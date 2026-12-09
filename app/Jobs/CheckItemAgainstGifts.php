<?php

namespace App\Jobs;

use App\Domain\Lists\DuplicateCheck\DuplicateCheck;
use App\Models\Item;
use Bherila\GenAiLaravel\Exceptions\GenAiRateLimitException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The duplicate check for one item (DuplicateCheck). Unique per item until it starts, so a burst
 * of edits is one check of the latest text. It never fails the owner's request: under a sync
 * queue it runs inside it, and nothing about guests' gifts may change what an owner sees.
 */
final class CheckItemAgainstGifts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    public function __construct(public readonly string $itemId) {}

    public function uniqueId(): string
    {
        return $this->itemId;
    }

    public function handle(DuplicateCheck $check): void
    {
        $item = Item::query()->find($this->itemId);
        if ($item === null) {
            return;
        }
        try {
            $check->run($item);
        } catch (GenAiRateLimitException $exception) {
            $this->release($exception->retryAfter ?? 60);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
