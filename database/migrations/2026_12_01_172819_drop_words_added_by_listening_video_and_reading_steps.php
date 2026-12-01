<?php

use App\Services\StepWordsCleanup;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Listening, Video Shadowing and Reading no longer add their phrases to
     * My Words; the ones they already added go (see StepWordsCleanup).
     */
    public function up(): void
    {
        app(StepWordsCleanup::class)->run();
    }

    public function down(): void
    {
        //
    }
};
