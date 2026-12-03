{{--
    Moka in motion: the plush drawing (the same as <x-teddy-avatar>) with
    one mood at a time, set by data-mood. A parent can change it live with
    x-bind:data-mood. Every mood respects reduced motion (he just stands).

      idle    blinks and breathes
      wave    waves a paw (saying hi or bye)
      wink    winks one eye, ears flapping
      happy   ears up, claps his paws, hops
      sad     head tilted, ears down ("Almost!")
      sleep   eyes shut, zzz floating up
      listen  one ear up, head turned to listen
      think   looks up, an ear twitches, dots
      shy     a paw over his eyes, pink cheeks
      dance   sways side to side, ears flapping, stars

    With `listens` he switches to listen while a <x-voice-recorder> on the
    page records (the window event eos-recording) and back after.

    @param string $mood the mood to start in
    @param bool $listens follow the page's recorder
--}}
@props(['mood' => 'idle', 'listens' => false])

<svg
    {{ $attributes->class(['moka-anim inline-block shrink-0 overflow-visible']) }}
    data-mood="{{ $mood }}"
    viewBox="0 0 140 100"
    role="img"
    aria-label="Moka"
    xmlns="http://www.w3.org/2000/svg"
    @if ($listens)
        x-data="{ before: @js($mood) }"
        x-on:eos-recording.window="if ($event.detail) { before = $el.dataset.mood; $el.dataset.mood = 'listen' } else if ($el.dataset.mood === 'listen') { $el.dataset.mood = before }"
    @endif
>
    <g class="mk-all">
        <ellipse cx="70" cy="92" rx="56" ry="6" fill="#000" opacity=".08" />
        <ellipse class="mk-paw-l" cx="22" cy="78" rx="18" ry="11" fill="#e6dcc8" />
        <ellipse cx="70" cy="62" rx="46" ry="30" fill="#efe6d4" />
        <g class="mk-head">
            <path class="mk-ear-l" d="M33 34c-7-9 1-21 12-17 6 2 8 8 6 14z" fill="#b5895c" />
            <path class="mk-ear-r" d="M107 34c7-9-1-21-12-17-6 2-8 8-6 14z" fill="#b5895c" />
            <ellipse cx="70" cy="56" rx="34" ry="27" fill="#f3ead9" />
            <circle class="mk-blush" cx="44" cy="64" r="6" fill="#ff8a8a" opacity="0" />
            <circle class="mk-blush" cx="96" cy="64" r="6" fill="#ff8a8a" opacity="0" />
            <ellipse cx="70" cy="66" rx="14" ry="11" fill="#b5895c" />
            <g class="mk-eyes">
                <g class="mk-eye"><circle cx="56" cy="54" r="5.2" fill="#1b1410" /><circle class="mk-shine" cx="54.5" cy="52.3" r="1.6" fill="#fff" /></g>
                <g class="mk-eye"><circle cx="84" cy="54" r="5.2" fill="#1b1410" /><circle class="mk-shine" cx="82.5" cy="52.3" r="1.6" fill="#fff" /></g>
            </g>
            <g class="mk-shut" opacity="0">
                <path d="M51 55c3 3 7 3 10 0" fill="none" stroke="#1b1410" stroke-width="2" stroke-linecap="round" />
                <path d="M79 55c3 3 7 3 10 0" fill="none" stroke="#1b1410" stroke-width="2" stroke-linecap="round" />
            </g>
            <path d="M64.5 63c0-3 11-3 11 0 0 3.5-3.5 5.5-5.5 5.5s-5.5-2-5.5-5.5z" fill="#1b1410" />
            <path d="M70 68.5v3.5" stroke="#1b1410" stroke-width="1.3" stroke-linecap="round" />
        </g>
        <ellipse class="mk-paw-r" cx="118" cy="78" rx="18" ry="11" fill="#e6dcc8" />
    </g>
    <g class="mk-zzz" fill="#7a5c46" font-family="Baloo 2, system-ui, sans-serif" font-weight="800" opacity="0">
        <text x="110" y="28" font-size="12">z</text><text x="120" y="16" font-size="15">z</text><text x="130" y="2" font-size="18">Z</text>
    </g>
    <g class="mk-dots" fill="#b5895c" opacity="0">
        <circle cx="112" cy="22" r="3" /><circle cx="122" cy="14" r="4" /><circle cx="134" cy="4" r="5" />
    </g>
    <g class="mk-stars" fill="#f5b83d" opacity="0">
        <path d="M14 14l2.5 5 5.5.8-4 3.9 1 5.5-5-2.6-5 2.6 1-5.5-4-3.9 5.5-.8z" />
        <path d="M124 8l2 4 4.4.6-3.2 3.1.8 4.4-4-2.1-4 2.1.8-4.4-3.2-3.1 4.4-.6z" />
        <path d="M70 -6l2 4 4.4.6-3.2 3.1.8 4.4-4-2.1-4 2.1.8-4.4-3.2-3.1 4.4-.6z" />
    </g>
</svg>

