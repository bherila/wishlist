<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Domain\Lists\Actions\InviteMembers;
use App\Domain\Lists\Actions\ListMembers;
use App\Domain\Lists\Actions\RemoveMember;
use App\Domain\Lists\Actions\ResendInvitation;
use App\Domain\Lists\Actions\SuggestInvitees;
use App\Domain\Lists\ListViewer;
use App\Models\User;
use App\Models\WishList;
use App\Support\ProviderAdministration;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** members.list, members.invite, members.resend, members.remove, invites.suggest. */
final class MemberHandler extends Handler
{
    public const int MAX_EMAILS = 20;

    /** The input of members.invite and admin.members.invite. */
    public const array INVITE_RULES = [
        'emails' => ['required', 'array', 'min:1', 'max:'.self::MAX_EMAILS],
        'emails.*' => ['required', 'string', 'max:254'],
        'note' => ['nullable', 'string', 'max:1000'],
    ];

    /** members.invite's 403 to an administrator who is not on the list. */
    public const string ADMINISTRATOR_OFF_LIST = 'You are not an owner of this list. As an administrator, invite people for its owner with admin.members.invite (MCP tool admin_members_invite).';

    public function index(Request $request, ListMembers $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->list($request)));
    }

    /**
     * Each address is reported ({@see InviteMembers}). Any status but 201 means nobody was
     * invited: 422 when every address failed.
     */
    public function store(Request $request, InviteMembers $action): JsonResponse
    {
        $input = Validator::make($request->all(), self::INVITE_RULES)->validate();
        $actor = $this->actor($request);
        $list = $this->list($request);
        $this->refuseAdministratorOffList($actor, $list);

        $result = $action->handle($actor, $list, $input['emails'], $input['note'] ?? null);

        return $this->data($result, $result['members'] === [] ? 422 : 201);
    }

    public function resend(Request $request, ResendInvitation $action): JsonResponse
    {
        $list = $this->list($request);

        return $this->data($action->handle($this->actor($request), $this->member($request, $list)));
    }

    public function destroy(Request $request, RemoveMember $action): JsonResponse
    {
        $list = $this->list($request);
        $action->handle($this->actor($request), $this->member($request, $list));

        return $this->data(null);
    }

    public function suggest(Request $request, SuggestInvitees $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->list($request), ['query' => $request->query('q')]));
    }

    /**
     * A list someone is not on is a 404, so a stranger never learns it exists (ListViewer).
     * An administrator already can (admin.lists.list), so for them the refusal is a 403 that
     * says what to use instead. The provider is asked only on this refusal path.
     */
    private function refuseAdministratorOffList(User $actor, WishList $list): void
    {
        if (! ListViewer::for($actor, $list)->isMember() && app(ProviderAdministration::class)->allows($actor)) {
            throw new AuthorizationException(self::ADMINISTRATOR_OFF_LIST);
        }
    }
}
