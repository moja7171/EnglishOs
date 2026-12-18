<?php

namespace App\Services;

use App\Models\AiUsageLog;
use App\Services\Concerns\UsesOutboundProxy;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Thin wrapper around Groq's OpenAI-compatible Whisper transcription API —
 * turns a learner's recorded Speaking Evidence into text. See EOS-009 §11.
 */
class GroqClient
{
    use UsesOutboundProxy;

    private const PROVIDER = 'groq';

    /** How a transcription shows in the admin's usage log. */
    private const USAGE_PROFILE = 'whisper';

    /** ...and a chat answer that grades the learner. */
    private const JUDGE_PROFILE = 'judge';

    /**
     * The gpt-oss models think before they answer, and that thinking is
     * counted in the reply's token cap: a cap sized for the answer alone
     * ends the reply empty. This much room is added on top of it.
     */
    private const REASONING_HEADROOM_TOKENS = 1000;

    private readonly string $apiKey;

    /**
     * Set only when the caller pinned models in the constructor (ad-hoc
     * probes such as the diagnostics report); a pinned chain never touches
     * the shared "unavailable" memory.
     *
     * @var list<array{model: string, thinking_level: ?string}>|null
     */
    private readonly ?array $pinnedChain;

    private readonly AiModelChain $chain;

    /**
     * The signed-in learner's own key (see AppServiceProvider), tried
     * before the app's key. Empty means "use the app's key".
     */
    private readonly string $personalKey;

    public function __construct(?string $apiKey = null, ?string $whisperModel = null, ?string $fallbackModel = null, ?string $personalKey = null)
    {
        $this->apiKey = $apiKey ?? (string) config('services.groq.key');
        $this->personalKey = trim((string) $personalKey);
        $this->chain = new AiModelChain;

        $this->pinnedChain = ($whisperModel !== null || $fallbackModel !== null)
            ? AiModelChain::parseChain([
                $whisperModel ?? (string) config('services.groq.whisper_model', 'whisper-large-v3-turbo'),
                $fallbackModel ?? (string) config('services.groq.fallback_model', 'whisper-large-v3'),
            ])
            : null;
    }

    /**
     * The configured Whisper chain, best first, with the legacy model +
     * fallback pair standing in when no list is configured.
     *
     * @return list<array{model: string, thinking_level: ?string}>
     */
    public function configuredChain(): array
    {
        if ($this->pinnedChain !== null) {
            return $this->pinnedChain;
        }

        $configured = AiModelChain::parseChain((array) config('services.groq.whisper_models', []));

        if ($configured !== []) {
            return $configured;
        }

        return AiModelChain::parseChain([
            (string) config('services.groq.whisper_model', 'whisper-large-v3-turbo'),
            (string) config('services.groq.fallback_model', 'whisper-large-v3'),
        ]);
    }

    /**
     * The chat models that answer when Gemini cannot, best first
     * (services.groq.judge_models) — empty when the fallback is turned off.
     *
     * @return list<array{model: string, thinking_level: ?string}>
     */
    public function judgeChain(): array
    {
        return AiModelChain::parseChain((array) config('services.groq.judge_models', []));
    }

    /**
     * True when chat() has a key and a model chain to answer with — so
     * GeminiClient knows whether a failed walk is really a learner left
     * without an answer.
     */
    public function canChat(): bool
    {
        return ($this->apiKey !== '' || $this->personalKey !== '') && $this->judgeChain() !== [];
    }

