<?php

namespace Tests\Feature;

use App\Models\DayActivity;
use App\Models\Evidence;
use App\Models\Mission;
use App\Models\MissionRun;
use App\Models\Reflection;
use App\Models\SelfAssessment;
use App\Models\SpeakingPrompt;
use App\Models\User;
use App\Notifications\StreakMilestoneReached;
use App\Services\GeminiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class MissionResultStepTest extends TestCase
{
    use RefreshDatabase;

    private function makeRun(): MissionRun
    {
        $learner = User::factory()->create();
        $mission = Mission::create([
            'code' => 'M01',
            'title' => 'My Daily Life',
            'module' => 'Me',
            'outcome' => 'I can talk about my daily routine.',
            'phases' => [
                [
                    'phase' => 'mission',
                    'steps' => [
                        [
                            'key' => 'mission_result',
                            'label' => 'Mission Result',
                            'skills' => ['Speaking', 'Writing'],
                            'reflection_questions' => [
                                'became_easier' => 'What became easier?',
                                'still_difficult' => 'What is still difficult?',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $this->actingAs($learner);

        return MissionRun::findOrStart($learner, $mission);
    }

    public function test_the_mission_can_still_be_finished_when_every_judge_model_fails(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->andThrow(new ConnectionException('every model down'));
        });

        $component = Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->call('getResult')
            ->assertSet('error', null)
            ->assertSet('status', 'needs_review')
            ->assertSet('evaluationUnavailable', true);

        $component->call('finish');

        $run->refresh();
        $this->assertSame('needs_review', $run->status);
        $this->assertNotNull($run->completed_at);

        $evidence = Evidence::where('mission_run_id', $run->id)->where('phase', 'mission_result')->firstOrFail();
        $this->assertTrue(json_decode($evidence->content_ref, true)['evaluation_unavailable']);
    }

    public function test_all_skills_must_be_rated_before_and_after(): void
    {
        $run = $this->makeRun();

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)
            ->set('scores.Speaking.after', 4)
            ->call('getResult')
            ->assertHasErrors(['scores']);

        $this->assertDatabaseCount('self_assessments', 0);
    }

    public function test_getting_a_result_then_finishing_persists_everything_and_completes_the_run(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->andReturn(json_encode([
                'status' => 'complete',
                'reason' => 'You clearly improved and met the mission outcome.',
            ]));
        });

        $component = Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'Talking about my routine.')
            ->set('reflection.still_difficult', 'Past tense.')
            ->call('getResult');

        $component->assertSet('status', 'complete')->assertSee('Mission done!')->assertSeeHtml('data-mood="dance"');

        $component->call('finish');

        $this->assertDatabaseCount('self_assessments', 2);
        $this->assertDatabaseHas('self_assessments', ['skill' => 'Speaking', 'before' => 2, 'after' => 4]);

        // Worked out from the scores: Speaking rose most, Writing is lowest now (a tie goes to the first).
        $reflection = Reflection::first();
        $this->assertSame('Speaking', $reflection->answers['became_easier']);
        $this->assertSame('Speaking', $reflection->answers['still_difficult']);

        $this->assertDatabaseHas('evidences', ['mission_run_id' => $run->id, 'phase' => 'mission_result']);

        $run->refresh();
        $this->assertSame('complete', $run->status);
        $this->assertNotNull($run->completed_at);
        $this->assertNull($run->currentStepKey());
    }

    public function test_an_empty_before_score_is_saved_as_null_not_an_empty_string(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->andReturn(json_encode([
                'status' => 'complete',
                'reason' => 'You clearly improved and met the mission outcome.',
            ]));
        });

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', '')->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', '')->set('scores.Writing.after', 4)
            ->call('getResult')
            ->call('finish');

        $this->assertDatabaseHas('self_assessments', ['skill' => 'Speaking', 'before' => null, 'after' => 4]);
        $this->assertDatabaseCount('self_assessments', 2);
    }

    public function test_missed_final_talk_goals_make_the_result_needs_review_not_retry_evidence(): void
    {
        $run = $this->makeRun();
        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'ai_conversation_2',
            'type' => Evidence::TYPE_TRANSCRIPT,
            'content_ref' => json_encode(['requirements' => ['Used the past tense' => false]]),
        ]);

        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->andReturn(json_encode([
                'status' => 'retry_evidence',
                'reason' => 'You need to meet more challenge requirements before completing the mission.',
                'weak_step' => 'mission_result',
            ]));
        });

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.after', 3)->set('scores.Writing.after', 3)
            ->call('getResult')
            ->assertSet('status', MissionRun::STATUS_NEEDS_REVIEW)
            ->assertSet('weakStep', null)
            ->call('finish');

        $this->assertSame(MissionRun::STATUS_NEEDS_REVIEW, $run->fresh()->status);
    }

    public function test_mission_result_is_never_offered_as_the_step_to_redo(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'needs_review',
            'reason' => 'A bit more work.',
            'weak_step' => 'mission_result',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.after', 3)->set('scores.Writing.after', 3)
            ->call('getResult')
            ->assertSet('weakStep', null)
            ->assertDontSee('Redo Mission Result');
    }

    public function test_retry_evidence_stays_when_the_final_talk_was_never_done(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->andReturn(json_encode([
                'status' => 'retry_evidence',
                'reason' => 'Please do the final talk.',
                'weak_step' => null,
            ]));
        });

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.after', 3)->set('scores.Writing.after', 3)
            ->call('getResult')
            ->assertSet('status', MissionRun::STATUS_RETRY_EVIDENCE);
    }

    public function test_getting_a_complete_result_triggers_the_confetti_burst_only_once(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->call('getResult')
            ->assertSeeHtml('window.eosConfetti?.burst()');
    }

    public function test_confetti_never_fires_for_a_non_complete_result(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'needs_review',
            'reason' => 'Almost there.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 3)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 3)
            ->call('getResult')
            ->assertDontSeeHtml('window.eosConfetti?.burst()');
    }

    public function test_confetti_never_fires_when_reviewing_an_already_completed_result(): void
    {
        $run = $this->makeRun();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_result',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => json_encode(['status' => 'complete', 'reason' => 'Nice work.']),
        ]);

        Livewire::test('missions.steps.mission-result', ['run' => $run, 'readOnly' => true])
            ->assertDontSeeHtml('window.eosConfetti?.burst()');
    }

    public function test_the_result_shows_a_before_after_comparison_per_skill(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 3)
            ->set('reflection.became_easier', 'Talking about my routine.')
            ->set('reflection.still_difficult', 'Past tense.')
            ->call('getResult')
            ->assertSee('2 →')
            ->assertSee('4/5')
            ->assertSee('3/5');
    }

    public function test_self_assessment_scores_never_reach_the_ai_status_prompt(): void
    {
        $run = $this->makeRun();

        // A self-report that would push a naive average toward "complete"
        // (huge before/after jump) must have zero influence on the prompt
        // — only objective Evidence is allowed to decide status.
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')
                ->once()
                ->withArgs(function (array $messages) {
                    $text = $messages[0]['text'] ?? '';

                    return ! str_contains($text, 'self-assessment')
                        && ! str_contains($text, '/5');
                })
                ->andReturn(json_encode(['status' => 'complete', 'reason' => 'Nice work.']));
        });

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 1)->set('scores.Speaking.after', 5)
            ->set('scores.Writing.before', 1)->set('scores.Writing.after', 5)
            ->call('getResult')
            ->assertHasNoErrors();
    }

    public function test_the_result_shows_which_target_vocabulary_words_were_actually_used(): void
    {
        $run = $this->makeRun();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'vocabulary_builder_1',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => json_encode(['selected_words' => ['wake up', 'commute', 'have a shower']]),
        ]);
        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'writing',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => 'Every morning I wake up early and commute to work by bus.',
        ]);

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->assertSee('Words you used')
            ->assertSee('2 of 3')
            ->assertSee('wake up')
            ->assertSee('commute')
            ->assertSee('have a shower');
    }

    public function test_no_vocabulary_section_renders_without_a_selection(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->assertDontSee('words used');
    }

    public function test_the_result_shows_the_learners_current_streak(): void
    {
        $run = $this->makeRun();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '3',
        ]);
        DayActivity::factory()->create(['learner_id' => $run->learner_id]); // a 2nd activity keeps today

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->assertSee('🔥 1-day streak');
    }

    public function test_no_streak_banner_without_any_active_days(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->assertDontSee('day streak');
    }

    public function test_reaching_a_7_day_streak_shows_the_milestone_celebration(): void
    {
        $run = $this->makeRun();

        for ($i = 1; $i < 7; $i++) {
            $evidence = Evidence::create([
                'mission_run_id' => $run->id,
                'phase' => 'mission_brief',
                'type' => Evidence::TYPE_SCORE,
                'content_ref' => '3',
            ]);
            $evidence->forceFill(['created_at' => now()->subDays($i)])->saveQuietly();
        }
        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '3',
        ]); // today, completes the 7-day streak
        DayActivity::factory()->create(['learner_id' => $run->learner_id]); // a 2nd activity keeps today

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->assertSee('7-day streak!');

        $this->assertSame(7, $run->learner->fresh()->celebrated_streak_milestone);
    }

    public function test_the_milestone_trophy_pops_and_reuses_the_shared_confetti_burst_even_when_the_mission_needs_review(): void
    {
        // A streak milestone is a learner-level fact (consecutive days
        // active), independent of whether THIS particular mission's result
        // came back "complete" — so the celebration must render on its own,
        // not only alongside the separate "mission complete" confetti
        // trigger further down the page.
        $run = $this->makeRun();

        for ($i = 1; $i < 7; $i++) {
            $evidence = Evidence::create([
                'mission_run_id' => $run->id,
                'phase' => 'mission_brief',
                'type' => Evidence::TYPE_SCORE,
                'content_ref' => '3',
            ]);
            $evidence->forceFill(['created_at' => now()->subDays($i)])->saveQuietly();
        }
        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '3',
        ]); // today, completes the 7-day streak
        DayActivity::factory()->create(['learner_id' => $run->learner_id]); // a 2nd activity keeps today

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'needs_review',
            'reason' => 'Almost there.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 3)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 3)
            ->call('getResult')
            ->assertSee('7-day streak!')
            ->assertSeeHtml('animate-badge-pop')
            ->assertSeeHtml('window.eosConfetti?.burst()');
    }

    public function test_completing_a_mission_on_a_milestone_day_bursts_confetti_only_once(): void
    {
        // When a mission both completes AND lands on a streak milestone in
        // the same render, the milestone block and the "mission complete"
        // block sit side by side on the page — without dedup, each would
        // independently call window.eosConfetti.burst(), stacking two
        // full-screen canvases. Only one call should ever reach the page.
        $run = $this->makeRun();

        for ($i = 1; $i < 7; $i++) {
            $evidence = Evidence::create([
                'mission_run_id' => $run->id,
                'phase' => 'mission_brief',
                'type' => Evidence::TYPE_SCORE,
                'content_ref' => '3',
            ]);
            $evidence->forceFill(['created_at' => now()->subDays($i)])->saveQuietly();
        }
        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '3',
        ]); // today, completes the 7-day streak
        DayActivity::factory()->create(['learner_id' => $run->learner_id]); // a 2nd activity keeps today

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        $html = Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->assertSee('7-day streak!')
            ->html();

        $this->assertSame(1, substr_count($html, 'window.eosConfetti?.burst()'));
    }

    public function test_reaching_a_milestone_also_creates_a_persistent_notification(): void
    {
        Notification::fake();
        $run = $this->makeRun();

        for ($i = 1; $i < 7; $i++) {
            $evidence = Evidence::create([
                'mission_run_id' => $run->id,
                'phase' => 'mission_brief',
                'type' => Evidence::TYPE_SCORE,
                'content_ref' => '3',
            ]);
            $evidence->forceFill(['created_at' => now()->subDays($i)])->saveQuietly();
        }
        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '3',
        ]); // today, completes the 7-day streak
        DayActivity::factory()->create(['learner_id' => $run->learner_id]); // a 2nd activity keeps today

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult');

        Notification::assertSentTo($run->learner, StreakMilestoneReached::class);
    }

    public function test_the_milestone_celebration_is_never_shown_in_read_only_mode(): void
    {
        $run = $this->makeRun();

        for ($i = 0; $i < 7; $i++) {
            $evidence = Evidence::create([
                'mission_run_id' => $run->id,
                'phase' => 'mission_brief',
                'type' => Evidence::TYPE_SCORE,
                'content_ref' => '3',
            ]);
            $evidence->forceFill(['created_at' => now()->subDays($i)])->saveQuietly();
        }

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_result',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => json_encode(['status' => 'complete', 'reason' => 'Nice work.']),
        ]);

        Livewire::test('missions.steps.mission-result', ['run' => $run, 'readOnly' => true])
            ->assertDontSee('day streak!');

        $this->assertSame(0, $run->learner->fresh()->celebrated_streak_milestone);
    }

    public function test_a_non_complete_status_offers_to_redo_the_flagged_step(): void
    {
        $run = $this->makeRun();
        $run->mission->update(['phases' => [['phase' => 'mission', 'steps' => [
            ['key' => 'grammar', 'label' => 'Grammar'],
            ['key' => 'mission_result', 'label' => 'Mission Result', 'skills' => ['Speaking', 'Writing']],
        ]]]]);

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'needs_review',
            'reason' => 'Your grammar needs a bit more work.',
            'weak_step' => 'grammar',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->assertSet('weakStep', 'grammar')
            ->assertSeeHtml(route('missions.show', ['mission' => $run->mission, 'step' => 'grammar', 'retry' => 1]))
            ->assertSee('Redo Grammar')
            ->assertSee('Get an updated result');
    }

    public function test_a_hallucinated_step_key_is_never_trusted(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'needs_review',
            'reason' => 'Needs work.',
            'weak_step' => 'not_a_real_step',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->assertSet('weakStep', null)
            ->assertDontSee('Redo Mission Result')
            // Still offered — recovering doesn't require a named weak step.
            ->assertSee('Get an updated result');
    }

    /**
     * A real run (2026-09-03) had the AI pick 'ai_feedback_1' as weak_step
     * and the app rendered a "Redo AI Feedback #1" button leading nowhere
     * useful — that step takes zero learner input, there is nothing to
     * redo. Even though 'ai_feedback_1' IS a real step in this mission
     * (unlike the hallucinated-key test above), it must still be rejected.
     */
    public function test_an_informational_ai_feedback_step_is_never_offered_as_the_weak_step(): void
    {
        $learner = User::factory()->create();
        $mission = Mission::create([
            'code' => 'M01',
            'title' => 'My Daily Life',
            'module' => 'Me',
            'outcome' => 'I can talk about my daily routine.',
            'phases' => [
                [
                    'phase' => 'mission',
                    'steps' => [
                        ['key' => 'ai_feedback_1', 'label' => 'AI Feedback #1'],
                        [
                            'key' => 'mission_result',
                            'label' => 'Mission Result',
                            'skills' => ['Speaking', 'Writing'],
                            'reflection_questions' => [
                                'became_easier' => 'What became easier?',
                                'still_difficult' => 'What is still difficult?',
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        $this->actingAs($learner);
        $run = MissionRun::findOrStart($learner, $mission);

        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')
                ->once()
                ->withArgs(function (array $messages, ?string $systemPrompt) {
                    // The candidate list offered to the AI must not even
                    // mention the informational step in the first place.
                    return ! str_contains($systemPrompt, 'ai_feedback_1');
                })
                ->andReturn(json_encode([
                    'status' => 'needs_review',
                    'reason' => 'Needs a bit more practice.',
                    'weak_step' => 'ai_feedback_1',
                ]));
        });

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->assertSet('weakStep', null)
            ->assertDontSee('Redo AI Feedback #1');
    }

    public function test_no_redo_links_when_status_is_complete_even_with_a_weak_step(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
            'weak_step' => 'mission_result',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->assertDontSee('Redo Mission Result')
            ->assertDontSee('Get an updated result');
    }

    /**
     * Mirrors the real seeded shape (see MissionSeeder) — each reflection
     * question authored as {label, type}, not a plain string — used only
     * by the tests below that exercise the actual pick-from-options UI.
     */
    private function makeRunWithSelectableReflection(): MissionRun
    {
        $learner = User::factory()->create();
        $mission = Mission::create([
            'code' => 'M01',
            'title' => 'My Daily Life',
            'module' => 'Me',
            'outcome' => 'I can talk about my daily routine.',
            'phases' => [
                [
                    'phase' => 'mission',
                    'steps' => [
                        [
                            'key' => 'mission_result',
                            'label' => 'Mission Result',
                            'skills' => ['Speaking', 'Writing'],
                            'reflection_questions' => [
                                'became_easier' => ['label' => 'What became easier?', 'type' => 'skills'],
                                'expression_to_keep' => ['label' => 'One expression I want to keep using', 'type' => 'vocabulary'],
                                'grammar_to_review' => ['label' => 'One grammar point I need to review', 'type' => 'errors'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $this->actingAs($learner);

        return MissionRun::findOrStart($learner, $mission);
    }

    public function test_selecting_a_chip_sets_the_reflection_answer(): void
    {
        $run = $this->makeRunWithSelectableReflection();

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->call('selectReflectionOption', 'became_easier', 'Speaking')
            ->assertSet('reflection.became_easier', 'Speaking');
    }

    public function test_a_vocabulary_type_reflection_offers_the_learners_own_words(): void
    {
        $run = $this->makeRunWithSelectableReflection();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'vocabulary_builder_1',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => json_encode(['selected_words' => ['wake up', 'commute']]),
        ]);

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->assertSee('One expression you want to keep using?')
            ->assertSee('wake up')
            ->assertSee('commute');
    }

    public function test_without_words_of_its_own_the_expression_screen_just_offers_the_result(): void
    {
        $run = $this->makeRunWithSelectableReflection(); // no vocabulary_builder Evidence

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->assertSee('Ready to see your result?')
            ->assertDontSee('One expression you want to keep using?');
    }

    public function test_a_selected_reflection_option_persists_through_finish(): void
    {
        $run = $this->makeRunWithSelectableReflection();

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        $component = Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->call('selectReflectionOption', 'became_easier', 'Speaking')
            ->call('getResult');

        $component->call('finish');

        $reflection = Reflection::first();
        $this->assertSame('Speaking', $reflection->answers['became_easier']);
    }

    public function test_read_only_mode_loads_the_saved_decision_without_calling_gemini(): void
    {
        $run = $this->makeRun();

        SelfAssessment::create(['mission_run_id' => $run->id, 'skill' => 'Speaking', 'before' => 2, 'after' => 4]);
        Reflection::create(['mission_run_id' => $run->id, 'answers' => ['became_easier' => 'Talking about my routine.']]);
        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_result',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => json_encode(['status' => 'complete', 'reason' => 'Saved reason.']),
        ]);

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldNotReceive('chat'));

        Livewire::test('missions.steps.mission-result', ['run' => $run, 'readOnly' => true])
            ->assertSet('status', 'complete')
            ->assertSet('reason', 'Saved reason.')
            ->assertDontSee('Finish Mission');
    }

    public function test_read_only_mode_reloads_the_saved_weak_step(): void
    {
        $run = $this->makeRun();

        SelfAssessment::create(['mission_run_id' => $run->id, 'skill' => 'Speaking', 'before' => 2, 'after' => 4]);
        Reflection::create(['mission_run_id' => $run->id, 'answers' => ['became_easier' => 'x']]);
        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_result',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => json_encode(['status' => 'needs_review', 'reason' => 'Saved reason.', 'weak_step' => 'mission_result']),
        ]);

        Livewire::test('missions.steps.mission-result', ['run' => $run, 'readOnly' => true])
            ->assertSet('weakStep', 'mission_result')
            ->assertSee('Redo Mission Result');
    }

    public function test_the_result_shows_the_day_1_comfort_score_from_mission_brief(): void
    {
        $run = $this->makeRun();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '2',
        ]);

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->set('afterScore', 4)
            ->assertSee('Day 1 → today')
            ->assertSee('2 → 4');
    }

    public function test_no_since_day_1_section_without_a_mission_brief_score(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->assertDontSee('2 → 4');
    }

    public function test_tapping_the_after_score_never_blocks_finish_and_is_saved(): void
    {
        $run = $this->makeRun();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '2',
        ]);

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        $component = Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->set('afterScore', 4);

        $component->call('finish');

        $evidence = Evidence::where('mission_run_id', $run->id)->where('phase', 'mission_result')->first();
        $content = json_decode($evidence->content_ref, true);
        $this->assertSame(4, $content['topic_comfort_after']);
    }

    public function test_finish_succeeds_without_ever_tapping_the_after_score(): void
    {
        $run = $this->makeRun();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '2',
        ]);

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        $component = Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult');

        $component->call('finish');

        $evidence = Evidence::where('mission_run_id', $run->id)->where('phase', 'mission_result')->first();
        $content = json_decode($evidence->content_ref, true);
        $this->assertNull($content['topic_comfort_after']);
    }

    public function test_read_only_mode_reloads_the_saved_after_score(): void
    {
        $run = $this->makeRun();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '2',
        ]);

        SelfAssessment::create(['mission_run_id' => $run->id, 'skill' => 'Speaking', 'before' => 2, 'after' => 4]);
        Reflection::create(['mission_run_id' => $run->id, 'answers' => ['became_easier' => 'x']]);
        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_result',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => json_encode(['status' => 'complete', 'reason' => 'Saved reason.', 'topic_comfort_after' => 5]),
        ]);

        Livewire::test('missions.steps.mission-result', ['run' => $run, 'readOnly' => true])
            ->assertSet('afterScore', 5)
            ->assertSee('2 → 5');
    }

    public function test_the_result_plays_day_1_next_to_the_final_talk(): void
    {
        $run = $this->makeRun();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '2',
        ]);
        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_AUDIO,
            'content_ref' => 'https://example.test/storage/warmup.webm',
        ]);
        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'ai_conversation_2',
            'type' => Evidence::TYPE_AUDIO,
            'content_ref' => 'https://example.test/storage/final-talk.webm',
        ]);

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'x')
            ->set('reflection.still_difficult', 'y')
            ->call('getResult')
            ->assertSee('Today')
            ->assertSeeHtml('https://example.test/storage/warmup.webm')
            ->assertSeeHtml('https://example.test/storage/final-talk.webm');
    }

    public function test_finishing_the_mission_dispatches_a_clear_draft_event(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->andReturn(json_encode([
                'status' => 'complete',
                'reason' => 'You clearly improved and met the mission outcome.',
            ]));
        });

        $component = Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->set('reflection.became_easier', 'Talking about my routine.')
            ->set('reflection.still_difficult', 'Past tense.')
            ->call('getResult');

        $component->call('finish')
            ->assertDispatched('clear-draft', prefix: "eos-draft:{$run->id}:mission_result:");
    }

    /**
     * @param  list<array<string, mixed>>  $extraSteps  steps placed before Mission Result
     */
    private function makeRunWithSpeakingPromptCandidates(array $extraSteps = []): MissionRun
    {
        $learner = User::factory()->create();
        $mission = Mission::create([
            'code' => 'M01',
            'title' => 'My Daily Life',
            'module' => 'Me',
            'outcome' => 'I can talk about my daily routine.',
            'phases' => [
                [
                    'phase' => 'foundation',
                    'steps' => [
                        ['key' => 'mission_brief', 'warm_up_questions' => ['What time do you usually wake up?', 'What do you do after work?']],
                        ['key' => 'ai_conversation_1', 'interview_questions' => ['How often do you exercise?']],
                        ...$extraSteps,
                        [
                            'key' => 'mission_result',
                            'label' => 'Mission Result',
                            'skills' => ['Speaking'],
                            'reflection_questions' => ['became_easier' => 'What became easier?'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->actingAs($learner);

        return MissionRun::findOrStart($learner, $mission);
    }

    public function test_speaking_prompt_candidates_come_from_mission_brief_and_ai_conversation(): void
    {
        $run = $this->makeRunWithSpeakingPromptCandidates();

        $candidates = Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->instance()
            ->speakingPromptCandidates();

        $this->assertSame([
            'What time do you usually wake up?',
            'What do you do after work?',
            'How often do you exercise?',
        ], $candidates);
    }

    public function test_speaking_prompt_candidates_include_the_final_talk_rounds_this_run_was_asked(): void
    {
        $pool = ['Round one?', 'Round two?', 'Round three?', 'Round four?', 'Round five?', 'Round six?'];
        $run = $this->makeRunWithSpeakingPromptCandidates([['key' => 'ai_conversation_2', 'round_pool' => $pool]]);

        $candidates = Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->instance()
            ->speakingPromptCandidates();

        $asked = $run->finalTalkRounds();

        $this->assertCount(3, $asked);
        $this->assertSame(['What time do you usually wake up?', 'What do you do after work?', 'How often do you exercise?', ...$asked], $candidates);
        $this->assertSame([], array_diff($asked, $pool));
    }

    public function test_finishing_puts_every_question_this_mission_asked_into_speaking_recall(): void
    {
        $run = $this->makeRunWithSpeakingPromptCandidates();

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'Nice work.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('reflection.became_easier', 'x')
            ->call('getResult')
            ->call('finish');

        $this->assertSame(3, SpeakingPrompt::where('learner_id', $run->learner_id)->count());

        $prompt = SpeakingPrompt::where('prompt', 'How often do you exercise?')->firstOrFail();
        $this->assertSame($run->id, $prompt->source_mission_run_id);
        $this->assertSame('M01', $prompt->mission_code);
        $this->assertTrue($prompt->isDue());
    }

    public function test_ratings_and_the_ai_result_come_back_after_leaving_the_step(): void
    {
        $run = $this->makeRun();

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'status' => 'complete',
            'reason' => 'You clearly improved and met the mission outcome.',
        ])));

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->set('scores.Speaking.before', 2)->set('scores.Speaking.after', 4)
            ->set('scores.Writing.before', 3)->set('scores.Writing.after', 4)
            ->call('getResult');

        $returned = Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->assertSet('status', 'complete')
            ->assertSet('reason', 'You clearly improved and met the mission outcome.');

        $this->assertEquals(['before' => 2, 'after' => 4], $returned->get('scores')['Speaking']);

        $returned->call('finish');
        $this->assertDatabaseCount('step_drafts', 0);
    }

    public function test_before_comes_from_the_previous_missions_now(): void
    {
        $run = $this->makeRun();
        $earlier = MissionRun::create([
            'learner_id' => $run->learner_id,
            'mission_id' => Mission::create(['code' => 'M00', 'title' => 'Earlier', 'module' => 'Me', 'outcome' => 'x', 'phases' => []])->id,
            'status' => MissionRun::STATUS_COMPLETE,
            'started_at' => now()->subWeek(),
        ]);
        SelfAssessment::create(['mission_run_id' => $earlier->id, 'skill' => 'Speaking', 'before' => 1, 'after' => 3]);

        Livewire::test('missions.steps.mission-result', ['run' => $run])
            ->assertSet('scores.Speaking', ['before' => 3, 'after' => null])
            ->assertSet('scores.Writing', ['before' => null, 'after' => null]);
    }
}
