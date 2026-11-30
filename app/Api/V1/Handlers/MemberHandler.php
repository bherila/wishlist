<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Domain\Lists\Actions\InviteMember;
use App\Domain\Lists\Actions\ListMembers;
use App\Domain\Lists\Actions\RemoveMember;
use App\Domain\Lists\Actions\ResendInvitation;
use App\Domain\Lists\Actions\SuggestInvitees;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** members.list, members.invite, members.resend, members.remove, invites.suggest. */
final class MemberHandler extends Handler
{
    public const int MAX_EMAILS = 20;

    public function index(Request $request, ListMembers $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->list($request)));
    }

    /**
     * InviteMember takes one address; the operation takes several and reports each. An
     * address the Action refuses (already a member, invalid) is listed under `failed` and
     * the rest still go out. The rate limit stops the whole call.
     */
    public function store(Request $request, InviteMember $action): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'emails' => ['required', 'array', 'min:1', 'max:'.self::MAX_EMAILS],
            'emails.*' => ['required', 'string', 'max:254'],
            'note' => ['nullable', 'string', 'max:1000'],
        ])->validate();

        $actor = $this->actor($request);
        $list = $this->list($request);
        $members = [];
        $failed = [];
        foreach (array_values(array_unique($input['emails'])) as $email) {
            try {
                $members[] = $action->handle($actor, $list, ['email' => $email, 'note' => $input['note'] ?? null]);
            } catch (ValidationException $exception) {
                $failed[] = ['email' => $email, 'message' => (string) collect($exception->errors())->flatten()->first()];
            }
        }

        return $this->data(['members' => $members, 'failed' => $failed], $members === [] ? 422 : 201);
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
