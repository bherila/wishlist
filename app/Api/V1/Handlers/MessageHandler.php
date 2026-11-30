<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Domain\Lists\Actions\ListMessages;
use App\Domain\Lists\Actions\PostMessage;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MessageSource;
use App\Domain\Lists\Projections\Projections;
use App\Models\ItemFollower;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** messages.list, messages.post. */
final class MessageHandler extends Handler
{
    /**
     * The conversation page: the projected item and the newest page of messages the
     * viewer may read (ListMessages; `before` pages back), with the viewer's own mute switch. An owner's thread carries no
     * follower data at all, so nothing in it can count guests.
     */
    public function index(Request $request, ListMessages $action): JsonResponse
    {
        $actor = $this->actor($request);
        $item = $this->item($request);
        $page = $action->handle($actor, $item, array_filter(['before' => $request->query('before')], static fn (mixed $value): bool => $value !== null));
        $viewer = ListViewer::forItem($actor, $item);
        $projection = Projections::for($viewer);
        $card = $projection->card();
        $muted = ItemFollower::query()->where('item_id', $item->id)->where('user_id', $actor->id)->whereNotNull('muted_at')->exists();

        $thread = [
            'role' => $viewer->role->value,
            'list' => ['id' => $card['id'], 'title' => $card['title'], 'owners' => $card['owners']],
            'item' => $projection->item($item),
            'messages' => $page['messages'],
            'next_cursor' => $page['next_cursor'],
            'muted' => $muted,
        ];
        if ($viewer->isGuest()) {
            $thread['following'] = ItemFollower::query()->where('item_id', $item->id)->where('user_id', $actor->id)->whereNull('muted_at')->exists();
        }

        return $this->data($thread);
    }

    public function store(Request $request, PostMessage $action): JsonResponse
    {
        $source = $request->attributes->get('wishlist_api_principal')?->via === 'session' ? MessageSource::Web : MessageSource::Api;

        return $this->data($action->handle($this->actor($request), $this->item($request), $this->input($request), $source), 201);
    }
}
