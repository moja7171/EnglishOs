<?php

namespace Tests\Feature;

use App\Models\DayActivity;
use App\Models\PairGame;
use App\Models\User;
use App\Services\GeminiClient;
use App\Services\GroqClient;
use App\Services\StreakRing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class MokaHomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_moka_sleeps_until_something_is_done_today_and_a_tap_wakes_him_to_greet_by_name(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'Sara Ahmadi']));

        Livewire::test('moka.home')
            ->assertSee('Moka is asleep')
            ->call('wake')
            ->assertDontSee('Moka is asleep')
            ->assertSee('Hi Sara! Ready to practise?')
            ->assertSee('What did you do today?');
    }

    public function test_after_a_slice_of_today_moka_is_awake_and_asks_the_days_question(): void
    {
        $learner = User::factory()->create(['name' => 'Ali']);
        app(StreakRing::class)->record($learner, 'review');
        $this->actingAs($learner);

        Livewire::test('moka.home')->assertDontSee('Moka is asleep')->assertSee('Moka asks');
    }

    public function test_the_spoken_answer_gets_one_line_of_feedback_kept_for_the_day(): void
    {
        $this->actingAs(User::factory()->create());
        $this->mock(GroqClient::class, fn ($mock) => $mock->shouldReceive('transcribe')->once()->andReturn('I went to work.'));
        $this->mock(GeminiClient::class, fn ($mock) => $mock->shouldReceive('chat')->once()->andReturn('Nice, clear answer!'));

        Livewire::test('moka.home')
            ->call('wake')
            ->set('audio', UploadedFile::fake()->create('moka-daily.webm', 100, 'audio/webm'))
            ->call('answer')
            ->assertSee('Nice, clear answer!');

        Livewire::test('moka.home')->call('wake')->assertSee('Nice, clear answer!');
    }

    public function test_on_a_seven_day_streak_moka_dances_and_says_well_done_by_name(): void
    {
        $learner = User::factory()->create(['name' => 'Sara', 'streak_ring_since' => now()->subDays(10)->toDateString()]);
        foreach (range(0, 6) as $daysAgo) {
            foreach (['review', 'listening'] as $activity) {
                DayActivity::create(['learner_id' => $learner->id, 'on_date' => now()->subDays($daysAgo)->toDateString(), 'activity' => $activity]);
            }
        }
        $this->actingAs($learner);

        Livewire::test('moka.home')->assertSee('7 days in a row Sara! Well done!')->assertSeeHtml('data-mood="dance"');
    }

    public function test_two_friends_starting_a_game_are_greeted_by_moka_by_name(): void
    {
        $sara = User::factory()->create(['name' => 'Sara']);
        $ali = User::factory()->create(['name' => 'Ali']);
        $game = PairGame::factory()->create(['user_a_id' => $sara->id, 'user_b_id' => $ali->id]);
        $this->actingAs($sara);

        Livewire::test('games.play', ['pairGame' => $game])->assertSee('Hi Sara and Ali! Have fun!');
    }

    public function test_home_shows_moka(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('home'))->assertOk()->assertSee('Moka is asleep');
    }
}
