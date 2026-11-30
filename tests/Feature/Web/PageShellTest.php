<?php

namespace Tests\Feature\Web;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The web UI's page shells carry no list data: they mount a screen that loads it from
 * /api/v1. These pin the mount points and the sign-in requirement.
 */
class PageShellTest extends TestCase
{
    use RefreshDatabase;

    private const LIST = '01JDEXAMPLE0000000000LIST1';

    private const ITEM = '01JDEXAMPLE0000000000ITEM1';

    public function test_home_is_the_landing_page_for_guests(): void
    {
        $this->get('/')->assertOk()->assertDontSee('id="dashboard"', false);
    }

    public function test_home_is_the_dashboard_when_signed_in(): void
    {
        $user = User::factory()->create(['name' => 'Ben Example']);

        $this->actingAs($user)->get('/')
            ->assertOk()
            ->assertSee('id="dashboard"', false)
            ->assertSee('data-user-name="Ben Example"', false);
    }

    public function test_list_and_item_shells_require_sign_in(): void
    {
        $this->get('/lists/'.self::LIST)->assertRedirect();
        $this->get('/lists/'.self::LIST.'/items/'.self::ITEM)->assertRedirect();
    }

    public function test_list_and_item_shells_mount_their_screens(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/lists/'.self::LIST)
            ->assertOk()
            ->assertSee('id="list-page"', false)
            ->assertSee('data-list-id="'.self::LIST.'"', false);

        $this->actingAs($user)->get('/lists/'.self::LIST.'/items/'.self::ITEM)
            ->assertOk()
            ->assertSee('id="item-page"', false)
            ->assertSee('data-item-id="'.self::ITEM.'"', false);
    }

    public function test_malformed_ids_are_not_found(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/lists/not-a-ulid')->assertNotFound();
        $this->actingAs($user)->get('/lists/'.self::LIST.'/items/<script>')->assertNotFound();
    }
}
