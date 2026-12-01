{{--
    Moka in motion with one line in a speech bubble, said once in his own
    voice (window.eosVoice.teddy) when it appears, and an optional Persian
    line under it. Used for his greetings, reactions and goodbyes.

    @param string $line what the bubble shows (English, plain text)
    @param string|null $say what he says aloud, when it differs from the
        bubble (a fixed line of config/moka_voice.php, which has a
        recording, instead of one with the learner's name)
    @param string|null $fa the Persian line under it
    @param string $mood see <x-moka>
    @param bool $speak say it aloud when it appears (default true)
    @param bool $listens follow the page's recorder (see <x-moka>)
    @param string $size Tailwind width of the drawing
--}}
@props(['line', 'say' => null, 'fa' => null, 'mood' => 'idle', 'speak' => true, 'listens' => false, 'size' => 'w-28'])

<div
    @if ($speak)
        x-data
        x-init="setTimeout(() => window.eosVoice?.teddy(@js($say ?? $line)), 250)"
    @endif
    {{ $attributes->class(['flex flex-col items-center gap-2 text-center']) }}
>
    <div class="relative rounded-2xl bg-[#fde2cf] px-3.5 py-2 text-[#3a2618] after:absolute after:-bottom-2 after:left-1/2 after:-ml-2 after:border-8 after:border-b-0 after:border-transparent after:border-t-[#fde2cf]">
        <p class="text-base font-extrabold" dir="ltr">{{ $line }}</p>
        @if (filled($fa))
            <p dir="rtl" class="text-sm font-semibold">{{ $fa }}</p>
        @endif
    </div>
    <x-moka :mood="$mood" :listens="$listens" class="{{ $size }} h-auto" />
</div>
