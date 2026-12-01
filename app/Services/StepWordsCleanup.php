<?php

namespace App\Services;

use App\Models\Mission;
use App\Models\VocabularyWord;

/**
 * My Words holds only words from a mission's Vocabulary Builder, the Vocab
 * in Use course, a game's missed word and the learner's own dictionary
 * saves. Listening, Video Shadowing and Reading used to add their phrases
 * by themselves; this removes those, once, whatever their review progress.
 * A phrase that is also a Vocabulary Builder word of any mission stays.
 */
class StepWordsCleanup
{
    /** The steps whose phrases no longer go to My Words, with the list each kept them in. */
    private const STEP_WORD_LISTS = [
        'listening' => 'target_phrases',
        'video_shadowing' => 'target_phrases',
        'reading_comprehension' => 'highlighted_phrases',
    ];

    /**
     * @return int how many words were removed
     */
    public function run(): int
    {
        $missions = Mission::all();
        $vocabularyWords = $missions
            ->flatMap(fn (Mission $mission) => array_column($mission->vocabularyEntries(), 'phrase'))
            ->map(fn (string $phrase) => mb_strtolower(trim($phrase)))
            ->flip();

        $removed = 0;

        foreach ($missions as $mission) {
            $stepWords = collect($this->stepPhrases($mission))
                ->map(fn (string $phrase) => mb_strtolower(trim($phrase)))
                ->reject(fn (string $phrase) => $vocabularyWords->has($phrase))
                ->unique()
                ->values();

            if ($stepWords->isEmpty()) {
                continue;
            }

            VocabularyWord::query()
                ->where('source', VocabularyWord::SOURCE_LESSON)
                ->whereHas('sourceMissionRun', fn ($run) => $run->where('mission_id', $mission->id))
                ->get()
                ->filter(fn (VocabularyWord $word) => $stepWords->contains(mb_strtolower(trim($word->word))))
                ->each(function (VocabularyWord $word) use (&$removed) {
                    $word->delete();
                    $removed++;
                });
        }

        return $removed;
    }

    /**
     * @return list<string>
     */
    private function stepPhrases(Mission $mission): array
    {
        $phrases = [];

        foreach (self::STEP_WORD_LISTS as $stepKey => $listKey) {
            foreach ($mission->stepContent($stepKey)[$listKey] ?? [] as $item) {
                $isReadingReusedWord = $stepKey === 'reading_comprehension' && ($item['type'] ?? null) !== 'new';

                if (is_array($item) && filled($item['phrase'] ?? null) && ! $isReadingReusedWord) {
                    $phrases[] = $item['phrase'];
                }
            }
        }

        return $phrases;
    }
}
