<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Domain\Lists\Actions\InviteMembers;
use App\Domain\Lists\Actions\ListMembers;
use App\Domain\Lists\Actions\RemoveMember;
use App\Domain\Lists\Actions\ResendInvitation;
use App\Domain\Lists\Actions\SuggestInvitees;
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
}