    /**
     * Sends a prompt to Groq's OpenAI-compatible chat endpoint and returns
     * the model's text reply — the same call shape as GeminiClient::chat(),
     * which hands every prompt here when Gemini cannot answer. Walks the
     * chain with the same rules (learner's own key first, then the app's; a
     * model that fails is skipped for a while).
     *
     * @param  array<int, array{role: string, text: string}>  $messages  Oldest first. role is 'user' or 'model'.
     * @param  bool  $json  Ask for a JSON object reply (the prompt must say JSON).
     * @param  string  $profile  How the call shows in the admin's usage log: the calling GeminiClient profile.
     */
    public function chat(array $messages, ?string $systemPrompt = null, ?int $maxOutputTokens = null, bool $json = false, string $profile = self::JUDGE_PROFILE): string
    {
        if ($this->apiKey === '' && $this->personalKey === '') {
            throw new RuntimeException('GROQ_API_KEY is not set.');
        }

        $payload = [
            'messages' => [
                ...($systemPrompt ? [['role' => 'system', 'content' => $systemPrompt]] : []),
                ...collect($messages)->map(fn (array $m) => [
                    'role' => $m['role'] === 'model' ? 'assistant' : 'user',
                    'content' => $m['text'],
                ])->all(),
            ],
            'temperature' => 0.2,
        ];

        if ($maxOutputTokens !== null) {
            $payload['max_completion_tokens'] = $maxOutputTokens + self::REASONING_HEADROOM_TOKENS;
        }

        if ($json) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $limits = [
            'max_attempts' => (int) config('services.groq.judge_max_attempts', 2),
            'budget' => (int) config('services.groq.judge_total_budget', 15),
            'attempt_timeout' => (int) config('services.groq.judge_attempt_timeout', 10),
        ];

        $usage = new AiUsage;

        if ($this->personalKey !== '') {
            try {
                return $usage->track(self::PROVIDER, $profile, AiUsageLog::KEY_OWN, fn () => $this->chain->walk(
                    provider: self::PROVIDER,
                    logLabel: 'GroqClient chat (personal key)',
                    chain: $this->judgeChain(),
                    attempt: fn (array $entry, int $timeout) => $this->chatAttempt($this->personalKey, $entry['model'], $payload, $timeout),
                    limits: GeminiClient::personalKeyLimits($limits),
                    tracked: false,
                ));
            } catch (Throwable $e) {
                if ($this->apiKey === '') {
                    throw $e;
                }
            }
        }

        $usage->ensureAppKeyAllowed(self::PROVIDER, $profile);

        return $usage->track(self::PROVIDER, $profile, AiUsageLog::KEY_APP, fn () => $this->chain->walk(
            provider: self::PROVIDER,
            logLabel: 'GroqClient chat',
            chain: $this->judgeChain(),
            attempt: fn (array $entry, int $timeout) => $this->chatAttempt($this->apiKey, $entry['model'], $payload, $timeout),
            limits: $limits,
            chainName: 'Groq chat',
        ));
    }

    /**
     * One timeout-bounded chat attempt against a single model. Left to
     * throw on failure — chat() decides whether to try the next model.
     */
    private function chatAttempt(string $apiKey, string $model, array $payload, int $timeoutSeconds): string
    {
        $url = 'https://api.groq.com/openai/v1/chat/completions';

        // Low effort: a grade or a short reply does not need long thinking,
        // and every second of it is the learner waiting.
        $extra = str_starts_with($model, 'openai/gpt-oss') ? ['reasoning_effort' => 'low'] : [];

        // 1 attempt per model: the next model in the chain IS the retry.
        $response = $this->withOutboundProxy(
            Http::withToken($apiKey)
                ->timeout($timeoutSeconds),
            $url,
        )
            ->post($this->outboundUrl($url), ['model' => $model] + $extra + $payload)
            ->throw();

        return (string) data_get($response->json(), 'choices.0.message.content', '');
    }

    /**
     * Transcribes a local audio file and returns the plain-text result.
     */
    public function transcribe(string $audioPath, string $source = 'whisper', ?string $traceId = null): string
    {
        return $this->request($audioPath, source: $source, traceId: $traceId)['text'];
    }

    /**
     * Same transcription, but also returns the recording's real duration
     * in seconds (Whisper's own verbose_json output, not guessed) — lets a
     * caller derive a genuine speaking-pace signal (words per minute) for
     * AI feedback on HOW something was said, not just what was said. See
     * ⚡ai-conversation1.blade.php's transcribeAndReflect().
     *
     * @return array{text: string, duration: float}
     */
    public function transcribeWithDuration(string $audioPath, string $source = 'whisper'): array
    {
        return $this->request($audioPath, verbose: true, source: $source);
    }

