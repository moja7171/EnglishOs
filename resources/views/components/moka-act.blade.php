{{--
    Moka's face that plays where it is (the Friends tab and his page): a
    tap shows him moving inside the same round frame for a moment, with a
    little "Hi!" and his own voice — no sheet over the page. Each tap is a
    different act, starting with a wink. Elsewhere a tap on his face still
    opens <x-moka-hello> (see <x-teddy-avatar>).

    wire:ignore: nothing here comes from the server again, and a re-render
    must not cut an act short.
--}}
<button
    type="button"
    wire:ignore
    x-data="{
        acts: ['wink', 'wave', 'dance', 'shy'],
        turn: 0,
        mood: 'idle',
        timer: null,
        act() {
            clearTimeout(this.timer);
            this.mood = this.acts[this.turn++ % this.acts.length];
            this.timer = setTimeout(() => { this.mood = 'idle' }, 2200);
            window.eosVoice?.teddy(this.$root.dataset.say);
        },
    }"
    x-on:click.prevent.stop="act()"
    data-say="{{ config('moka_voice.lines.hello') }}"
    aria-label="Moka says hi"
    {{ $attributes->class(['relative inline-flex shrink-0 cursor-pointer rounded-full']) }}
>
    {{-- The round frame clips him; the "Hi!" sits outside it. --}}
    <span class="flex h-full w-full items-center overflow-hidden rounded-full bg-[#fde2cf]">
        <x-moka mood="idle" x-bind:data-mood="mood" class="h-auto w-full !overflow-hidden" />
    </span>
    <span
        x-show="mood !== 'idle'"
        x-cloak
        x-transition.scale.origin.bottom.left
        aria-hidden="true"
        class="pointer-events-none absolute -top-2 left-[70%] z-10 rounded-2xl rounded-bl-sm bg-ink px-2 py-0.5 text-xs font-extrabold whitespace-nowrap text-ground dark:bg-ink-dark dark:text-ground-dark"
    >Hi!</span>
</button>
