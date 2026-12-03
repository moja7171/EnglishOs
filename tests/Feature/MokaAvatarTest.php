<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Tests\TestCase;

class MokaAvatarTest extends TestCase
{
    use RefreshDatabase;

    public function test_tapping_moka_makes_him_say_hello(): void
    {
        $html = Blade::render('<x-teddy-avatar class="h-9 w-9" />');

        $this->assertStringContainsString("\$dispatch('moka-hello')", $html);
    }

    public function test_where_the_tap_already_starts_a_game_moka_does_not_say_hello(): void
    {
        $html = Blade::render('<x-teddy-avatar class="h-11 w-11" :hello="false" />');

        $this->assertStringNotContainsString('moka-hello', $html);
        $this->assertStringContainsString('aria-label="Moka"', $html);
    }

    public function test_in_friends_a_tap_on_moka_plays_in_place_instead_of_opening_the_sheet(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['friends.index', 'friends.teddy'] as $component) {
            Livewire::test($component)
                ->assertSeeHtml('aria-label="Moka says hi"')
                ->assertDontSeeHtml("\$dispatch('moka-hello')");
        }
    }

    public function test_every_app_page_has_mokas_hello_greeting_the_learner_by_name(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'Sara Ahmadi']));

        $this->get(route('games.index'))
            ->assertOk()
            ->assertSee('x-on:moka-hello.window', false)
            ->assertSee("Hi Sara! I'm Moka.")
            ->assertSee('سلام Sara! من موکام. بیا با هم تمرین کنیم.')
            ->assertSee(route('friends.teddy'), false);
    }

    public function test_pages_tell_mokas_voice_where_his_recordings_are(): void
    {
        config(['media.base_url' => 'https://dl.example.test/englishos']);
        $this->actingAs(User::factory()->create());

        $this->get(route('games.index'))->assertSee('<meta name="eos-media-base" content="https://dl.example.test/englishos">', false);
    }

    public function test_every_fixed_line_moka_says_has_a_recording_name_the_voice_can_find(): void
    {
        foreach (config('moka_voice.lines') as $line) {
            $this->assertSame(trim(preg_replace('/\s+/', ' ', $line)), $line, 'A line is stored the way it is hashed.');
        }

        $this->assertSame('en-GB-MaisieNeural', config('moka_voice.voice'));
    }

    public function test_moka_says_a_name_only_when_his_english_voice_can_read_it(): void
    {
        $this->assertSame('Nice one Ali!', User::factory()->make(['name' => 'Ali Rezaei'])->mokaLine('Nice one', '!'));
        $this->assertSame('Nice one!', User::factory()->make(['name' => 'سارا محمدی'])->mokaLine('Nice one', '!'));
        $this->assertSame('سارا', User::factory()->make(['name' => 'سارا محمدی'])->firstName());
    }
}