    /**
     * Same transcription, split into Whisper's own segments (sentence/
     * phrase-length chunks — never individual words: neither Groq nor
     * OpenAI's Whisper API exposes true per-word confidence, only word
     * TIMESTAMPS with no probability attached), each tagged with a rough
     * confidence tier derived from that segment's avg_logprob. This is an
     * approximation — how sure Whisper was it heard the words right, not a
     * calibrated phonetic pronunciation score — good enough to flag "this
     * stretch is worth listening back to", not a precise measurement.
     * Thresholds are a starting heuristic, not derived from any dataset.
     *
     * @return array{text: string, duration: float, segments: list<array{text: string, confidence: string}>}
     */
    public function transcribeWithConfidence(string $audioPath): array
    {
        $data = $this->request($audioPath, verbose: true, segments: true);

        $segments = collect($data['segments'])
            ->map(fn (array $segment) => [
                'text' => trim((string) ($segment['text'] ?? '')),
                'confidence' => self::confidenceTier((float) ($segment['avg_logprob'] ?? 0.0)),
            ])
            ->filter(fn (array $segment) => $segment['text'] !== '')
            ->values()
            ->all();

        return ['text' => $data['text'], 'duration' => $data['duration'], 'segments' => $segments];
    }

    /**
     * Same transcription, but keeping Whisper's own segment start/end
     * times (seconds) instead of collapsing them into a confidence tier
     * — the real timing a shadowing player pauses on. Meant to be called
     * once per mission audio file, offline (see
     * missions:cache-shadow-timestamps), never live on a page view.
     *
     * @return list<array{text: string, start: float, end: float}>
     */
    public function transcribeSegmentsWithTimestamps(string $audioPath): array
    {
        $data = $this->request($audioPath, verbose: true, segments: true);

        return collect($data['segments'])
            ->map(fn (array $segment) => [
                'text' => trim((string) ($segment['text'] ?? '')),
                'start' => (float) ($segment['start'] ?? 0.0),
                'end' => (float) ($segment['end'] ?? 0.0),
            ])
            ->filter(fn (array $segment) => $segment['text'] !== '')
            ->values()
            ->all();
    }

    /**
     * Same transcription, one entry per spoken WORD with its own real
     * start/end time (seconds). Segment timing is sentence-ish at best —
     * one segment can hold several sentences, so a line inside it could
     * only be placed by guessing — while word timing lets a shadow line's
     * pause land exactly where its last word ends. Offline only, like
     * transcribeSegmentsWithTimestamps() (see missions:cache-shadow-timestamps).
     *
     * @return list<array{text: string, start: float, end: float}>
     */
    public function transcribeWordsWithTimestamps(string $audioPath): array
    {
        $data = $this->request($audioPath, verbose: true, granularity: 'word');

        return collect($data['words'])
            ->map(fn (array $word) => [
                'text' => trim((string) ($word['word'] ?? '')),
                'start' => (float) ($word['start'] ?? 0.0),
                'end' => (float) ($word['end'] ?? 0.0),
            ])
            ->filter(fn (array $word) => $word['text'] !== '')
            ->values()
            ->all();
    }

    private static function confidenceTier(float $avgLogprob): string
    {
        return match (true) {
            $avgLogprob >= -0.35 => 'high',
            $avgLogprob >= -0.7 => 'medium',
            default => 'low',
        };
    }

    /**
     * @return array{text: string, duration: float, segments: array, words: array}
     */
    private function request(string $audioPath, bool $verbose = false, bool $segments = false, ?string $granularity = null, string $source = 'whisper', ?string $traceId = null): array
    {
        $diagnostics = new GroqWhisperDiagnostics($source, hrtime(true), array_column($this->configuredChain(), 'model'), $traceId);
        $result = null;
        $error = null;

        try {
            return $result = $this->requestWithDiagnostics($audioPath, $verbose, $segments, $granularity, $diagnostics);
        } catch (Throwable $e) {
            $error = $e;

            throw $e;
        } finally {
            $diagnostics->finish($error, $result === null ? null : trim($result['text']) !== '');
        }
    }

