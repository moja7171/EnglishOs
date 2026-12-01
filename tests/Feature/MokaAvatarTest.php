<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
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

    public function test_every_app_page_has_mokas_hello_with_the_way_to_practise_with_him(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('games.index'))
            ->assertOk()
            ->assertSee('x-on:moka-hello.window', false)
            ->assertSee('سلام، من موکام! بیا با هم تمرین کنیم.')
            ->assertSee(route('friends.teddy'), false);
    }
}
