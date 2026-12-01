<?php

namespace Tests\Feature;

use App\Models\Evidence;
use App\Models\Mission;
use App\Models\MissionRun;
use App\Models\User;
use App\Services\PexelsClient;
use Database\Seeders\AskAnswerSeeder;
use Database\Seeders\MissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MissionRunnerNavigationTest extends TestCase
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
                [
                    'phase' => 'foundation',
                    'steps' => [
                        ['key' => 'mission_brief'],
                        ['key' => 'vocabulary_builder'],
                        ['key' => 'listening'],
                    ],
                ],
            ],
        ]);
    }

    public function test_a_future_step_is_not_reachable_but_opens_as_a_preview(): void
    {
        $learner = User::factory()->create();
        $mission = $this->makeMission();
        MissionRun::findOrStart($learner, $mission);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'listening'])
            ->assertSet('activeStepKey', 'listening')
            ->assertSet('reachableStepKeys', ['mission_brief'])
            ->assertSet('currentStepKey', 'mission_brief')
            ->assertSet('isPreviewing', true)
            ->assertSet('isReviewing', false);
    }

    public function test_an_unknown_step_key_still_falls_back_to_the_current_step(): void
    {
        $learner = User::factory()->create();
        $mission = $this->makeMission();
        MissionRun::findOrStart($learner, $mission);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'no_such_step'])
            ->assertSet('activeStepKey', 'mission_brief')
            ->assertSet('isPreviewing', false);
    }

    public function test_a_completed_step_can_be_reviewed_without_disturbing_progress(): void
    {
        $learner = User::factory()->create();
        $mission = $this->makeMission();
        $run = MissionRun::findOrStart($learner, $mission);

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '3',
        ]);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'mission_brief'])
            ->assertSet('activeStepKey', 'mission_brief')
            ->assertSet('currentStepKey', 'vocabulary_builder')
            ->assertSet('isReviewing', true);

        // Progress itself is untouched by merely viewing a past step.
        $this->assertSame('vocabulary_builder', $run->fresh()->currentStepKey());
    }

    /**
     * Epic H: "Practice again" is always available while reviewing any
     * redoable step — not just when Mission Result's AI happens to
     * suggest it.
     */
    public function test_a_practice_again_link_is_offered_while_reviewing_a_redoable_step(): void
    {
        $learner = User::factory()->create();
        $mission = $this->makeMission();
        $run = MissionRun::findOrStart($learner, $mission);

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '3',
        ]);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'mission_brief'])
            ->assertSeeHtml(route('missions.show', [$mission, 'mission_brief', 'retry' => 1]))
            ->assertSee('Practice again');
    }

    public function test_no_practice_again_link_for_a_pure_ai_summary_step(): void
    {
        $learner = User::factory()->create();
        $mission = Mission::create([
            'code' => 'M01',
            'title' => 'My Daily Life',
            'module' => 'Me',
            'outcome' => 'I can talk about my daily routine.',
            'phases' => [['phase' => 'foundation', 'steps' => [
                ['key' => 'mission_brief'],
                ['key' => 'ai_feedback_1'],
            ]]],
        ]);
        $run = MissionRun::findOrStart($learner, $mission);

        Evidence::create(['mission_run_id' => $run->id, 'phase' => 'mission_brief', 'type' => Evidence::TYPE_SCORE, 'content_ref' => '3']);
        Evidence::create(['mission_run_id' => $run->id, 'phase' => 'ai_feedback_1', 'type' => Evidence::TYPE_TEXT, 'content_ref' => '{}']);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'ai_feedback_1'])
            ->assertSet('isReviewing', true)
            ->assertDontSee('Practice again');
    }

    public function test_no_practice_again_link_while_not_reviewing(): void
    {
        $learner = User::factory()->create();
        $mission = $this->makeMission();
        MissionRun::findOrStart($learner, $mission);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'mission_brief'])
            ->assertSet('isReviewing', false)
            ->assertDontSee('Practice again');
    }

    public function test_retry_reopens_an_already_evidenced_step_as_live_and_editable(): void
    {
        $learner = User::factory()->create();
        $mission = $this->makeMission();
        $run = MissionRun::findOrStart($learner, $mission);

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '3',
        ]);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'mission_brief'])
            ->set('retry', true)
            ->assertSet('activeStepKey', 'mission_brief')
            ->assertSet('isReviewing', false);
    }

    /**
     * Direct-URL access is the path the overview page's own gated card
     * can't cover, since it never renders a link to a gated mission in
     * the first place.
     */
    public function test_direct_url_access_to_a_gated_mission_is_a_preview_that_never_starts_it(): void
    {
        $learner = User::factory()->create();
        $m01 = $this->makeMission();
        $m02 = Mission::create([
            'code' => 'M02',
            'title' => 'My Neighborhood',
            'module' => 'Me',
            'outcome' => 'I can describe where I live.',
            'phases' => [['phase' => 'foundation', 'steps' => [['key' => 'mission_brief']]]],
        ]);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $m02, 'step' => null])
            ->assertNoRedirect()
            ->assertSet('missionLocked', true)
            ->assertSet('gatingMission.code', 'M01');

        // Visiting must not plant a run - that would exempt M02 from its gate.
        $this->assertDatabaseMissing('mission_runs', ['learner_id' => $learner->id, 'mission_id' => $m02->id]);
        $this->assertSame($m01->id, MissionRun::gatingMission($learner, $m02)?->id);
    }

    public function test_the_next_step_key_only_spans_reachable_steps(): void
    {
        $learner = User::factory()->create();
        $mission = $this->makeMission();
        $run = MissionRun::findOrStart($learner, $mission);

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '3',
        ]);

        $this->actingAs($learner);

        // Viewing the completed mission_brief step.
        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'mission_brief'])
            ->assertSet('nextStepKey', 'vocabulary_builder')
            ->assertSee('Next step');

        // Viewing the current (not yet completed) vocabulary_builder step.
        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'vocabulary_builder'])
            ->assertSet('nextStepKey', null) // listening isn't reachable yet
            ->assertDontSee('Next step');
    }

    public function test_a_fully_complete_mission_defaults_to_the_completion_card(): void
    {
        $learner = User::factory()->create();
        $mission = $this->makeMission();
        $run = MissionRun::findOrStart($learner, $mission);

        foreach ($mission->stepKeys() as $key) {
            Evidence::create([
                'mission_run_id' => $run->id,
                'phase' => $key,
                'type' => Evidence::TYPE_TEXT,
                'content_ref' => 'done',
            ]);
        }
        $run->update(['status' => 'complete']);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission])
            ->assertSet('activeStepKey', null);

        // But a specific completed step can still be reviewed on request.
        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'listening'])
            ->assertSet('activeStepKey', 'listening')
            ->assertSet('isReviewing', true);
    }

    public function test_reviewing_a_real_seeded_step_shows_the_same_layout_with_the_saved_answer(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        $run = MissionRun::findOrStart($learner, $mission);

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '4',
        ]);

        $this->actingAs($learner);

        // Real seeded warm-up question text AND the saved score both render
        // through the exact same mission-brief component the live step uses.
        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'mission_brief'])
            ->assertSee('What time do you usually wake up?')
            ->assertSeeHtml('bg-accent') // the "4" button rendered as chosen
            ->assertDontSee('Continue');
    }

    public function test_a_fresh_run_shows_the_day_overview_with_all_four_days(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        MissionRun::findOrStart($learner, $mission);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission])
            ->assertSet('showOverview', true)
            ->assertSee('Day 1')
            ->assertSee('Day 2')
            ->assertSee('Day 3')
            ->assertSee('Day 4')
            ->assertSee('Today')
            ->assertSeeHtml('x-data="{ openDay: 1 }"')
            ->assertSee('Start') // Day 1's lesson, not started yet, is the one filled button
            ->assertDontSee('All done');
    }

    public function test_mid_day_bare_visit_skips_the_overview_and_goes_to_the_step(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        $run = MissionRun::findOrStart($learner, $mission);

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '3',
        ]);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission])
            ->assertSet('showOverview', false)
            ->assertSet('activeStepKey', 'vocabulary_builder_1');
    }

    public function test_finishing_a_day_shows_the_overview_again_with_that_day_marked_done(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        $run = MissionRun::findOrStart($learner, $mission);

        foreach (['mission_brief', 'vocabulary_builder_1', 'listening'] as $key) {
            Evidence::create([
                'mission_run_id' => $run->id,
                'phase' => $key,
                'type' => Evidence::TYPE_TEXT,
                'content_ref' => 'done',
            ]);
        }

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission])
            ->assertSet('showOverview', true)
            ->assertSeeHtml('aria-label="Day 1 Lesson, done"')
            ->assertSee('Done · tap to review') // Day 1's lesson now opens as a review
            ->assertSee('Pick one'); // and its listening is still to do
    }

    public function test_a_half_done_lesson_shows_the_time_left_and_continue(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        $run = MissionRun::findOrStart($learner, $mission);
        Evidence::create(['mission_run_id' => $run->id, 'phase' => 'mission_brief', 'type' => Evidence::TYPE_TEXT, 'content_ref' => 'done']);
        $left = $mission->stepDuration('vocabulary_builder_1') + $mission->stepDuration('listening');

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'overview'])
            ->assertSee('1 of 3 done · ~'.Mission::formatDuration($left).' left')
            ->assertSee('Continue');
    }

    public function test_the_lesson_card_lists_the_days_steps_and_continue_goes_straight_in(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        $run = MissionRun::findOrStart($learner, $mission);

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => 'done',
        ]);

        $this->actingAs($learner);

        $component = Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'overview'])
            ->assertSee('1 of 3 done')
            ->assertSee('You are here')
            ->assertSeeHtml('aria-label="Day 1 steps"')
            ->assertSeeHtml('wire:key="day-1-step-vocabulary_builder_1"')
            ->assertSeeHtml('href="'.route('missions.show', [$mission, 'vocabulary_builder_1']).'" wire:navigate x-on:click.stop');

        $states = collect($component->instance()->missionDays[0]['steps'])->pluck('state', 'key');
        $this->assertSame('done', $states['mission_brief']);
        $this->assertSame('now', $states['vocabulary_builder_1']);
        $this->assertSame('ahead', $states['listening']);
    }

    public function test_the_header_line_is_full_while_reviewing_the_last_step_of_a_finished_day(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        $run = MissionRun::findOrStart($learner, $mission);

        foreach (['mission_brief', 'vocabulary_builder_1', 'listening'] as $key) {
            Evidence::create([
                'mission_run_id' => $run->id,
                'phase' => $key,
                'type' => Evidence::TYPE_TEXT,
                'content_ref' => 'done',
            ]);
        }

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'listening'])
            ->assertSeeHtml('aria-label="Step 3 of 3"')
            ->assertSeeHtml('style="width: 100%"');
    }

    public function test_next_and_previous_never_cross_a_day_boundary(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        $run = MissionRun::findOrStart($learner, $mission);

        foreach (['mission_brief', 'vocabulary_builder_1', 'listening'] as $key) {
            Evidence::create([
                'mission_run_id' => $run->id,
                'phase' => $key,
                'type' => Evidence::TYPE_TEXT,
                'content_ref' => 'done',
            ]);
        }

        $this->actingAs($learner);

        // "listening" is the last step of Day 1 — even though grammar_in_context
        // (Day 2) is the actual next mission-wide step, Next must not offer it.
        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'listening'])
            ->assertSet('nextStepKey', null);
    }

    public function test_the_overview_pseudo_step_always_forces_the_overview_even_mid_day(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        $run = MissionRun::findOrStart($learner, $mission);

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'mission_brief',
            'type' => Evidence::TYPE_SCORE,
            'content_ref' => '3',
        ]);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'overview'])
            ->assertSet('showOverview', true);
    }

    public function test_each_day_on_the_mission_page_opens_its_listening_and_daily_talk(): void
    {
        $learner = User::factory()->create();
        $mission = $this->makeMission();
        MissionRun::findOrStart($learner, $mission);
        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'overview'])
            ->assertSeeHtml('aria-label="Day 1 Listening"')
            ->assertSeeHtml('href="'.route('listening.show', ['M01', 1]).'"')
            ->assertSeeHtml('aria-label="Day 1 Daily talk"')
            ->assertSeeHtml('href="'.route('pi.practice', ['M01', 1]).'"');
    }

    public function test_a_day_with_ask_and_answer_cards_shows_it_instead_of_pi_on_the_mission_page(): void
    {
        $this->seed(MissionSeeder::class);
        $this->seed(AskAnswerSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        MissionRun::findOrStart($learner, $mission);
        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'overview'])
            ->assertSeeHtml('aria-label="Day 1 Ask &amp; Answer"')
            ->assertSee('Moka or a friend')
            ->assertDontSee('with Pi');
    }

    public function test_the_day_asked_for_is_the_one_unfolded(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        MissionRun::findOrStart($learner, $mission);
        $this->actingAs($learner);

        Livewire::withQueryParams(['day' => 3])
            ->test('missions.runner', ['mission' => $mission, 'step' => 'overview'])
            ->assertSeeHtml('x-data="{ openDay: 3 }"');
    }

    public function test_a_steps_way_back_opens_the_mission_page_on_its_day(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        MissionRun::findOrStart($learner, $mission);
        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'grammar_in_context'])
            ->assertSeeHtml('href="'.route('missions.show', [$mission, 'overview', 'day' => 2]).'"');
    }

    public function test_a_finished_mission_shows_its_days_and_recap_not_an_empty_done_card(): void
    {
        $learner = User::factory()->create();
        $mission = $this->makeMission();
        $run = MissionRun::findOrStart($learner, $mission);

        foreach ($mission->stepKeys() as $key) {
            Evidence::create(['mission_run_id' => $run->id, 'phase' => $key, 'type' => Evidence::TYPE_TEXT, 'content_ref' => 'done']);
        }
        $run->update(['status' => 'complete']);
        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission])
            ->assertDontSee('My Daily Life — done')
            ->assertSee('Done')
            ->assertSeeHtml('aria-label="Day 1 Lesson, done"')
            ->assertSeeHtml('href="'.route('listening.show', ['M01', 1]).'"')
            ->assertSeeHtml('href="'.route('pi.practice', ['M01', 1]).'"')
            ->assertSeeHtml('x-data="{ openDay: 1 }"')
            ->assertSeeHtml('wire:name="progress.mission"');
    }

    public function test_a_locked_mission_still_opens_each_days_listening_and_daily_talk_as_a_preview(): void
    {
        $this->makeMission();
        $locked = Mission::create([
            'code' => 'M02',
            'title' => 'Food',
            'module' => 'Me',
            'outcome' => 'I can talk about food.',
            'phases' => [['phase' => 'foundation', 'steps' => [['key' => 'mission_brief']]]],
        ]);
        $this->actingAs(User::factory()->create());

        Livewire::test('missions.runner', ['mission' => $locked])
            ->assertSee('Preview only · unlocks after M01')
            ->assertSeeHtml('href="'.route('listening.show', ['M02', 1]).'"')
            ->assertSeeHtml('href="'.route('pi.practice', ['M02', 1]).'"')
            ->assertSeeInOrder(['Lesson', 'Preview', 'Listening', 'Preview', 'Daily talk', 'Preview']);
    }

    public function test_the_within_day_checklist_shows_real_step_labels_not_just_numbers(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        MissionRun::findOrStart($learner, $mission);

        $this->actingAs($learner);

        // On Day 1's first step, all three of that day's real labels should
        // already be visible (icon + text), not hidden behind a numbered dot.
        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'mission_brief'])
            ->assertSee('Get Ready')
            ->assertSee('New Words')
            ->assertSee('Listening')
            // A later day's steps must stay invisible-as-content on Day 1 — the
            // checklist only ever lists the active day's own steps.
            ->assertDontSee('Mission Result');
    }

    public function test_a_step_page_has_the_mission_and_step_header_and_no_hero_while_the_overview_has_the_hero(): void
    {
        $this->seed(MissionSeeder::class);

        $learner = User::factory()->create();
        $mission = Mission::where('code', 'M01')->firstOrFail();
        MissionRun::findOrStart($learner, $mission);

        $this->actingAs($learner);

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'mission_brief'])
            ->assertSeeHtml('data-step-header')
            ->assertSee('M01 · My Daily Life')
            ->assertSee('Day 1 · Get Ready')
            ->assertSeeHtml('aria-label="Step 1 of 3"')
            ->assertSeeHtml('data-ask-instructor-trigger')
            ->assertDontSee($mission->outcome)
            ->assertDontSeeHtml('data-mission-banner');

        Livewire::test('missions.runner', ['mission' => $mission, 'step' => 'overview'])
            ->assertDontSeeHtml('data-step-header')
            ->assertSee($mission->outcome)
            ->assertSeeHtml('data-mission-banner')
            ->assertSeeHtml('href="'.route('missions.index').'"');
    }

    public function test_the_hero_panel_shows_an_ambient_video_when_the_mission_has_a_query(): void
    {
        $learner = User::factory()->create();
        $mission = Mission::create([
            'code' => 'M01',
            'title' => 'My Daily Life',
            'module' => 'Me',
            'outcome' => 'I can talk about my daily routine.',
            'phases' => [[
                'phase' => 'foundation',
                'steps' => [['key' => 'mission_brief', 'ambient_video_query' => 'quiet morning coffee sunrise']],
            ]],
        ]);
        MissionRun::findOrStart($learner, $mission);
        $this->actingAs($learner);

        $this->mock(PexelsClient::class, function ($mock) {
            $mock->shouldReceive('cachedImageUrl')->andReturn(null);
            $mock->shouldReceive('videoUrlFor')
                ->with('M01-ambient', 'quiet morning coffee sunrise')
                ->once()
                ->andReturn('http://localhost/storage/ambient-videos/m01-ambient.mp4');
        });

        Livewire::test('missions.runner', ['mission' => $mission])
            ->assertSeeHtml('http://localhost/storage/ambient-videos/m01-ambient.mp4');
    }

    public function test_no_ambient_video_without_a_query(): void
    {
        $learner = User::factory()->create();
        $mission = $this->makeMission();
        MissionRun::findOrStart($learner, $mission);
        $this->actingAs($learner);

        $this->mock(PexelsClient::class, function ($mock) {
            $mock->shouldReceive('cachedImageUrl')->andReturn(null);
            $mock->shouldNotReceive('videoUrlFor');
        });

        Livewire::test('missions.runner', ['mission' => $mission])->assertDontSeeHtml('<video');
    }
}
