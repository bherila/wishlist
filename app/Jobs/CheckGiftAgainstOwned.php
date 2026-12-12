<?php

namespace App\Jobs;

use App\Domain\Lists\DuplicateCheck\OwnedCheck;
use App\Models\Gift;
use Bherila\GenAiLaravel\Exceptions\GenAiRateLimitException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Coalesce rapid edits and check the latest saved gift. */
final class CheckGiftAgainstOwned implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    public function __construct(public readonly string $giftId) {}

    public function uniqueId(): string
    {
        return $this->giftId;
    }

    public function handle(OwnedCheck $check): void
    {
        $gift = Gift::query()->find($this->giftId);
        if ($gift === null) {
            return;
        }
        try {
            $check->run($gift);
        } catch (GenAiRateLimitException $exception) {
            $this->release($exception->retryAfter ?? 60);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
