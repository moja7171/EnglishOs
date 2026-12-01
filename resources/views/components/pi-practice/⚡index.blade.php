<?php

use App\Models\Mission;
use App\Models\PairGame;
use App\Services\AiPractices;
use App\Services\ListeningPicks;
use App\Services\PiPractice;
use App\Services\PiPrompts;
use App\Services\ProgramPlanner;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    /**
     * Locked: these decide which day's practice is shown AND which day the
     * practice tick is filed under, so the browser must never be able
     * to rewrite them after mount() has checked them.
     */
    #[Locked]
    public string $missionCode = '';

    #[Locked]
    public int $day = 1;

    /**
     * No arguments = the day the learner is pointed at (see PiPractice:
     * the day they just finished, or their current day). Any other day
     * opens too; one ahead of their program position is a preview (see
     * isAhead()): its prompt and plan show, but it can't be done yet.
     */
    public function mount(?string $requestedMission = null, ?int $requestedDay = null): void
    {
        $target = $requestedMission === null
            ? $this->target
            : ['missionCode' => $requestedMission, 'dayNumber' => $requestedDay ?? 1];

        $this->missionCode = $target['missionCode'];
        $this->day = $target['dayNumber'];
    }

    /**
     * "I did it": the learner's word is the tick, filed under the day on
     * screen and counted toward the streak (see User::activeDates()). The
     * day is re-checked here, not trusted from mount(): a day ahead is
     * refused.
     */
    /**
     * Whether Ask & Answer is written for this day: then it is the Daily
     * talk, and Pi is the optional free talk below it.
     */
    #[Computed]
    public function hasGame(): bool
    {
        return PiPractice::hasAskAnswer($this->missionCode, $this->day);
    }

    /**
     * The Daily talk with Moka: Ask & Answer on this day's situations.
     */
    public function startGame(): void
    {
        if ($this->isAhead || ! $this->hasGame) {
            return;
        }

        $practice = app(AiPractices::class)->start(auth()->user(), PairGame::GAME_ASK, [$this->missionCode.'-'.$this->day]);

        if ($practice) {
            $this->redirectRoute('ai-practice.show', $practice, navigate: true);
        }
    }

    public function markPracticed(): void
    {
        if ($this->isAhead) {
            return;
        }

        auth()->user()->recordPiPracticeToday($this->missionCode, $this->day);

        unset($this->practicedDaysByMission, $this->practicedDays, $this->isPracticed, $this->missionDays);
    }

    #[Computed]
    public function program(): array
    {
        return app(ProgramPlanner::class)->plan(auth()->user());
    }

    /**
     * The day the practice entry points open — see PiPractice::targetFor().
     * After the whole program is done it falls back to the last day.
     *
     * @return array{missionCode: string, dayNumber: int}
     */
    #[Computed]
    public function target(): array
    {
        return app(PiPractice::class)->targetFor(auth()->user(), $this->program['today'])
            ?? ['missionCode' => 'M24', 'dayNumber' => 4];
    }

    /**
     * Program position of the learner's own current day (0-95). Once the
     * whole program is done every day counts as reached.
     */
    #[Computed]
    public function currentIndex(): int
    {
        $picks = app(ListeningPicks::class);
        $current = $picks->dayFor($this->program['today']);

        return $current === null
            ? ProgramPlanner::TOTAL_DAYS - 1
            : $picks->indexOf($current['missionCode'], $current['dayNumber']);
    }

    /**
     * A day the learner's program hasn't reached yet.
     */
    #[Computed]
    public function isAhead(): bool
    {
        return app(ListeningPicks::class)->indexOf($this->missionCode, $this->day) > $this->currentIndex;
    }

    #[Computed]
    public function isToday(): bool
    {
        return $this->target['missionCode'] === $this->missionCode && $this->target['dayNumber'] === $this->day;
    }

    /**
     * @return array{title: string, goal: string, words: list<string>, mistakes: list<array{wrong: string, right: string}>, grammar: ?string, plan: list<string>, prompt: string}
     */
    #[Computed]
    public function task(): array
    {
        return app(PiPrompts::class)->weakPointsTask(auth()->user());
    }

    #[Computed]
    public function missionTitle(): string
    {
        return Mission::roadmapCatalog()[$this->missionCode]['title'];
    }

    /**
     * The days whose practice is done, by mission code.
     *
     * @return array<string, list<int>>
     */
    #[Computed]
    public function practicedDaysByMission(): array
    {
        return auth()->user()->piPracticedDaysByMission();
    }

    /**
     * The days of the mission on screen whose practice is done.
     *
     * @return list<int>
     */
    #[Computed]
    public function practicedDays(): array
    {
        return $this->practicedDaysByMission[$this->missionCode] ?? [];
    }

    /**
     * The tick on the banner and on this day's "I did it".
     */
    #[Computed]
    public function isPracticed(): bool
    {
        return in_array($this->day, $this->practicedDays, true);
    }

    /**
     * The four days of the mission on screen, for the quick day switcher
     * under the title, each marked against the learner's own position.
     *
     * @return list<array{number: int, title: string, state: string, viewing: bool, done: bool}>
     */
    #[Computed]
    public function missionDays(): array
    {
        $picks = app(ListeningPicks::class);
        $viewing = $picks->indexOf($this->missionCode, $this->day);
        $targetIndex = $picks->indexOf($this->target['missionCode'], $this->target['dayNumber']);

        return collect([1, 2, 3, 4])
            ->map(function (int $number) use ($picks, $viewing, $targetIndex) {
                $index = $picks->indexOf($this->missionCode, $number);

                return [
                    'number' => $number,
                    'title' => 'Day '.$number,
                    'state' => match (true) {
                        $index > $this->currentIndex => 'future',
                        $index === $targetIndex => 'today',
                        default => 'past',
                    },
                    'viewing' => $index === $viewing,
                    'done' => in_array($number, $this->practicedDays, true),
                ];
            })
            ->values()
            ->all();
    }
};
?>

