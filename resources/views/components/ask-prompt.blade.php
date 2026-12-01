{{--
    What the speaker sees before saying an Ask & Answer sentence (see
    App\Services\AskAnswerPrompt). A question: from M07 its English key
    words, the Persian one tap away; before that the Persian line. An
    answer: about the learner's own life, the Persian only a faint idea.

    @param array $level the level being said (fa, fa_extra, en…)
    @param bool $question asking (true) or answering (false)
    @param array $card the Ask & Answer card
--}}
@props(['level', 'question', 'card'])

@php
    $keywords = $question ? App\Services\AskAnswerPrompt::keywordsFor($card, $level) : null;
@endphp

@if ($question)
    <p class="text-xs font-extrabold tracking-wider text-ink-faint uppercase dark:text-ink-faint-dark">Ask in English</p>
    @if ($keywords)
        <div x-data="{ persian: false }" class="space-y-2">
            <p dir="ltr" class="font-display text-2xl leading-snug font-extrabold text-ink dark:text-ink-dark">{{ $keywords }}</p>
            <button type="button" x-show="! persian" x-on:click="persian = true" class="min-h-11 cursor-pointer text-sm font-bold text-accent-ink dark:text-accent-ink-dark">فارسی</button>
            <p x-show="persian" x-cloak dir="rtl" class="text-base font-semibold text-ink-soft dark:text-ink-soft-dark">{{ $level['fa'] }}</p>
        </div>
    @else
        <p dir="rtl" class="font-display text-2xl leading-snug font-extrabold text-ink dark:text-ink-dark">{{ $level['fa'] }}</p>
    @endif
    @if (filled($level['fa_extra'] ?? null))
        <p dir="rtl" class="text-sm font-semibold text-ink-faint dark:text-ink-faint-dark">✨ اگر خواستی، بعدش: {{ $level['fa_extra'] }}</p>
    @endif
@else
    <p class="text-xs font-extrabold tracking-wider text-ink-faint uppercase dark:text-ink-faint-dark">Answer about yourself</p>
    <p dir="rtl" class="text-sm font-semibold text-ink-faint dark:text-ink-faint-dark">💡 مثلاً: {{ $level['fa'] }}</p>
    <p dir="rtl" class="text-sm font-semibold text-ink-faint dark:text-ink-faint-dark">✨ یک جزئیات بیشتر هم بگو</p>
@endif
