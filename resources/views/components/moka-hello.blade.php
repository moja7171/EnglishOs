{{--
    Moka says hello: mounted once in the app layout, opened by a tap on his
    face (<x-teddy-avatar> dispatches `moka-hello`; in the Friends tab his
    face is <x-moka-act>, which plays in place instead). He pops up
    from below and waves (<x-moka>), and greets the learner by name in his
    own voice (window.eosVoice.teddy, see User::mokaLine()).
    "Let's practise" opens his page; a tap outside, Esc, a swipe down or
    "Later" closes it. With reduced motion he just appears.
--}}
<div
    x-data="{
        hello: false,
        line: 0,
        timer: null,
        open() {
            this.hello = false;
            this.line = 0;
            this.$nextTick(() => {
                this.hello = true;
                clearTimeout(this.timer);
                this.timer = setTimeout(() => { this.line = 1 }, 1600);
                window.eosVoice?.teddy(this.$root.dataset.say);
            });
        },
    }"
    x-on:moka-hello.window="open()"
    data-say="{{ config('moka_voice.lines.hello') }}"
>
    @php
        $learner = auth()->user();
        $hi = $learner ? $learner->mokaLine('Hi', "! I'm Moka.") : "Hi! I'm Moka.";
        $faName = $learner ? ' '.$learner->firstName() : '';
    @endphp
    <x-bottom-sheet show="hello" label="Moka says hi">
        <div class="flex flex-col items-center gap-1 text-center">
            <div class="relative rounded-2xl bg-[#fde2cf] px-4 py-2.5 text-[#3a2618] after:absolute after:-bottom-2 after:left-1/2 after:-ml-2 after:border-8 after:border-b-0 after:border-transparent after:border-t-[#fde2cf]">
                <p class="text-lg font-extrabold" dir="ltr" x-text="line === 0 ? @js($hi) : 'Let\'s practise together.'">{{ $hi }}</p>
                <p dir="rtl" class="text-sm font-semibold">سلام{{ $faName }}! من موکام. بیا با هم تمرین کنیم.</p>
            </div>

            <div x-bind:class="hello ? 'moka-on' : ''" class="mt-3">
                <x-moka mood="wave" class="h-auto w-56" />
            </div>

            <a href="{{ route('friends.teddy') }}" wire:navigate x-on:click="hello = false" class="mt-4 block w-full rounded-2xl bg-accent px-5 py-3.5 text-base font-extrabold text-white dark:bg-accent-dark">Let's practise</a>
            <button type="button" x-on:click="hello = false" class="min-h-11 cursor-pointer text-sm font-bold text-ink-faint dark:text-ink-faint-dark">Later</button>
        </div>
    </x-bottom-sheet>
</div>

@once
    <style>
        .moka-on { animation: moka-pop .6s cubic-bezier(.2, .9, .3, 1.4) both; }
        @keyframes moka-pop { 0% { transform: translateY(60px) scale(.6) } 60% { transform: translateY(-10px) scale(1.04) } 100% { transform: none } }
        @media (prefers-reduced-motion: reduce) { .moka-on { animation: none; } }
    </style>
@endonce
