<?php

namespace Tests\Feature;

use App\Services\AskAnswerPrompt;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class AskAnswerPromptTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function level(): array
    {
        return ['fa' => 'بپرس کجا کار می‌کند', 'fa_extra' => null, 'en' => "Where do you work, and what's your job?"];
    }

    private function render(bool $question, string $source): string
    {
        return Blade::render('<x-ask-prompt :level="$level" :question="$question" :card="$card" />', [
            'level' => $this->level(),
            'question' => $question,
            'card' => ['source' => $source],
        ]);
    }

    public function test_from_m07_a_question_starts_from_its_english_key_words_with_the_persian_a_tap_away(): void
    {
        $html = $this->render(true, 'M07 · Day 2');

        $this->assertStringContainsString('where · work · and · what · job', $html);
        $this->assertStringContainsString('x-show="persian"', $html);
        $this->assertStringContainsString('بپرس کجا کار می‌کند', $html);
    }

    public function test_before_m07_a_question_is_asked_from_its_persian_line(): void
    {
        $html = $this->render(true, 'M06 · Day 2');

        $this->assertStringNotContainsString('where · work', $html);
        $this->assertStringNotContainsString('x-show="persian"', $html);
        $this->assertStringContainsString('بپرس کجا کار می‌کند', $html);
    }

    public function test_an_answer_is_about_the_learner_with_the_persian_only_as_an_idea(): void
    {
        $html = $this->render(false, 'M09 · Day 1');

        $this->assertStringContainsString('Answer about yourself', $html);
        $this->assertStringContainsString('مثلاً: بپرس کجا کار می‌کند', $html);
    }

    public function test_the_small_words_are_left_for_the_learner(): void
    {
        $this->assertSame(['how', 'long', 'known', 'friend'], AskAnswerPrompt::keywords('How long have you known your friend?'));
        $this->assertSame(['go', 'university', 'or', 'start', 'working'], AskAnswerPrompt::keywords("Did you go to university, or didn't you start working?"));
    }

    public function test_a_question_with_too_few_key_words_stays_in_persian(): void
    {
        $this->assertNull(AskAnswerPrompt::keywordsFor(['source' => 'M10 · Day 1'], ['en' => 'Is it far?']));
    }
}
