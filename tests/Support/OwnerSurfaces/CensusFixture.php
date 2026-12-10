<?php

namespace Tests\Support\OwnerSurfaces;

use App\Domain\Lists\Actions\AddAlreadyHave;
use App\Domain\Lists\Actions\ClaimItem;
use App\Domain\Lists\Actions\PostMessage;
use App\Domain\Lists\Actions\UpdateItem;
use App\Domain\Lists\GiftMatches;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MatchSource;
use App\Domain\Lists\MemberRole;
use App\Domain\Lists\MessageAudience;
use App\Models\AlreadyHave;
use App\Models\Gift;
use App\Models\GiftMatch;
use App\Models\Item;
use App\Models\ItemMessage;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Database\Eloquent\Model;

/**
 * A list seeded with sentinels the owners must never see: claims (one of them the last unit,
 * one partial, one item over-claimed after the owner lowered its quantity), a `guests`-audience
 * message, and the system notices claimers get when the owner edits a claimed item. Also owner-visible canaries, so a probe that returns nothing is caught.
 */
final class CensusFixture
{
    public const GUESTS_SENTINEL = 'SENTINEL-GUESTS-LANE-7f3a';

    public const GIFT_SENTINEL = 'SENTINEL-OTHER-GIFT-9c2e';

    public const CANARY_ITEM = 'Census Teapot';

    public const CANARY_QUESTION = 'CANARY-EVERYONE-QUESTION';

    public const CANARY_ANSWER = 'CANARY-OWNER-ANSWER';

    /**
     * Case-insensitive patterns that must not appear anywhere in what an owner can obtain.
     *
     * @var list<string>
     */
    public const FORBIDDEN_PATTERNS = [
        '/'.self::GUESTS_SENTINEL.'/i',
        '/'.self::GIFT_SENTINEL.'/i',
        '/"gifts"/',          // the other-gifts key
        '/gift_match/i',      // gift_matches, gift_match_proposed
        '/claim/i',            // claims, claimed_quantity, "after you claimed it"
        '/availab/i',          // available_quantity, "3 of 6 still available"
        '/still needed/i',
        '/getting this/i',
        '/follow/i',           // followers / following
        '/list_events|audit/i',
        '/"guests"/',          // a guests audience label or a guests count key
    ];

    public User $owner;

    public User $coOwner;

    public User $guest;

    public User $otherGuest;

    public User $outsider;

    public WishList $list;

    public Item $claimedItem;

    public Item $partialItem;

    public Item $plainItem;

    /** Claimed 3 times over before the owner lowered its quantity to 1. */
    public Item $overClaimedItem;

    public ListMember $pendingMember;

    public ListMember $guestMember;

    public ItemMessage $guestsMessage;

    /** Gwen's other gift, not on the list. */
    public Gift $gift;

    /** A pending match: the plain vase may be Gwen's other gift. */
    public GiftMatch $match;

    /** Something the owners already have. */
    public AlreadyHave $alreadyHave;

