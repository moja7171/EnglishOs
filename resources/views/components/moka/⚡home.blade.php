<?php

use App\Livewire\Concerns\GivesQuickSpokenFeedback;
use App\Models\AskAnswerItem;
use App\Services\PiPractice;
use App\Services\ProgramPlanner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Moka on Home: a one-row card above Review, small so he never pushes the
 * lesson off a phone screen. Before anything is done today he is
 * asleep (zzz); a tap wakes him and he greets the learner by name. Awake,
 * "Answer" opens a sheet with the day's question (one Ask & Answer
 * question of the day they are on), answered by voice for one line of
 * feedback. Once the day's three main steps are done he dances, and on a
 * 7, 14, 21… day streak he says well done.
 */
new class extends Component
{
    use GivesQuickSpokenFeedback;
    use WithFileUploads;

    /** Days in a row that make Moka say well done. */
    public const STREAK_STEP = 7;

    public ?UploadedFile $audio = null;

    public bool $awake = false;

    public ?string $feedback = null;

    public function mount(): void
    {
        $this->feedback = Cache::get($this->answerKey());
    }

    /**
     * @return array{mood: string, line: string, say: ?string, fa: string, kind: string}
     */
    #[Computed]
    public function state(): array
    {
        $learner = auth()->user();
        $ring = $learner->streakRing();
        $plan = app(ProgramPlanner::class)->plan($learner);
        $dayDone = ($plan['today']['dayCompletedToday'] ?? false) && $learner->hasPracticedWithPiToday();
        $name = $learner->firstName();

        return match (true) {
            $ring['keptToday'] && $ring['current'] > 0 && $ring['current'] % self::STREAK_STEP === 0 => [
                'mood' => 'dance', 'kind' => 'streak',
                'line' => $learner->mokaLine($ring['current'].' days in a row', '! Well done!'),
                'say' => config('moka_voice.lines.streak'),
                'fa' => $ring['current'].' روز پشت هم، '.$name.'! آفرین!',
            ],
            $dayDone => [
                'mood' => 'dance', 'kind' => 'done',
                'line' => $learner->mokaLine('Day done', '! Great job!'),
                'say' => config('moka_voice.lines.day_done'),
                'fa' => 'روز تموم شد '.$name.'! عالی بود!',
            ],
            $ring['todaySlices'] === 0 && ! $this->awake => [
                'mood' => 'sleep', 'kind' => 'asleep',
                'line' => 'Zzz…',
                'say' => null,
                'fa' => 'موکا خوابه. بیدارش کن!',
            ],
            default => [
                'mood' => 'wave', 'kind' => 'awake',
                'line' => $learner->mokaLine('Hi', '! Ready to practise?'),
                'say' => config('moka_voice.lines.ready'),
                'fa' => 'آماده‌ای تمرین کنیم؟',
            ],
        };
    }

    /**
     * Today's question: one Ask & Answer question of the day the learner is
     * on, the same all day, or a general one before there is any.
     */
    #[Computed]
    public function question(): string
    {
        $target = app(PiPractice::class)->targetFor(auth()->user(), app(ProgramPlanner::class)->plan(auth()->user())['today']);
        $items = $target === null ? collect() : AskAnswerItem::query()
            ->where('mission_number', (int) substr($target['missionCode'], 1))
            ->where('day', $target['dayNumber'])
            ->orderBy('id')
            ->get();

        $item = $items->isEmpty() ? null : $items[crc32(today()->toDateString()) % $items->count()];

        return $item?->questions[1]['en'] ?? config('moka_voice.lines.daily_fallback');
    }

    public function wake(): void
    {
        $this->awake = true;
        unset($this->state);
    }

    public function answer(): void
    {
        if (! $this->audio instanceof UploadedFile) {
            return;
        }

        $this->feedback = $this->quickSpokenFeedback($this->audio, $this->question) ?? "I couldn't hear you well. Try again?";
        $this->audio = null;
        Cache::put($this->answerKey(), $this->feedback, now()->endOfDay());
    }

    private function answerKey(): string
    {
        return 'moka-daily:'.auth()->id().':'.today()->toDateString();
    }
};
?>

@php $state = $this->state; @endphp
<section x-data="{ asking: false }" class="rounded-3xl bg-surface p-3 dark:bg-surface-dark" aria-label="Moka">
    @if ($state['kind'] === 'asleep')
        <button type="button" wire:click="wake" class="flex w-full cursor-pointer items-center gap-3 text-start">
            <x-moka mood="sleep" class="h-auto w-20" />
            <span class="min-w-0 flex-1">
                <span class="block text-sm font-extrabold text-ink dark:text-ink-dark">Moka is asleep</span>
                <span dir="rtl" class="block text-xs font-semibold text-ink-soft dark:text-ink-soft-dark">{{ $state['fa'] }}</span>
            </span>
        </button>
    @else
        <div class="flex items-center gap-3" wire:key="moka-home-{{ $state['kind'] }}">
            <x-moka :mood="$state['mood']" class="h-auto w-20" />
            <div class="min-w-0 flex-1">
                <p class="text-sm font-extrabold text-ink dark:text-ink-dark" dir="ltr">{{ $state['line'] }}</p>
                <p dir="rtl" class="text-xs font-semibold text-ink-soft dark:text-ink-soft-dark">{{ $state['fa'] }}</p>
            </div>
            @if ($state['kind'] === 'awake')
                <button type="button" x-on:click="asking = true" @class([
                    'shrink-0 cursor-pointer rounded-full px-4 py-2 text-sm font-extrabold',
                    'bg-accent text-white dark:bg-accent-dark' => ! $feedback,
                    'bg-success-soft text-success dark:bg-success-soft-dark dark:text-success-dark' => $feedback,
                ])>{{ $feedback ? '✓ See' : 'Answer' }}</button>
            @endif
        </div>

        {{-- He says his line once, when a tap has just woken him. --}}
        @if ($awake && $state['say'])
            <span wire:key="moka-says-{{ $state['kind'] }}" x-init="setTimeout(() => window.eosVoice?.teddy(@js($state['say'])), 250)"></span>
        @endif

        @if ($state['kind'] === 'awake')
            <x-bottom-sheet show="asking" label="Moka asks" class="text-center">
                <p class="text-xs font-extrabold tracking-wide text-ink-faint uppercase dark:text-ink-faint-dark">Moka asks</p>
                <p class="flex items-center justify-center gap-2 text-lg font-extrabold text-ink dark:text-ink-dark" dir="ltr">{{ $this->question }} <x-speak-button :text="$this->question" voice="teddy" /></p>
                @if ($feedback)
                    <p class="rounded-xl bg-success-soft px-3 py-2 text-sm font-semibold text-success dark:bg-success-soft-dark dark:text-success-dark" dir="ltr">{{ $feedback }}</p>
                @else
                    {{-- Only while the sheet is open: closing it removes the recorder, which stops the mic. --}}
                    <div wire:ignore class="flex justify-center">
                        <template x-if="asking">
                            <div>
                                <x-voice-recorder field="audio" :file="$audio" on-recorded="answer" file-name="moka-daily.webm" />
                            </div>
                        </template>
                    </div>
                    <p wire:loading wire:target="answer" class="text-sm font-semibold text-ink-soft dark:text-ink-soft-dark">Moka is listening…</p>
                @endif
            </x-bottom-sheet>
        @endif
    @endif
</section>
