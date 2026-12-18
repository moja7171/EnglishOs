<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class GroqWhisperDiagnostics
{
    private const CHANNEL = 'groq_whisper';

    private const TAIL_BYTES = 131_072;

    private array $attempts = [];

    private array $walks = [];

    private array $audio = [];

    private string $stage = 'checking_key';

    /** @param list<string> $models */
    public function __construct(private readonly string $source, private readonly int $startedAt, private readonly array $models, private readonly ?string $traceId) {}

    public function stage(string $stage): void
    {
        $this->stage = $stage;
    }

    public function audio(int $bytes, string $mime, string $extension, bool $generatedFilename): void
    {
        $this->audio = [
            'audio_bytes' => $bytes,
            'audio_mime' => $mime ?: null,
            'multipart_extension' => preg_match('/\A[a-z0-9]{1,10}\z/i', $extension) ? $extension : null,
            'multipart_name_source' => $generatedFilename ? 'generated' : 'upload',
        ];
    }

    /**
     * @param  list<string>  $candidates
     * @param  array<string, array{until: int, reason: string, since: int}>  $unavailable
     */
    public function walk(string $keySource, string $stopReason, array $candidates, array $unavailable): void
    {
        $this->walks[] = [
            'key_source' => $keySource,
            'candidates' => $candidates,
            'unavailable_at_selection' => $unavailable,
            'stop_reason' => $stopReason,
        ];
    }

    public function attempt(string $apiKey, string $keySource, string $model, int $timeout, int $startedAt, ?Response $response, ?Throwable $error, ?string $kind, ?string $relayTrace): void
    {
        $headers = [];
        $secrets = array_filter([
            $apiKey,
            (string) config('services.groq.key'),
            (string) config('services.ai_proxy.secret'),
            (string) config('services.diagnostics.token'),
        ]);

        foreach ([
            'Retry-After', 'X-RateLimit-Limit-Requests', 'X-RateLimit-Remaining-Requests',
            'X-RateLimit-Reset-Requests', 'X-RateLimit-Limit-Tokens', 'X-RateLimit-Remaining-Tokens',
            'X-RateLimit-Reset-Tokens', 'X-Request-ID', 'CF-Ray',
        ] as $header) {
            $value = $response?->header($header);

            if (is_string($value) && preg_match('/\A[a-z0-9,. :_+-]{1,100}\z/i', $value) && ! Str::contains($value, $secrets)) {
                $headers[strtolower($header)] = $value;
            }
        }

        $errorType = $response?->failed() ? $response->json('error.type') : null;
        $errorCode = $response?->failed() ? $response->json('error.code') : null;
        $message = $error?->getMessage() ?? '';
        preg_match('/\bcURL error (\d{1,3}):/i', $message, $curl);

        $this->attempts[] = [
            'key_source' => $keySource,
            'model' => $model,
            'relay_trace_id' => $relayTrace,
            'timeout_seconds' => $timeout,
            'elapsed_ms' => (int) round((hrtime(true) - $startedAt) / 1e6),
            'http_status' => $response?->status(),
            'kind' => $kind,
            'error_class' => $error === null ? null : $error::class,
            'curl_errno' => isset($curl[1]) ? (int) $curl[1] : null,
            'provider_error_type' => self::errorIdentifier($errorType, $secrets),
            'provider_error_code' => self::errorIdentifier($errorCode, $secrets),
            'response_is_json' => $response === null ? null : str_contains(strtolower($response->header('Content-Type') ?? ''), 'json'),
            'response_hint' => $response?->failed() ? $this->failureHint($response) : null,
            'headers' => $headers,
        ];
    }

    public function finish(?Throwable $error, ?bool $hasText): void
    {
        self::write('Groq Whisper transcription', [
            'trace_id' => $this->traceId,
            'source' => $this->source,
            'stage' => $this->stage,
            'relay' => self::relayHost(),
            'elapsed_ms' => (int) round((hrtime(true) - $this->startedAt) / 1e6),
            'final_error_class' => $error === null ? null : $error::class,
            'has_transcript' => $hasText,
            ...$this->audio,
            'configured_models' => $this->models,
            'walks' => $this->walks,
            'attempts' => $this->attempts,
        ]);
    }

    /** @param list<string> $failedRules */
    public static function flowFailure(string $traceId, string $stage, Throwable $error, array $failedRules = [], string $source = 'talk_it_out'): void
    {
        self::write('Groq Whisper flow failure', [
            'trace_id' => $traceId,
            'source' => $source,
            'stage' => $stage,
            'final_error_class' => $error::class,
            'failed_upload_rules' => $failedRules,
        ]);
    }

    /** @param array<string, mixed> $context */
    private static function write(string $message, array $context): void
    {
        try {
            $context['trace_id'] ??= (string) Str::uuid();
            Log::channel(self::CHANNEL)->info($message, $context);
        } catch (Throwable) {
            // A logging failure must never change the transcription result.
        }
    }

    public static function relayHost(): string
    {
        $url = (string) config('services.ai_proxy.url');

        return $url === '' ? 'direct' : (parse_url($url, PHP_URL_HOST) ?: 'invalid relay URL');
    }

    /** @return list<string> */
    public static function recent(bool $failuresOnly = false): array
    {
        $path = (string) config('logging.channels.'.self::CHANNEL.'.path');

        if ($path === '') {
            return [];
        }

        $entries = [];

        foreach ([now()->subDay(), now()] as $day) {
            $datedPath = dirname($path).'/'.pathinfo($path, PATHINFO_FILENAME).'-'.$day->format('Y-m-d').'.log';
            $file = @fopen($datedPath, 'rb');

            if ($file === false) {
                continue;
            }

            try {
                $stat = fstat($file);
                $offset = max(0, ($stat['size'] ?? 0) - self::TAIL_BYTES);
                fseek($file, $offset);

                if ($offset > 0) {
                    fgets($file);
                }

                $tail = (string) stream_get_contents($file, self::TAIL_BYTES);
                $lines = explode("\n", $tail);
                array_pop($lines);
                $entries = [...$entries, ...array_filter($lines, fn (string $line): bool => preg_match('/ Groq Whisper (?:transcription|flow failure) \{/', $line) === 1)];
            } finally {
                fclose($file);
            }
        }

        if ($failuresOnly) {
            $failedTraces = [];

            foreach ($entries as $entry) {
                if (preg_match('/"(?:final_error_class|error_class)":"|"has_transcript":false/', $entry) && preg_match('/"trace_id":"([a-f0-9-]+)"/i', $entry, $trace)) {
                    $failedTraces[$trace[1]] = true;
                }
            }

            $entries = array_filter($entries, fn (string $entry): bool => preg_match('/"trace_id":"([a-f0-9-]+)"/i', $entry, $trace) && isset($failedTraces[$trace[1]]));
        }

        return array_slice($entries, -15);
    }

    /** @param array<string> $secrets */
    private static function errorIdentifier(mixed $value, array $secrets): ?string
    {
        return (is_string($value) || is_int($value)) && preg_match('/\A(?!gsk_)[a-z0-9_-]{1,64}\z/i', (string) $value)
            && ! Str::contains((string) $value, $secrets)
            ? (string) $value
            : null;
    }

    private function failureHint(Response $response): ?string
    {
        $body = $response->body();
        $message = $response->json('error.message');
        $message = is_string($message) ? strtolower($message) : '';

        return match (true) {
            trim($body) === 'bad auth' => 'relay_rejected_auth',
            trim($body) === 'target not allowed' => 'relay_rejected_target',
            str_starts_with($body, 'relay fetch failed') => 'relay_fetch_failed',
            preg_match('/\Aerror code:\s*\d{4}\s*\z/i', $body) === 1 => trim($body),
            str_contains($message, 'invalid api key') => 'provider_rejected_key',
            str_contains($message, 'rate limit') => 'provider_rate_limit',
            str_contains($message, 'file') && str_contains($message, 'format') => 'provider_file_format',
            str_contains($message, 'audio') && str_contains($message, 'duration') => 'provider_audio_duration',
            $message !== '' => 'provider_error_message_present',
            default => null,
        };
    }
}