    public static function seed(): self
    {
        $f = new self;
        $f->owner = User::factory()->create(['name' => 'Olive Owner', 'email' => 'olive@example.test']);
        $f->coOwner = User::factory()->create(['name' => 'Oscar Owner', 'email' => 'oscar@example.test']);
        $f->guest = User::factory()->create(['name' => 'Gwen Guest', 'email' => 'gwen@example.test']);
        $f->otherGuest = User::factory()->create(['name' => 'Gary Guest', 'email' => 'gary@example.test']);
        $f->outsider = User::factory()->create(['name' => 'Nora Nobody', 'email' => 'nora@example.test']);
        foreach ([$f->owner, $f->coOwner, $f->guest, $f->otherGuest] as $i => $user) {
            $user->forceFill(['oauth_provider' => 'example-id', 'oauth_subject' => 'census-'.$i])->save();
        }

        $f->list = WishList::factory()->ownedBy($f->owner)->create(['title' => 'Census list', 'occasion' => 'wedding']);
        ListMember::factory()->forUser($f->coOwner)->owner()->create(['list_id' => $f->list->id]);
        $f->guestMember = ListMember::factory()->forUser($f->guest)->guest()->create(['list_id' => $f->list->id]);
        ListMember::factory()->forUser($f->otherGuest)->guest()->create(['list_id' => $f->list->id]);
        $f->pendingMember = ListMember::factory()->create(['list_id' => $f->list->id, 'email' => 'pending@example.test']);

        $f->claimedItem = Item::factory()->create(['list_id' => $f->list->id, 'name' => self::CANARY_ITEM, 'quantity' => 1, 'position' => 1, 'url' => 'https://shop.example.test/teapot', 'notes' => null]);
        $f->partialItem = Item::factory()->create(['list_id' => $f->list->id, 'name' => 'Place setting', 'quantity' => 8, 'position' => 2, 'url' => 'https://shop.example.test/setting', 'notes' => null]);
        $f->plainItem = Item::factory()->create(['list_id' => $f->list->id, 'name' => 'Plain vase', 'quantity' => 1, 'position' => 3, 'url' => null, 'notes' => null]);
        $f->overClaimedItem = Item::factory()->create(['list_id' => $f->list->id, 'name' => 'Mug set', 'quantity' => 3, 'position' => 4, 'url' => null, 'notes' => null]);

        app(ClaimItem::class)->handle($f->guest, $f->claimedItem, 1);
        app(ClaimItem::class)->handle($f->otherGuest, $f->partialItem, 3);
        app(ClaimItem::class)->handle($f->guest, $f->overClaimedItem, 2);
        app(ClaimItem::class)->handle($f->otherGuest, $f->overClaimedItem, 1);
        app(PostMessage::class)->handle($f->guest, $f->claimedItem, ['body' => self::GUESTS_SENTINEL.' I bought it']);
        app(PostMessage::class)->handle($f->otherGuest, $f->claimedItem, ['body' => self::CANARY_QUESTION, 'audience' => 'everyone']);
        app(PostMessage::class)->handle($f->owner, $f->claimedItem, ['body' => self::CANARY_ANSWER]);
        // The owner edits a claimed item: claimers get a guests-lane system notice.
        app(UpdateItem::class)->handle($f->owner, $f->claimedItem, ['notes' => 'Blue, please']);
        // The owner lowers a quantity below what is claimed: the item stays over-claimed.
        app(UpdateItem::class)->handle($f->owner, $f->overClaimedItem, ['quantity' => 1]);

        $f->gift = Gift::query()->create(['list_id' => $f->list->id, 'user_id' => $f->guest->id, 'name' => self::GIFT_SENTINEL.' scarf', 'notes' => 'Blue']);
        $f->match = GiftMatches::propose($f->gift, $f->plainItem, MatchSource::Check, self::GIFT_SENTINEL.' looks like the vase', null);

        $f->alreadyHave = AlreadyHave::query()->findOrFail((string) app(AddAlreadyHave::class)->handle($f->owner, $f->list, ['name' => 'Census stand mixer'])['id']);

        $f->guestsMessage = ItemMessage::query()->where('audience', MessageAudience::Guests->value)->whereNotNull('author_id')->sole();

        return $f->fresh();
    }

    /** Reload every model, after a probe's changes were rolled back. */
    public function fresh(): self
    {
        $this->owner = User::query()->findOrFail($this->owner->id);
        $this->coOwner = User::query()->findOrFail($this->coOwner->id);
        $this->guest = User::query()->findOrFail($this->guest->id);
        $this->otherGuest = User::query()->findOrFail($this->otherGuest->id);
        $this->outsider = User::query()->findOrFail($this->outsider->id);
        $this->list = WishList::query()->findOrFail($this->list->id);
        $this->claimedItem = Item::query()->findOrFail($this->claimedItem->id);
        $this->partialItem = Item::query()->findOrFail($this->partialItem->id);
        $this->plainItem = Item::query()->findOrFail($this->plainItem->id);
        $this->overClaimedItem = Item::query()->findOrFail($this->overClaimedItem->id);
        $this->pendingMember = ListMember::query()->findOrFail($this->pendingMember->id);
        $this->guestMember = ListMember::query()->findOrFail($this->guestMember->id);
        $this->guestsMessage = ItemMessage::query()->findOrFail($this->guestsMessage->id);
        $this->gift = Gift::query()->findOrFail($this->gift->id);
        $this->match = GiftMatch::query()->findOrFail($this->match->id);
        $this->alreadyHave = AlreadyHave::query()->findOrFail($this->alreadyHave->id);

        return $this;
    }

    public function ownerViewer(): ListViewer
    {
        $viewer = ListViewer::for($this->owner, $this->list);
        assert($viewer->role->value === MemberRole::Owner->value);

        return $viewer;
    }
}
