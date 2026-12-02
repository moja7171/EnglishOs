{{--
    The app's brand mark: Moka, the plush bear the app is named after
    (the same drawing as <x-teddy-avatar>, the whole of him on his dark
    purple square, as on the home-screen icon). Colors are fixed, a stable brand
    identity, not something that shifts per mission or between light/dark.

    @param string $iconClass Tailwind sizing classes for the mark, e.g. "h-8 w-8".
    @param bool $withText Whether to show the "Moka" wordmark next to the mark.
    @param string $textClass Tailwind classes for the wordmark text.
--}}
@props(['iconClass' => 'h-8 w-8', 'withText' => true, 'textClass' => 'text-lg'])

<span class="inline-flex items-center gap-2">
    <svg viewBox="-5 -17 150 150" class="{{ $iconClass }} shrink-0 overflow-hidden rounded-xl" aria-hidden="true">
        <defs>
            <linearGradient id="moka-logo-bg" x1="-5" y1="-17" x2="145" y2="133" gradientUnits="userSpaceOnUse">
                <stop offset="0" stop-color="#322d5c" />
                <stop offset="1" stop-color="#211d3f" />
            </linearGradient>
        </defs>
        <rect x="-5" y="-17" width="150" height="150" fill="url(#moka-logo-bg)" />
        <ellipse cx="70" cy="92" rx="56" ry="6" fill="#000" opacity=".25" />
        <ellipse cx="22" cy="78" rx="18" ry="11" fill="#e6dcc8" />
        <ellipse cx="118" cy="78" rx="18" ry="11" fill="#e6dcc8" />
        <ellipse cx="70" cy="62" rx="46" ry="30" fill="#efe6d4" />
        <path d="M33 34c-7-9 1-21 12-17 6 2 8 8 6 14z" fill="#b5895c" />
        <path d="M107 34c7-9-1-21-12-17-6 2-8 8-6 14z" fill="#b5895c" />
        <ellipse cx="70" cy="56" rx="34" ry="27" fill="#f3ead9" />
        <ellipse cx="70" cy="66" rx="14" ry="11" fill="#b5895c" />
        <circle cx="56" cy="54" r="5.2" fill="#1b1410" />
        <circle cx="84" cy="54" r="5.2" fill="#1b1410" />
        <circle cx="54.5" cy="52.3" r="1.6" fill="#fff" />
        <circle cx="82.5" cy="52.3" r="1.6" fill="#fff" />
        <path d="M64.5 63c0-3 11-3 11 0 0 3.5-3.5 5.5-5.5 5.5s-5.5-2-5.5-5.5z" fill="#1b1410" />
        <path d="M70 68.5v3.5" stroke="#1b1410" stroke-width="1.3" stroke-linecap="round" />
    </svg>

    @if ($withText)
        <span class="whitespace-nowrap font-display font-bold text-ink dark:text-ink-dark {{ $textClass }}">Moka</span>
    @endif
</span>
