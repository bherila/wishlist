<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Domain\Lists\Actions\ClaimItem;
use App\Domain\Lists\Actions\MarkClaimDone;
use App\Domain\Lists\Actions\ReleaseClaim;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** claims.claim, claims.update, claims.release (guests only; ListViewer refuses an owner with 403). */
final class ClaimHandler extends Handler
{
    public function claim(Request $request, ClaimItem $action): JsonResponse
    {
        $quantity = $request->input('quantity', 1);
        if (! is_int($quantity) && ! (is_string($quantity) && ctype_digit($quantity))) {
            throw ValidationException::withMessages(['quantity' => 'The quantity must be a whole number.']);
        }

        return $this->data($action->handle($this->actor($request), $this->item($request), (int) $quantity));
    }

    public function update(Request $request, MarkClaimDone $action): JsonResponse
    {
        $done = $request->input('done');
        $reimbursed = $request->input('reimbursed');
        if ((! is_bool($done) && ($done !== null || ! is_bool($reimbursed))) || ($reimbursed !== null && ! is_bool($reimbursed))) {
            throw ValidationException::withMessages(['done' => 'Say whether it is done: true or false.']);
        }

        return $this->data($action->handle($this->actor($request), $this->item($request), $done, $reimbursed));
    }

    public function release(Request $request, ReleaseClaim $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->item($request)));
    }
}
