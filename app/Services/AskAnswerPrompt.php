<?php

namespace App\Services;

/**
 * What the speaker sees before saying an Ask & Answer sentence. Up to M06 a
 * question is asked from its Persian line. From M07 the question's own key
 * words come first in English (where · work · weekends) and the Persian is
 * one tap away, so the learner builds the question in English instead of
 * translating it; the small words (do, did, you, the, at…) are exactly
 * what they add themselves. An answer is always the learner's own: the
 * Persian line is only an idea.
 */
class AskAnswerPrompt
{
    /** The first mission whose questions start from English key words. */
    public const KEYWORDS_FROM_MISSION = 7;

    /** Words the learner adds themselves: helpers, pronouns, articles and small prepositions. */
    private const LEFT_OUT = [
        'do', 'does', 'did', 'is', 'are', 'am', 'was', 'were', 'be', 'been', 'being', 'have', 'has', 'had',
        'will', 'would', 'can', 'could', 'should', 'shall', 'may', 'might', 'must',
        'you', 'your', 'yours', 'yourself', 'i', 'me', 'my', 'he', 'him', 'his', 'she', 'her', 'it', 'its',
        'we', 'us', 'our', 'they', 'them', 'their', 'there',
        'a', 'an', 'the', 'to', 'at', 'in', 'on', 'of', 'for', 'with', 'from', 'by', 'about', 'into',
    ];

    /**
     * The question's key words, or null when this card asks from Persian
     * (before M07, or too few key words to build from).
     *
     * @param  array<string, mixed>  $card
     * @param  array<string, mixed>  $level
     */
    public static function keywordsFor(array $card, array $level): ?string
    {
        if (preg_match('/^M(\d+)/', (string) ($card['source'] ?? ''), $match) !== 1 || (int) $match[1] < self::KEYWORDS_FROM_MISSION) {
            return null;
        }

        $words = self::keywords((string) ($level['en'] ?? ''));

        return count($words) >= 2 ? implode(' · ', $words) : null;
    }

    /**
     * @return list<string>
     */
    public static function keywords(string $sentence): array
    {
        $text = mb_strtolower(str_replace(['’', '‘'], "'", $sentence));
        $words = preg_split('/[^a-z0-9\'-]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $kept = [];

        foreach ($words as $word) {
            $word = preg_replace("/'(s|re|ve|ll|d|m)$/", '', $word) ?? $word;

            if (str_ends_with($word, "n't") || in_array($word, self::LEFT_OUT, true) || $word === '') {
                continue;
            }

            $kept[] = $word;
        }

        return $kept;
    }
}
