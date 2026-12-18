<?php

namespace App\Console\Commands;

use App\Services\AiRelayDiagnostics;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Monitors the selected relay path every minute. Direct VPS routing also
 * checks a speaking-sized upload periodically and only fails over to
 * Cloudflare if that path can carry the full upload.
 *
 * A path is healthy when a bare POST with a body of PROBE_BODY_BYTES comes
 * back as the relay's own 401 "bad auth": no Gemini call is spent, and the
 * short probe checks connectivity. The full probe is representative of a
 * three-minute WebM recording. Neither probe spends provider quota.
 *
 * Switching needs consecutive results so one dropped probe doesn't flip the
 * live path: the vps path must fail FAILURES_BEFORE_SWITCH runs in a row
 * (and the tunnel must be healthy) to move to the tunnel, and must be healthy
 * SUCCESSES_BEFORE_RETURN runs in a row to move back. A broken tunnel is
 * left immediately when the vps path is fine.
 */
class AiRelayFailover extends Command
{
    private const PROBE_BODY_BYTES = 3000;

    private const SPEAKING_PROBE_BODY_BYTES = 800_000;

    private const FAILURES_BEFORE_SWITCH = 2;

    private const SUCCESSES_BEFORE_RETURN = 3;

    private const FAILURES_KEY = 'ai-relay-failover:primary-failures';

    private const SUCCESSES_KEY = 'ai-relay-failover:primary-successes';

    public const RECOVER_DIRECT_KEY = 'ai-relay-failover:recover-direct';

    private const RECOVERY_PROBE_KEY = 'ai-relay-failover:recovery-probe';

    private const OUTAGE_LOGGED_KEY = 'ai-relay-failover:direct-outage-logged';

    protected $signature = 'ai:relay-failover';

    protected $description = 'Moves AI_PROXY_TARGET to the backup relay path when the vps path is down, and back when it recovers';

    public function handle(): int
    {
        $primaryUrl = (string) config('services.ai_proxy.slots.vps.url');
        $backupUrl = (string) config('services.ai_proxy.slots.local.url');

        $target = config('services.ai_proxy.target');

        if ($target === 'vps-direct') {
            $this->handleOnDirect($primaryUrl);

            return self::SUCCESS;
        }

        if ($target === 'vps' && Cache::get(self::RECOVER_DIRECT_KEY) && $this->recoverDirect($primaryUrl)) {
            return self::SUCCESS;
        }

        if ($primaryUrl === '' || $backupUrl === '') {
            $this->info('Both relay slots need a URL for failover — nothing to do.');

            return self::SUCCESS;
        }

        $primaryHealthy = $this->relayAnswers($primaryUrl);

        if (config('services.ai_proxy.target') === 'local') {
            $this->handleOnBackup($primaryHealthy, $backupUrl);
        } else {
            $this->handleOnPrimary($primaryHealthy, $backupUrl);
        }

        return self::SUCCESS;
    }

    private function handleOnDirect(string $primaryUrl): void
    {
        $origin = (new AiRelayDiagnostics)->originOptions($primaryUrl);
        $failures = (int) Cache::get(self::FAILURES_KEY, 0);
        $fullProbe = $failures > 0 || Cache::add(AiRelayDiagnostics::DIRECT_UPLOAD_PROBE_KEY, true, now()->addMinutes(15));

        if ($origin !== null && $this->relayAnswers($primaryUrl, $origin, $fullProbe ? self::SPEAKING_PROBE_BODY_BYTES : self::PROBE_BODY_BYTES)) {
            Cache::forget(self::FAILURES_KEY);
            Cache::forget(self::OUTAGE_LOGGED_KEY);

            return;
        }

        $failures++;
        Cache::put(self::FAILURES_KEY, $failures, now()->addHour());

        if ($failures < self::FAILURES_BEFORE_SWITCH) {
            return;
        }

        if ($primaryUrl !== '' && $this->relayAnswers($primaryUrl, [], self::SPEAKING_PROBE_BODY_BYTES)) {
            if ($this->switchTo('vps', 'the direct VPS path failed and Cloudflare accepted a speaking-sized upload')) {
                Cache::forever(self::RECOVER_DIRECT_KEY, true);
                Cache::put(self::RECOVERY_PROBE_KEY, true, now()->addMinutes(5));
            }

            return;
        }

        if (Cache::add(self::OUTAGE_LOGGED_KEY, true, now()->addMinutes(15))) {
            Log::error('AiRelayFailover: neither direct VPS nor Cloudflare accepted a speaking-sized upload.');
        }
    }

