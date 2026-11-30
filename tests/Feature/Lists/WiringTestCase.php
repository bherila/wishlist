<?php

namespace Tests\Feature\Lists;

use App\Models\Item;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A list with an owner, a co-owner, two guests and an item, and a reply domain configured. */
abstract class WiringTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected User $coOwner;

    protected User $guest;

    protected User $otherGuest;

    protected WishList $list;

    protected Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'inbound-mail.reply_domain' => 'reply.example.test',
            'inbound-mail.trusted_authserv_id' => null,
            'mail.from.address' => 'lists@example.test',
        ]);

        $this->owner = $this->person('Olive Owner', 'olive@example.test');
        $this->coOwner = $this->person('Oscar Owner', 'oscar@example.test');
        $this->guest = $this->person('Gwen Guest', 'gwen@example.test');
        $this->otherGuest = $this->person('Gary Guest', 'gary@example.test');

        $this->list = WishList::factory()->ownedBy($this->owner)->create(['title' => 'Birthday list', 'occasion' => 'birthday']);
        ListMember::factory()->forUser($this->coOwner)->owner()->create(['list_id' => $this->list->id]);
        ListMember::factory()->forUser($this->guest)->guest()->create(['list_id' => $this->list->id]);
        ListMember::factory()->forUser($this->otherGuest)->guest()->create(['list_id' => $this->list->id]);
        $this->item = Item::factory()->create(['list_id' => $this->list->id, 'name' => 'Dutch oven', 'quantity' => 1, 'price_estimate_cents' => 4500]);
    }

    protected function person(string $name, string $email): User
    {
        $user = User::factory()->create(['name' => $name, 'email' => $email]);
        $user->forceFill(['oauth_provider' => 'example-id', 'oauth_subject' => 'sub-'.$user->id])->save();

        return $user;
    }

    protected function fixture(string $name, string $token, ?string $sourceId = null): string
    {
        $raw = (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/InboundMail/'.$name);

        return str_replace('{{TOKEN}}', $token, $raw);
    }
}