@once
    <style>
        .moka-anim * { transform-box: view-box; }
        .moka-anim .mk-eye { transform-box: fill-box; transform-origin: center; animation: mk-blink 3.4s infinite; }
        .moka-anim .mk-all { animation: mk-breathe 3s ease-in-out infinite; transform-origin: 70px 92px; }
        .moka-anim .mk-ear-l { transform-origin: 45px 31px; }
        .moka-anim .mk-ear-r { transform-origin: 95px 31px; }
        .moka-anim .mk-head { transform-origin: 70px 70px; transition: transform .3s; }
        .moka-anim .mk-paw-r { transform-origin: 110px 80px; transition: transform .3s; }
        .moka-anim .mk-paw-l { transform-origin: 30px 80px; }
        .moka-anim .mk-blush, .moka-anim .mk-shut, .moka-anim .mk-eyes, .moka-anim .mk-zzz, .moka-anim .mk-dots, .moka-anim .mk-stars { transition: opacity .25s; }

        .moka-anim[data-mood=wink] .mk-eye:last-child { animation: mk-wink 1.1s ease-in-out infinite; }
        .moka-anim[data-mood=wink] .mk-ear-l { animation: mk-flap-l .3s ease-in-out infinite alternate; }
        .moka-anim[data-mood=wink] .mk-ear-r { animation: mk-flap-r .3s ease-in-out infinite alternate; }

        .moka-anim[data-mood=wave] .mk-paw-r { animation: mk-wave .45s ease-in-out infinite alternate; }

        .moka-anim[data-mood=happy] .mk-all { animation: mk-hop .5s ease-in-out infinite; }
        .moka-anim[data-mood=happy] .mk-ear-l { transform: rotate(16deg); }
        .moka-anim[data-mood=happy] .mk-ear-r { transform: rotate(-16deg); }
        .moka-anim[data-mood=happy] .mk-paw-l { animation: mk-clap-l .5s ease-in-out infinite; }
        .moka-anim[data-mood=happy] .mk-paw-r { animation: mk-clap-r .5s ease-in-out infinite; }

        .moka-anim[data-mood=sad] .mk-all { animation: none; }
        .moka-anim[data-mood=sad] .mk-head { transform: rotate(-9deg) translateY(2px); }
        .moka-anim[data-mood=sad] .mk-ear-l { transform: rotate(-38deg); }
        .moka-anim[data-mood=sad] .mk-ear-r { transform: rotate(38deg); }

        .moka-anim[data-mood=sleep] .mk-all { animation: mk-breathe 4s ease-in-out infinite; }
        .moka-anim[data-mood=sleep] .mk-eyes { opacity: 0; }
        .moka-anim[data-mood=sleep] .mk-shut { opacity: 1; }
        .moka-anim[data-mood=sleep] .mk-ear-l { transform: rotate(-24deg); }
        .moka-anim[data-mood=sleep] .mk-ear-r { transform: rotate(24deg); }
        .moka-anim[data-mood=sleep] .mk-zzz { opacity: 1; animation: mk-float 2.4s ease-in-out infinite; }

        .moka-anim[data-mood=listen] .mk-head { transform: rotate(7deg); }
        .moka-anim[data-mood=listen] .mk-ear-r { transform: rotate(-22deg) translateY(-4px); }
        .moka-anim[data-mood=listen] .mk-ear-l { animation: mk-twitch 1.6s ease-in-out infinite; }

        .moka-anim[data-mood=think] .mk-eyes { transform: translateY(-2.5px); }
        .moka-anim[data-mood=think] .mk-ear-r { animation: mk-twitch 1s ease-in-out infinite; }
        .moka-anim[data-mood=think] .mk-dots { opacity: 1; animation: mk-float 1.6s ease-in-out infinite; }

        .moka-anim[data-mood=shy] .mk-blush { opacity: .55; }
        .moka-anim[data-mood=shy] .mk-paw-r { transform: translate(-34px, -24px) rotate(-30deg); }
        .moka-anim[data-mood=shy] .mk-head { transform: rotate(-6deg); }

        .moka-anim[data-mood=dance] .mk-all { animation: mk-sway .6s ease-in-out infinite alternate; }
        .moka-anim[data-mood=dance] .mk-ear-l { animation: mk-flap-l .3s ease-in-out infinite alternate; }
        .moka-anim[data-mood=dance] .mk-ear-r { animation: mk-flap-r .3s ease-in-out infinite alternate; }
        .moka-anim[data-mood=dance] .mk-paw-r { animation: mk-wave .3s ease-in-out infinite alternate; }
        .moka-anim[data-mood=dance] .mk-stars { opacity: 1; animation: mk-twinkle .8s ease-in-out infinite alternate; }

        @keyframes mk-blink { 0%, 46%, 54%, 100% { transform: scaleY(1) } 50% { transform: scaleY(.1) } }
        @keyframes mk-wink { 0%, 15%, 85%, 100% { transform: scaleY(1) } 30%, 70% { transform: scaleY(.1) } }
        @keyframes mk-breathe { 50% { transform: scale(1.015, .985) } }
        @keyframes mk-wave { from { transform: rotate(0) } to { transform: rotate(-38deg) translate(-2px, -6px) } }
        @keyframes mk-hop { 50% { transform: translateY(-5px) } }
        @keyframes mk-clap-l { 50% { transform: translate(14px, -10px) rotate(25deg) } }
        @keyframes mk-clap-r { 50% { transform: translate(-14px, -10px) rotate(-25deg) } }
        @keyframes mk-float { 0% { transform: translateY(4px) } 100% { transform: translateY(-4px) } }
        @keyframes mk-twitch { 0%, 70%, 100% { transform: rotate(0) } 80% { transform: rotate(-12deg) } 90% { transform: rotate(6deg) } }
        @keyframes mk-sway { from { transform: rotate(-6deg) } to { transform: rotate(6deg) } }
        @keyframes mk-flap-l { to { transform: rotate(-20deg) } }
        @keyframes mk-flap-r { to { transform: rotate(20deg) } }
        @keyframes mk-twinkle { from { transform: scale(.9) } to { transform: scale(1.1) } }
        @media (prefers-reduced-motion: reduce) {
            .moka-anim *, .moka-anim .mk-all { animation: none !important; }
        }
    </style>
@endonce
