{{--
    Moka, the AI classmate: drawn from the real plush toy (cream body
    lying down, floppy brown ears, brown muzzle, round black eyes). The
    whole plush, paws and ears included, sits inside the round frame.
    A tap makes him say hello (<x-moka-hello>, in the app layout);
    `:hello="false"` where the tap already does something else (Moka's
    "Play now" tile).

    @param bool $hello tap to see Moka say hi (default true)
--}}
@props(['hello' => true])

<svg
    {{ $attributes->class(['inline-block shrink-0 overflow-hidden rounded-full', 'cursor-pointer' => $hello]) }}
    viewBox="0 -12 140 140"
    role="img"
    aria-label="Moka"
    xmlns="http://www.w3.org/2000/svg"
    @if ($hello)
        x-data
        tabindex="0"
        x-on:click.prevent.stop="$dispatch('moka-hello')"
        x-on:keydown.enter.prevent="$dispatch('moka-hello')"
    @endif
>
    <rect x="0" y="-12" width="140" height="140" fill="#fde2cf" />
    {{-- shadow and the paws lying out to the sides --}}
    <ellipse cx="70" cy="92" rx="56" ry="6" fill="#000" opacity=".08" />
    <ellipse cx="22" cy="78" rx="18" ry="11" fill="#e6dcc8" />
    <ellipse cx="118" cy="78" rx="18" ry="11" fill="#e6dcc8" />
    {{-- body, ears, head --}}
    <ellipse cx="70" cy="62" rx="46" ry="30" fill="#efe6d4" />
    <path d="M33 34c-7-9 1-21 12-17 6 2 8 8 6 14z" fill="#b5895c" />
    <path d="M107 34c7-9-1-21-12-17-6 2-8 8-6 14z" fill="#b5895c" />
    <ellipse cx="70" cy="56" rx="34" ry="27" fill="#f3ead9" />
    {{-- muzzle, eyes, nose --}}
    <ellipse cx="70" cy="66" rx="14" ry="11" fill="#b5895c" />
    <circle cx="56" cy="54" r="5.2" fill="#1b1410" />
    <circle cx="84" cy="54" r="5.2" fill="#1b1410" />
    <circle cx="54.5" cy="52.3" r="1.6" fill="#fff" />
    <circle cx="82.5" cy="52.3" r="1.6" fill="#fff" />
    <path d="M64.5 63c0-3 11-3 11 0 0 3.5-3.5 5.5-5.5 5.5s-5.5-2-5.5-5.5z" fill="#1b1410" />
    <path d="M70 68.5v3.5" stroke="#1b1410" stroke-width="1.3" stroke-linecap="round" />
</svg>
