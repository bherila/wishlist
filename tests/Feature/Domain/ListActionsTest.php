<?php

namespace Tests\Feature\Domain;

use App\Domain\Lists\Actions\ArchiveList;
use App\Domain\Lists\Actions\ClaimItem;
use App\Domain\Lists\Actions\CreateItem;
use App\Domain\Lists\Actions\CreateList;
use App\Domain\Lists\Actions\ListLists;
use App\Domain\Lists\Actions\ShowList;
use App\Domain\Lists\Actions\UpdateList;
use App\Domain\Lists\MemberRole;
use App\Models\Item;
use App\Models\ListMember;
use App\Models\WishList;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

final class ListActionsTest extends DomainTestCase
{
    public function test_the_creator_becomes_the_owner_member(): void
    {
        $result = app(CreateList::class)->handle($this->stranger, [
            'title' => 'Christmas 2027', 'occasion' => 'christmas', 'event_date' => '2027-12-25',
            'linked_url' => 'https://gallery.example.test/x',
        ]);

        $this->assertSame('owner', $result['role']);
        $member = ListMember::query()->where('list_id', $result['id'])->sole();
        $this->assertSame(MemberRole::Owner, $member->role);
        $this->assertSame($this->stranger->id, $member->user_id);
        $this->assertNotNull($member->joined_at);
    }

    public function test_list_input_is_validated(): void
    {
        foreach ([
            ['title' => str_repeat('x', 121), 'occasion' => 'birthday'],
            ['title' => 'x', 'occasion' => 'graduation'],
            ['title' => 'x', 'occasion' => 'other', 'linked_url' => 'http://insecure.example.test'],
            ['title' => 'x', 'occasion' => 'other', 'description' => str_repeat('d', 2001)],
        ] as $input) {
            try {
                app(CreateList::class)->handle($this->owner, $input);
                $this->fail('Accepted '.json_encode($input));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, WishList::query()->count());
    }

    public function test_only_owners_update_and_archive(): void
    {
        $this->assertSame('New', app(UpdateList::class)->handle($this->owner, $this->list, ['title' => 'New'])['title']);

        $this->expectException(AuthorizationException::class);
        app(UpdateList::class)->handle($this->guest, $this->list, ['title' => 'Hijack']);
    }

    public function test_a_stranger_gets_not_found_never_forbidden(): void
    {
        foreach ([
            fn () => app(ShowList::class)->handle($this->stranger, $this->list),
            fn () => app(UpdateList::class)->handle($this->stranger, $this->list, ['title' => 'x']),
            fn () => app(ArchiveList::class)->handle($this->stranger, $this->list),
        ] as $call) {
            try {
                $call();
                $this->fail('A stranger reached the list.');
            } catch (ModelNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_archived_list_takes_no_new_items_and_leaves_the_dashboard(): void
    {
        app(ArchiveList::class)->handle($this->owner, $this->list);

        $this->assertSame([], app(ListLists::class)->handle($this->owner)['mine']);
        $this->assertCount(1, app(ListLists::class)->handle($this->owner, includeArchived: true)['mine']);

        $this->expectException(ValidationException::class);
        app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'Late']);
    }

    public function test_dashboard_cards_split_by_role(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id, 'quantity' => 1]);
        Item::factory()->create(['list_id' => $this->list->id]);
        app(ClaimItem::class)->handle($this->guest, $item);

        $ownerCard = app(ListLists::class)->handle($this->owner)['mine'][0];
        $this->assertSame(2, $ownerCard['item_count']);
        $this->assertSame(1, $ownerCard['member_count']);
        $this->assertArrayNotHasKey('available_count', $ownerCard);

        $guestCard = app(ListLists::class)->handle($this->guest)['shared'][0];
        $this->assertSame([1, 2, 1], [$guestCard['available_count'], $guestCard['total_quantity'], $guestCard['my_claim_count']]);
    }

    public function test_first_visit_marks_an_invited_member_joined(): void
    {
        $member = ListMember::query()->where('user_id', $this->guest->id)->sole();
        $member->forceFill(['joined_at' => null])->save();

        app(ShowList::class)->handle($this->guest, $this->list);

        $this->assertNotNull($member->fresh()?->joined_at);
    }

    public function test_a_removed_member_cannot_see_the_list(): void
    {
        ListMember::query()->where('user_id', $this->guest->id)->update(['removed_at' => now()]);

        $this->expectException(ModelNotFoundException::class);
        app(ShowList::class)->handle($this->guest, $this->list);
    }
}
