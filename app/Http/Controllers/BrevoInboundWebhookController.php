<?php

namespace App\Http\Controllers;

use App\Http\Requests\InboundMail\BrevoInboundRequest;
use App\Support\InboundMail\InboundPipeline;
use App\Support\InboundMail\Sources\BrevoInboundSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * POST /api/inbound-mail/brevo: replies to thread email, pushed by Brevo's inbound parsing
 * (docs/MAIL.md, "Brevo inbound parsing"). VerifyBrevoInboundToken has authenticated the
 * request before this runs.
 *
 * Each item addressed to one of our reply addresses goes through the same pipeline as a
 * polled message, synchronously, so the answer tells Brevo whether to retry. Anything else
 * (another application's inbound mail on the same Brevo account) is ignored unrecorded.
 *
 * Brevo retries only on 429 or no answer, and discards a webhook on any other 4xx or a 5xx
 * (developers.brevo.com/docs/retry-mechanism). So a recorded outcome, a duplicate included,
 * answers 200; a failure before the pipeline could record the message (the database is
 * unavailable) answers 429, and Brevo sends the whole request again 10 minutes, 1, 2 and
 * 8 hours later. Items already recorded are then duplicates, and a row a failed attempt
 * left `processing` is resumed once stale (InboundPipeline::STALE_PROCESSING_SECONDS).
 */
final class BrevoInboundWebhookController extends Controller
{
    public function __invoke(BrevoInboundRequest $request, BrevoInboundSource $source, InboundPipeline $pipeline): JsonResponse
    {
        /** @var list<mixed> $items */
        $items = (array) $request->input('items', []);
        $counts = [];
        $ignored = 0;
        $failed = 0;

        foreach ($items as $item) {
            $message = is_array($item) ? $source->message($item) : null;
            if ($message === null) {
                $ignored++;

                continue;
            }

            try {
                $status = $pipeline->process($message);
            } catch (Throwable $e) {
                report($e);
                $failed++;

                continue;
            }
            $counts[$status->value] = ($counts[$status->value] ?? 0) + 1;
        }

        ksort($counts);
        $summary = ['statuses' => (object) $counts, 'ignored' => $ignored, 'failed' => $failed];
        if ($failed > 0) {
            Log::warning('inbound-mail: brevo delivery failed; asking Brevo to retry', ['failed' => $failed]);

            return response()->json($summary, 429, ['Retry-After' => '600']);
        }

        return response()->json($summary);
    }
}
