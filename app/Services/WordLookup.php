<?php

namespace App\Services;

use App\Models\DictionaryEntry;
use App\Models\PhraseForm;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the tap-a-word sheet shows for one word or phrase: the English
 * meanings (WiktionaryClient) and the Persian ones — from the offline
 * dictionary (PersianGlossary) when it has the word, else MyMemoryClient
 * and later Gemini. Outside services are asked once per word for every
 * learner and the answer is kept in dictionary_entries.
 *
 * A phrase is looked up under its base form ("gave up" as "give up", see
 * PhraseForm). One the dictionary does not list ("went to the shop") is not
 * a dictionary entry, so it only gets a Persian translation of the phrase
 * as used in its sentence (Gemini, else MyMemory) and no English meanings.
 *
 * Fails soft in both directions: a source that cannot be reached leaves
 * its half of the entry empty rather than failing the lookup, and a gap
 * caused by an outage is never cached as if it were an answer — a word is
 * only stored as "unknown to the dictionary" when the dictionary actually
 * said so.
 */
class WordLookup
{
    /** Longest word the sheet looks up — keeps a stray long selection out of the services. */
    private const MAX_LENGTH = 40;

    /** Longest phrase the sheet looks up, in words and in letters. */
    public const MAX_PHRASE_WORDS = 6;

    private const MAX_PHRASE_LENGTH = 60;

    /** How long a missing Persian translation waits before the next tap asks again. */
    private const TRANSLATION_RETRY_SECONDS = 600;

    /** How long a failed Persian-meanings request waits before the sheet's "Try again" can ask Gemini once more. */
    private const PERSIAN_RETRY_SECONDS = 30;

    public function __construct(
        private readonly WiktionaryClient $dictionary,
        private readonly MyMemoryClient $translator,
        private readonly GeminiWordDefiner $gemini,
        private readonly PersianGlossary $glossary,
    ) {}

    /**
     * The word or phrase as it is looked up and stored: lower-cased, without
     * the punctuation or quotes around it, its words one space apart. null
     * for anything else (a number, text in another script, more than
     * MAX_PHRASE_WORDS words).
     */
    public static function normalize(string $word): ?string
    {
        $words = preg_split('/\s+/u', trim($word), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === [] || count($words) > self::MAX_PHRASE_WORDS) {
            return null;
        }

        $plain = [];

        foreach ($words as $part) {
            $part = self::normalizeWord($part);

            if ($part === null) {
                return null;
            }

            $plain[] = $part;
        }

        $phrase = implode(' ', $plain);

        return count($plain) === 1 || mb_strlen($phrase) <= self::MAX_PHRASE_LENGTH ? $phrase : null;
    }

    /** Whether a normalized key is a phrase rather than one word. */
    public static function isPhrase(string $key): bool
    {
        return str_contains($key, ' ');
    }

    private static function normalizeWord(string $word): ?string
    {
        $word = mb_strtolower(str_replace('’', "'", $word));
        $word = preg_replace('/^[^\p{L}]+|[^\p{L}]+$/u', '', $word) ?? '';

        if ($word === '' || mb_strlen($word) > self::MAX_LENGTH) {
            return null;
        }

        return preg_match("/^[a-z]+(?:['-][a-z]+)*$/", $word) === 1 ? $word : null;
    }

    /**
     * What can be shown at once, without asking any outside service: for a
     * word nobody has looked up yet but whose Persian the offline dictionary
     * has, an unsaved entry with the Persian only and the English marked as
     * still to come. null otherwise — then lookup() is the answer.
     */
    public function preview(string $word): ?DictionaryEntry
    {
        $key = $this->keyFor($word);

        if ($key === null || DictionaryEntry::where('word', $key)->exists()) {
            return null;
        }

        $senses = $this->glossary->senses($key);

        if ($senses === []) {
            return null;
        }

        $entry = new DictionaryEntry([
            'word' => $key,
            'meanings' => [],
            'translation_fa' => $senses[0]['words'],
            'persian_senses' => $senses,
            'persian_source' => $senses[0]['source'] ?? 'wiktionary',
        ]);
        $entry->englishPending = true;

        return $entry;
    }

    /**
     * null when $word is not a lookable word or phrase, or when neither
     * source could be asked. Otherwise the entry — saved, except while the
     * dictionary could not be reached (then it is only a transient one, so
     * the next tap asks again). $sentence is where the learner met it, read
     * only to translate a phrase the dictionary does not list.
     */
    public function lookup(string $word, ?string $sentence = null): ?DictionaryEntry
    {
        $key = $this->keyFor($word);

        if ($key === null) {
            return null;
        }

        $entry = DictionaryEntry::where('word', $key)->first();

        if ($entry === null) {
            return $this->fetchNew($key, $sentence);
        }

        if ($entry->translation_fa === null && Cache::add("dictionary-entry-translation-retry:{$key}", true, self::TRANSLATION_RETRY_SECONDS)) {
            $translation = $this->translate($key);

            if ($translation !== null) {
                $entry->update(['translation_fa' => $translation]);
            }
        }

        return $entry;
    }

