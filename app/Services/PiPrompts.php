<?php

namespace App\Services;

use App\Models\Mission;
use App\Models\NotebookEntry;
use App\Models\User;

/**
 * Builds the ready-to-paste prompt for Pi (or any other live-voice AI
 * assistant) — a separate app with no API of ours to call, so the whole
 * mechanism is "tell the learner exactly what to paste where".
 *
 * Pi has one job: a free chat about the learner's own weak points — the
 * My Words they find hardest, the mistakes their Notebook saw most often
 * and the grammar of the mission they are on. Pi steers the chat so they
 * need those, corrects them as they talk and, at the end, names three weak
 * points and gives a short prompt to paste next time. The prompt is
 * self-contained (level and rules travel in it) because Pi keeps a single
 * running conversation. It is offered on the /pi page and in the Notebook;
 * the page takes the learner's word that they did it (see
 * App\Models\User::recordPiPracticeToday()).
 */
class PiPrompts
{
    /**
     * Asks Android to open Pi in its app — a plain link from the installed
     * web app opens Pi's website, which blocks many of our learners. The
     * page appends a fallback back to itself (see piAndroidIntentJs()) so
     * a phone that can't open the app stays put instead of landing on the
     * blocked site.
     */
    public const PI_ANDROID_INTENT = 'intent://pi.ai#Intent;scheme=https;package=ai.inflection.pi';

    /** What the practice is called on screen. */
    public const TITLE = 'Your weak points';

    /** At most this many words go into one prompt. */
    public const WEAK_WORDS = 5;

    /** At most this many Notebook mistakes go into one prompt. */
    public const MISTAKES = 3;

    /**
     * The words the learner can say to steer a session — listed in every
     * prompt and on the guide page.
     *
     * @var array<string, string>
     */
    public const CONTROL_WORDS = [
        'slower' => 'speak more slowly',
        'stop' => 'end the chat',
    ];

    /**
     * The JavaScript expression for PI_ANDROID_INTENT with a fallback to
     * the current page.
     */
    public static function piAndroidIntentJs(): string
    {
        return "'".self::PI_ANDROID_INTENT.";S.browser_fallback_url=' + encodeURIComponent(location.href.split('#')[0] + '#pi') + ';end'";
    }

    /**
     * The practice with everything the Pi page shows about it: what goes
     * into the chat and the prompt to paste.
     *
     * @return array{title: string, goal: string, words: list<string>, mistakes: list<array{wrong: string, right: string}>, grammar: ?string, plan: list<string>, prompt: string}
     */
    public function weakPointsTask(User $learner): array
    {
        $mission = $this->currentMission($learner);
        $words = $this->weakWords($learner, $mission);
        $mistakes = $this->mistakes($learner);
        $grammar = $this->grammarOf($mission);

        return [
            'title' => self::TITLE,
            'goal' => 'A free chat about the words and mistakes you find hard.',
            'words' => $words,
            'mistakes' => $mistakes,
            'grammar' => $grammar,
            'plan' => [
                'Pi chats with you and brings in your hard words',
                'You talk freely and Pi fixes your sentences',
                'At the end Pi names 3 weak points and gives you a prompt for next time',
            ],
            'prompt' => $this->prompt($learner, $words, $mistakes, $grammar),
        ];
    }

    /**
     * My Words the learner finds hardest: reviewed but still weak first,
     * then the ones not reviewed yet; the current mission's words when
     * there are none.
     *
     * @return list<string>
     */
    private function weakWords(User $learner, ?Mission $mission): array
    {
        $words = $learner->vocabularyWords()
            ->orderByRaw('case when repetitions > 0 then 0 else 1 end')
            ->orderBy('interval_days')
            ->orderBy('ease_factor')
            ->orderByDesc('id')
            ->limit(30)
            ->pluck('word')
            ->map(fn ($word) => trim((string) $word))
            ->filter(fn (string $word) => $word !== '' && str_word_count($word) <= 3 && ! str_contains($word, '('))
            ->unique()
            ->take(self::WEAK_WORDS)
            ->values();

        if ($words->isEmpty()) {
            $words = collect($mission?->vocabularyEntries() ?? [])
                ->pluck('phrase')
                ->reject(fn (string $phrase) => str_contains($phrase, '('))
                ->take(self::WEAK_WORDS)
                ->values();
        }

        return $words->all();
    }

    /**
     * The Notebook mistakes seen most often and still being learned.
     *
     * @return list<array{wrong: string, right: string}>
     */
    private function mistakes(User $learner): array
    {
        return NotebookEntry::query()
            ->where('learner_id', $learner->id)
            ->where('kind', NotebookEntry::KIND_MISTAKE)
            ->active()
            ->whereNotNull('original')
            ->whereNotNull('better')
            ->orderByDesc('times_seen')
            ->orderByDesc('last_seen_at')
            ->limit(self::MISTAKES)
            ->get()
            ->map(fn (NotebookEntry $entry) => ['wrong' => trim((string) $entry->original), 'right' => trim((string) $entry->better)])
            ->values()
            ->all();
    }

    private function grammarOf(?Mission $mission): ?string
    {
        $focus = $mission?->stepContent('grammar_in_context')['focus'] ?? null;

        return filled($focus) ? strip_tags((string) $focus) : null;
    }

    /** The mission the learner is on (their newest run), or the first one. */
    private function currentMission(User $learner): ?Mission
    {
        return $learner->missionRuns()->with('mission')->latest('started_at')->first()?->mission
            ?? Mission::where('code', 'M01')->first();
    }

    /**
     * @param  list<string>  $words
     * @param  list<array{wrong: string, right: string}>  $mistakes
     */
    private function prompt(User $learner, array $words, array $mistakes, ?string $grammar): string
    {
        $level = $learner->cefr_level ?: 'B1';
        $points = [];

        if ($words !== []) {
            $points[] = '- Words I find hard: '.implode(', ', $words).'. Steer the chat so I need them, and invite me to use them.';
        }

        if ($mistakes !== []) {
            $points[] = '- Mistakes I often make: '.collect($mistakes)->map(fn (array $mistake) => '"'.$mistake['wrong'].'" → "'.$mistake['right'].'"')->implode('; ').'. Listen for them.';
        }

        if ($grammar !== null) {
            $points[] = "- Grammar I am learning now: {$grammar}. Ask questions that make me use it.";
        }

        if ($points === []) {
            $points[] = '- I am just starting. Find my weak points as we talk.';
        }

        return "I'm an English learner at {$level} level. Let's have a relaxed voice chat, like two friends, so I can practise my weak points.\n\n"
            ."My weak points:\n".implode("\n", $points)."\n\n"
            ."How to talk with me:\n"
            ."- You are my warm, fun friend, not a teacher. Use simple, everyday words.\n"
            ."- Start with one short, cheerful line and a question that needs one of my words. Don't ask how I am.\n"
            ."- Keep every turn short: 1-2 simple sentences. I should talk more than you. Ask one question at most in a turn.\n"
            ."- When I make a mistake, finish your reply first. Then say \"You can say:\" and the corrected sentence, once, for the most important mistake only.\n"
            .'- After about '.PiPractice::MINUTES." minutes (roughly 15 of my turns), end the chat. If I say \"stop\", end it then. If I say \"slower\", speak more slowly.\n"
            ."- To end, say two things: \"Your weak points today:\" and 3 very short points (the mistakes I made most, or words I avoided); then \"Next time, paste this:\" and a prompt of under 80 words I can paste to you next time to practise exactly those points.\n\n"
            .'Start now.';
    }
}
