<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Domain\Lists\Actions\CreateItem;
use App\Domain\Lists\Actions\CreateList;
use App\Domain\Lists\Actions\DeleteItem;
use App\Domain\Lists\Actions\InviteMembers;
use App\Domain\Lists\Actions\ReorderItems;
use App\Domain\Lists\Actions\ShowList;
use App\Domain\Lists\Actions\UpdateItem;
use App\Domain\Lists\Actions\UpdateList;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\OwnerProjection;
use App\Domain\Lists\Projections\Projections;
use App\Http\Requests\AdminUserSearchRequest;
use App\Models\ListEvent;
use App\Models\User;
use App\Models\WishList;
use App\Support\ProviderAdministration;
use BWH\Auth\OAuth\Session\ProviderIdentityStatusClient;
use BWH\Auth\OAuth\Session\ProviderStatusUnavailable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * A deliberately narrow delegation: setup and inviting people, always as an actual owner
 * of the named list. No claims, guest conversations, arbitrary impersonation or role grants.
 * The MCP/REST registry gate checks current provider authority and the token's scopes.
 */
final class AdminSetupHandler extends Handler
{
    public function users(AdminUserSearchRequest $request): JsonResponse
    {
        $this->requireAdmin($request);
        $q = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $request->validated('q'));

        return $this->data(User::query()->whereNull('disabled_at')->whereNotNull('oauth_subject')
            ->where('oauth_provider', config('bherila-auth.oauth_client.provider'))
            ->where(fn ($query) => $query->where('name', 'like', '%'.$q.'%')->orWhere('email', 'like', '%'.$q.'%'))
            ->orderBy('id')->limit(25)->get(['id', 'name', 'email'])->toArray());
    }

    public function lists(Request $request): JsonResponse
    {
        $owner = $this->owner($request);
        $lists = WishList::query()->whereHas('owners', fn ($query) => $query->where('user_id', $owner->id))
            ->orderByDesc('created_at')->limit(500)->get();
        OwnerProjection::preloadCards($lists);
        $viewers = ListViewer::forMany($owner, $lists);

        return $this->data($lists->map(fn (WishList $list): array => Projections::for($viewers[$list->id]->mustOwn())->card())->all());
    }

    public function show(Request $request, ShowList $action): JsonResponse
    {
        $owner = $this->owner($request);
        $list = $this->list($request);
        ListViewer::for($owner, $list)->mustOwn();

        return $this->data($action->handle($owner, $list));
    }

    public function create(Request $request, CreateList $action): JsonResponse
    {
        $owner = $this->owner($request);
        $result = DB::transaction(function () use ($request, $owner, $action): array {
            $result = $action->handle($owner, $this->input($request));
            $this->audit($request, $owner, (string) $result['id'], 'lists.create');

            return $result;
        });

        return $this->data($result, 201);
    }

    public function update(Request $request, UpdateList $action): JsonResponse
    {
        $owner = $this->owner($request);
        $list = $this->list($request);

        return $this->write($request, $owner, $list->id, 'lists.update', fn (): array => $action->handle($owner, $list, $this->input($request)));
    }

    public function addItem(Request $request, CreateItem $action): JsonResponse
    {
        $owner = $this->owner($request);
        $list = $this->list($request);

        return $this->write($request, $owner, $list->id, 'items.create', fn (): array => $action->handle($owner, $list, $this->input($request)), 201);
    }

    public function updateItem(Request $request, UpdateItem $action): JsonResponse
    {
        $owner = $this->owner($request);
        $item = $this->item($request);

        return $this->write($request, $owner, $item->list_id, 'items.update', fn (): array => $action->handle($owner, $item, $this->input($request)));
    }

    public function deleteItem(Request $request, DeleteItem $action): JsonResponse
    {
        $owner = $this->owner($request);
        $item = $this->item($request);

        return $this->write($request, $owner, $item->list_id, 'items.delete', function () use ($owner, $item, $action): null {
            $action->handle($owner, $item);

            return null;
        });
    }

    public function reorder(Request $request, ReorderItems $action): JsonResponse
    {
        $owner = $this->owner($request);
        $list = $this->list($request);

        return $this->write($request, $owner, $list->id, 'items.reorder', function () use ($request, $owner, $list, $action): null {
            $action->handle($owner, $list, $this->input($request));

            return null;
        });
    }

    /**
     * members.invite for the selected owner: they are the inviter, so the email, the
     * provider sign-up, the daily invitation limits and the list's event history are theirs.
     * Audited to the administrator once per call that invited anyone, in the same transaction.
     */
    public function invite(Request $request, InviteMembers $action): JsonResponse
    {
        $owner = $this->owner($request);
        $list = $this->list($request);
        $input = Validator::make($this->input($request), MemberHandler::INVITE_RULES)->validate();
        ListViewer::for($owner, $list)->mustOwn();

        // One transaction, like every admin write: an audit failure rolls the invitations back,
        // and InvitationRequested (dispatched after commit) never sends them.
        $result = DB::transaction(function () use ($request, $owner, $list, $input, $action): array {
            $result = $action->handle($owner, $list, $input['emails'], $input['note'] ?? null);
            if ($result['members'] !== []) {
                $this->audit($request, $owner, $list->id, 'members.invite');
            }

            return $result;
        });

        return $this->data($result, $result['members'] === [] ? 422 : 201);
    }

    private function requireAdmin(Request $request): void
    {
        abort_unless(app(ProviderAdministration::class)->allows($this->actor($request)), 403);
    }

    private function owner(Request $request): User
    {
        $this->requireAdmin($request);
        $id = $request->route('user');
        abort_unless(is_string($id) && preg_match('/^[1-9][0-9]{0,18}$/D', $id) === 1, 404);

        $owner = User::query()->whereNull('disabled_at')->whereNotNull('oauth_subject')
            ->where('oauth_subject', '<>', '')
            ->where('oauth_provider', config('bherila-auth.oauth_client.provider'))->whereKey($id)->firstOrFail();
        $subject = $owner->oauth_subject;
        abort_unless(is_string($subject) && $subject !== '', 404);
        try {
            abort_if(app(ProviderIdentityStatusClient::class)->status($subject) === null, 404);
        } catch (ProviderStatusUnavailable) {
            abort(503, 'The selected owner’s current provider access could not be verified.');
        }

        return $owner;
    }

    private function write(Request $request, User $owner, string $listId, string $operation, Closure $action, int $status = 200): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $owner, $listId, $operation, $action): mixed {
            $result = $action();
            $this->audit($request, $owner, $listId, $operation);

            return $result;
        });

        return $this->data($result, $status);
    }

    private function audit(Request $request, User $owner, string $listId, string $operation): void
    {
        ListEvent::record(ListEventType::AdminSetup, $listId, $this->actor($request), data: ['operation' => $operation, 'owner_id' => $owner->id]);
    }
}
