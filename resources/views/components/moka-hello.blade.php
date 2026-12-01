{{--
    Moka says hello: mounted once in the app layout, opened by a tap on his
    face anywhere (<x-teddy-avatar> dispatches `moka-hello`). He pops up
    from below, wiggles his ears, blinks and waves a paw, and says "Hi, I'm
    Moka! Let's practise together." in his own voice (window.eosVoice.teddy).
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
                window.eosVoice?.teddy('Hi, I\'m Moka! Let\'s practise together.');
            });
        },
    }"
    x-on:moka-hello.window="open()"
>
    <x-bottom-sheet show="hello" label="Moka says hi">
        <div class="flex flex-col items-center gap-1 text-center">
            <div class="relative rounded-2xl bg-[#fde2cf] px-4 py-2.5 text-[#3a2618] after:absolute after:-bottom-2 after:left-1/2 after:-ml-2 after:border-8 after:border-b-0 after:border-transparent after:border-t-[#fde2cf]">
                <p class="text-lg font-extrabold" x-text="line === 0 ? 'Hi, I\'m Moka!' : 'Let\'s practise together.'">Hi, I'm Moka!</p>
                <p dir="rtl" class="text-sm font-semibold">سلام، من موکام! بیا با هم تمرین کنیم.</p>
            </div>

            <svg x-bind:class="hello ? 'moka-on' : ''" class="moka-hello mt-3 h-auto w-56 overflow-visible" viewBox="0 0 140 100" aria-hidden="true">
                <g class="moka-bob">
                    <ellipse cx="70" cy="92" rx="56" ry="6" fill="#000" opacity=".08" />
                    <ellipse cx="22" cy="78" rx="18" ry="11" fill="#e6dcc8" />
                    <ellipse cx="70" cy="62" rx="46" ry="30" fill="#efe6d4" />
                    <path class="moka-ear-l" d="M33 34c-7-9 1-21 12-17 6 2 8 8 6 14z" fill="#b5895c" />
                    <path class="moka-ear-r" d="M107 34c7-9-1-21-12-17-6 2-8 8-6 14z" fill="#b5895c" />
                    <ellipse cx="70" cy="56" rx="34" ry="27" fill="#f3ead9" />
                    <ellipse cx="70" cy="66" rx="14" ry="11" fill="#b5895c" />
                    <g class="moka-eye"><circle cx="56" cy="54" r="5.2" fill="#1b1410" /><circle cx="54.5" cy="52.3" r="1.6" fill="#fff" /></g>
                    <g class="moka-eye"><circle cx="84" cy="54" r="5.2" fill="#1b1410" /><circle cx="82.5" cy="52.3" r="1.6" fill="#fff" /></g>
                    <path d="M64.5 63c0-3 11-3 11 0 0 3.5-3.5 5.5-5.5 5.5s-5.5-2-5.5-5.5z" fill="#1b1410" />
                    <path d="M70 68.5v3.5" stroke="#1b1410" stroke-width="1.3" stroke-linecap="round" />
                    <ellipse class="moka-paw" cx="118" cy="78" rx="18" ry="11" fill="#e6dcc8" />
                </g>
            </svg>

            <a href="{{ route('friends.teddy') }}" wire:navigate x-on:click="hello = false" class="mt-4 block w-full rounded-2xl bg-accent px-5 py-3.5 text-base font-extrabold text-white dark:bg-accent-dark">Let's practise</a>
            <button type="button" x-on:click="hello = false" class="min-h-11 cursor-pointer text-sm font-bold text-ink-faint dark:text-ink-faint-dark">Later</button>
        </div>
    </x-bottom-sheet>
</div>

@once
    <style>
        .moka-on { animation: moka-pop .6s cubic-bezier(.2, .9, .3, 1.4) both; }
        .moka-on .moka-ear-l { animation: moka-wig-l .5s ease-in-out .5s 3; transform-origin: 45px 31px; }
        .moka-on .moka-ear-r { animation: moka-wig-r .5s ease-in-out .5s 3; transform-origin: 95px 31px; }
        .moka-on .moka-paw { animation: moka-wave .45s ease-in-out .7s 4 alternate; transform-origin: 110px 80px; }
        .moka-on .moka-bob { animation: moka-bob 1.4s ease-in-out 1.1s infinite; }
        .moka-hello .moka-eye { animation: moka-blink 3.2s infinite; transform-box: fill-box; transform-origin: center; }
        @keyframes moka-pop { 0% { transform: translateY(60px) scale(.6) } 60% { transform: translateY(-10px) scale(1.04) } 100% { transform: none } }
        @keyframes moka-wig-l { 50% { transform: rotate(-14deg) } }
        @keyframes moka-wig-r { 50% { transform: rotate(14deg) } }
        @keyframes moka-wave { from { transform: rotate(0) } to { transform: rotate(-38deg) translate(-2px, -6px) } }
        @keyframes moka-bob { 50% { transform: translateY(-3px) } }
        @keyframes moka-blink { 0%, 46%, 54%, 100% { transform: scaleY(1) } 50% { transform: scaleY(.1) } }
        @media (prefers-reduced-motion: reduce) {
            .moka-on, .moka-on .moka-ear-l, .moka-on .moka-ear-r, .moka-on .moka-paw, .moka-on .moka-bob, .moka-hello .moka-eye { animation: none; }
        }
    </style>
@endonce
