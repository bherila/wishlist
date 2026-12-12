<?php

namespace App\Domain\Lists\Mail;

use App\Domain\Lists\Validation\ItemRules;
use App\Mail\Data\EarlierMessage;
use App\Mail\Data\ThreadMailRecipient;
use App\Mail\Data\ThreadMessageData;
use App\Mail\Recipients\Follower;
use App\Models\Item;
use App\Models\ItemMessage;
use App\Support\InboundMail\ReplyAddress;
use App\Support\Mail\Audience;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\URL;

/** Turns a posted message into ThreadMessageMail's plain data, and a follower into its recipient. */
final class ThreadMessages
{
    /** Earlier messages from the same lane shown under the new one. */
    public const EARLIER = 3;

    public function __construct(private readonly ReplyAddress $replyAddress) {}

    /**
     * Everything a guest recipient may see. For an owner-side recipient pass it through
     * ThreadMessageData::forOwnerSide() (ThreadMessageMail does so again).
     */
    public function data(ItemMessage $message): ThreadMessageData
    {
        $item = $message->item;
        $list = $item->list;
        $appName = (string) config('app.name', 'Wishlist');

        $earlier = ItemMessage::query()
            ->where('item_id', $item->id)
            ->where('audience', $message->audience->value)
            ->whereKeyNot($message->id)
            ->where('created_at', '<=', $message->created_at)
            ->with('author')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::EARLIER)
            ->get()
            ->map(fn (ItemMessage $m): EarlierMessage => new EarlierMessage($m->author->name ?? $appName, $m->body, Audience::from($m->audience->value)))
            ->all();

        $firstOwner = $list->owners()->whereNotNull('user_id')->with('user')->orderBy('id')->first();

        return new ThreadMessageData(
            subject: ListThreads::subject($item),
            audience: Audience::from($message->audience->value),
            messageId: $message->id,
            listTitle: $list->title,
            ownerName: $firstOwner->user->name ?? 'the owner',
            itemName: $item->name,
            authorName: $message->author->name ?? $appName,
            body: $message->body,
            postedAt: CarbonImmutable::parse($message->created_at),
            conversationUrl: $item->trashed() ? route('lists.show', $list->id) : route('lists.items.show', [$list->id, $item->id]),
            settingsUrl: route('settings.notifications'),
            itemDetail: self::itemDetail($item),
            guestOnlyDetail: self::claimSummary($item),
            earlier: array_values($earlier),
        );
    }

    /**
     * The follower's own Reply-To (none when no reply domain is configured, or the item is
     * deleted) and one-click unsubscribe link.
     */
    public function recipient(Follower $follower, Item $item, Audience $audience): ThreadMailRecipient
    {
        $replyTo = null;
        if (ReplyAddress::domain() !== null && ! $item->trashed()) {
            // An owner's reply always lands in `everyone`, so that is the only lane they hold.
            $lane = $follower->ownerSide ? Audience::Everyone : $audience;
            $replyTo = $this->replyAddress->issue(ListThreads::subject($item), $follower->userId, $lane)->address;
        }

        return ThreadMailRecipient::fromFollower(
            $follower,
            $replyTo,
            url(URL::signedRoute('mail.unsubscribe.show', ['item' => $item->id, 'user' => $follower->userId], absolute: false)),
        );
    }

    /** e.g. "Size: M · Colour: navy · about $45 · 2 other options". */
    private static function itemDetail(Item $item): ?string
    {
        $parts = array_map(
            fn (array $spec): string => $spec['name'].': '.$spec['value'].($spec['flexible'] ? ' (or similar)' : ''),
            ItemRules::present($item->specs),
        );
        $parts[] = self::priceLabel($item);
        $options = count($item->options ?? []);
        $parts[] = $options === 0 ? null : ($options === 1 ? '1 other option' : $options.' other options');
        $detail = implode(' · ', array_filter($parts, fn (?string $part): bool => $part !== null));

        return $detail === '' ? null : $detail;
    }

    /** e.g. "about $45". */
    private static function priceLabel(Item $item): ?string
    {
        if ($item->amount_paid_cents !== null) {
            return 'Already purchased by the owner for '.number_format($item->amount_paid_cents / 100, 2).' '.$item->currency.' each';
        }
        if ($item->price_estimate_cents === null) {
            return null;
        }
        $amount = $item->price_estimate_cents / 100;
        $formatted = number_format($amount, $item->price_estimate_cents % 100 === 0 ? 0 : 2);

        return 'about '.($item->currency === 'USD' ? '$'.$formatted : $formatted.' '.$item->currency);
    }

    /** Who is getting it: guest-only, never given to an owner-side recipient. */
    private static function claimSummary(Item $item): ?string
    {
        $claims = $item->claims()->with('user')->orderBy('id')->get();
        if ($claims->isEmpty()) {
            return null;
        }
        if ($item->quantity === 1) {
            return $claims->firstOrFail()->user->name.' is getting this';
        }

        return $claims->sum('quantity').' of '.$item->quantity.' claimed';
    }
}
