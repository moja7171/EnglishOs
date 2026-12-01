<?php

/**
 * Mission steps the learner never sees. Hiding is done when a mission's
 * phases are read (App\Models\Mission::phases), so the seeded content, the
 * media and every learner's saved answers stay as they are, and removing a
 * key from this list brings the step back. A comma-separated
 * MISSIONS_HIDDEN_STEPS in .env overrides the list ("" shows everything).
 */
return [
    'hidden_steps' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MISSIONS_HIDDEN_STEPS', 'story_sequence,picture_description,daily_listen_2,daily_listen_3')),
    ))),

    /*
     * Shadowing from Day 1's Listening audio, added the same way when the
     * phases are read: shadowing_1 right after Listening on Day 1 and
     * shadowing_4 first on Day 4, for every mission with lines written in
     * config/listening_shadow.php. MISSIONS_SHADOW_STEPS=false leaves
     * them out.
     */
    'shadow_steps' => (bool) env('MISSIONS_SHADOW_STEPS', true),
];
