<?php

/**
 * Child process for ClaimConcurrencyTest: one guest claiming each listed item through the real
 * ClaimItem action, on its own database connection, all workers released by one shared clock.
 *
 * Usage: php claim-worker.php <user-id> <start-at-unix-float> <quantity> <item-id,item-id,...>
 * Prints one JSON object mapping item id to "ok", "refused" or "error: ...".
 */

use App\Domain\Lists\Actions\ClaimItem;
use App\Domain\Lists\Events\ItemClaimed;
use App\Models\Item;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

Event::fake([ItemClaimed::class]);

/** @var list<string> $argv */
$argv = $_SERVER['argv'];
[, $userId, $startAt, $quantity, $itemIds] = $argv;
$user = User::query()->findOrFail((int) $userId);
$results = [];

foreach (explode(',', $itemIds) as $round => $itemId) {
    // Every worker waits for the same instant before each item, so the two transactions
    // reach the item row together instead of one finishing before the other starts.
    $until = (float) $startAt + $round * 0.05;
    while (microtime(true) < $until) {
        usleep(200);
    }

    try {
        (new ClaimItem)->handle($user, Item::query()->findOrFail($itemId), (int) $quantity);
        $results[$itemId] = 'ok';
    } catch (ValidationException) {
        $results[$itemId] = 'refused';
    } catch (Throwable $e) {
        $results[$itemId] = 'error: '.$e::class.': '.$e->getMessage();
    }
}

echo json_encode($results, JSON_THROW_ON_ERROR);
