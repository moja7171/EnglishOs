<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // AI Instructor LLM (conversation, feedback, error extraction,
    // mission result decisions) — EOS-009 §8.
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        // Used only when the primary model's own timeout+retry is exhausted
        // (e.g. the 2026-09-04 outage where the pinned model hung outright
        // while another model, on the same key, responded fine). Chosen as
        // a different "-flash-lite" model (2026-10-07): quota is counted per
        // model, so it has its own allowance, and the lite tier's is the
        // generous one — the free tier capped gemini-3.6-flash at 20
        // requests a day. Not a thinking "-flash" model: those spend the
        // whole 220-token budget Miss Rose's replies are capped at on thinking
        // and answer with a cut-off sentence (and take ~35 s). Not a moving
        // "-latest" alias either, which can resolve to the primary model
        // and share its quota.
        'fallback_model' => env('GEMINI_FALLBACK_MODEL', 'gemini-3.1-flash-lite'),

        // Ordered free-tier model chains, best first (see App\Services\
        // GeminiClient::chat() and App\Services\AiModelChain). Comma
        // separated; an entry may carry a thinking level after a colon
        // ("gemini-3.5-flash:minimal") for the "thinking" flash models, which
        // would otherwise spend a capped reply's whole token budget on
        // thinking. "chat" = Miss Rose and conversation (high volume, cheap
        // models first); "judge" = anything that grades the learner (quality
        // first). Quota is counted per model, so keep the top of the two
        // lists different: chat traffic must not drain the judge's allowance.
        // Empty = use the single model + fallback_model pair above, which is
        // what production did before chains existed.
        'chat_models' => array_values(array_filter(array_map('trim', explode(',', (string) env('GEMINI_CHAT_MODELS', ''))))),
        'judge_models' => array_values(array_filter(array_map('trim', explode(',', (string) env('GEMINI_JUDGE_MODELS', ''))))),

        // So a learner is never left waiting on a model that is down: each
        // attempt is cut off after attempt_timeout seconds (the relay caps a
        // provider call at 30 s anyway), a request tries at most
        // max_attempts models, and total_budget seconds is the ceiling
        // across all of them.
        // 6 s, not more: through the relay a struggling Gemini model used
        // to hold a Check for 20 s before Groq (2 s) got a turn — measured
        // 2026-11-03. Groq's fallback answers within the same request.
        'attempt_timeout' => (int) env('GEMINI_ATTEMPT_TIMEOUT', 6),
        'max_attempts' => (int) env('GEMINI_MAX_ATTEMPTS', 3),
        'total_budget' => (int) env('GEMINI_TOTAL_BUDGET', 6),
    ],

    // Speech-to-text for recorded Evidence audio — EOS-009 §11.
    'groq' => [
        'key' => env('GROQ_API_KEY'),
        'whisper_model' => env('GROQ_WHISPER_MODEL', 'whisper-large-v3-turbo'),
        // Same fallback treatment as gemini.fallback_model above — a
        // different, genuinely available Whisper variant on Groq (verified
        // against Groq's model docs 2026-09-04), not a guessed name.
        'fallback_model' => env('GROQ_FALLBACK_MODEL', 'whisper-large-v3'),

        // Ordered Whisper chain, best first, comma separated — same idea and
        // same timeouts as gemini.chat_models above. Empty = the single
        // whisper_model + fallback_model pair.
        'whisper_models' => array_values(array_filter(array_map('trim', explode(',', (string) env('GROQ_WHISPER_MODELS', ''))))),
        'attempt_timeout' => (int) env('GROQ_ATTEMPT_TIMEOUT', 12),
        'max_attempts' => (int) env('GROQ_MAX_ATTEMPTS', 3),
        'total_budget' => (int) env('GROQ_TOTAL_BUDGET', 25),

        // Groq's chat models answer when Gemini cannot (see
        // App\Services\GeminiClient::chat(): every AI feature falls back
        // here): quick (2-4 s) and, on the sentences tried 2026-10-29, as
        // accurate as Gemini's lite models. Ordered chain, best first,
        // comma separated; set the variable empty to turn the fallback off.
        'judge_models' => array_values(array_filter(array_map('trim', explode(',', (string) env('GROQ_JUDGE_MODELS', 'openai/gpt-oss-120b,openai/gpt-oss-20b'))))),
        'judge_attempt_timeout' => (int) env('GROQ_JUDGE_ATTEMPT_TIMEOUT', 10),
        'judge_max_attempts' => (int) env('GROQ_JUDGE_MAX_ATTEMPTS', 2),
        'judge_total_budget' => (int) env('GROQ_JUDGE_TOTAL_BUDGET', 15),
    ],

    // The most AI time one web request may spend across every call it
    // makes (see App\Services\AiModelChain::walk()), so a Check ends in a
    // clear "try again" card well before the host cuts the request off.
    'ai' => [
        'request_budget' => (int) env('AI_REQUEST_BUDGET', 25),
    ],

    'pexels' => [
        // Free tier, instant key approval, generous limits (200 req/hour) —
        // see App\Services\PexelsClient. Optional feature: absent key just
        // means vocabulary flashcards silently skip images, nothing breaks.
        'key' => env('PEXELS_API_KEY'),
    ],

    // The tap-a-word dictionary sheet (App\Services\WordLookup): English
    // definitions come from Wiktionary's free API (no key), Persian
    // from MyMemory. Both go through the same relay as the AI providers
    // when one is configured — see ai_proxy below.
    'mymemory' => [
        // Optional: an email sent as MyMemory's `de` parameter raises the
        // anonymous daily cap (about 5,000 characters) roughly tenfold.
        'email' => env('MYMEMORY_EMAIL'),
    ],

    // Routes GeminiClient/GroqClient/PexelsClient's outbound calls through
    // a small HTTP relay instead of connecting directly — for when the app
    // runs somewhere that can't reach these providers itself (e.g.
    // Iran-based shared hosting, where Gemini/Groq/Pexels are filtered).
    // Not a real forward proxy (that needs the CONNECT method over a raw
    // TCP tunnel — infra that turned out to need paid/verified services);
    // this relay speaks plain HTTP request/response instead, so it works
    // over a simple HTTP tunnel (e.g. a free localhost.run/ngrok HTTP
    // tunnel to the relay script in scripts/ai-relay.py, run on a machine
    // that CAN reach these providers). See
    // App\Services\Concerns\UsesOutboundProxy.
    //
    // Two relay slots are kept side by side — "vps" (a real always-on VPS,
    // scripts/vps-relay-setup.sh) and "local" (a laptop running
    // scripts/ai-relay.js plus a localhost.run tunnel, started by hand) —
    // and AI_PROXY_TARGET picks which one is live. Switch with
    // `php artisan ai:relay-use vps|local` (see App\Console\Commands\
    // AiRelayUse), or the token-gated /_diag/ai-relay-use route on a host
    // with no SSH/terminal. Both slots empty by default: every call
    // connects directly, same as before this existed.
    'ai_proxy' => (static function (): array {
        $target = env('AI_PROXY_TARGET', 'vps');
        $target = in_array($target, ['local', 'vps-direct'], true) ? $target : 'vps';

        return [
            'target' => $target,
            'vps_origin_ip' => env('AI_PROXY_VPS_ORIGIN_IP', '82.115.21.133'),
            'url' => $target === 'local' ? env('AI_PROXY_URL_LOCAL') : env('AI_PROXY_URL_VPS'),
            'secret' => $target === 'local' ? env('AI_PROXY_SECRET_LOCAL') : env('AI_PROXY_SECRET_VPS'),
            // Whether each slot has a URL set, for the profile page's
            // admin-only "AI Relay" tab — read here (not via env() in the
            // view) because env() outside config files returns null once
            // config:cache has run.
            'configured' => [
                'vps' => env('AI_PROXY_URL_VPS') !== null && env('AI_PROXY_URL_VPS') !== '',
                'vps-direct' => env('AI_PROXY_URL_VPS') !== null && env('AI_PROXY_URL_VPS') !== ''
                    && filter_var(env('AI_PROXY_VPS_ORIGIN_IP', '82.115.21.133'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
                'local' => env('AI_PROXY_URL_LOCAL') !== null && env('AI_PROXY_URL_LOCAL') !== '',
            ],
            // Both slots' raw values regardless of which one is live, for
            // App\Console\Commands\AiRelaySyncLocalUrl: it asks the "vps"
            // relay what the "local" tunnel's current URL is.
            'slots' => [
                'vps' => ['url' => env('AI_PROXY_URL_VPS'), 'secret' => env('AI_PROXY_SECRET_VPS')],
                'local' => ['url' => env('AI_PROXY_URL_LOCAL')],
            ],
        ];
    })(),

    // Gates the temporary /_diag/ai report (App\Http\Controllers\AiDiagnosticController).
    // Empty token = the route 404s.
    'diagnostics' => [
        'token' => env('DEPLOY_TOKEN'),
    ],

];
