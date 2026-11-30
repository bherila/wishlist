<?php

namespace App\Http\Controllers;

use App\Domain\Lists\Mail\ListThreads;
use App\Models\InboundEmail;
use App\Support\InboundMail\InboundMessage;
use App\Support\InboundMail\InboundPipeline;
use App\Support\InboundMail\InboundStatus;
use App\Support\InboundMail\ReplySubject;
use App\Support\InboundMail\ReplyTextExtractor;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;

/**
 * The confirm link a held reply's bound recipient gets (EmailHeldReplyNotifier). Signed and
 * expiring; no session needed, because the link was sent to the bound address only.
 *
 * GET shows the reply and a button and changes nothing, so a mail scanner that follows links
 * cannot post it. POST (with the page's CSRF token) releases it through
 * InboundPipeline::releaseHeld(), which claims the row atomically and posts at most once.
 */
final class HeldReplyController extends Controller
{
    public function show(string $inboundEmail, ReplyTextExtractor $extractor): Response
    {
        $inboundEmail = $this->held($inboundEmail);
        $raw = $inboundEmail->rawMessage();
        if ($inboundEmail->status !== InboundStatus::Held || $raw === null) {
            return $this->page($inboundEmail, $inboundEmail->status === InboundStatus::Posted ? 'posted' : 'closed');
        }

        $body = $extractor->extract(new InboundMessage($inboundEmail->source, $inboundEmail->source_id, $raw, CarbonImmutable::parse($inboundEmail->received_at)));

        return $this->page($inboundEmail, $body === null ? 'closed' : 'review', $body);
    }

    public function confirm(string $inboundEmail, InboundPipeline $pipeline): Response
    {
        $inboundEmail = $this->held($inboundEmail);
        $status = $pipeline->releaseHeld($inboundEmail);

        return $this->page($inboundEmail, $status === InboundStatus::Posted ? 'posted' : 'closed');
    }

    /** Looked up here, after the signature check, so an unsigned request cannot probe which ids exist. */
    private function held(string $id): InboundEmail
    {
        return InboundEmail::query()->findOrFail((int) $id);
    }

    /** @param  'review'|'posted'|'closed'  $state */
    private function page(InboundEmail $row, string $state, ?string $body = null): Response
    {
        $token = $row->replyToken;
        $item = $token === null ? null : ListThreads::item(new ReplySubject($token->subject_type, $token->subject_id));

        return response()->view('mail-links.held-reply', [
            'state' => $state,
            'body' => $body,
            'itemName' => $item?->name,
            'listTitle' => $item?->list->title,
            'conversationUrl' => $item !== null && ! $item->trashed() ? route('lists.items.show', [$item->list_id, $item->id]) : null,
        ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