    /** The key an entry is kept under: normalized, a phrase under its base form. */
    private function keyFor(string $word): ?string
    {
        $key = self::normalize($word);

        return $key !== null && self::isPhrase($key) ? (PhraseForm::baseOf($key) ?? $key) : $key;
    }

    /**
     * Replaces the quick Persian answer with the meanings per part of
     * speech: from the offline dictionary when it has the word (now that
     * the English meanings can point at the base form of "overslept"), else
     * Gemini's (see GeminiWordDefiner::persianMeanings()). Asked after the
     * first answer has been shown, so the tap itself stays fast, and kept
     * for every learner like the rest of the entry. Returns the entry
     * unchanged when it already has them or Gemini cannot be asked — a
     * failure is not retried for half a minute, so a quota that ran out is
     * not hammered by every tap.
     */
    public function improvePersian(DictionaryEntry $entry): DictionaryEntry
    {
        if (! $entry->exists || $entry->persian_senses !== null || $entry->isTranslationOnly()) {
            return $entry;
        }

        if (! Cache::add("dictionary-entry-persian-retry:{$entry->word}", true, self::PERSIAN_RETRY_SECONDS)) {
            return $entry;
        }

        $senses = $this->glossary->senses($entry->word, $entry->meanings);
        $source = $senses[0]['source'] ?? 'wiktionary';

        if ($senses === []) {
            $source = 'gemini';

            try {
                $senses = $this->gemini->persianMeanings($entry->word, $entry->meanings);
            } catch (Throwable $exception) {
                Log::warning("Persian meanings failed for \"{$entry->word}\": {$exception->getMessage()}");

                return $entry;
            }
        }

        if ($senses !== []) {
            $entry->update(['persian_senses' => $senses, 'persian_source' => $source, 'translation_fa' => $senses[0]['words']]);
            Cache::forget("dictionary-entry-persian-retry:{$entry->word}");
        }

        return $entry;
    }

    /**
     * How common a phrase the dictionary lists is (WordFrequency::RARE to
     * VERY_COMMON): rated by Gemini once and kept on the entry, asked again
     * no sooner than ten minutes after a failure. Single words are read from
     * the frequency list instead (DictionaryEntry::knownCommonness()). null
     * for a phrase that could not be rated yet, or one the dictionary does
     * not list.
     */
    public function ratePhrase(DictionaryEntry $entry): ?int
    {
        if ($entry->commonness !== null) {
            return $entry->commonness;
        }

        if (! $entry->exists || ! self::isPhrase($entry->word) || $entry->isTranslationOnly()
            || ! Cache::add("dictionary-entry-commonness-retry:{$entry->word}", true, self::TRANSLATION_RETRY_SECONDS)) {
            return null;
        }

        try {
            $level = $this->gemini->commonness($entry->word);
        } catch (Throwable $exception) {
            Log::warning("Commonness failed for \"{$entry->word}\": {$exception->getMessage()}");

            return null;
        }

        if ($level !== null) {
            $entry->update(['commonness' => $level]);
        }

        return $level;
    }

    /**
     * The Persian of $word in the meaning and sentence a learner met it in
     * (Gemini). The dictionary's own Persian is for the word in general —
     * the first sense, often word for word — so this is what a word added
     * to My Words keeps. Null when there is neither a meaning nor a
     * sentence to go by, or when Gemini cannot be asked.
     */
    public function persianInContext(string $word, ?string $meaning, ?string $pos, ?string $sentence): ?string
    {
        if (blank($meaning) && blank($sentence)) {
            return null;
        }

        try {
            return $this->gemini->persianInContext([[
                'id' => 1,
                'word' => $word,
                'meaning' => $meaning,
                'pos' => $pos,
                'sentence' => $sentence,
            ]])['1'] ?? null;
        } catch (Throwable $exception) {
            Log::warning("In-context Persian failed for \"{$word}\": {$exception->getMessage()}");

            return null;
        }
    }

