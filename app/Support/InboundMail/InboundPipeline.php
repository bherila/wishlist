<?php

namespace App\Support\InboundMail;

use App\Models\InboundEmail;
use App\Models\ReplyToken;
use App\Support\InboundMail\Contracts\HeldReplyNotifier;
use App\Support\InboundMail\Contracts\ReplyHandler;
use App\Support\InboundMail\Contracts\ReplyParticipants;
use App\Support\Mail\Audience;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One inbound message, start to finish (wishlist spec, "Mail" → "Pipeline"):
 *
 *  1. dedupe on (source, source id) and on Message-ID, recording the message;
 *  2. drop auto-replies and bounces;
 *  3. resolve the reply token;
 *  4. check the sender against the token's recipient, else hold;
 *  5. extract the reply text;
 *  6. hand it to the ReplyHandler in the token's audience (`everyone` for an owner).
 *
 * Every outcome is recorded on the `inbound_emails` row, and the message is never
 * handed to the handler twice for one outcome. A row left in `processing` by a worker that
 * died is picked up again once it is STALE_PROCESSING_SECONDS old; the handler is idempotent
 * per Message-ID, so a reply posted just before the crash is not posted again.
 */
final class InboundPipeline
{
    /** A row still `processing` after this long belongs to a worker that died. */
    public const STALE_PROCESSING_SECONDS = 300;

    public function __construct(
        private readonly ReplyAddress $replyAddress,
        private readonly AutoReplyDetector $autoReplies,
        private readonly ReplyTextExtractor $extractor,
        private readonly SenderCheck $senderCheck,
        private readonly ReplyParticipants $participants,
        private readonly ReplyHandler $handler,
        private readonly HeldReplyNotifier $heldNotifier,
        private readonly int $maxRawBytes = 10 * 1024 * 1024,
    ) {}

