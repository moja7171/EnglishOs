<?php

namespace App\Livewire\Concerns;

use App\Models\Evidence;
use App\Models\MissionRun;
use App\Services\PexelsClient;
use Illuminate\Http\UploadedFile;
use Livewire\Attributes\Computed;
use Livewire\WithFileUploads;

/**
 * Shared logic for "Listen Again", which opens Day 2/3/4 of a mission —
 * one file per day (⚡daily-listen-2/3/4.blade.php) so each has its own
 * real, distinct step key (Evidence Before Progress requires a FRESH row
 * per day; reusing one key across days would let listening once satisfy
 * every later day too).
 *
 * Mission structure redesign, Epic C: the old "listen once, then type any
 * word you remember" recall was replaced with a small (2-line), mandatory
 * shadowing exercise — the same lenient AI judgment SpokenAnswerChecker's
 * checkShadowing() gives everywhere else, on lines that are never the
 * same ones any other daily-listen day used (see each day's own seeded
 * shadow_lines). Later redesign: Listen Again became this mission's ONLY
 * shadowing practice (Day 1 Listening dropped it entirely — see
 * ⚡listening.blade.php), driven by the real Whisper pause points in
 * shadowTimestamps() below instead of a plain static list + recorder.
 */
trait DailyListenStep
{
    use ChecksShadowLines;
    use KeepsShadowDrafts;
    use PreviewsStep;
    use TracksAiUsage;
    use TracksCheckAttempts;
    use WithFileUploads;

    public MissionRun $run;

    public bool $readOnly = false;

    /** @var array<int, ?UploadedFile> keyed by shadowLines() index — only the upload slot, see KeepsShadowDrafts */
    public array $shadowRecordings = [];

    /** @var array<int, string> saved recording URLs, for read-only review */
    public array $savedShadowUrls = [];

    public function mount(): void
    {
        if (! $this->readOnly) {
            $this->restoreShadowDraftsWithFeedback();

            return;
        }

        foreach ($this->run->evidence()->where('phase', $this->phaseKey())->where('type', Evidence::TYPE_AUDIO)->get() as $audio) {
            $decoded = json_decode($audio->content_ref, true);

            if (is_array($decoded) && isset($decoded['line_index'], $decoded['url'])) {
                $this->savedShadowUrls[$decoded['line_index']] = $decoded['url'];
            }
        }
    }

    /**
     * This day's own small shadow-line pool — distinct from every other
     * daily-listen day's, so the same audio never asks for the exact
     * same line twice across a mission (see each day's own seeded
     * shadow_lines under its own step key).
     *
     * @return list<string>
     */
    public function shadowLines(): array
    {
        return $this->run->mission->stepContent($this->phaseKey())['shadow_lines'] ?? [];
    }

    /**
     * Real Whisper-derived pause points, parallel to shadowLines() by
     * index — see missions:cache-shadow-timestamps. [] entries (or a
     * missing index) mean that line just never pauses playback; shadowing
     * it is still possible manually, it just isn't automatic.
     *
     * @return list<array{start: float, end: float}|null>
     */
    public function shadowTimestamps(): array
    {
        return $this->run->mission->stepContent($this->phaseKey())['shadow_timestamps'] ?? [];
    }

    /**
     * Every real chunk of Day 1's Listening audio (this day's own, reused
     * audio) with real timing — drives the synced text panel. Same cache
     * as shadowTimestamps(), different key. A conversation's chunks come
     * speaker-tagged (`listening_turns`, see
     * missions:align-listening-speakers) so the panel can read as a chat;
     * anything else keeps the plain Whisper segments.
     *
     * @return list<array{text: string, start: float, end: float, speaker?: string}>
     */
    public function listeningSegments(): array
    {
        $content = $this->listeningContent();

        return ($content['listening_turns'] ?? []) ?: ($content['listening_segments'] ?? []);
    }

    /**
     * Lines with a checked take. Any verdict counts (lesson design 4: a
     * take is enough, "Almost" included — never a dead end).
     */
    public function shadowedCount(): int
    {
        return collect($this->feedback)
            ->filter(fn ($item, $key) => str_starts_with($key, 'shadow_'))
            ->count();
    }

    public function save(): void
    {
        $lines = $this->shadowLines();

        if ($this->shadowedCount() < count($lines)) {
            $this->addError('shadowRecordings', 'Shadow every line before continuing.');

            return;
        }

        Evidence::create([
            'mission_run_id' => $this->run->id,
            'phase' => $this->phaseKey(),
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => json_encode(['shadowed_lines' => count($lines)]),
        ]);

        $this->saveShadowEvidence();

        $this->dispatch('clear-draft', prefix: $this->draftPrefix());
        $this->redirect($this->run->urlAfterSavingAStep(), navigate: true);
    }

    /**
     * Reuses Day 1's real Listening content (audio) — this mission only
     * has one real listening episode; the point is repeated exposure to
     * the same audio, not fresh content every day.
     */
    protected function listeningContent(): array
    {
        return $this->run->mission->stepContent('listening');
    }

    /** The small label over the step's first screen. */
    public function stepKind(): string
    {
        return 'Listen Again';
    }

    /** Whether the whole talk plays once before the lines. */
    public function listensFirst(): bool
    {
        return true;
    }

    public function hook(): ?string
    {
        return $this->run->mission->stepContent($this->phaseKey())['hook'] ?? null;
    }

    /**
     * This day's own cover image — each day gets its own image_query (for
     * visual variety across the 4 listens of the same episode), fetched
     * and cached the same fetch-once principle as every other
     * PexelsClient call. Purely decorative, fails soft (null) on no
     * query/no key/any error.
     */
    #[Computed]
    public function heroImageUrl(): ?string
    {
        $query = $this->run->mission->stepContent($this->phaseKey())['image_query'] ?? null;

        if (! $query) {
            return null;
        }

        return app(PexelsClient::class)->imageUrlFor($this->run->mission->code.'-'.$this->phaseKey(), $query);
    }

    /**
     * Which of the mission's four days this step is on, read off the step
     * key ("daily_listen_2", "shadowing_4") — what a listen of the shared
     * episode is filed under.
     */
    public function dayNumber(): int
    {
        return (int) substr($this->phaseKey(), -1);
    }

    /**
     * Same eos-draft:{run}:{step}: prefix as every other step's browser-
     * side draft (here: where the audio was left), cleared on save.
     */
    public function draftPrefix(): string
    {
        return "eos-draft:{$this->run->id}:{$this->phaseKey()}:";
    }

    abstract protected function phaseKey(): string;
}
