<?php

namespace App\Http\Requests\InboundMail;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The shape of a Brevo inbound-parsing webhook (developers.brevo.com/docs/inbound-parse-webhooks):
 * `{"items": [{Uuid, MessageId, InReplyTo, From, To, Cc, ReplyTo, Recipients, SentAtDate,
 * Subject, RawTextBody, RawHtmlBody, ExtractedMarkdownMessage, Headers, ...}]}`.
 *
 * Authentication happened in VerifyBrevoInboundToken, before the body was read. These rules
 * bound sizes and types; fields that may legitimately be missing on one message are
 * nullable and objects are bounded by size rather than by a key list, so one odd item or
 * a field Brevo adds later does not refuse a batch (Brevo would discard all of it).
 * `Recipients` may hold Mailbox objects or plain strings and `Headers` values may be a
 * string or a list, so BrevoInboundItem checks their entries' types itself.
 */
final class BrevoInboundRequest extends FormRequest
{
    public const MAX_ITEMS = 50;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*' => ['required', 'array', 'max:100'],
            'items.*.Uuid' => ['nullable', 'array', 'max:100'],
            'items.*.Uuid.*' => ['nullable', 'string', 'max:100'],
            'items.*.MessageId' => ['nullable', 'string', 'max:998'],
            'items.*.InReplyTo' => ['nullable', 'string', 'max:998'],
            'items.*.From' => ['nullable', 'array', 'max:20'],
            'items.*.From.Address' => ['nullable', 'string', 'max:320'],
            'items.*.From.Name' => ['nullable', 'string', 'max:1000'],
            'items.*.ReplyTo' => ['nullable', 'array', 'max:20'],
            'items.*.ReplyTo.Address' => ['nullable', 'string', 'max:320'],
            'items.*.ReplyTo.Name' => ['nullable', 'string', 'max:1000'],
            'items.*.To' => ['nullable', 'array', 'max:100'],
            'items.*.To.*' => ['nullable', 'array', 'max:20'],
            'items.*.To.*.Address' => ['nullable', 'string', 'max:320'],
            'items.*.To.*.Name' => ['nullable', 'string', 'max:1000'],
            'items.*.Cc' => ['nullable', 'array', 'max:100'],
            'items.*.Cc.*' => ['nullable', 'array', 'max:20'],
            'items.*.Cc.*.Address' => ['nullable', 'string', 'max:320'],
            'items.*.Cc.*.Name' => ['nullable', 'string', 'max:1000'],
            'items.*.Recipients' => ['nullable', 'array', 'max:100'],
            'items.*.SentAtDate' => ['nullable', 'string', 'max:200'],
            'items.*.Subject' => ['nullable', 'string', 'max:2000'],
            'items.*.RawTextBody' => ['nullable', 'string'],
            'items.*.RawHtmlBody' => ['nullable', 'string'],
            'items.*.ExtractedMarkdownMessage' => ['nullable', 'string'],
            'items.*.Headers' => ['nullable', 'array', 'max:500'],
        ];
    }
}