    /** @return array{text: string, duration: float, segments: array, words: array} */
    private function requestWithDiagnostics(string $audioPath, bool $verbose, bool $segments, ?string $granularity, GroqWhisperDiagnostics $diagnostics): array
    {
        if ($this->apiKey === '' && $this->personalKey === '') {
            throw new RuntimeException('GROQ_API_KEY is not set.');
        }

        $payload = [
            'response_format' => $verbose ? 'verbose_json' : 'json',
        ];

        if ($segments || $granularity !== null) {
            $payload['timestamp_granularities[]'] = $granularity ?? 'segment';
        }

        // file_get_contents() reads the audio into an in-memory string (not
        // a stream handle), so the same bytes are safe to resend both across
        // a single model's attempt() AND, if that model is the one that's
        // down, across the fallback attempt below.
        $diagnostics->stage('reading_audio');
        $fileBody = file_get_contents($audioPath);
        $filename = basename($audioPath);
        $mime = function_exists('mime_content_type') ? (@mime_content_type($audioPath) ?: '') : '';
        $generatedFilename = pathinfo($filename, PATHINFO_EXTENSION) === '';

        // Livewire temp uploads often have no extension (e.g. "php123.tmp").
        // Groq uses the filename to detect format, so give it a real audio
        // extension when missing to avoid a format-detection 400.
        if ($generatedFilename) {
            $extension = match (true) {
                str_contains($mime, 'webm') => 'webm',
                str_contains($mime, 'ogg') => 'ogg',
                str_contains($mime, 'mpeg'), str_contains($mime, 'mp3') => 'mp3',
                str_contains($mime, 'wav'), str_contains($mime, 'wave'), str_contains($mime, 'x-wav') => 'wav',
                str_contains($mime, 'mp4'), str_contains($mime, 'm4a'), str_contains($mime, 'aac') => 'm4a',
                default => 'webm',
            };

            $filename = "audio.{$extension}";
        }

        $diagnostics->audio(strlen($fileBody), $mime, pathinfo($filename, PATHINFO_EXTENSION), $generatedFilename);
        $logContext = ['audio_bytes' => strlen($fileBody), 'relay' => GroqWhisperDiagnostics::relayHost()];

        // Same chain walk as GeminiClient::chat() — Groq's Whisper endpoint
        // occasionally 503s, hangs, or runs out of its per-day audio
        // allowance too, and this backs every transcription call site
        // (Activation, Story Sequence, Picture Description, both AI
        // Conversation steps, partner sessions, friends conversation, Miss Rose
        // voice). The big upload is read once into a string above, so the
        // same bytes are safe to resend to the next model.
        $limits = [
            'max_attempts' => (int) config('services.groq.max_attempts', 3),
            'budget' => (int) config('services.groq.total_budget', 25),
            'attempt_timeout' => (int) config('services.groq.attempt_timeout', 12),
        ];

        // The learner's own key first, the app's key as the silent
        // fallback — same rules as GeminiClient::chat().
        $usage = new AiUsage;

        if ($this->personalKey !== '') {
            $diagnostics->stage('personal_key_chain');

            try {
                return $usage->track(self::PROVIDER, self::USAGE_PROFILE, AiUsageLog::KEY_OWN, fn () => $this->chain->walk(
                    provider: self::PROVIDER,
                    logLabel: 'GroqClient (personal key)',
                    chain: $this->configuredChain(),
                    attempt: fn (array $entry, int $timeout) => $this->attempt($this->personalKey, AiUsageLog::KEY_OWN, $entry['model'], $payload, $fileBody, $filename, $timeout, $diagnostics),
                    limits: GeminiClient::personalKeyLimits($limits),
                    tracked: false,
                    logContext: $logContext,
                    monitor: fn (string $reason, array $candidates, array $unavailable) => $diagnostics->walk(AiUsageLog::KEY_OWN, $reason, $candidates, $unavailable),
                ));
            } catch (Throwable $e) {
                if ($this->apiKey === '') {
                    throw $e;
                }
            }
        }

        $diagnostics->stage('app_key_chain');
        $walkAppKey = fn () => $this->chain->walk(
            provider: self::PROVIDER,
            logLabel: 'GroqClient',
            chain: $this->configuredChain(),
            attempt: fn (array $entry, int $timeout) => $this->attempt($this->apiKey, AiUsageLog::KEY_APP, $entry['model'], $payload, $fileBody, $filename, $timeout, $diagnostics),
            limits: $limits,
            tracked: $this->pinnedChain === null,
            // The upload size is what failed on the Iranian host's network
            // path for big bodies, so it is part of every failure line.
            logContext: $logContext,
            chainName: 'Groq Whisper',
            monitor: fn (string $reason, array $candidates, array $unavailable) => $diagnostics->walk(AiUsageLog::KEY_APP, $reason, $candidates, $unavailable),
        );

        // A pinned chain is an admin probe (diagnostics), not a learner's request.
        if ($this->pinnedChain !== null) {
            return $walkAppKey();
        }

        $diagnostics->stage('app_key_gate');
        $usage->ensureAppKeyAllowed(self::PROVIDER, self::USAGE_PROFILE);
        $diagnostics->stage('app_key_chain');

        return $usage->track(self::PROVIDER, self::USAGE_PROFILE, AiUsageLog::KEY_APP, $walkAppKey);
    }

