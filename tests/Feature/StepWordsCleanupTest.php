<?php

namespace Tests\Feature;

use App\Models\Mission;
use App\Models\MissionRun;
use App\Models\User;
use App\Models\VocabularyWord;
use App\Services\StepWordsCleanup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StepWordsCleanupTest extends TestCase
{
    use RefreshDatabase;

    private function makeRun(User $learner): MissionRun
    {
        $mission = Mission::create([
            'code' => 'M01',
            'title' => 'My Daily Life',
            'module' => 'Me',
            'outcome' => 'I can talk about my daily routine.',
            'phases' => [[
                'phase' => 'build',
                'steps' => [
                    ['key' => 'vocabulary_builder', 'words' => [['phrase' => 'get up', 'meaning' => 'to leave your bed']]],
                    ['key' => 'listening', 'target_phrases' => [['phrase' => 'sleep in'], ['phrase' => 'get up']]],
                    ['key' => 'video_shadowing', 'target_phrases' => [['phrase' => 'feel like (something)']]],
                    ['key' => 'reading_comprehension', 'highlighted_phrases' => [['phrase' => 'exhausted', 'type' => 'new'], ['phrase' => 'commute', 'type' => 'reused']]],
                ],
            ]],
        ]);

        return MissionRun::findOrStart($learner, $mission);
    }

    private function word(User $learner, string $word, ?MissionRun $run, array $extra = []): VocabularyWord
    {
        return VocabularyWord::create(['learner_id' => $learner->id, 'word' => $word, 'source_mission_run_id' => $run?->id, 'next_review_at' => now(), ...$extra]);
    }

    public function test_words_the_listening_video_and_reading_steps_added_are_removed_even_after_review(): void
    {
        $learner = User::factory()->create();
        $run = $this->makeRun($learner);
        $this->word($learner, 'sleep in', $run, ['repetitions' => 3, 'last_reviewed_at' => now()]);
        $this->word($learner, 'Feel like (something)', $run);
        $this->word($learner, 'exhausted', $run);

        $removed = app(StepWordsCleanup::class)->run();

        $this->assertSame(3, $removed);
        $this->assertDatabaseCount('vocabulary_words', 0);
    }

    public function test_vocabulary_builder_words_dictionary_saves_and_course_words_stay(): void
    {
        $learner = User::factory()->create();
        $run = $this->makeRun($learner);
        $this->word($learner, 'get up', $run);
        $this->word($learner, 'commute', $run);
        $this->word($learner, 'sleep in', null);
        $this->word($learner, 'exhausted', $run, ['source' => VocabularyWord::SOURCE_VOCAB]);

        $removed = app(StepWordsCleanup::class)->run();

        $this->assertSame(0, $removed);
        $this->assertDatabaseCount('vocabulary_words', 4);
    }
}
