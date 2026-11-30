<?php

namespace App\Http\Controllers;

use App\Domain\Lists\Actions\SetItemMuted;
use App\Models\Item;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Response;

/**
 * "Stop emails for this item": the per-recipient List-Unsubscribe link in thread mail (RFC 8058).
 * Signed, with no session. A mail client's one-click POST carries no CSRF token, so the POST is
 * exempt from it; the signature is the credential, and all it can do is mute one item for one
 * person. GET (a person clicking the link in the email, or a scanner) only shows a button.
 */
final class MailUnsubscribeController extends Controller
{
    public function show(string $item, string $user): Response
    {
        return $this->page('confirm', $this->item($item));
    }

    public function store(string $item, string $user, SetItemMuted $mute): Response
    {
        $subject = $this->item($item);
        $person = User::query()->find((int) $user);
        if ($subject !== null && $person !== null) {
            try {
                $mute->handle($person, $subject, true);
            } catch (ModelNotFoundException|AuthorizationException) {
                // No longer on the list: nothing will be sent anyway.
            }
        }

        return $this->page('done', $subject);
    }

    private function item(string $id): ?Item
    {
        return Item::withTrashed()->find($id);
    }

    /** @param  'confirm'|'done'  $state */
    private function page(string $state, ?Item $item): Response
    {
        return response()->view('mail-links.unsubscribe', ['state' => $state, 'itemName' => $item?->name])
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
