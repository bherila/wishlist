<?php

namespace Tests\Feature\Domain;

use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

abstract class DomainTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected User $guest;

    protected User $stranger;

    protected WishList $list;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['name' => 'Olive Owner']);
        $this->guest = User::factory()->create(['name' => 'Gwen Guest']);
        $this->stranger = User::factory()->create();
        $this->list = WishList::factory()->ownedBy($this->owner)->create(['title' => 'Birthday']);
        ListMember::factory()->forUser($this->guest)->guest()->create(['list_id' => $this->list->id]);
    }

    protected function addGuest(string $name = 'Another Guest'): User
    {
        $user = User::factory()->create(['name' => $name]);
        ListMember::factory()->forUser($user)->guest()->create(['list_id' => $this->list->id]);

        return $user;
    }
}