    public function process(InboundMessage $message): InboundStatus
    {
        $tooLarge = strlen($message->raw) > $this->maxRawBytes;
        $unparseable = false;
        $messageId = $from = $subject = null;
        if (! $tooLarge) {
            try {
                $messageId = $message->messageId();
                $from = $message->fromAddress();
                $from = $from === null ? null : mb_substr($from, 0, 320);
                $subject = $message->subject();
            } catch (Throwable) {
                // Recorded and dropped below, so one malformed message cannot wedge the mailbox.
                $unparseable = true;
            }
        }
        $messageIdHash = $messageId === null ? null : hash('sha256', strtolower($messageId));

        $existing = $this->existing($message, $messageIdHash);
        if ($existing !== null) {
            $row = $this->resume($existing);
            if ($row === null) {
                return InboundStatus::Duplicate;
            }
            Log::notice('inbound-mail: resuming interrupted processing', ['inbound_email_id' => $row->id]);

            return $this->continue($row, $message, $tooLarge, $unparseable);
        }

        try {
            $row = InboundEmail::query()->create([
                'source' => $message->source,
                'source_id' => mb_substr($message->sourceId, 0, 191),
                'message_id_hash' => $messageIdHash,
                'message_id' => $messageId,
                'from_address' => $from,
                'subject' => $subject,
                'status' => InboundStatus::Processing,
                'raw_message' => $tooLarge ? null : InboundEmail::encodeRaw($message->raw),
                'received_at' => $message->receivedAt ?? now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return InboundStatus::Duplicate;
        }

        return $this->continue($row, $message, $tooLarge, $unparseable);
    }

    private function continue(InboundEmail $row, InboundMessage $message, bool $tooLarge, bool $unparseable): InboundStatus
    {
        if ($tooLarge) {
            return $this->finish($row, InboundStatus::DroppedTooLarge);
        }
        if ($unparseable) {
            return $this->finish($row, InboundStatus::Failed, 'unparseable');
        }

        try {
            return $this->run($row, $message);
        } catch (Throwable $e) {
            Log::warning('inbound-mail: processing failed', ['inbound_email_id' => $row->id, 'exception' => $e::class]);

            return $this->finish($row, InboundStatus::Failed, $e::class);
        }
    }

    /**
     * Post a held reply once its bound recipient confirms it. Returns the new status,
     * or the current one when the row is not a held reply that can still be posted.
     *
     * The row is claimed with one conditional UPDATE (held → processing) before anything
     * else, so of two confirmations racing, exactly one posts. A release whose worker died
     * after claiming (processing, already processed once, and stale) can be confirmed again.
     */
    public function releaseHeld(InboundEmail $row): InboundStatus
    {
        $claimed = InboundEmail::query()
            ->whereKey($row->id)
            ->whereNotNull('raw_message')
            ->where(fn ($query) => $query
                ->where('status', InboundStatus::Held->value)
                ->orWhere(fn ($q) => $q
                    ->where('status', InboundStatus::Processing->value)
                    ->whereNotNull('processed_at')
                    ->where('updated_at', '<=', $this->staleBefore())))
            ->update(['status' => InboundStatus::Processing->value, 'updated_at' => now()]);
        $row->refresh();
        $raw = $row->rawMessage();
        if ($claimed !== 1 || $raw === null) {
            return $row->status;
        }

        $token = $row->replyToken;
        if ($token === null || ! $token->isUsable()) {
            return $this->finish($row, InboundStatus::DroppedInvalidToken, 'token_unusable_at_release');
        }

        $message = new InboundMessage($row->source, $row->source_id, $raw, CarbonImmutable::parse($row->received_at));

        return $this->post($row, $message, $token);
    }

    private function run(InboundEmail $row, InboundMessage $message): InboundStatus
    {
        $automated = $this->autoReplies->reason($message);
        if ($automated !== null) {
            return $this->finish($row, InboundStatus::DroppedAutomated, $automated);
        }

        $recipients = $message->recipientAddresses();
        $token = $this->replyAddress->resolve($recipients);
        if ($token === null) {
            return $this->replyAddress->addressedToUs($recipients)
                ? $this->finish($row, InboundStatus::DroppedInvalidToken)
                : $this->finish($row, InboundStatus::DroppedNoToken);
        }

        $row->forceFill(['reply_token_id' => $token->id])->save();

        $verdict = $this->senderCheck->verdict($message, $token);
        if ($verdict === SenderVerdict::RecipientGone) {
            return $this->finish($row, InboundStatus::DroppedInvalidToken, $verdict->value);
        }
        if ($verdict !== SenderVerdict::Accept) {
            $status = $this->finish($row, InboundStatus::Held, $verdict->value);
            $bound = $this->senderCheck->boundAddress($token);
            if ($bound !== null) {
                $this->heldNotifier->notify($row, $token, $bound);
            }

            return $status;
        }

        return $this->post($row, $message, $token);
    }

    private function post(InboundEmail $row, InboundMessage $message, ReplyToken $token): InboundStatus
    {
        $body = $this->extractor->extract($message);
        if ($body === null) {
            return $this->finish($row, InboundStatus::DroppedEmpty);
        }

        $subject = new ReplySubject($token->subject_type, $token->subject_id);
        // A reply lands in the audience of the email it answers; an owner's always in `everyone`.
        $audience = $this->participants->isOwnerSide($subject, $token->recipient_user_id)
            ? Audience::Everyone
            : $token->audience;

        try {
            $this->handler->handle(new AcceptedReply(
                subject: $subject,
                authorUserId: $token->recipient_user_id,
                audience: $audience,
                body: $body,
                messageId: $row->message_id ?? 'inbound-'.$row->id,
                inboundEmailId: $row->id,
                receivedAt: CarbonImmutable::parse($row->received_at),
            ));
        } catch (Throwable $e) {
            Log::notice('inbound-mail: handler refused reply', ['inbound_email_id' => $row->id, 'exception' => $e::class]);

            return $this->finish($row, InboundStatus::Failed, $e::class);
        }

        $token->forceFill(['last_used_at' => now()])->save();

        return $this->finish($row, InboundStatus::Posted);
    }

    /** The row already recorded for this message (same source id, or same Message-ID), if any. */
    private function existing(InboundMessage $message, ?string $messageIdHash): ?InboundEmail
    {
        return InboundEmail::query()
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('source', $message->source)->where('source_id', mb_substr($message->sourceId, 0, 191)))
                ->when($messageIdHash !== null, fn ($q) => $q->orWhere('message_id_hash', $messageIdHash)))
            ->orderBy('id')
            ->first();
    }

    /**
     * Take over a row a dead worker left in `processing`: one conditional UPDATE, so only one
     * poll resumes it. Null when the row is finished, or another worker may still be on it.
     */
    private function resume(InboundEmail $row): ?InboundEmail
    {
        $claimed = InboundEmail::query()
            ->whereKey($row->id)
            ->where('status', InboundStatus::Processing->value)
            ->where('updated_at', '<=', $this->staleBefore())
            ->update(['updated_at' => now()]);

        return $claimed === 1 ? $row->refresh() : null;
    }

    private function staleBefore(): CarbonImmutable
    {
        return CarbonImmutable::now()->subSeconds(self::STALE_PROCESSING_SECONDS);
    }

    private function finish(InboundEmail $row, InboundStatus $status, ?string $reason = null): InboundStatus
    {
        $row->forceFill([
            'status' => $status,
            'status_reason' => $reason === null ? null : mb_substr($reason, 0, 255),
            'processed_at' => now(),
        ])->save();

        return $status;
    }
}
