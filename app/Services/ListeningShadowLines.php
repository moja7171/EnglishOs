<?php

namespace App\Services;

use App\Models\Mission;

/**
 * The lines a learner shadows from a mission's Day 1 Listening audio on
 * Day 1 (right after Listening) and Day 4 (see config/missions.php
 * shadow_steps): 5 and then 8 whole, clear sentences picked by hand, each
 * with its own start and end in the audio (config/listening_shadow.php),
 * so it plays and pauses exactly where it is said.
 */
class ListeningShadowLines
{
    /** The days that have a shadowing step. */
    public const DAYS = [1, 4];

    /**
     * @return list<array{text: string, start: float, end: float}>
     */
    public function forDay(Mission $mission, int $day): array
    {
        return array_values(config("listening_shadow.{$mission->code}.{$day}", []));
    }

    /** Whether lines are written for this mission's shadowing on $day. */
    public function has(Mission $mission, int $day): bool
    {
        return $this->forDay($mission, $day) !== [];
    }
}
