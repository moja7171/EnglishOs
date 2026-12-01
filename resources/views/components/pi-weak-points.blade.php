{{--
    Talk with Pi about the learner's weak points (see
    App\Services\PiPrompts::weakPointsTask()): what goes into the chat, one
    "Copy & open Pi" and the full prompt one tap further. Used on the Pi
    page and in the Notebook. The slot (the Pi page's "I did it") shows
    once the prompt was copied; `copied` is remembered in this browser.

    @param array $task PiPrompts::weakPointsTask()
    @param string $copiedKey localStorage key for "the prompt was copied"
    @param bool $disabled no copying (a day ahead on the Pi page)
--}}
@props(['task', 'copiedKey' => 'eos-pi-copied', 'disabled' => false])

@php
    $openPi = 'if (/Android/i.test(navigator.userAgent)) { window.location.href = '.App\Services\PiPrompts::piAndroidIntentJs().' }';
@endphp

<div
    x-data="{
        copied: false,
        fullPrompt: false,
        showPrompt: false,
        init() {
            try { this.copied = localStorage.getItem({{ Illuminate\Support\Js::from($copiedKey) }}) === '1' } catch (e) {}
        },
        copyAndOpen() {
            navigator.clipboard?.writeText($refs.prompt.value);
            this.copied = true;
            try { localStorage.setItem({{ Illuminate\Support\Js::from($copiedKey) }}, '1') } catch (e) {}
            {{ $openPi }}
        },
    }"
    {{ $attributes->class(['space-y-4']) }}
>
    <textarea x-ref="prompt" readonly hidden aria-hidden="true">{{ $task['prompt'] }}</textarea>

    <section class="card flex flex-col items-center gap-3 p-5 text-center" aria-label="Talk with Pi">
        <span class="inline-flex h-14 w-14 items-center justify-center rounded-3xl bg-linear-to-br from-[#1fa98a] to-[#0e5c4b] text-lg font-extrabold text-white" aria-hidden="true">Pi</span>
        <h2 class="text-lg font-extrabold text-ink dark:text-ink-dark">Your weak points · with Pi</h2>
        <p class="text-sm text-ink-soft dark:text-ink-soft-dark">
            {{ collect([count($task['words']) ? count($task['words']).' '.Str::plural('word', count($task['words'])) : null, count($task['mistakes']) ? count($task['mistakes']).' '.Str::plural('mistake', count($task['mistakes'])) : null, $task['grammar']])->filter()->implode(' · ') ?: 'Pi finds your weak points as you talk.' }}
        </p>
        @unless ($disabled)
            <button type="button" x-on:click="copyAndOpen()" class="inline-flex w-full cursor-pointer items-center justify-center gap-2 rounded-2xl bg-accent px-5 py-3.5 text-base font-extrabold text-white shadow-sm transition-colors hover:opacity-90 dark:bg-accent-dark">
                @svg('heroicon-s-microphone', 'h-5 w-5') Copy &amp; open Pi
            </button>
            {{ $slot }}
        @endunless
        <button type="button" x-on:click="showPrompt = true" class="cursor-pointer text-sm font-extrabold text-ink-faint hover:text-ink dark:text-ink-faint-dark dark:hover:text-ink-dark">See prompt</button>
    </section>

    <x-bottom-sheet show="showPrompt" label="What Pi will do">
        <x-slot:title>What Pi will do</x-slot:title>
        @if ($task['words'] !== [] || $task['mistakes'] !== [])
            <div class="space-y-2 rounded-xl bg-surface-sunken p-3 text-sm dark:bg-surface-sunken-dark">
                @if ($task['words'] !== [])
                    <p class="font-semibold text-ink dark:text-ink-dark">{{ implode(' · ', $task['words']) }}</p>
                @endif
                @foreach ($task['mistakes'] as $mistake)
                    <p class="text-ink-soft dark:text-ink-soft-dark"><span class="line-through">{{ $mistake['wrong'] }}</span> → <span class="font-semibold text-success dark:text-success-dark">{{ $mistake['right'] }}</span></p>
                @endforeach
            </div>
        @endif
        <ol class="space-y-2">
            @foreach ($task['plan'] as $planStep)
                <li class="flex items-start gap-2.5 rounded-xl bg-surface-sunken px-3 py-2 text-sm font-semibold text-ink dark:bg-surface-sunken-dark dark:text-ink-dark">
                    <span class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full border-2 border-line text-[10px] font-extrabold dark:border-line-dark">{{ $loop->iteration }}</span>
                    {{ $planStep }}
                </li>
            @endforeach
        </ol>
        <button type="button" x-on:click="fullPrompt = ! fullPrompt" class="w-fit cursor-pointer rounded-full border border-line px-3 py-1 text-xs font-bold text-ink-soft dark:border-line-dark dark:text-ink-soft-dark" x-text="fullPrompt ? 'Hide full prompt' : 'Show full prompt'">Show full prompt</button>
        <p x-show="fullPrompt" x-cloak class="max-h-60 overflow-y-auto rounded-xl bg-surface-sunken p-3 text-xs whitespace-pre-line text-ink-soft dark:bg-surface-sunken-dark dark:text-ink-soft-dark">{{ $task['prompt'] }}</p>
        @unless ($disabled)
            <button type="button" x-on:click="showPrompt = false; copyAndOpen()" class="inline-flex w-full cursor-pointer items-center justify-center gap-2 rounded-2xl bg-accent px-5 py-3.5 text-base font-extrabold text-white dark:bg-accent-dark">Copy &amp; open Pi</button>
        @endunless
    </x-bottom-sheet>
</div>