<div class="mx-auto max-w-2xl space-y-5 p-6">
    <livewire:usage-guide :guide="$this->hasGame ? 'game_ask' : 'daily_talk'" :key="'pi-guide-'.($this->hasGame ? 'ask' : 'pi')" />

    {{-- The mission's photo banner, the same as /listening: the way back
         to this day on the mission's page (where Daily talk sits beside
         the day's Lesson and Listening), the four days, and whether
         this day's practice is done. --}}
    <x-mission-banner
        :mission-code="$missionCode"
        :title="$this->hasGame ? 'Ask & Answer' : 'Daily talk'"
        icon="heroicon-o-microphone"
        :back-href="app(App\Services\MissionGrid::class)->pageUrl($missionCode, $day)"
        :back-label="$missionCode.' · '.$this->missionTitle.' · Day '.$day"
        :done-label="$this->isPracticed ? 'Practiced' : null"
    >
        <x-slot:actions>
            <x-usage-guide-button on-photo />
        </x-slot:actions>
        <p class="mt-0.5 text-sm text-white/80">{{ $this->hasGame ? 'With Moka or a friend' : $this->task['title'] }} · {{ App\Services\PiPractice::MINUTES }} min</p>
        <x-mission-day-pills :mission-code="$missionCode" route-name="pi.practice" :days="$this->missionDays" />
    </x-mission-banner>

    @if (! $this->isToday)
        <a href="{{ route('pi.practice') }}" wire:navigate class="inline-flex items-center gap-1 text-xs font-semibold text-accent-ink underline dark:text-accent-ink-dark">
            Back to today ({{ $this->target['missionCode'] }} · Day {{ $this->target['dayNumber'] }})
        </a>
    @endif

    @if ($this->isAhead)
        <x-preview-only-note />
    @endif

    @php
        $copiedKey = 'eos-pi-copied:'.$missionCode.':'.$day;
    @endphp

    @if ($this->hasGame)
        {{-- Where Ask & Answer is written for the day it is the Daily talk. --}}
        <div class="card space-y-3 p-5">
            <div>
                <p class="text-xs font-extrabold tracking-wider text-ink-faint uppercase dark:text-ink-faint-dark">Ask &amp; Answer</p>
                <p class="font-display text-xl font-extrabold text-ink dark:text-ink-dark">{{ $this->isPracticed ? 'Done today ✓' : 'Ask it. Answer it. 6 min.' }}</p>
            </div>
            <button type="button" wire:click="startGame" wire:loading.attr="disabled" wire:target="startGame" @disabled($this->isAhead) class="block w-full cursor-pointer rounded-2xl bg-accent px-5 py-4 text-base font-extrabold text-white shadow-[0_4px_0_color-mix(in_srgb,var(--color-accent)_60%,black)] disabled:opacity-50 dark:bg-accent-dark">With Moka</button>
            <a href="{{ route('games.setup', ['game' => PairGame::GAME_ASK]) }}" wire:navigate class="block text-center text-sm font-bold text-accent-ink dark:text-accent-ink-dark">With a friend ›</a>
        </div>
        <a href="{{ route('games.index') }}" wire:navigate class="flex items-center justify-between rounded-2xl bg-surface px-4 py-3 text-sm font-extrabold text-ink shadow-sm dark:bg-surface-dark dark:text-ink-dark">
            <span>More games</span>
            @svg('heroicon-o-chevron-right', 'h-5 w-5 text-ink-faint dark:text-ink-faint-dark')
        </a>
        <details class="group">
            <summary class="cursor-pointer text-center text-sm font-bold text-ink-soft dark:text-ink-soft-dark">Your weak points with Pi (optional)</summary>
            <div class="mt-4">
    @endif

    {{-- Talk with Pi about the learner's weak points; "I did it" ticks the day once the prompt was copied. --}}
    <x-pi-weak-points :task="$this->task" :copied-key="$copiedKey" :disabled="$this->isAhead">
        @if ($this->isPracticed)
            <p class="text-sm font-extrabold text-success dark:text-success-dark">✓ Done for this day</p>
        @else
            <button type="button" x-show="copied" x-cloak wire:click="markPracticed" wire:loading.attr="disabled" wire:target="markPracticed" class="inline-flex w-full cursor-pointer items-center justify-center gap-2 rounded-2xl border-2 border-success px-5 py-3 text-base font-extrabold text-success disabled:opacity-60 dark:border-success-dark dark:text-success-dark">
                @svg('heroicon-s-check', 'h-5 w-5') I did it
            </button>
        @endif
    </x-pi-weak-points>
    @if ($this->hasGame)
            </div>
        </details>
    @endif
</div>
