<?php

namespace Tests\Feature;

use App\Models\Evidence;
use App\Models\Mission;
use App\Models\MissionRun;
use App\Models\User;
use App\Services\GeminiClient;
use App\Services\GroqClient;
use App\Services\NewStepsBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class ShadowingStepsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'missions.shadow_steps' => true,
            'listening_shadow.M01' => [
                1 => [['text' => 'I usually get up early.', 'start' => 1.0, 'end' => 2.5], ['text' => 'I never skip breakfast.', 'start' => 4.0, 'end' => 5.5]],
                4 => [['text' => "Otherwise I'm grumpy.", 'start' => 7.0, 'end' => 8.0], ['text' => 'Sometimes I oversleep.', 'start' => 9.0, 'end' => 10.0], ['text' => 'I like mornings.', 'start' => 11.0, 'end' => 12.0]],
            ],
        ]);
    }

    private function makeMission(string $code = 'M01'): Mission
    {
        return Mission::create([
            'code' => $code,
            'title' => 'My Daily Life',
            'module' => 'Me',
            'outcome' => 'I can talk about my daily routine.',
            'phases' => [
                ['phase' => 'foundation', 'steps' => [
                    ['key' => 'mission_brief'],
                    ['key' => 'listening', 'audio_url' => 'http://localhost/storage/missions/m01/mornings.mp3', 'listening_segments' => [['text' => 'Hello and welcome.', 'start' => 0.0, 'end' => 3.0]]],
                    ['key' => 'vocabulary_builder_1'],
                ]],
                ['phase' => 'build', 'steps' => [['key' => 'grammar_in_context']]],
                ['phase' => 'practice', 'steps' => [['key' => 'writing']]],
                ['phase' => 'challenge', 'steps' => [['key' => 'error_log'], 'mission_result']],
            ],
        ]);
    }

    private function runWith(Mission $mission, array $doneSteps): MissionRun
    {
        $learner = User::factory()->create();
        $run = MissionRun::findOrStart($learner, $mission);

        foreach ($doneSteps as $step) {
            Evidence::create(['mission_run_id' => $run->id, 'phase' => $step, 'type' => Evidence::TYPE_TEXT, 'content_ref' => '{}']);
        }

        $this->actingAs($learner);

        return $run;
    }

    public function test_shadowing_comes_right_after_listening_on_day_1_and_opens_day_4(): void
    {
        $mission = $this->makeMission();

        $this->assertSame(
            ['mission_brief', 'listening', 'shadowing_1', 'vocabulary_builder_1', 'grammar_in_context', 'writing', 'shadowing_4', 'error_log', 'mission_result'],
            $mission->stepKeys(),
        );
        $this->assertSame('Shadowing', $mission->stepLabel('shadowing_4'));
    }

    public function test_a_mission_without_written_lines_or_with_the_switch_off_has_no_shadowing(): void
    {
        $this->assertNotContains('shadowing_1', $this->makeMission('M99')->stepKeys());

        config(['missions.shadow_steps' => false]);
        $this->assertNotContains('shadowing_1', $this->makeMission()->fresh()->stepKeys());
    }

    public function test_day_1_goes_straight_to_its_lines_and_day_4_plays_the_talk_first(): void
    {
        $run = $this->runWith($this->makeMission(), ['mission_brief', 'listening']);

        Livewire::test('missions.steps.shadowing-1', ['run' => $run])
            ->assertSee('Shadowing')
            ->assertSee('I usually get up early.')
            ->assertDontSee('Listen first');

        Livewire::test('missions.steps.shadowing-4', ['run' => $run])
            ->assertSee('Listen first')
            ->assertSee('Sometimes I oversleep.');
    }

    public function test_saying_every_line_saves_the_step_and_moves_on(): void
    {
        $run = $this->runWith($this->makeMission(), ['mission_brief', 'listening']);
        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->twice()->andReturn('I usually get up early.'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->twice()->andReturn(json_encode(['severity' => 'none', 'hint' => ''])));

        $component = Livewire::test('missions.steps.shadowing-1', ['run' => $run])
            ->set('shadowRecordings.0', UploadedFile::fake()->create('shadow-0.webm', 200, 'audio/webm'))
            ->call('checkShadowLine', 0)
            ->call('save')
            ->assertHasErrors('shadowRecordings');

        $component->set('shadowRecordings.1', UploadedFile::fake()->create('shadow-1.webm', 200, 'audio/webm'))
            ->call('checkShadowLine', 1)
            ->call('save')
            ->assertRedirect(route('missions.show', $run->mission));

        $this->assertSame(2, Evidence::where('mission_run_id', $run->id)->where('phase', 'shadowing_1')->where('type', Evidence::TYPE_AUDIO)->count());
        $this->assertSame('vocabulary_builder_1', $run->fresh()->currentStepKey());
    }

    public function test_learners_already_past_a_new_step_are_not_sent_back_to_it(): void
    {
        $mission = $this->makeMission();
        $notThereYet = $this->runWith($mission, ['mission_brief']);
        $onDayTwo = $this->runWith($mission, ['mission_brief', 'listening', 'vocabulary_builder_1']);
        $finished = $this->runWith($mission, ['mission_brief', 'listening', 'vocabulary_builder_1', 'grammar_in_context', 'writing', 'error_log', 'mission_result']);

        $written = app(NewStepsBackfill::class)->run(['shadowing_1', 'shadowing_4']);

        $this->assertSame(3, $written);
        $this->assertSame('listening', $notThereYet->fresh()->currentStepKey());
        $this->assertSame('grammar_in_context', $onDayTwo->fresh()->currentStepKey());
        $this->assertNull($finished->fresh()->currentStepKey());
    }
}
