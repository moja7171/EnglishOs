<?php

namespace App\Services;

use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AiRelayDiagnostics
{
    public const DIRECT_UPLOAD_PROBE_KEY = 'ai-relay-failover:direct-upload-probe';

    /** @return array<string, mixed> */
    public static function transfer(TransferStats $stats): array
    {
        $result = ['http_status' => $stats->getResponse()?->getStatusCode()];
        $error = $stats->getHandlerErrorData();
        $result['curl_errno'] = is_int($error) ? $error : null;

        foreach (['namelookup_time', 'connect_time', 'appconnect_time', 'pretransfer_time', 'starttransfer_time', 'total_time', 'size_upload', 'size_download', 'http_version'] as $name) {
            $value = $stats->getHandlerStat($name);

            if (is_numeric($value)) {
                $result[$name] = round((float) $value, 4);
            }
        }

        $ip = $stats->getHandlerStat('primary_ip');
        $result['primary_ip'] = filter_var($ip, FILTER_VALIDATE_IP) ?: null;

        return $result;
    }

    public static function logTransfer(string $traceId, string $target, TransferStats $stats): void
    {
        try {
            Log::channel('ai_relay')->info('AI relay transfer', [
                'trace_id' => $traceId,
                'provider' => parse_url($target, PHP_URL_HOST),
                'relay' => $stats->getEffectiveUri()->getHost(),
                ...self::transfer($stats),
            ]);

            if (config('services.ai_proxy.target') === 'vps-direct'
                && ! $stats->hasResponse()
                && ($stats->getRequest()->getBody()->getSize() ?? 0) >= 100000) {
                Cache::forget(self::DIRECT_UPLOAD_PROBE_KEY);
            }
        } catch (Throwable) {
            // Diagnostics must not interrupt provider requests.
        }
    }

    /** @return list<string> */
    public function report(): array
    {
        $url = (string) config('services.ai_proxy.url');
        $primary = (string) config('services.ai_proxy.slots.vps.url');
        $secret = (string) config('services.ai_proxy.secret');
        $lines = [
            'AI relay network diagnostics — '.now()->toIso8601String(),
            'Active relay: '.GroqWhisperDiagnostics::relayHost(),
            'Active slot: '.config('services.ai_proxy.target'),
            'PHP: '.PHP_VERSION.'; cURL: '.(function_exists('curl_version') ? curl_version()['version'] : 'missing'),
            'All timings in seconds; upload/download sizes in bytes.',
            'Upload probes expect the relay to return HTTP 401 bad auth; provider probes use no provider keys.',
            '',
            '== Recent outbound transfers (newest last) ==',
            ...$this->recent(),
            '',
            '== Live probes from this application host ==',
        ];

        if ($url === '') {
            return [...$lines, 'Relay not configured.'];
        }

        $probes = [
            'relay_small_http1' => [$url, 3000, 1.1, [], null],
            'relay_large_http1' => [$url, 100000, 1.1, [], null],
            'relay_large_http2' => [$url, 100000, 2.0, [], null],
        ];

        $originProbes = [];
        $origin = $this->originOptions($primary);

        if ($origin !== null) {
            $originProbes['origin_small'] = [$primary, 3000, 1.1, $origin, null];
            $originProbes['origin_large'] = [$primary, 100000, 1.1, $origin, null];
        } else {
            $lines[] = 'Direct VPS probe unavailable (origin IP or HTTPS relay not configured).';
        }

        if ($secret !== '') {
            foreach ([
                'Groq' => 'https://api.groq.com/openai/v1/models',
                'Gemini' => 'https://generativelanguage.googleapis.com/v1beta/models',
                'Pexels' => 'https://api.pexels.com/v1/search?query=english&per_page=1',
            ] as $name => $target) {
                $probes[$name] = [$url, 0, 1.1, [], $target];
            }
        }

        $timings = [];
        $traceIds = [];
        $responses = $this->runProbes($probes, $secret, $timings, $traceIds);

        // CURLOPT_RESOLVE modifies libcurl's shared DNS cache inside a pool.
        // Separate handlers keep origin resolution out of the Cloudflare probes.
        if ($originProbes !== []) {
            $responses += $this->runProbes($originProbes, $secret, $timings, $traceIds);
        }

        foreach ($probes + $originProbes as $name => [, $bytes]) {
            $response = $responses[$name] ?? null;
            preg_match('/\bcURL error (\d{1,3}):/i', $response instanceof Throwable ? $response->getMessage() : '', $curl);
            $lines[] = $name.': '.json_encode([
                'trace_id' => $traceIds[$name],
                'expected_upload_bytes' => $bytes,
                'http_status' => $response instanceof Response ? $response->status() : null,
                'relay_bad_auth' => $response instanceof Response && $response->status() === 401 && trim($response->body()) === 'bad auth',
                'response_is_json' => $response instanceof Response && str_contains(strtolower($response->header('Content-Type')), 'json'),
                'error_class' => $response instanceof Throwable ? $response::class : null,
                'curl_errno' => isset($curl[1]) ? (int) $curl[1] : null,
                ...($timings[$name] ?? []),
            ], JSON_UNESCAPED_SLASHES);
        }

        return $lines;
    }

    /**
     * @param  array<string, array>  $probes
     * @param  array<string, array>  $timings
     * @param  array<string, string>  $traceIds
     * @return array<string, Response|Throwable>
     */
    private function runProbes(array $probes, string $secret, array &$timings, array &$traceIds): array
    {
        return Http::pool(function (Pool $pool) use ($probes, $secret, &$timings, &$traceIds): void {
            foreach ($probes as $name => [$endpoint, $bytes, $version, $options, $target]) {
                $trace = (string) Str::uuid();
                $traceIds[$name] = $trace;
                if (defined('CURLOPT_FRESH_CONNECT')) {
                    $options['curl'][CURLOPT_FRESH_CONNECT] = true;
                    $options['curl'][CURLOPT_FORBID_REUSE] = true;
                }
                $request = $pool->as($name)->connectTimeout(3)->timeout(9)
                    ->withHeaders(['X-Relay-Trace' => $trace])
                    ->withOptions($options + [
                        'allow_redirects' => false,
                        'version' => $version,
                        'on_stats' => function (TransferStats $stats) use (&$timings, $name): void {
                            $timings[$name] = self::transfer($stats);
                        },
                    ]);

                if ($target !== null) {
                    $request->withHeaders(['X-Relay-Auth' => $secret, 'X-Relay-Url' => $target])->get($endpoint);
                } else {
                    $request->withBody(str_repeat('a', $bytes), 'application/octet-stream')->post($endpoint);
                }
            }
        });
    }

    /** @return array<string, mixed>|null */
    public function originOptions(string $url): ?array
    {
        $host = parse_url($url, PHP_URL_HOST);
        $ip = config('services.ai_proxy.vps_origin_ip');

        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! $host || ! defined('CURLOPT_RESOLVE') || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }

        $port = parse_url($url, PHP_URL_PORT) ?? 443;

        return ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]]];
    }

    /** @return list<string> */
    private function recent(): array
    {
        $path = (string) config('logging.channels.ai_relay.path');
        $file = @fopen(dirname($path).'/'.pathinfo($path, PATHINFO_FILENAME).'-'.now()->toDateString().'.log', 'rb');

        if ($file === false) {
            return ['No transfer records yet.'];
        }

        try {
            $offset = max(0, (fstat($file)['size'] ?? 0) - 131072);
            fseek($file, $offset);

            if ($offset > 0) {
                fgets($file);
            }

            $lines = explode("\n", (string) stream_get_contents($file, 131072));
            array_pop($lines);

            return array_slice(array_values(array_filter($lines, fn (string $line): bool => str_contains($line, 'AI relay transfer {'))), -30);
        } finally {
            fclose($file);
        }
    }
}
