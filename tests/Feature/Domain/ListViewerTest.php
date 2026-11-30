<?php

namespace Tests\Feature\Domain;

use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\ViewerRole;
use App\Models\Item;
use App\Models\ListMember;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class ListViewerTest extends DomainTestCase
{
    public function test_roles(): void
    {
        $this->assertSame(ViewerRole::Owner, ListViewer::for($this->owner, $this->list)->role);
        $this->assertSame(ViewerRole::Guest, ListViewer::for($this->guest, $this->list)->role);
        $this->assertSame(ViewerRole::None, ListViewer::for($this->stranger, $this->list)->role);
        $this->assertSame([MessageAudience::Everyone], ListViewer::for($this->owner, $this->list)->readableAudiences());
        $this->assertSame([], ListViewer::for($this->stranger, $this->list)->readableAudiences());
    }

    public function test_a_pending_or_removed_row_is_not_membership(): void
    {
        $pendingUser = User::factory()->create(['email' => 'pending@example.test']);
        ListMember::factory()->create(['list_id' => $this->list->id, 'email' => 'pending@example.test']);
        ListMember::query()->where('user_id', $this->guest->id)->update(['removed_at' => now()]);

        $this->assertSame(ViewerRole::None, ListViewer::for($pendingUser, $this->list)->role);
        $this->assertSame(ViewerRole::None, ListViewer::for($this->guest, $this->list)->role);
    }

    public function test_an_owner_row_wins_over_a_guest_row(): void
    {
        ListMember::factory()->create(['list_id' => $this->list->id, 'user_id' => $this->owner->id, 'email' => 'alias@example.test']);

        $this->assertSame(ViewerRole::Owner, ListViewer::for($this->owner, $this->list)->role);
    }

    public function test_a_deleted_item_is_not_found(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id]);
        $item->delete();

        $this->expectException(ModelNotFoundException::class);
        ListViewer::forItem($this->guest, $item);
    }
}
