{{-- @param bool $fill Makes the page exactly one viewport tall (h-dvh) so a
     component below can pin a composer to the bottom (the friend chat).
     It is the one kind of page without the bottom nav, which would sit
     on top of that composer.
     @param bool $focus Marks a full-attention screen (a mission, the
     placement test, a partner session): new-alert banners wait until the
     learner leaves it, see <x-notification-banner>. The bottom nav stays,
     so the other tabs are always one tap away.
     @param bool $stay Back keeps the page as it was left, for a screen that
     polls by itself; a page mid-task (data-step-header) is kept anyway.
     Every other page redraws from the server after Back, see app.js.
     @param bool $refreshOnReturn Redraws when the learner comes back to the
     app after a while: overview pages, with nothing in progress to lose. --}}
@props(['focus' => false, 'fill' => false, 'stay' => false, 'refreshOnReturn' => false])

@php
    $showNav = auth()->check() && ! $fill;
    $shell = auth()->check() ? app(App\Services\AppShell::class)->state(auth()->user()) : null;
    // The install offer comes right after the AI keys: installing needs a VPN,
    // and the keys page has just had the learner turn it on. Never on the
    // sign-in / sign-up screens.
    $offerInstall = auth()->check() && ! auth()->user()->mustAddAiKeys();
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @if ($mediaBase = config('media.base_url'))
        <meta name="eos-media-base" content="{{ $mediaBase }}">
    @endif
    <title>Moka</title>
    <meta name="description" content="Learn English with Moka.">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    {{-- PWA: installable on a phone home screen (manifest + a minimal
         service worker, see public/sw.js — no offline-first caching,
         this is a server-rendered Livewire app with nothing meaningful
         to serve offline). theme-color tints the OS status bar/task
         switcher to match the app's own navy, not the browser default. --}}
    <link rel="manifest" href="/manifest.webmanifest">
    <meta name="theme-color" content="#211d3f">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Moka">
    {{-- The browser offers installing once per page load, and wire:navigate
         never reloads the page, so the offer is kept on window: the banner
         of every later page picks it up (see the install prompt below). --}}
    <script>
        window.addEventListener('beforeinstallprompt', function (event) {
            event.preventDefault();
            window.eosInstallPrompt = event;
            window.dispatchEvent(new Event('eos-install-ready'));
        });
    </script>
    {{-- Vazirmatn: the only Persian-script font in the app, scoped to the
         two steps (AI Feedback #1, Error Log) that render real Persian
         feedback text via the .font-fa utility below — everything else
         keeps using --font-sans (Figtree/system), untouched. --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@400;500;600;700&display=swap" rel="stylesheet">
    {{-- Theme (light/dark). Applies the dark class before first paint (saved
         toggle choice, else the OS preference) so a dark-mode learner never
         sees a white flash. wire:navigate copies the NEW page's <html>
         attributes over the current ones on every navigation — which strips
         the class, since the server never renders it — so a MutationObserver
         puts it straight back (microtask, i.e. before paint). window.eosTheme
         is the single source of truth; the header toggle just calls set(). --}}
    <script>
        (function () {
            var root = document.documentElement;
            var media = window.matchMedia('(prefers-color-scheme: dark)');
            var saved = null;
            try { saved = localStorage.getItem('eosTheme'); } catch (e) {}

            var theme = window.eosTheme = {
                dark: saved ? saved === 'dark' : media.matches,
                set: function (dark) {
                    theme.dark = dark;
                    try { localStorage.setItem('eosTheme', dark ? 'dark' : 'light'); } catch (e) {}
                    apply();
                },
            };

            function apply() {
                if (root.classList.contains('dark') !== theme.dark) {
                    root.classList.toggle('dark', theme.dark);
                }
                var meta = document.querySelector('meta[name=theme-color]');
                if (meta) { meta.setAttribute('content', theme.dark ? '#0f0d21' : '#211d3f'); }
            }

            apply();
            new MutationObserver(apply).observe(root, { attributes: true, attributeFilter: ['class'] });
            media.addEventListener('change', function (event) {
                var chosen = null;
                try { chosen = localStorage.getItem('eosTheme'); } catch (e) {}
                if (! chosen) { theme.dark = event.matches; apply(); }
            });
        })();
    </script>
    {{-- The browser's timezone, for showing message times in the learner's own
         zone (see User::displayTimezone()). Written once per zone change. --}}
    <script>
        try {
            var eosTz = Intl.DateTimeFormat().resolvedOptions().timeZone;
            if (eosTz && document.cookie.indexOf('eos_tz=' + encodeURIComponent(eosTz)) === -1) {
                document.cookie = 'eos_tz=' + encodeURIComponent(eosTz) + '; path=/; max-age=31536000; samesite=lax';
            }
        } catch (e) {}
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body @if ($focus) data-no-interrupt @endif @if ($fill || $stay) data-stay @endif @if ($refreshOnReturn) data-refresh-on-return @endif @if ($shell) data-shell="{{ json_encode(Illuminate\Support\Arr::except($shell, 'avatar')) }}" data-left-app-url="{{ route('app.hidden') }}" @endif class="bg-ground text-ink antialiased dark:bg-ground-dark dark:text-ink-dark {{ $showNav ? 'pb-[calc(5.5rem+env(safe-area-inset-bottom))]' : '' }} {{ $fill ? 'flex h-dvh flex-col overflow-hidden' : '' }}">
    {{-- Deliberately bare: the logo mark on the left; notifications and the
         avatar (which opens <x-account-menu>) on the right. Navigation
         lives in <x-bottom-nav> and everything secondary in the avatar's
         sheet, so the top of the screen stays calm. Signed-out pages keep
         the full wordmark (it is the only branding on the login screen)
         and the theme switch. A mission step hides it (see app.css), so
         the step's own ✕ / progress header opens the screen like a lesson. --}}
    <div data-app-topbar class="mx-auto flex w-full max-w-2xl shrink-0 items-center justify-between gap-2 px-3 pt-4 text-xs text-ink-faint sm:px-6 dark:text-ink-faint-dark">
        <a href="{{ route('home') }}" wire:navigate aria-label="Moka home" class="inline-flex w-fit min-w-0 transition-opacity hover:opacity-80">
            <x-logo icon-class="h-8 w-8" :with-text="! auth()->check()" text-class="text-sm sm:text-base" />
        </a>

        @auth
            <div class="flex items-center gap-1.5">
                <livewire:streak.ring />
                <livewire:notifications.bell />
                <x-account-menu />
            </div>
        @else
            <x-theme-toggle />
        @endauth
    </div>

    {{ $slot }}

    @if ($showNav)
        <x-bottom-nav :shell="$shell" />
    @endif

    @auth
        <x-dictionary-sheet />
        <x-notification-banner />
    @endauth

    {{-- Custom install prompt: Chrome/Edge on Android removed their own
         automatic "Add to Home screen" banner years ago — a site now has to
         capture beforeinstallprompt itself and offer its own call to action,
         or nothing ever invites the user to install at all (the browser's
         only remaining affordance is a buried "Install app" menu item).
         "Not now" hides it for a week and a successful install for a month —
         never forever: uninstalling the app leaves localStorage behind, and
         a forever-dismissed banner meant a reinstall was never offered again.
         The month matters too: when Chrome can only make a plain shortcut
         (no WebAPK) it keeps firing beforeinstallprompt, which would
         otherwise bring the banner straight back in the browser tab. It only
         shows once the learner's AI keys are saved ($offerInstall). --}}
    <div
        x-data="{
            deferredPrompt: window.eosInstallPrompt ?? null,
            dismissed: false,
            init() {
                try {
                    this.dismissed = Number(localStorage.getItem('eosInstallPromptDismissedUntil')) > Date.now();
                    localStorage.removeItem('eosInstallPromptDismissed');
                } catch (e) {}
            },
            async install() {
                const installPrompt = this.deferredPrompt;
                if (! installPrompt) { return }
                this.deferredPrompt = window.eosInstallPrompt = null;
                installPrompt.prompt();
                const choice = await installPrompt.userChoice;
                if (choice.outcome === 'accepted') { this.hideFor(30) }
            },
            dismiss() {
                this.hideFor(7);
            },
            hideFor(days) {
                this.dismissed = true;
                try { localStorage.setItem('eosInstallPromptDismissedUntil', Date.now() + days * 24 * 60 * 60 * 1000) } catch (e) {}
            },
        }"
        x-on:eos-install-ready.window="deferredPrompt = window.eosInstallPrompt"
        x-on:appinstalled.window="deferredPrompt = window.eosInstallPrompt = null; hideFor(30)"
        x-show="{{ $offerInstall ? 'true' : 'false' }} && deferredPrompt && !dismissed"
        x-cloak
        x-transition
        class="fixed inset-x-3 {{ $showNav ? 'bottom-[calc(5.5rem+env(safe-area-inset-bottom))]' : 'bottom-3' }} z-30 mx-auto flex max-w-2xl items-center gap-3 rounded-xl border border-line bg-surface px-4 py-3 text-xs shadow-lg sm:inset-x-6 dark:border-line-dark dark:bg-surface-dark"
    >
        <x-logo icon-class="h-8 w-8" :with-text="false" />
        <div class="flex-1">
            <p class="font-semibold text-ink dark:text-ink-dark">Install Moka</p>
            <p class="text-ink-faint dark:text-ink-faint-dark">Turn on your VPN, then add it to your home screen.</p>
        </div>
        <button type="button" x-on:click="dismiss()" class="px-2 py-1.5 font-semibold text-ink-faint transition-colors hover:text-ink dark:text-ink-faint-dark dark:hover:text-ink-dark">Not now</button>
        <button type="button" x-on:click="install()" class="shrink-0 rounded-full bg-accent px-3 py-1.5 font-semibold text-white dark:bg-accent-dark">Install</button>
    </div>

    <x-image-viewer />
    <x-moka-hello />

    @livewireScripts
    <script>
        // Service workers require a secure context (HTTPS, or exactly
        // "localhost") — this check keeps a plain-HTTP dev visit from
        // throwing in the console instead of silently no-op'ing.
        if ('serviceWorker' in navigator && window.isSecureContext) {
            window.addEventListener('load', () => {
                navigator.serviceWorker.register('/sw.js').catch(() => {
                    // Installability is a progressive enhancement — a
                    // failed registration should never block the app.
                });
            });
        }
    </script>
</body>
</html>
