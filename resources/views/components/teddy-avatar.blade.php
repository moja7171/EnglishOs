{{--
    Moka, the AI classmate: drawn from the real plush toy (cream body
    lying down, floppy brown ears, brown muzzle, round black eyes). The
    picture is the whole plush; the round clip shows its face and the
    tips of its paws, so it reads as one of the friends at any size.
--}}
<svg {{ $attributes->class(['inline-block shrink-0 overflow-hidden rounded-full']) }} viewBox="20 2 100 100" role="img" aria-label="Moka" xmlns="http://www.w3.org/2000/svg">
    <rect x="20" y="2" width="100" height="100" fill="#fde2cf" />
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