    /**
     * The model ids Groq currently lists for this key, or null when the
     * listing itself failed — lets diagnostics spot a retired Whisper model.
     * Costs no transcription quota.
     *
     * @return list<string>|null
     */
    public function listedModels(): ?array
    {
        $url = 'https://api.groq.com/openai/v1/models';

        try {
            $response = $this->withOutboundProxy(Http::withToken($this->apiKey)->timeout(10), $url)
                ->get($this->outboundUrl($url));
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        return array_values(array_map('strval', array_filter((array) $response->json('data.*.id'))));
    }

    /**
     * Whether this key is good: listing models proves Groq knows it, and
     * one tiny real request catches a blocked account. false when Groq
     * rejects the key itself, null when the list could not be reached at
     * all. A model that is busy or out of quota says nothing against the
     * key. Costs up to two requests.
     */
    public static function keyWorks(string $key): ?bool
    {
        $client = new self(apiKey: $key);
        $url = 'https://api.groq.com/openai/v1/models';

        try {
            $response = $client->withOutboundProxy(Http::withToken($key)->timeout(10), $url)
                ->get($client->outboundUrl($url));
        } catch (Throwable) {
            return null;
        }

        if (in_array($response->status(), [400, 401, 403], true)) {
            return false;
        }

        if (! $response->successful()) {
            return null;
        }

        $url = 'https://api.groq.com/openai/v1/chat/completions';

        foreach (array_slice($client->judgeChain(), 0, 2) as $entry) {
            try {
                $response = $client->withOutboundProxy(Http::withToken($key)->timeout(6), $url)
                    ->post($client->outboundUrl($url), [
                        'model' => $entry['model'],
                        'messages' => [['role' => 'user', 'content' => 'Hi']],
                        'max_completion_tokens' => 20,
                    ]);
            } catch (Throwable) {
                continue;
            }

            if ($response->successful() || $response->status() === 429) {
                return true;
            }

            if (in_array($response->status(), [401, 403], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * One HTTP attempt against a single Whisper model. Left
     * to throw on failure — request() decides whether that's the end of
     * the road or a cue to try the fallback model.
     *
     * @return array{text: string, duration: float, segments: array, words: array}
     */
    private function attempt(string $apiKey, string $keySource, string $model, array $payload, string $fileBody, string $filename, int $timeoutSeconds, GroqWhisperDiagnostics $diagnostics): array
    {
        $payload['model'] = $model;

        // 1 attempt per model: the next model in the chain IS the retry.
        $url = 'https://api.groq.com/openai/v1/audio/transcriptions';

        $startedAt = hrtime(true);
        $relayTrace = config('services.ai_proxy.url') ? (string) Str::uuid() : null;
        $response = null;
        $error = null;

        try {
            $response = $this->withOutboundProxy(
                Http::withToken($apiKey)->timeout($timeoutSeconds),
                $url,
                $relayTrace,
            )
                ->attach('file', $fileBody, $filename)
                ->post($this->outboundUrl($url), $payload);

            $response->throw();
        } catch (Throwable $e) {
            $error = $e;

            throw $e;
        } finally {
            try {
                $diagnostics->attempt($apiKey, $keySource, $model, $timeoutSeconds, $startedAt, $response, $error, $error === null ? null : $this->chain->classify($error)['kind'], $relayTrace);
            } catch (Throwable) {
                // A failed observation must not mask the provider response.
            }
        }

        return [
            'text' => (string) data_get($response->json(), 'text', ''),
            'duration' => (float) data_get($response->json(), 'duration', 0.0),
            'segments' => (array) data_get($response->json(), 'segments', []),
            'words' => (array) data_get($response->json(), 'words', []),
        ];
    }
}
