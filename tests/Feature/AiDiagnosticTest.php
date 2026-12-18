<?php

namespace Tests\Feature;

use App\Services\AiModelChain;
use App\Services\AiRelayDiagnostics;
use App\Services\GroqClient;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AiDiagnosticTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.diagnostics.token' => 'diag-token',
            'services.gemini.key' => 'secret-gemini-key',
            'services.ai_proxy.url' => 'https://relay.test/',
            'services.ai_proxy.secret' => 'secret-relay-value',
        ]);
    }

    public function test_missing_or_wrong_token_is_a_404(): void
    {
        $this->get('/_diag/ai')->assertNotFound();
        $this->get('/_diag/ai?token=nope')->assertNotFound();
    }

    public function test_route_is_disabled_when_no_token_is_configured(): void
    {
        config(['services.diagnostics.token' => '']);

        $this->get('/_diag/ai?token=')->assertNotFound();
    }

    public function test_whisper_report_is_token_gated_and_does_not_run_provider_probes(): void
    {
        Http::preventStrayRequests();
        config(['logging.channels.groq_whisper.path' => null]);

        $this->get('/_diag/ai?only=whisper')->assertNotFound();
        $this->get('/_diag/ai?only=whisper&token=wrong')->assertNotFound();
        $this->get('/_diag/ai?only=whisper&token=diag-token&clear_log=1')
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('No entries yet', false)
            ->assertDontSee('Clearing laravel.log', false);

        Http::assertNothingSent();
    }

    public function test_relay_report_compares_upload_sizes_and_provider_paths_without_disclosing_secrets(): void
    {
        config(['services.ai_proxy.slots.vps.url' => 'https://relay.test/']);
        Http::preventStrayRequests();
        Http::fake([
            'relay.test/*' => fn ($request) => strlen($request->body()) === 100000
                ? Http::failedConnection('cURL error 28: private transport message')
                : Http::response('bad auth', 401),
        ]);

        $this->get('/_diag/ai?only=relay')->assertNotFound();
        $this->get('/_diag/ai?only=relay&token=diag-token')
            ->assertOk()
            ->assertSee('relay_small_http1:', false)
            ->assertSee('relay_large_http1:', false)
            ->assertSee('relay_large_http2:', false)
            ->assertSee('origin_large:', false)
            ->assertSee('Groq:', false)
            ->assertSee('Gemini:', false)
            ->assertSee('Pexels:', false)
            ->assertSee('"relay_bad_auth":true', false)
            ->assertSee('ConnectionException', false)
            ->assertDontSee('private transport message', false)
            ->assertDontSee('secret-relay-value', false);

        Http::assertSent(fn ($request) => $request->hasHeader('X-Relay-Url', 'https://api.groq.com/openai/v1/models')
            && $request->hasHeader('X-Relay-Trace')
            && ! $request->hasHeader('Authorization'));
    }

    public function test_transfer_statistics_include_upload_progress_without_request_content(): void
    {
        $stats = new TransferStats(new Request('POST', 'https://relay.test/?token=private', [], 'private body'), null, 12, 28, [
            'size_upload' => 4200,
            'appconnect_time' => 0.3,
            'starttransfer_time' => 0,
            'total_time' => 12,
            'url' => 'https://relay.test/?token=private',
        ]);

        $this->assertSame([
            'http_status' => null,
            'curl_errno' => 28,
            'appconnect_time' => 0.3,
            'starttransfer_time' => 0.0,
            'total_time' => 12.0,
            'size_upload' => 4200.0,
            'primary_ip' => null,
        ], AiRelayDiagnostics::transfer($stats));
    }

    public function test_a_failed_large_direct_upload_requests_a_new_health_probe(): void
    {
        config(['services.ai_proxy.target' => 'vps-direct']);
        Cache::put(AiRelayDiagnostics::DIRECT_UPLOAD_PROBE_KEY, true, now()->addMinutes(15));
        $stats = new TransferStats(new Request('POST', 'https://relay.test/', [], str_repeat('a', 750000)), null, 12, 28);

        AiRelayDiagnostics::logTransfer((string) Str::uuid(), 'https://api.groq.com/openai/v1/audio/transcriptions', $stats);

        $this->assertFalse(Cache::has(AiRelayDiagnostics::DIRECT_UPLOAD_PROBE_KEY));
    }

    public function test_whisper_probe_uses_the_selected_origin_with_tls_verification(): void
    {
        config([
            'services.ai_proxy.slots.vps.url' => 'https://relay.test/',
            'services.ai_proxy.slots.vps.secret' => 'test-relay-secret',
            'services.groq.key' => 'test-groq-secret',
            'services.groq.whisper_models' => ['whisper-large-v3-turbo'],
        ]);
        Http::preventStrayRequests();
        Http::fake(function ($request, $options) {
            $this->assertSame(['relay.test:443:82.115.21.133'], $options['curl'][CURLOPT_RESOLVE]);
            $this->assertNotFalse($options['verify'] ?? true);
            $this->assertTrue($request->hasHeader('X-Relay-Auth', 'test-relay-secret'));

            return Http::response(['text' => '']);
        });

        $this->get('/_diag/ai?only=whisper-probe&via=vps-direct&token=diag-token')
            ->assertOk()
            ->assertSee('128044 bytes', false)
            ->assertSee('OK — Whisper returned', false)
            ->assertDontSee('test-groq-secret', false);
        Http::assertSentCount(1);
    }

    public function test_the_long_whisper_probe_uploads_the_three_minute_webm_and_reports_the_decoded_duration(): void
    {
        config([
            'services.ai_proxy.slots.vps.url' => 'https://relay.test/',
            'services.ai_proxy.slots.vps.secret' => 'test-relay-secret',
            'services.groq.key' => 'test-groq-secret',
            'services.groq.whisper_models' => ['whisper-large-v3-turbo'],
        ]);
        Http::preventStrayRequests();
        Http::fake(['relay.test/*' => Http::response(['text' => 'A synthetic recording.', 'duration' => 180.0])]);

        $this->get('/_diag/ai?only=whisper-probe&via=vps-direct&duration=180&token=diag-token')
            ->assertOk()
            ->assertSee('757651 bytes', false)
            ->assertSee('Whisper decoded duration: 180 seconds; transcript words: 3', false)
            ->assertDontSee('test-groq-secret', false);

        Http::assertSent(fn ($request) => str_contains($request->body(), 'whisper-diagnostic-180.webm')
            && strlen($request->body()) > 750000);
    }

    public function test_whisper_report_shows_the_connection_and_http_failures_without_raw_payloads(): void
    {
        $logPath = sys_get_temp_dir().'/whisper-test-'.Str::uuid();
        $datedLog = $logPath.'-'.now()->format('Y-m-d').'.log';
        $audio = tmpfile();
        fwrite($audio, 'private-recording-bytes');
        config([
            'logging.channels.groq_whisper.path' => $logPath.'.log',
            'services.groq.key' => 'secret-groq-key',
            'services.groq.whisper_models' => ['whisper-large-v3-turbo', 'whisper-large-v3'],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'relay.test/*' => Http::sequence()
                ->pushFailedConnection('cURL error 28: private transport message')
                ->push(['error' => [
                    'type' => 'invalid_request_error',
                    'code' => 'secret-groq-key',
                    'message' => 'Provider echoed private learner text and secret-groq-key',
                ]], 400, ['X-Request-ID' => 'request-123', 'Retry-After' => '10'])
                ->push(['text' => 'private transcript']),
        ]);

        try {
            try {
                (new GroqClient)->transcribe(stream_get_meta_data($audio)['uri'], source: 'talk_it_out');
                $this->fail('The provider error should still reach the caller.');
            } catch (RequestException $e) {
                $this->assertSame(400, $e->response->status());
            }

            $this->assertSame('private transcript', (new GroqClient)->transcribe(stream_get_meta_data($audio)['uri']));

            $this->get('/_diag/ai?only=whisper&token=diag-token')
                ->assertOk()
                ->assertSee('"source":"talk_it_out"', false)
                ->assertSee('"audio_bytes":23', false)
                ->assertSee('"multipart_extension":"webm"', false)
                ->assertSee('"model":"whisper-large-v3-turbo"', false)
                ->assertSee('"curl_errno":28', false)
                ->assertSee('"model":"whisper-large-v3"', false)
                ->assertSee('"relay_trace_id":"'.Http::recorded()->last()[0]->header('X-Relay-Trace')[0].'"', false)
                ->assertSee('"http_status":400', false)
                ->assertSee('"stop_reason":"bad_request"', false)
                ->assertSee('"provider_error_type":"invalid_request_error"', false)
                ->assertSee('"retry-after":"10"', false)
                ->assertSee('"x-request-id":"request-123"', false)
                ->assertSee('"candidates":["whisper-large-v3"],"unavailable_at_selection":{"whisper-large-v3-turbo":', false)
                ->assertSee('"reason":"transient"', false)
                ->assertDontSee('private', false)
                ->assertDontSee('secret-groq-key', false);

            $this->assertStringNotContainsString('secret-groq-key', file_get_contents($datedLog));
            Http::assertSentCount(3);
        } finally {
            fclose($audio);
            @unlink($datedLog);
        }
    }

    public function test_report_shows_the_real_failure_and_never_leaks_secrets(): void
    {
        Http::fake([
            'relay.test/*' => Http::response('bad auth secret-relay-value', 401),
            '*' => Http::response('blocked', 403),
        ]);

        $response = $this->get('/_diag/ai?token=diag-token');

        $response->assertOk();
        $response->assertSee('HTTP 401', false);
        $response->assertSee('FAILED', false);
        $response->assertSee('response status: 401', false);
        $response->assertSee('body-size sweep', false);
        $response->assertSee('Control: big POST bodies', false);
        $response->assertSee('relay VPS itself', false);
        $response->assertSee('Relay upload sweep', false);
        $response->assertSee('body ~256000 bytes, no auth', false);
        $response->assertSee('GroqClient::transcribe()', false);
        $response->assertDontSee('secret-relay-value', false);
        $response->assertDontSee('secret-gemini-key', false);
    }

    public function test_the_chain_report_flags_a_retired_model_and_a_model_in_the_penalty_box(): void
    {
        config([
            'services.gemini.chat_models' => ['retired-model', 'tired-model'],
            'services.gemini.judge_models' => ['tired-model'],
            'services.groq.key' => 'secret-groq-key',
            'services.groq.whisper_models' => ['whisper-large-v3-turbo'],
        ]);
        (new AiModelChain)->markUnavailable('gemini', 'tired-model', AiModelChain::KIND_DAILY_QUOTA, 3600);

        Http::fake(function ($request) {
            $target = $request->header('X-Relay-Url')[0] ?? '';

            return match (true) {
                str_ends_with($target, '/v1beta/models/retired-model') => Http::response(['error' => 'gone'], 404),
                str_ends_with($target, '/v1beta/models/tired-model') => Http::response(['name' => 'models/tired-model']),
                str_ends_with($target, '/openai/v1/models') => Http::response(['data' => [['id' => 'whisper-large-v3-turbo']]]),
                default => Http::response('blocked', 403),
            };
        });

        $response = $this->get('/_diag/ai?token=diag-token');

        $response->assertSee('1. retired-model — GONE', false);
        $response->assertSee('2. tired-model — exists; SKIPPED (daily_quota)', false);
        $response->assertSee('1. whisper-large-v3-turbo — exists; in rotation', false);
        $response->assertSee('gemini chat chain: retired-model → tired-model', false);
        $response->assertDontSee('secret-groq-key', false);
    }

    public function test_the_transcription_probe_sends_a_real_wav_through_the_relay_and_reports_what_whisper_said(): void
    {
        config(['services.groq.key' => 'secret-groq-key']);
        Http::fake([
            'relay.test/*' => Http::response(['text' => ' hello tone'], 200),
            '*' => Http::response('blocked', 403),
        ]);

        $this->get('/_diag/ai?token=diag-token')
            ->assertOk()
            ->assertSee('Whisper returned: "hello tone"', false)
            ->assertDontSee('secret-groq-key', false);

        Http::assertSent(fn ($request) => $request->hasHeader('X-Relay-Url', 'https://api.groq.com/openai/v1/audio/transcriptions')
            && str_contains($request->body(), 'RIFF')
            && str_contains($request->body(), 'WAVEfmt '));
    }

    public function test_the_upload_sweep_posts_big_bodies_to_the_relay_without_its_secret(): void
    {
        Http::fake(['relay.test/*' => Http::response('bad auth', 401), '*' => Http::response('x', 403)]);

        $this->get('/_diag/ai?token=diag-token')->assertOk();

        Http::assertSent(fn ($request) => $request->url() === 'https://relay.test/'
            && strlen($request->body()) === 256_000
            && ! $request->hasHeader('X-Relay-Auth'));
    }

    public function test_clear_log_only_empties_the_log_when_asked(): void
    {
        Http::fake(['*' => Http::response('blocked', 403)]);
        $log = storage_path('logs/laravel.log');
        $original = is_file($log) ? file_get_contents($log) : null;

        try {
            file_put_contents($log, 'old noisy log');

            $this->get('/_diag/ai?token=diag-token')->assertOk();
            $this->assertStringContainsString('old noisy log', file_get_contents($log));

            $this->get('/_diag/ai?token=diag-token&clear_log=1')->assertOk()->assertSee('cleared: freed', false);
            $this->assertSame('', file_get_contents($log));
        } finally {
            $original === null ? @unlink($log) : file_put_contents($log, $original);
        }
    }
}