    private function recoverDirect(string $primaryUrl): bool
    {
        $origin = (new AiRelayDiagnostics)->originOptions($primaryUrl);

        if ($origin === null || ! Cache::add(self::RECOVERY_PROBE_KEY, true, now()->addMinutes(5))) {
            return false;
        }

        if (! $this->relayAnswers($primaryUrl, $origin, self::SPEAKING_PROBE_BODY_BYTES)) {
            return false;
        }

        return $this->switchTo('vps-direct', 'the direct VPS path accepted a speaking-sized upload again');
    }

    private function handleOnPrimary(bool $primaryHealthy, string $backupUrl): void
    {
        if ($primaryHealthy) {
            Cache::forget(self::FAILURES_KEY);
            $this->info('The vps relay path is healthy.');

            return;
        }

        $failures = (int) Cache::get(self::FAILURES_KEY, 0) + 1;
        Cache::put(self::FAILURES_KEY, $failures, now()->addHour());

        if ($failures < self::FAILURES_BEFORE_SWITCH) {
            $this->warn("The vps relay path failed its probe ({$failures}/".self::FAILURES_BEFORE_SWITCH.').');

            return;
        }

        if (! $this->relayAnswers($backupUrl)) {
            $this->error('The vps relay path is down and so is the tunnel — staying on vps.');

            return;
        }

        $this->switchTo('local', 'the vps relay path failed '.$failures.' probes in a row');
    }

    private function handleOnBackup(bool $primaryHealthy, string $backupUrl): void
    {
        if (! $primaryHealthy) {
            Cache::forget(self::SUCCESSES_KEY);
            $this->info('Staying on the tunnel — the vps relay path is still down.');

            return;
        }

        $successes = (int) Cache::get(self::SUCCESSES_KEY, 0) + 1;
        Cache::put(self::SUCCESSES_KEY, $successes, now()->addHour());

        if ($successes >= self::SUCCESSES_BEFORE_RETURN) {
            $this->switchTo('vps', 'the vps relay path is healthy again');

            return;
        }

        if (! $this->relayAnswers($backupUrl)) {
            $this->switchTo('vps', 'the tunnel stopped answering and the vps relay path is healthy');

            return;
        }

        $this->info("The vps relay path is healthy again ({$successes}/".self::SUCCESSES_BEFORE_RETURN.') — waiting before moving back.');
    }

    private function switchTo(string $target, string $reason): bool
    {
        if ($this->call('ai:relay-use', ['target' => $target]) !== self::SUCCESS) {
            return false;
        }

        Cache::forget(self::FAILURES_KEY);
        Cache::forget(self::SUCCESSES_KEY);

        Log::error("AiRelayFailover: switched AI_PROXY_TARGET to \"{$target}\" — {$reason}.");

        return true;
    }

    private function relayAnswers(string $relayUrl, array $options = [], int $bytes = self::PROBE_BODY_BYTES): bool
    {
        try {
            $response = Http::connectTimeout(3)
                ->withOptions($options)
                ->timeout(6)
                ->withBody(str_repeat('a', $bytes), $bytes === self::PROBE_BODY_BYTES ? 'text/plain' : 'application/octet-stream')
                ->post($relayUrl);
        } catch (ConnectionException) {
            return false;
        }

        return $response->status() === 401 && str_contains($response->body(), 'bad auth');
    }
}
