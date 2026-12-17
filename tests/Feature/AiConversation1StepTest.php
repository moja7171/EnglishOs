<?php

namespace Tests\Feature;

use App\Models\AIFeedback;
use App\Models\Evidence;
use App\Models\Mission;
use App\Models\MissionRun;
use App\Models\User;
use App\Services\GeminiClient;
use App\Services\GroqClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Mission structure redesign, Epic E: the old standalone Activation step
 * (2 minutes of solo recording, with a Persian reflection) is now this
 * step's own warm-up round, and AI Feedback #1 (the report card on the
 * interview) is generated automatically as part of this step's own
 * completion recap — see ⚡ai-conversation1.blade.php. The warm-up used to
 * also require writing 5 personal sentences first; that writing sub-step
 * was removed, leaving just the recording.
 */
class AiConversation1StepTest extends TestCase
{
    use RefreshDatabase;

    private function makeRun(int $questionCount = 2): MissionRun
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
                            'key' => 'ai_conversation_1',
                            'warm_up_task' => 'Record 2 minutes of solo speaking about your daily life, without reading.',
                            'interview_questions' => array_slice([
                                'What time do you usually wake up?',
                                'What do you normally do in the morning?',
                                'How often do you exercise?',
                            ], 0, $questionCount),
                        ],
                        ['key' => 'writing'],
                    ],
                ],
            ],
        ]);

        $this->actingAs($learner);

        return MissionRun::findOrStart($learner, $mission);
    }

    /**
     * Mocks the exact call sequence finishWarmUp() makes (transcribe, then
     * reflect) and drives the component past the warm-up round into the
     * interview phase.
     */
    private function completeWarmUp($component, string $reflectionHighlight = 'خیلی روان صحبت کردی.', string $reflectionTip = 'ادامه بده.'): void
    {
        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribeWithConfidence')->once()->andReturn([
                'text' => 'I usually wake up at seven and have breakfast.',
                'duration' => 90.0,
                'segments' => [
                    ['text' => 'I usually wake up at seven', 'confidence' => 'high'],
                    ['text' => 'and have breakfast.', 'confidence' => 'low'],
                ],
            ]);
        });
        $this->mock(GeminiClient::class, function ($mock) use ($reflectionHighlight, $reflectionTip) {
            $mock->shouldReceive('chat')->once()->andReturn(json_encode(['highlight' => $reflectionHighlight, 'tip' => $reflectionTip]));
        });

        $component->set('warmUpAudioFiles.0', UploadedFile::fake()->create('speaking.webm', 500, 'audio/webm'))
            ->call('keepWarmUpTake', 0)
            ->call('finishWarmUp');
    }

    // -----------------------------------------------------------------
    // Warm-up round (was Activation)
    // -----------------------------------------------------------------

    public function test_warm_up_recording_is_required(): void
    {
        Storage::fake('public');
        $run = $this->makeRun();

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $component->call('finishWarmUp')->assertHasErrors(['warmUpAudioFiles']);

        $this->assertDatabaseCount('evidences', 0);
        $component->assertSet('warmUpDone', false);
    }

    public function test_the_warm_up_has_no_word_pills(): void
    {
        $run = $this->makeRun();

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'vocabulary_builder_1',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => json_encode(['selected_words' => ['wake up', 'have a shower', 'go to bed']]),
        ]);

        Livewire::test('missions.steps.ai-conversation1', ['run' => $run])
            // Lesson design 8: the warm-up is the questions and the mic only.
            ->assertDontSee('Words you picked');
    }

    public function test_each_talk_alone_question_has_its_own_screen_and_recorder_counting_towards_thirty_seconds(): void
    {
        $run = $this->makeRunWithWarmUpQuestions(['What time do you usually wake up?', 'What do you eat for breakfast?', 'How do you get to work?']);

        Livewire::test('missions.steps.ai-conversation1', ['run' => $run])
            ->assertSee('Talk alone · 1 / 3')
            ->assertSee('Talk alone · 3 / 3')
            ->assertSeeHtml('warmUpAudioFiles.0')
            ->assertSeeHtml('warmUpAudioFiles.2')
            ->assertSeeHtml('TARGET_SECONDS: 30,');
    }

    public function test_the_warm_up_cannot_finish_until_every_question_has_its_take_and_each_answer_is_kept_under_its_question(): void
    {
        Storage::fake('public');
        $run = $this->makeRunWithWarmUpQuestions(['What time do you usually wake up?', 'What do you eat for breakfast?']);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run])
            ->set('warmUpAudioFiles.0', UploadedFile::fake()->create('one.webm', 500, 'audio/webm'))
            ->call('keepWarmUpTake', 0)
            ->call('finishWarmUp')
            ->assertHasErrors(['warmUpAudioFiles'])
            ->assertSet('warmUpDone', false);

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribeWithConfidence')->twice()->andReturn(
                ['text' => 'At seven.', 'duration' => 20.0, 'segments' => []],
                ['text' => 'Eggs and bread.', 'duration' => 25.0, 'segments' => []],
            );
        });
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode(['highlight' => 'خوب بود.', 'tip' => 'ادامه بده.'])));

        $component->set('warmUpAudioFiles.1', UploadedFile::fake()->create('two.webm', 500, 'audio/webm'))
            ->call('keepWarmUpTake', 1)
            ->call('finishWarmUp')
            ->assertHasNoErrors()
            ->assertSet('warmUpDone', true)
            ->assertSet('transcript', 'At seven. Eggs and bread.');

        $this->assertSame(
            [['question' => 'What time do you usually wake up?', 'text' => 'At seven.'], ['question' => 'What do you eat for breakfast?', 'text' => 'Eggs and bread.']],
            $component->get('warmUpAnswers'),
        );
        $this->assertCount(2, $component->get('warmUpAudioUrls'));
    }

    /**
     * @param  list<string>  $warmUpQuestions
     */
    private function makeRunWithWarmUpQuestions(array $warmUpQuestions): MissionRun
    {
        $learner = User::factory()->create();
        $mission = Mission::create([
            'code' => 'M01',
            'title' => 'My Daily Life',
            'module' => 'Me',
            'outcome' => 'I can talk about my daily routine.',
            'phases' => [
                ['phase' => 'foundation', 'steps' => [['key' => 'mission_brief', 'warm_up_questions' => $warmUpQuestions]]],
                ['phase' => 'mission', 'steps' => [['key' => 'ai_conversation_1', 'interview_questions' => ['Q1']]]],
            ],
        ]);
        $this->actingAs($learner);

        return MissionRun::findOrStart($learner, $mission);
    }

    public function test_the_warm_up_does_not_show_a_pi_practice_card(): void
    {
        $run = $this->makeRun();

        Livewire::test('missions.steps.ai-conversation1', ['run' => $run])
            ->assertDontSee('chat in your voice AI app')
            ->assertDontSee('Want more practice?');
    }

    public function test_finishing_the_warm_up_moves_into_the_interview_without_saving_evidence_yet(): void
    {
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 2);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $component->assertSet('warmUpDone', true)
            ->assertSet('completed', false)
            ->assertSet('transcript', 'I usually wake up at seven and have breakfast.')
            ->assertSee('1 / 2');

        $this->assertDatabaseCount('evidences', 0);
        $this->assertSame('ai_conversation_1', $run->fresh()->currentStepKey());
    }

    public function test_a_failed_warm_up_transcription_does_not_block_moving_into_the_interview(): void
    {
        Storage::fake('public');
        $run = $this->makeRun();

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribeWithConfidence')->once()->andThrow(new \RuntimeException('Groq is down.'));
        });
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldNotReceive('chat'));

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $component->set('warmUpAudioFiles.0', UploadedFile::fake()->create('speaking.webm', 500, 'audio/webm'))
            ->call('keepWarmUpTake', 0)
            ->call('finishWarmUp')
            ->assertSet('warmUpDone', true)
            ->assertSet('transcript', null)
            ->assertSet('reflection', null);
    }

    public function test_a_long_enough_warm_up_recording_gets_a_real_pace_signal_in_the_reflection_prompt(): void
    {
        Storage::fake('public');
        $run = $this->makeRun();

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribeWithConfidence')->once()->andReturn([
                'text' => 'I usually um wake up at seven and uh have breakfast then I go to work by bus every day',
                'duration' => 60.0,
                'segments' => [],
            ]);
        });
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')
                ->once()
                ->withArgs(fn (array $messages, ?string $systemPrompt) => str_contains($systemPrompt, '20 words per minute')
                    && str_contains($systemPrompt, '60 seconds')
                    && str_contains($systemPrompt, 'with 2 filler words'))
                ->andReturn(json_encode(['highlight' => 'خوب بود.', 'tip' => 'ادامه بده.']));
        });

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $component->set('warmUpAudioFiles.0', UploadedFile::fake()->create('speaking.webm', 500, 'audio/webm'))
            ->call('keepWarmUpTake', 0)
            ->call('finishWarmUp');
    }

    public function test_the_same_warm_up_questions_from_mission_brief_are_shown_before_recording(): void
    {
        $learner = User::factory()->create();
        $mission = Mission::create([
            'code' => 'M01',
            'title' => 'My Daily Life',
            'module' => 'Me',
            'outcome' => 'I can talk about my daily routine.',
            'phases' => [
                ['phase' => 'foundation', 'steps' => [['key' => 'mission_brief', 'warm_up_questions' => ['What time do you usually wake up?']]]],
                ['phase' => 'mission', 'steps' => [['key' => 'ai_conversation_1', 'interview_questions' => ['Q1']]]],
            ],
        ]);
        $this->actingAs($learner);
        $run = MissionRun::findOrStart($learner, $mission);

        Livewire::test('missions.steps.ai-conversation1', ['run' => $run])
            ->assertSee('What time do you usually wake up?')
            ->assertSeeHtml('heardText(');
    }

    public function test_finishing_the_warm_up_dispatches_a_clear_draft_event(): void
    {
        Storage::fake('public');
        $run = $this->makeRun();

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $component->assertDispatched('clear-draft', prefix: "eos-draft:{$run->id}:ai_conversation_1:");
    }

    // -----------------------------------------------------------------
    // Interview round (unchanged AI Conversation #1 behavior)
    // -----------------------------------------------------------------

    public function test_each_answer_is_transcribed_and_gets_a_one_line_check_then_finishes_with_feedback_per_answer(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 2);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribe')->twice()->andReturn('I wake up at seven.', 'I have breakfast and go to work.');
        });
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->andReturn(
                json_encode(['severity' => 'none', 'hint' => '']),
                json_encode(['status' => 'fix', 'original' => 'I wake up at seven', 'corrected' => 'I usually wake up at seven', 'why' => 'برای عادت قید تکرار بیاور.']),
                json_encode(['severity' => 'none', 'hint' => '']),
                json_encode(['status' => 'ok', 'original' => null, 'corrected' => null, 'why' => 'جوابت کامل بود.']),
                $this->learnerFeedbackReply([
                    'sentences' => [['original' => 'I wake up at seven.', 'status' => 'fix', 'corrected' => 'I usually wake up at seven.', 'why' => 'برای عادت‌ها قید تکرار بیاور.', 'pattern' => 'adverbs of frequency', 'answer' => 2]],
                    'positives' => ['نقطه قوت تو این بود که واضح جواب دادی.'],
                ]),
            );
        });

        $component
            ->set('audioFile', UploadedFile::fake()->create('answer1.webm', 100, 'audio/webm'))
            ->call('submitAnswer');

        $component->assertSet('round', 1);
        $this->assertCount(1, $component->get('turns'));
        $this->assertSame('I wake up at seven.', $component->get('turns')[0]['answer']);
        $this->assertSame('I usually wake up at seven', $component->get('turns')[0]['check']['corrected']);
        $component->assertSee('برای عادت قید تکرار بیاور.');

        $component
            ->set('audioFile', UploadedFile::fake()->create('answer2.webm', 100, 'audio/webm'))
            ->call('submitAnswer')
            ->assertSet('completed', true)
            ->assertSee('Feedback')
            ->assertSee('Record 2 minutes of solo speaking about your daily life, without reading.')
            ->assertSee('I have breakfast and go to work.')
            ->assertSee('نقطه قوت تو این بود که واضح جواب دادی.')
            ->assertSee('I usually wake up at seven.')
            ->assertSee('1 اشتباه');

        $this->assertDatabaseHas('evidences', ['mission_run_id' => $run->id, 'phase' => 'ai_conversation_1', 'type' => Evidence::TYPE_TEXT]);
        $this->assertDatabaseHas('evidences', ['mission_run_id' => $run->id, 'phase' => 'ai_conversation_1', 'type' => Evidence::TYPE_AUDIO]);

        $textEvidence = Evidence::where('phase', 'ai_conversation_1')->where('type', Evidence::TYPE_TEXT)->first();
        $content = json_decode($textEvidence->content_ref, true);
        $this->assertCount(2, $content['turns']);
        $this->assertSame('I usually wake up at seven and have breakfast.', $content['transcript']);
        $this->assertSame('I wake up at seven.', $content['feedback']['sentences'][0]['original']);

        $this->assertDatabaseCount('ai_feedbacks', 1);
        $this->assertSame($textEvidence->id, AIFeedback::first()->evidence_id);

        // Evidence is already saved — currentStepKey has already advanced,
        // the recap is just a courtesy screen before navigating away.
        $this->assertSame('writing', $run->fresh()->currentStepKey());
        $this->assertDatabaseCount('step_drafts', 0);

        $component->call('proceed')->assertRedirect(route('missions.show', $run->mission));
    }

    public function test_after_an_answer_the_next_question_is_shown_and_its_answer_is_saved_under_it(): void
    {
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 3);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->twice()->andReturn('At seven.', 'I have breakfast.'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->andReturn(
            json_encode(['severity' => 'none', 'hint' => '']),
            'Nice!',
            json_encode(['severity' => 'none', 'hint' => '']),
            'Sounds good!',
        ));

        $component->set('audioFile', UploadedFile::fake()->create('answer1.webm', 100, 'audio/webm'))
            ->call('submitAnswer')
            ->assertSee('What do you normally do in the morning?');

        $component->set('audioFile', UploadedFile::fake()->create('answer2.webm', 100, 'audio/webm'))
            ->call('submitAnswer')
            ->assertSee('How often do you exercise?');

        $this->assertSame('What do you normally do in the morning?', $component->get('turns')[1]['question']);
        $this->assertSame('I have breakfast.', $component->get('turns')[1]['answer']);
    }

    public function test_a_warm_up_recording_is_kept_when_the_learner_leaves_before_continuing(): void
    {
        Storage::fake('public');
        $run = $this->makeRun();

        Livewire::test('missions.steps.ai-conversation1', ['run' => $run])
            ->set('warmUpAudioFiles.0', UploadedFile::fake()->create('speaking.webm', 500, 'audio/webm'))
            ->call('keepWarmUpTake', 0);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run])
            ->assertSet('warmUpDone', false);

        Storage::disk('public')->assertExists($component->get('warmUpAudioPaths')[0]);
        $this->assertNotNull($component->get('warmUpAudioUrls')[0]);
        $this->assertDatabaseCount('evidences', 0);
    }

    public function test_leaving_mid_interview_comes_back_to_the_next_question_with_the_answers_so_far(): void
    {
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 3);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andReturn('At seven.'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->andReturn(json_encode(['severity' => 'none', 'hint' => '']), 'Nice!'));

        $component->set('audioFile', UploadedFile::fake()->create('answer1.webm', 100, 'audio/webm'))->call('submitAnswer');

        $returned = Livewire::test('missions.steps.ai-conversation1', ['run' => $run])
            ->assertSet('warmUpDone', true)
            ->assertSet('round', 1)
            ->assertSet('transcript', 'I usually wake up at seven and have breakfast.')
            ->assertSee('What do you normally do in the morning?');

        $this->assertSame('At seven.', $returned->get('turns')[0]['answer']);
        $this->assertNotEmpty($returned->get('warmUpAudioUrls'));
    }

    public function test_a_major_feedback_severity_records_a_struggle_signal(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 1);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andReturn('I wake up at seven.'));
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->andReturn(
                json_encode(['severity' => 'none', 'hint' => '']),
                'Every day?',
                $this->learnerFeedbackReply(['severity' => 'major']),
            );
        });

        $component->set('audioFile', UploadedFile::fake()->create('answer1.webm', 100, 'audio/webm'))->call('submitAnswer');

        $this->assertGreaterThanOrEqual(1, $run->fresh()->struggle_signal_count);
    }

    public function test_a_malformed_feedback_response_does_not_block_completion(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 1);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andReturn('I wake up at seven.'));
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->andReturn(
                json_encode(['severity' => 'none', 'hint' => '']),
                'Every day?',
                'not valid json',
            );
        });

        $component->set('audioFile', UploadedFile::fake()->create('answer1.webm', 100, 'audio/webm'))
            ->call('submitAnswer')
            ->assertSet('completed', true)
            ->assertSet('feedback', null);

        $this->assertDatabaseHas('evidences', ['mission_run_id' => $run->id, 'phase' => 'ai_conversation_1', 'type' => Evidence::TYPE_TEXT]);
        $this->assertDatabaseCount('ai_feedbacks', 0);
        $this->assertSame('writing', $run->fresh()->currentStepKey());
    }

    public function test_an_answer_is_accepted_unevaluated_when_every_judge_model_fails(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 2);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andReturn('I wake up at seven.'));
        $this->mock(GeminiClient::class, function ($mock) {
            $mock->shouldReceive('chat')->twice()->andThrow(new ConnectionException('every model down'));
        });

        $component->set('audioFile', UploadedFile::fake()->create('answer1.webm', 100, 'audio/webm'))
            ->call('submitAnswer')
            ->assertSet('round', 1)
            ->assertSet('error', null)
            ->assertSet('notice', fn ($notice) => str_contains($notice, "couldn't check it just now"))
            ->assertSet('turns.0.answer', 'I wake up at seven.')
            ->assertSet('turns.0.check', null);
    }

    public function test_a_failed_ai_call_shows_an_error_without_losing_progress(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 2);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('transcribe')->once()->andThrow(new \RuntimeException('service unavailable'));
        });

        $component
            ->set('audioFile', UploadedFile::fake()->create('answer1.webm', 100, 'audio/webm'))
            ->call('submitAnswer')
            ->assertSet('round', 0)
            ->assertSet('error', 'Something went wrong talking to the AI Instructor — please try again in a moment.')
            ->assertDontSee('service unavailable');

        $this->assertDatabaseCount('evidences', 0);
    }

    public function test_a_missing_recording_is_visible_in_the_whisper_report(): void
    {
        $logPath = sys_get_temp_dir().'/whisper-step-test-'.Str::uuid();
        $datedLog = $logPath.'-'.now()->format('Y-m-d').'.log';
        config([
            'logging.channels.groq_whisper.path' => $logPath.'.log',
            'services.diagnostics.token' => 'report-token',
        ]);
        $run = $this->makeRun();

        try {
            Livewire::test('missions.steps.ai-conversation1', ['run' => $run])
                ->call('submitAnswer')
                ->assertHasErrors(['audioFile' => 'required']);

            $this->get('/_diag/ai?only=whisper&token=report-token')
                ->assertOk()
                ->assertSee('"source":"talk_it_out"', false)
                ->assertSee('"stage":"upload_validation"', false)
                ->assertSee('"failed_upload_rules":["Required"]', false);
        } finally {
            @unlink($datedLog);
        }
    }

    public function test_the_current_question_is_read_out_and_has_its_own_speaker(): void
    {
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 2);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $component
            ->assertSee('What time do you usually wake up?')
            // The question is heard first: it reads itself out and its text stays blurred until tapped.
            ->assertSeeHtml('heardText(')
            ->assertSeeHtml('screen === 2')
            ->assertSee('Tap to read the text');
    }

    public function test_no_friend_card_sits_beside_the_question(): void
    {
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 2);
        $friend = User::factory()->create(['name' => 'Priya']);
        $run->learner->follow($friend);
        $friend->acceptFollowRequest($run->learner);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        // The friend card beside each question is cut (lesson design 8).
        $component->assertDontSee('Priya');
    }

    public function test_an_off_topic_answer_is_not_advanced_and_shows_an_encouraging_hint(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 2);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andReturn('Pizza is great.'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn(json_encode([
            'severity' => 'major',
            'hint' => "That's not quite about your morning — want to try again?",
        ])));

        $component
            ->set('audioFile', UploadedFile::fake()->create('answer1.webm', 100, 'audio/webm'))
            ->call('submitAnswer')
            ->assertSet('round', 0)
            ->assertSet('turns', [])
            ->assertSee("That's not quite about your morning — want to try again?");

        $this->assertDatabaseCount('evidences', 0);
    }

    public function test_after_3_off_topic_attempts_an_example_can_be_revealed(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 1);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->times(3)->andReturn('a', 'b', 'c'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->times(3)->andReturn(
            json_encode(['severity' => 'major', 'hint' => 'Try again.']),
            json_encode(['severity' => 'major', 'hint' => 'Try again.']),
            json_encode(['severity' => 'major', 'hint' => 'Try again.']),
        ));

        foreach (['a.webm', 'b.webm', 'c.webm'] as $file) {
            $component->set('audioFile', UploadedFile::fake()->create($file, 100, 'audio/webm'))->call('submitAnswer');
        }

        $component->assertSet('offerReveal.0', true);

        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn('I usually wake up at seven.'));

        $component->call('revealExample', 0)
            ->assertSet('exampleAnswer.0', 'I usually wake up at seven.')
            ->assertSet('checkAttempts.0', 0)
            ->assertSee('I usually wake up at seven.');
    }

    public function test_shows_the_question_count_and_no_word_pills(): void
    {
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 2);

        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'vocabulary_builder_1',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => json_encode(['selected_words' => ['wake up', 'have a shower']]),
        ]);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $component
            ->assertSee('1 / 2')
            ->assertDontSee('Words you picked');
    }

    public function test_shows_the_shared_thinking_indicator_while_submitting(): void
    {
        Storage::fake('public');
        $run = $this->makeRun(questionCount: 2);

        $component = Livewire::test('missions.steps.ai-conversation1', ['run' => $run]);
        $this->completeWarmUp($component);

        $component
            ->assertSeeHtml('wire:target="submitAnswer"')
            ->assertSee('Listening to your answer…');
    }

    // -----------------------------------------------------------------
    // Read-only review
    // -----------------------------------------------------------------

    private function saveCompletedEvidence(MissionRun $run, array $overrides = []): Evidence
    {
        return Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'ai_conversation_1',
            'type' => Evidence::TYPE_TEXT,
            'content_ref' => json_encode(array_merge([
                'transcript' => 'I usually wake up at seven and have breakfast.',
                'segments' => [['text' => 'I usually wake up at seven', 'confidence' => 'high']],
                'reflection' => ['highlight' => 'خیلی روان صحبت کردی.', 'tip' => 'دفعه‌ی بعد یه جزئیات بیشتر اضافه کن.'],
                'turns' => [
                    ['question' => 'What time do you usually wake up?', 'answer' => 'Seven.', 'followup' => 'Every day?'],
                    ['question' => 'What do you normally do in the morning?', 'answer' => 'Breakfast.', 'followup' => 'What do you eat?'],
                ],
                'feedback' => [
                    'strength' => 'نقطه قوت تو این بود که واضح جواب دادی.',
                    'expression' => 'از عبارت wake up درست استفاده کردی.',
                    'correction' => [
                        'original' => 'I wake up at seven.',
                        'corrected' => 'I usually wake up at seven.',
                        'why' => 'برای توصیف عادت‌های روزمره باید از قید تکرار استفاده کنی.',
                        'suggestion' => 'برای تمرین بیشتر، چند جمله با usually بنویس.',
                    ],
                    'severity' => 'minor',
                ],
            ], $overrides)),
        ]);
    }

    public function test_read_only_mode_reloads_everything_without_calling_groq_or_gemini(): void
    {
        $run = $this->makeRun(questionCount: 2);
        $this->saveCompletedEvidence($run);
        Evidence::create([
            'mission_run_id' => $run->id,
            'phase' => 'ai_conversation_1',
            'type' => Evidence::TYPE_AUDIO,
            'content_ref' => 'http://localhost/storage/missions/m01/evidence/speaking.webm',
        ]);

        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldNotReceive('transcribe'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldNotReceive('chat'));

        Livewire::test('missions.steps.ai-conversation1', ['run' => $run, 'readOnly' => true])
            ->assertSet('transcript', 'I usually wake up at seven and have breakfast.')
            ->assertSet('completed', true)
            ->assertSeeHtml('http://localhost/storage/missions/m01/evidence/speaking.webm')
            ->assertSee('نقطه قوت تو این بود که واضح جواب دادی.')
            ->assertSee('Warm-up')
            ->assertSee('Breakfast.') // every answer has its own card
            ->assertDontSee('خیلی روان صحبت کردی.') // the warm-up reflection no longer repeats in the recap
            ->assertDontSee('Every day?') // nor the old follow-up questions
            ->assertDontSeeHtml('data-text=')
            ->assertDontSeeHtml('keepWarmUpTake');
    }

    /**
     * Regression: Evidence saved under the OLD flat-string `correction`
     * shape (before it became the nested {original, corrected, why,
     * suggestion} object, back when this was a separate AI Feedback #1
     * step) used to still render an empty, alarming "SOMETHING TO FIX"
     * card with no body text. Must still be omitted entirely.
     */
    public function test_read_only_mode_with_old_flat_string_correction_shape_omits_the_empty_card(): void
    {
        $run = $this->makeRun(questionCount: 1);
        $this->saveCompletedEvidence($run, [
            'feedback' => [
                'strength' => 'نقطه قوت تو این بود که واضح جواب دادی.',
                'expression' => 'از عبارت wake up درست استفاده کردی.',
                'correction' => 'I wake up at seven. -> I usually wake up at seven.', // old flat-string shape
                'severity' => 'minor',
            ],
        ]);

        Livewire::test('missions.steps.ai-conversation1', ['run' => $run, 'readOnly' => true])
            ->assertSee('نقطه قوت تو این بود که واضح جواب دادی.')
            ->assertDontSee('Something to fix');
    }
}
