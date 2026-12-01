<?php

use App\Services\NewStepsBackfill;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * The Shadowing steps (Day 1 after Listening, Day 4 first) count as
     * done for learners already past them, so nobody is sent back.
     */
    public function up(): void
    {
        app(NewStepsBackfill::class)->run(['shadowing_1', 'shadowing_4']);
    }

    public function down(): void
    {
        //
    }
};
