<?php

namespace Tests\Feature;

use App\Models\Evidence;
use App\Models\Mission;
use App\Models\MissionRun;
use App\Models\User;
use App\Services\GeminiClient;
use App\Services\GroqClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class AiConversation2StepTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The 3-minute challenge keeps its take on the public disk.
        Storage::fake('public');
    }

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
                            'key' => 'ai_conversation_2',
                            'rounds' => ['Describe your typical weekday.', 'Compare weekday and weekend.'],
                            'final_prompt' => 'Speak for 3 minutes about your daily life.',
                            'requirements' => ['Present Simple', '5+ vocabulary expressions'],
                        ],
                        ['key' => 'error_log'],
                    ],
                ],
            ],
        ]);

        $this->actingAs($learner);

        return MissionRun::findOrStart($learner, $mission);
    }

    public function test_full_flow_records_two_rounds_then_the_final_challenge_and_advances_the_run(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribe')
                ->times(4)
                ->andReturn('I get up and go to work.', 'Weekends are more relaxed.', 'Do you have a daily routine?', 'I usually wake up at seven and I often cook dinner.');
        });
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')
                ->times(9)
                ->andReturn(
                    json_encode(['severity' => 'none', 'hint' => '']),
                    'What time do you leave for work?',
                    json_encode(['severity' => 'none', 'hint' => '']),
                    'What do you enjoy most about weekends?',
                    json_encode(['severity' => 'none', 'hint' => '']), // checkGenuineQuestion
                    'I usually wake up early too!', // the AI's answer to the learner's question
                    json_encode(['severity' => 'none', 'hint' => '']),
                    json_encode([
                        'requirements' => ['Present Simple' => true, '5+ vocabulary expressions' => false],
                        'note' => 'Good use of Present Simple, try more vocabulary next time.',
                    ]),
                    $this->learnerFeedbackReply(['severity' => 'minor']), // the shared feedback on the whole talk
                );
        });

        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run]);

        $component->set('audioFile', UploadedFile::fake()->create('r1.webm', 100, 'audio/webm'))
            ->call('submitRoundAnswer')
            ->assertSet('roundIndex', 1);

        $component->set('audioFile', UploadedFile::fake()->create('r2.webm', 100, 'audio/webm'))
            ->call('submitRoundAnswer')
            ->assertSet('roundIndex', 2)
            ->assertSet('qaRoundsDone', true)
            ->assertSet('inFinalStage', false);

        $component->set('audioFile', UploadedFile::fake()->create('question.webm', 100, 'audio/webm'))
            ->call('submitLearnerQuestion')
            ->assertSet('roleReversalDone', true)
            ->assertSet('inFinalStage', true);

        $component->set('audioFile', UploadedFile::fake()->create('final.webm', 100, 'audio/webm'))
            ->call('submitFinalChallenge')
            ->assertSet('checklist', ['Present Simple' => true, '5+ vocabulary expressions' => false]);

        $component->call('finishConversation')
            ->assertSet('completed', true)
            ->assertSee('I work in a hospital.')
            ->call('proceed')
            ->assertRedirect(route('missions.show', $run->mission));

        $evidence = Evidence::where('phase', 'ai_conversation_2')->where('type', Evidence::TYPE_TRANSCRIPT)->first();
        $this->assertNotNull($evidence);
        $content = json_decode($evidence->content_ref, true);
        $this->assertCount(2, $content['rounds']);
        $this->assertTrue($content['requirements']['Present Simple']);
        $this->assertSame('Do you have a daily routine?', $content['role_reversal']['question']);
        $this->assertSame('I usually wake up early too!', $content['role_reversal']['answer']);
        $this->assertSame('minor', $content['feedback']['severity']);
        $this->assertDatabaseHas('evidences', ['phase' => 'ai_conversation_2', 'type' => Evidence::TYPE_AUDIO]);
        $this->assertDatabaseCount('step_drafts', 0);

        $this->assertSame('error_log', $run->fresh()->currentStepKey());
    }

    public function test_final_challenge_grading_is_grounded_in_the_learners_own_selected_words(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'vocabulary_builder_1',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => json_encode([
                'selected_words' => ['wake up', 'have a shower', 'do the housework'],
                'examples' => [],
            ]),
        ]);

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribe')
                ->times(3)
                ->andReturn('answer 1', 'answer 2', 'final answer');
        });
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')
                ->times(5)
                ->andReturn(
                    json_encode(['severity' => 'none', 'hint' => '']),
                    'a follow-up question',
                    json_encode(['severity' => 'none', 'hint' => '']),
                    'a follow-up question',
                    json_encode(['severity' => 'none', 'hint' => '']),
                )
                ->ordered();
            $mock->shouldReceive('chat')
                ->once()
                ->withArgs(function (array $messages, ?string $systemPrompt) {
                    return str_contains($systemPrompt, 'wake up')
                        && str_contains($systemPrompt, 'have a shower')
                        && str_contains($systemPrompt, 'do the housework')
                        && str_contains($systemPrompt, 'target vocabulary words');
                })
                ->andReturn(json_encode([
                    'requirements' => ['Present Simple' => true, '5+ vocabulary expressions' => true],
                    'note' => 'Great use of your target words.',
                ]))
                ->ordered();
        });

        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run]);
        $component->set('audioFile', UploadedFile::fake()->create('r1.webm', 100, 'audio/webm'))->call('submitRoundAnswer');
        $component->set('audioFile', UploadedFile::fake()->create('r2.webm', 100, 'audio/webm'))->call('submitRoundAnswer');
        $component->set('audioFile', UploadedFile::fake()->create('final.webm', 100, 'audio/webm'))
            ->call('submitFinalChallenge')
            ->assertSet('checklist.5+ vocabulary expressions', true);
    }

    /**
     * A real run (2026-09-03) had "1+ BBC expression" marked false despite
     * the transcript genuinely containing "oversleep" and "morning
     * person" — the AI had no way to know what "BBC expression" meant as
     * a bare label. Grounds it in the mission's own Listening target_phrases,
     * same pattern as the vocabulary-words grounding above.
     */
    public function test_the_bbc_expression_requirement_is_grounded_in_listenings_target_phrases(): void
    {
        Storage::fake('local');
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
                            'key' => 'listening',
                            'target_phrases' => [
                                ['phrase' => 'get up', 'meaning' => 'to stand up and leave your bed'],
                                ['phrase' => 'oversleep', 'meaning' => 'to sleep longer than you should, by accident'],
                                ['phrase' => 'morning person', 'meaning' => 'someone with a lot of energy at the start of the day'],
                            ],
                        ],
                        [
                            'key' => 'ai_conversation_2',
                            'rounds' => ['Describe your typical weekday.', 'Compare weekday and weekend.'],
                            'final_prompt' => 'Speak for 3 minutes about your daily life.',
                            'requirements' => ['Present Simple', '1+ BBC expression'],
                        ],
                        ['key' => 'error_log'],
                    ],
                ],
            ],
        ]);
        $this->actingAs($learner);
        $run = MissionRun::findOrStart($learner, $mission);

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribe')
                ->times(3)
                ->andReturn('answer 1', 'answer 2', 'I never oversleep because I am a morning person.');
        });
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')
                ->times(5)
                ->andReturn(
                    json_encode(['severity' => 'none', 'hint' => '']),
                    'a follow-up question',
                    json_encode(['severity' => 'none', 'hint' => '']),
                    'a follow-up question',
                    json_encode(['severity' => 'none', 'hint' => '']),
                )
                ->ordered();
            $mock->shouldReceive('chat')
                ->once()
                ->withArgs(function (array $messages, ?string $systemPrompt) {
                    return str_contains($systemPrompt, 'BBC expression')
                        && str_contains($systemPrompt, 'oversleep')
                        && str_contains($systemPrompt, 'morning person')
                        && str_contains($systemPrompt, 'Listening episode');
                })
                ->andReturn(json_encode([
                    'requirements' => ['Present Simple' => true, '1+ BBC expression' => true],
                    'note' => 'Nice use of "oversleep" and "morning person".',
                ]))
                ->ordered();
        });

        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run]);
        $component->set('audioFile', UploadedFile::fake()->create('r1.webm', 100, 'audio/webm'))->call('submitRoundAnswer');
        $component->set('audioFile', UploadedFile::fake()->create('r2.webm', 100, 'audio/webm'))->call('submitRoundAnswer');
        $component->set('audioFile', UploadedFile::fake()->create('final.webm', 100, 'audio/webm'))
            ->call('submitFinalChallenge')
            ->assertSet('checklist.1+ BBC expression', true);
    }

    public function test_the_raw_ai_checklist_response_is_stored_for_future_auditing(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribe')->times(3)->andReturn('a1', 'a2', 'a3');
        });
        $rawChecklistJson = json_encode([
            'requirements' => ['Present Simple' => true, '5+ vocabulary expressions' => false],
            'note' => 'Good use of Present Simple.',
        ]);
        $this->mock(GeminiClient::class, function ($mock) use ($rawChecklistJson) {
            $mock->shouldReceive('chat')
                ->times(5)
                ->andReturn(
                    json_encode(['severity' => 'none', 'hint' => '']),
                    'follow-up',
                    json_encode(['severity' => 'none', 'hint' => '']),
                    'follow-up',
                    json_encode(['severity' => 'none', 'hint' => '']),
                )
                ->ordered();
            $mock->shouldReceive('chat')->once()->andReturn($rawChecklistJson)->ordered();
        });

        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run]);
        $component->set('audioFile', UploadedFile::fake()->create('r1.webm', 100, 'audio/webm'))->call('submitRoundAnswer');
        $component->set('audioFile', UploadedFile::fake()->create('r2.webm', 100, 'audio/webm'))->call('submitRoundAnswer');
        $component->set('audioFile', UploadedFile::fake()->create('final.webm', 100, 'audio/webm'))
            ->call('submitFinalChallenge')
            ->assertSet('checklistRawResponse', $rawChecklistJson)
            ->call('finishConversation');

        $evidence = Evidence::where('phase', 'ai_conversation_2')->first();
        $content = json_decode($evidence->content_ref, true);
        $this->assertSame($rawChecklistJson, $content['raw_ai_response']);
    }

    public function test_shows_its_hook_alongside_the_alpine_recorder_widget(): void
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
                    'steps' => [[
                        'key' => 'ai_conversation_2',
                        'hook' => "This one's harder on purpose.",
                        'rounds' => ['Describe your typical weekday.'],
                        'final_prompt' => 'Speak for 3 minutes.',
                        'requirements' => ['Present Simple'],
                    ]],
                ],
            ],
        ]);
        $this->actingAs($learner);
        $run = MissionRun::findOrStart($learner, $mission);

        Livewire::test('missions.steps.ai-conversation2', ['run' => $run])
            ->assertSee("This one's harder on purpose.");
    }

    public function test_the_final_talk_screen_shows_the_question_and_one_clock_and_the_goals_only_after_the_check(): void
    {
        $run = $this->makeRun();

        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run])
            ->assertSee('Your question')
            ->assertSeeHtml('data-talk-clock')
            ->assertSeeHtml('TARGET_SECONDS: 180')
            ->assertDontSee('Your goals');

        $component->set('checklist', ['Present Simple' => true])
            ->assertSee('Your goals')
            ->assertSee('Present Simple')
            ->assertDontSeeHtml('data-talk-clock');
    }

    public function test_the_round_prompt_is_read_aloud_with_a_speaker_to_hear_it_again(): void
    {
        $run = $this->makeRun();

        Livewire::test('missions.steps.ai-conversation2', ['run' => $run])
            ->assertSee('Describe your typical weekday.')
            ->assertSee('Hear “Describe your typical weekday.”', false)
            ->assertSeeHtml('heardText(')
            ->assertSee('Tap to read the text');
    }

    public function test_the_feedback_screen_offers_a_partner_session_with_a_mutual_friend(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();
        $friend = User::factory()->create(['name' => 'Priya']);
        $run->learner->follow($friend);
        $friend->acceptFollowRequest($run->learner);

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribe')
                ->times(4)
                ->andReturn('I get up and go to work.', 'Weekends are more relaxed.', 'What do you usually eat?', 'I usually wake up at seven.');
        });
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')
                ->times(9)
                ->andReturn(
                    json_encode(['severity' => 'none', 'hint' => '']),
                    'What time do you leave for work?',
                    json_encode(['severity' => 'none', 'hint' => '']),
                    'What do you enjoy most about weekends?',
                    json_encode(['severity' => 'none', 'hint' => '']),
                    'I usually eat breakfast at eight.',
                    json_encode(['severity' => 'none', 'hint' => '']),
                    json_encode(['requirements' => ['Present Simple' => true, '5+ vocabulary expressions' => false], 'note' => 'Good job.']),
                    $this->learnerFeedbackReply(['severity' => 'minor']),
                );
        });

        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run]);

        foreach (['r1.webm', 'r2.webm'] as $file) {
            $component->set('audioFile', UploadedFile::fake()->create($file, 100, 'audio/webm'))->call('submitRoundAnswer');
        }

        $component->set('audioFile', UploadedFile::fake()->create('question.webm', 100, 'audio/webm'))
            ->call('submitLearnerQuestion');

        $component
            ->set('audioFile', UploadedFile::fake()->create('final.webm', 100, 'audio/webm'))
            ->call('submitFinalChallenge')
            ->call('finishConversation')
            ->assertSee('Do this with a partner')
            ->assertSee('Priya')
            ->assertSeeHtml(route('missions.practice-with-friend', ['mission' => $run->mission, 'step' => 'ai_conversation_2', 'friend' => $friend]));
    }

    public function test_the_final_challenge_prompt_has_a_speaker(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribe')
                ->times(3)
                ->andReturn('I get up and go to work.', 'Weekends are more relaxed.', 'What do you do on weekends?');
        });
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->times(6)->andReturn(
                json_encode(['severity' => 'none', 'hint' => '']),
                'Reaction one.',
                json_encode(['severity' => 'none', 'hint' => '']),
                'Reaction two.',
                json_encode(['severity' => 'none', 'hint' => '']),
                'I like to relax and read.',
            );
        });

        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run]);

        foreach (['recording-1.webm', 'recording-2.webm'] as $file) {
            $component
                ->set('audioFile', UploadedFile::fake()->create($file, 100, 'audio/webm'))
                ->call('submitRoundAnswer');
        }

        $component->set('audioFile', UploadedFile::fake()->create('question.webm', 100, 'audio/webm'))
            ->call('submitLearnerQuestion');

        $component
            ->assertSeeHtml('data-text="Speak for 3 minutes about your daily life."')
            ->assertSeeHtml('eosVoice?.speak');
    }

    public function test_an_off_topic_round_answer_is_not_advanced_and_shows_an_encouraging_hint(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andReturn('Pizza is great.'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'severity' => 'major',
            'hint' => "That's not quite about your weekday — want to try again?",
        ])));

        Livewire::test('missions.steps.ai-conversation2', ['run' => $run])
            ->set('audioFile', UploadedFile::fake()->create('r1.webm', 100, 'audio/webm'))
            ->call('submitRoundAnswer')
            ->assertSet('roundIndex', 0)
            ->assertSet('turns', [])
            ->assertSee("That's not quite about your weekday — want to try again?");
    }

    public function test_an_off_topic_final_challenge_is_not_graded_and_shows_an_encouraging_hint(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribe')
                ->times(4)
                ->andReturn('I get up and go to work.', 'Weekends are more relaxed.', 'What do you do at the weekend?', 'Pizza is my favorite food.');
        });
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->times(7)->andReturn(
                json_encode(['severity' => 'none', 'hint' => '']),
                'What time do you leave for work?',
                json_encode(['severity' => 'none', 'hint' => '']),
                'What do you enjoy most about weekends?',
                json_encode(['severity' => 'none', 'hint' => '']),
                'I usually relax at home.',
                json_encode(['severity' => 'major', 'hint' => "That's not about your daily life — want to try again?"]),
            );
        });

        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run]);

        foreach (['r1.webm', 'r2.webm'] as $file) {
            $component->set('audioFile', UploadedFile::fake()->create($file, 100, 'audio/webm'))->call('submitRoundAnswer');
        }

        $component->set('audioFile', UploadedFile::fake()->create('question.webm', 100, 'audio/webm'))
            ->call('submitLearnerQuestion');

        $component
            ->set('audioFile', UploadedFile::fake()->create('final.webm', 100, 'audio/webm'))
            ->call('submitFinalChallenge')
            ->assertSet('checklist', null)
            ->assertSee("That's not about your daily life — want to try again?");
    }

    public function test_a_saved_final_recording_can_be_checked_again_after_a_failed_transcription_and_reload(): void
    {
        $run = $this->makeRun();
        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andThrow(new \RuntimeException('relay unavailable')));
        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run])
            ->set('roundIndex', 2)
            ->set('roleReversalDone', true)
            ->set('audioFile', UploadedFile::fake()->create('final.webm', 740, 'audio/webm'))
            ->call('submitFinalChallenge')
            ->assertSet('finalCheckPending', true)
            ->assertSee('Retry check');
        $savedPath = $component->get('finalAudioPath');
        Storage::disk('public')->assertExists($savedPath);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andReturn('I wake up at seven.'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->twice()->andReturn(
            json_encode(['severity' => 'none', 'hint' => '']),
            json_encode(['requirements' => ['Present Simple' => true], 'note' => 'Good work.']),
        ));

        Livewire::test('missions.steps.ai-conversation2', ['run' => $run])
            ->assertSee('Retry check')
            ->call('retryFinalCheck')
            ->assertSet('finalAudioPath', $savedPath)
            ->assertSet('finalCheckPending', false)
            ->assertSet('checklist', ['Present Simple' => true]);
    }

    public function test_retrying_final_feedback_does_not_transcribe_the_saved_recording_twice(): void
    {
        $run = $this->makeRun();
        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andReturn('I wake up at seven.'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andThrow(new \RuntimeException('judge unavailable')));

        Livewire::test('missions.steps.ai-conversation2', ['run' => $run])
            ->set('roundIndex', 2)
            ->set('roleReversalDone', true)
            ->set('audioFile', UploadedFile::fake()->create('final.webm', 740, 'audio/webm'))
            ->call('submitFinalChallenge')
            ->assertSet('finalTranscript', 'I wake up at seven.')
            ->assertSet('finalCheckPending', true);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldNotReceive('transcribe'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->twice()->andReturn(
            json_encode(['severity' => 'none', 'hint' => '']),
            json_encode(['requirements' => ['Present Simple' => true], 'note' => 'Good work.']),
        ));

        Livewire::test('missions.steps.ai-conversation2', ['run' => $run])
            ->call('retryFinalCheck')
            ->assertSet('finalCheckPending', false)
            ->assertSet('checklist', ['Present Simple' => true]);
    }

    public function test_after_3_off_topic_final_challenge_attempts_an_example_can_be_revealed(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->times(3)->andReturn('a', 'b', 'c'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->times(3)->andReturn(
            json_encode(['severity' => 'major', 'hint' => 'Try again.']),
            json_encode(['severity' => 'major', 'hint' => 'Try again.']),
            json_encode(['severity' => 'major', 'hint' => 'Try again.']),
        ));

        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run]);
        $component->set('roundIndex', 2)->set('roleReversalDone', true); // skip straight to the final stage

        foreach (['a.webm', 'b.webm', 'c.webm'] as $file) {
            $component->set('audioFile', UploadedFile::fake()->create($file, 100, 'audio/webm'))->call('submitFinalChallenge');
        }

        $component->assertSet('offerReveal.final', true);

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn('I usually wake up early and go to work.'));

        $component->call('revealExample', 'final')
            ->assertSet('exampleAnswer.final', 'I usually wake up early and go to work.')
            ->assertSet('checkAttempts.final', 0)
            ->assertSee('I usually wake up early and go to work.');
    }

    public function test_read_only_review_never_wires_up_speech(): void
    {
        $run = $this->makeRun();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'ai_conversation_2',
            'type' => Evidence::TYPE_TRANSCRIPT,
            'content_ref' => json_encode([
                'rounds' => [
                    ['prompt' => 'Describe your typical weekday.', 'answer' => 'Work then home.', 'followup' => 'Anything else?'],
                    ['prompt' => 'Compare weekday and weekend.', 'answer' => 'Weekends are calmer.', 'followup' => 'Nice.'],
                ],
                'final_transcript' => 'I usually wake up at seven.',
                'requirements' => ['Present Simple' => true, '5+ vocabulary expressions' => false],
                'note' => 'Good job.',
            ]),
        ]);

        Livewire::test('missions.steps.ai-conversation2', ['run' => $run, 'readOnly' => true])
            ->assertDontSeeHtml('data-text=');
    }

    public function test_read_only_mode_reloads_the_role_reversal_exchange(): void
    {
        $run = $this->makeRun();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'ai_conversation_2',
            'type' => Evidence::TYPE_TRANSCRIPT,
            'content_ref' => json_encode([
                'rounds' => [
                    ['prompt' => 'Describe your typical weekday.', 'answer' => 'Work then home.', 'followup' => 'Anything else?'],
                    ['prompt' => 'Compare weekday and weekend.', 'answer' => 'Weekends are calmer.', 'followup' => 'Nice.'],
                ],
                'role_reversal' => ['question' => 'What do you do on weekends?', 'answer' => 'I like to relax.'],
                'final_transcript' => 'I usually wake up at seven.',
                'requirements' => ['Present Simple' => true, '5+ vocabulary expressions' => false],
                'note' => 'Good job.',
            ]),
        ]);

        Livewire::test('missions.steps.ai-conversation2', ['run' => $run, 'readOnly' => true])
            ->assertSet('roleReversalDone', true)
            ->assertSee('What do you do on weekends?')
            ->assertSee('I like to relax.');
    }

    public function test_after_a_round_the_next_prompt_is_shown(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andReturn('I get up and go to work.'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->twice()->andReturn(json_encode(['severity' => 'none', 'hint' => '']), 'Nice!'));

        Livewire::test('missions.steps.ai-conversation2', ['run' => $run])
            ->set('audioFile', UploadedFile::fake()->create('r1.webm', 100, 'audio/webm'))
            ->call('submitRoundAnswer')
            ->assertSee('Compare weekday and weekend.');
    }

    public function test_leaving_mid_talk_comes_back_to_the_next_part_with_the_answers_so_far(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();
        $this->completeQaRounds(Livewire::test('missions.steps.ai-conversation2', ['run' => $run]));

        $returned = Livewire::test('missions.steps.ai-conversation2', ['run' => $run])
            ->assertSet('roundIndex', 2)
            ->assertSee('Your turn — ask me something');

        $this->assertSame(['a1', 'a2'], array_column($returned->get('turns'), 'answer'));
        $this->assertDatabaseCount('evidences', 0);
    }

    // -----------------------------------------------------------------
    // Role-reversal round (Epic E)
    // -----------------------------------------------------------------

    private function completeQaRounds($component): void
    {
        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->twice()->andReturn('a1', 'a2'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->times(4)->andReturn(
            json_encode(['severity' => 'none', 'hint' => '']),
            'follow-up 1',
            json_encode(['severity' => 'none', 'hint' => '']),
            'follow-up 2',
        ));

        foreach (['r1.webm', 'r2.webm'] as $file) {
            $component->set('audioFile', UploadedFile::fake()->create($file, 100, 'audio/webm'))->call('submitRoundAnswer');
        }
    }

    public function test_the_role_reversal_round_shows_the_topic_and_recorder(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();
        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run]);
        $this->completeQaRounds($component);

        $component
            ->assertSet('qaRoundsDone', true)
            ->assertSee('Your turn — ask me something')
            ->assertSee('daily life')
            ->assertSeeHtml("this.\$wire.upload('audioFile'")
            ->assertSeeHtml("this.\$wire.call('submitLearnerQuestion')");
    }

    public function test_a_genuine_question_is_answered_and_advances_to_the_final_challenge(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();
        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run]);
        $this->completeQaRounds($component);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andReturn('Do you sleep a lot?'));
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->once()->andReturn(json_encode(['severity' => 'none', 'hint' => '']))->ordered();
            $mock->shouldReceive('chat')->once()->andReturn('I don\'t sleep, I\'m an AI!')->ordered();
        });

        $component->set('audioFile', UploadedFile::fake()->create('question.webm', 100, 'audio/webm'))
            ->call('submitLearnerQuestion')
            ->assertSet('roleReversalDone', true)
            ->assertSet('learnerQuestion', 'Do you sleep a lot?')
            ->assertSet('aiAnswerToLearner', "I don't sleep, I'm an AI!")
            ->assertSet('inFinalStage', true)
            ->assertSee('Do you sleep a lot?')
            ->assertSee("I don't sleep, I'm an AI!");
    }

    public function test_a_non_question_in_the_role_reversal_round_is_not_advanced(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();
        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run]);
        $this->completeQaRounds($component);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andReturn('Pizza is great.'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'severity' => 'major',
            'hint' => "That's not really a question — want to try asking me something?",
        ])));

        $component->set('audioFile', UploadedFile::fake()->create('question.webm', 100, 'audio/webm'))
            ->call('submitLearnerQuestion')
            ->assertSet('roleReversalDone', false)
            ->assertSee("That's not really a question — want to try asking me something?");
    }

    public function test_after_3_failed_role_reversal_attempts_an_example_question_can_be_revealed(): void
    {
        Storage::fake('local');
        $run = $this->makeRun();
        $component = Livewire::test('missions.steps.ai-conversation2', ['run' => $run]);
        $this->completeQaRounds($component);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->times(3)->andReturn('a', 'b', 'c'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->times(3)->andReturn(
            json_encode(['severity' => 'major', 'hint' => 'Try again.']),
            json_encode(['severity' => 'major', 'hint' => 'Try again.']),
            json_encode(['severity' => 'major', 'hint' => 'Try again.']),
        ));

        foreach (['a.webm', 'b.webm', 'c.webm'] as $file) {
            $component->set('audioFile', UploadedFile::fake()->create($file, 100, 'audio/webm'))->call('submitLearnerQuestion');
        }

        $component->assertSet('offerReveal.role_reversal', true);

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn('What do you usually do on weekends?'));

        $component->call('revealExample', 'role_reversal')
            ->assertSet('exampleAnswer.role_reversal', 'What do you usually do on weekends?')
            ->assertSet('checkAttempts.role_reversal', 0)
            ->assertSee('What do you usually do on weekends?');
    }

    /**
     * Epic E: a `round_pool` bigger than ROUNDS_PER_ATTEMPT is shuffled
     * per-run, not per-render — re-fetching the same run's rounds twice
     * must return the exact same subset in the exact same order, or an
     * in-progress attempt's already-answered rounds would desync from
     * the next prompt shown.
     */
    public function test_a_large_round_pool_is_selected_deterministically_per_run(): void
    {
        $learner = User::factory()->create();
        $mission = Mission::create([
            'code' => 'M01',
            'title' => 'My Daily Life',
            'module' => 'Me',
            'outcome' => 'Outcome.',
            'phases' => [['phase' => 'mission', 'steps' => [[
                'key' => 'ai_conversation_2',
                'round_pool' => ['P1', 'P2', 'P3', 'P4', 'P5', 'P6'],
                'final_prompt' => 'Final.',
                'requirements' => ['Present Simple'],
            ]]]],
        ]);
        $this->actingAs($learner);
        $run = MissionRun::findOrStart($learner, $mission);

        $first = Livewire::test('missions.steps.ai-conversation2', ['run' => $run])->instance()->rounds;
        $second = Livewire::test('missions.steps.ai-conversation2', ['run' => $run])->instance()->rounds;

        $this->assertSame($first, $second);
        $this->assertCount(3, $first);
        // Every picked prompt must genuinely come from the seeded pool.
        foreach ($first as $prompt) {
            $this->assertContains($prompt, ['P1', 'P2', 'P3', 'P4', 'P5', 'P6']);
        }
    }
}
