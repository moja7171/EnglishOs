<?php

namespace App\Services;

use App\Models\Evidence;
use App\Models\MissionRun;

/**
 * When a step is added to every mission (like the Shadowing steps), a
 * learner who is already past the place it was added would be sent back
 * to it, since the current step is the first one without Evidence. This
 * gives such runs a quiet "done" Evidence row for the new step, so only
 * learners who have not reached it yet meet it.
 */
class NewStepsBackfill
{
    /**
     * @param  list<string>  $stepKeys  the added steps
     * @return int how many Evidence rows were written
     */
    public function run(array $stepKeys): int
    {
        $written = 0;

        MissionRun::with('mission')->chunkById(100, function ($runs) use ($stepKeys, &$written) {
            foreach ($runs as $run) {
                $order = $run->mission->stepKeys();
                $recorded = $run->evidence()->pluck('phase')->unique()->all();

                foreach ($stepKeys as $key) {
                    $position = array_search($key, $order, true);

                    if ($position === false || in_array($key, $recorded, true)) {
                        continue;
                    }

                    $isPastIt = array_intersect(array_slice($order, $position + 1), $recorded) !== [];

                    if ($isPastIt) {
                        Evidence::create([
                            'mission_run_id' => $run->id,
                            'phase' => $key,
                            'type' => Evidence::TYPE_TEXT,
                            'content_ref' => json_encode(['added_after_this_point' => true]),
                        ]);
                        $written++;
                    }
                }
            }
        });

        return $written;
    }
}