    /**
     * The Persian of one English meaning of $word, for the sheet's line
     * when the learner picks another meaning. The same for every learner,
     * so it is kept for a month; a failure is not retried for a minute.
     */
    public function persianForMeaning(string $word, string $meaning, ?string $pos): ?string
    {
        $key = 'dictionary-meaning-persian:'.sha1($word.'|'.$meaning);

        if (is_string($kept = Cache::get($key))) {
            return $kept;
        }

        if (! Cache::add("{$key}:asked", true, 60)) {
            return null;
        }

        $persian = $this->persianInContext($word, $meaning, $pos, null);

        if ($persian !== null) {
            Cache::put($key, $persian, now()->addDays(30));
            Cache::forget("{$key}:asked");
        }

        return $persian;
    }

    /**
     * Asks Wiktionary and, unless the offline dictionary already has the
     * Persian, MyMemory at the same time — a first tap on a word costs the
     * slower answer, not their sum. With the offline Persian the sheet has
     * already shown it (see preview()), so Wiktionary is given longer before
     * Gemini is asked in its place.
     */
    private function fetchNew(string $key, ?string $sentence): ?DictionaryEntry
    {
        $early = $this->glossary->senses($key);

        $responses = Http::pool(function (Pool $pool) use ($key, $early) {
            $requests = [$this->dictionary->fetch($pool->as('dictionary'), $key, patient: $early !== [])];

            if ($early === []) {
                $requests[] = $this->translator->fetch($pool->as('translation'), $key);
            }

            return $requests;
        });

        $dictionaryAnswered = true;
        $definition = null;
        $translation = null;

        try {
            $definition = $this->dictionary->parse($responses['dictionary']);
        } catch (Throwable $exception) {
            $dictionaryAnswered = false;
            Log::warning("Dictionary lookup failed for \"{$key}\": {$exception->getMessage()}");
        }

        if (isset($responses['translation'])) {
            try {
                $translation = $this->translator->parse($responses['translation'], $key);
            } catch (Throwable $exception) {
                Log::warning("Persian translation failed for \"{$key}\": {$exception->getMessage()}");
            }
        }

        // The dictionary is down, or it does not list this form: ask Gemini
        // for the meanings (and a Persian word if nothing else had one). Not
        // for a phrase — one the dictionary does not list is not an entry.
        $second = $definition === null && ! self::isPhrase($key) ? $this->askGemini($key) : null;

        if ($second !== null) {
            $definition = ['phonetic' => null, 'audio_url' => null, 'meanings' => $second['meanings']];
            $translation ??= $second['translation_fa'];
            $dictionaryAnswered = true;
        }

        // Asked again now that the English meanings are known: they put the
        // parts of speech in their order, and a form such as "overslept" is
        // only found once they say it is the past tense of "oversleep".
        $senses = $this->glossary->senses($key, $definition['meanings'] ?? []);

        $translationSource = 'mymemory';

        if (self::isPhrase($key) && $dictionaryAnswered && $definition === null && $senses === []) {
            $inSentence = $this->translatePhrase($key, $sentence);

            if ($inSentence !== null) {
                [$translation, $translationSource] = [$inSentence, 'gemini'];
            }
        }

        if (! $dictionaryAnswered && $translation === null && $senses === []) {
            return null;
        }

        $attributes = [
            'word' => $key,
            'phonetic' => $definition['phonetic'] ?? null,
            'audio_url' => $definition['audio_url'] ?? null,
            'meanings' => $definition['meanings'] ?? [],
            'translation_fa' => $senses !== [] ? $senses[0]['words'] : $translation,
            'persian_senses' => $senses ?: null,
            'persian_source' => $senses !== [] ? ($senses[0]['source'] ?? 'wiktionary') : ($translation !== null ? $translationSource : null),
        ];

        return $dictionaryAnswered
            ? DictionaryEntry::create($attributes)
            : new DictionaryEntry($attributes);
    }

    /**
     * @return array{meanings: list<array{pos: string, definitions: list<array{definition: string, example: ?string}>}>, translation_fa: ?string}|null
     */
    private function askGemini(string $key): ?array
    {
        try {
            $answer = $this->gemini->define($key);
        } catch (Throwable $exception) {
            Log::warning("Gemini word lookup failed for \"{$key}\": {$exception->getMessage()}");

            return null;
        }

        return $answer['meanings'] === [] ? null : $answer;
    }

    /**
     * The Persian of a phrase the dictionary does not list, as it is meant
     * in the sentence it was met in.
     */
    private function translatePhrase(string $key, ?string $sentence): ?string
    {
        try {
            return $this->gemini->translatePhrase($key, $sentence);
        } catch (Throwable $exception) {
            Log::warning("Gemini phrase translation failed for \"{$key}\": {$exception->getMessage()}");

            return null;
        }
    }

    private function translate(string $key): ?string
    {
        try {
            return $this->translator->translateToPersian($key);
        } catch (Throwable $exception) {
            Log::warning("Persian translation failed for \"{$key}\": {$exception->getMessage()}");

            return null;
        }
    }
}
