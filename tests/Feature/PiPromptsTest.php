<?php

namespace Tests\Feature;

use App\Models\Mission;
use App\Models\MissionRun;
use App\Models\NotebookEntry;
use App\Models\User;
use App\Models\VocabularyWord;
use App\Services\PiPrompts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PiPromptsTest extends TestCase
{
    use RefreshDatabase;

    private function makeMission(): Mission
    {
        return Mission::create([
            'code' => 'M01',
            'title' => 'My Daily Life',
            'module' => 'Me',
            'outcome' => 'I can talk about my daily routine.',
            'phases' => [
                ['phase' => 'foundation', 'steps' => [
                    ['key' => 'vocabulary_builder_1', 'words' => [['phrase' => 'get up'], ['phrase' => 'sleep in'], ['phrase' => 'feel like (something)']]],
                    ['key' => 'grammar_in_context', 'focus' => 'Present Simple + Adverbs of Frequency'],
                ]],
            ],
        ]);
    }

    public function test_the_prompt_brings_my_weakest_words_my_most_repeated_mistakes_and_my_grammar(): void
    {
        $learner = User::factory()->create(['cefr_level' => 'A2+']);
        MissionRun::findOrStart($learner, $this->makeMission());
        VocabularyWord::create(['learner_id' => $learner->id, 'word' => 'strong word', 'repetitions' => 5, 'interval_days' => 40, 'last_reviewed_at' => now(), 'next_review_at' => now()->addMonth()]);
        VocabularyWord::create(['learner_id' => $learner->id, 'word' => 'commute', 'repetitions' => 2, 'interval_days' => 1, 'last_reviewed_at' => now(), 'next_review_at' => now()]);
        NotebookEntry::factory()->create(['learner_id' => $learner->id, 'original' => 'He go to work.', 'better' => 'He goes to work.', 'times_seen' => 4]);
        NotebookEntry::factory()->create(['learner_id' => $learner->id, 'original' => 'Old one.', 'better' => 'Fixed one.', 'times_seen' => 9, 'learned_at' => now()]);

        $task = app(PiPrompts::class)->weakPointsTask($learner);

        $this->assertSame('commute', $task['words'][0], 'The weakest reviewed word comes first.');
        $this->assertSame([['wrong' => 'He go to work.', 'right' => 'He goes to work.']], $task['mistakes']);
        $this->assertSame('Present Simple + Adverbs of Frequency', $task['grammar']);
        $this->assertStringContainsString('at A2+ level', $task['prompt']);
        $this->assertStringContainsString('Words I find hard: commute', $task['prompt']);
        $this->assertStringContainsString('"He go to work." → "He goes to work."', $task['prompt']);
        $this->assertStringContainsString('Grammar I am learning now: Present Simple', $task['prompt']);
        $this->assertStringContainsString('"Your weak points today:"', $task['prompt']);
        $this->assertStringContainsString('"Next time, paste this:"', $task['prompt']);
        $this->assertStringNotContainsString('Old one.', $task['prompt']);
    }

    public function test_a_new_learner_with_no_words_or_mistakes_gets_the_missions_words(): void
    {
        $this->makeMission();

        $task = app(PiPrompts::class)->weakPointsTask(User::factory()->create());

        $this->assertSame(['get up', 'sleep in'], $task['words']);
        $this->assertSame([], $task['mistakes']);
        $this->assertStringNotContainsString('Mistakes I often make', $task['prompt']);
    }

    public function test_the_notebook_offers_the_same_chat_with_pi(): void
    {
        $this->makeMission();
        $this->actingAs(User::factory()->create());

        $this->get(route('notebook.index'))->assertOk()->assertSee('Your weak points · with Pi')->assertSee('Copy &amp; open Pi', false);
    }
}
