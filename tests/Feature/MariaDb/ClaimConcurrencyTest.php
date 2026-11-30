<?php

namespace Tests\Feature\MariaDb;

use App\Models\Claim;
use App\Models\Item;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

/**
 * The claim over-claim race, run for real: separate PHP processes, separate connections, one
 * shared start time. ClaimItem locks the item row (`SELECT ... FOR UPDATE`), which SQLite
 * cannot exercise (it has no row locks and a single in-memory connection).
 */
#[Group('mariadb')]
final class ClaimConcurrencyTest extends MariaDbTestCase
{
    /** @return array<string, array{int, int, int}> workers, item quantity, items */
    public static function contests(): array
    {
        return [
            'two guests, one unit each' => [2, 1, 12],
            'three guests, two units' => [3, 2, 8],
        ];
    }

    #[DataProvider('contests')]
    public function test_racing_guests_never_claim_more_than_the_quantity(int $workers, int $quantity, int $items): void
    {
        $owner = User::factory()->create();
        $list = WishList::factory()->ownedBy($owner)->create();
        $guests = [];
        for ($i = 0; $i < $workers; $i++) {
            $guests[] = $guest = User::factory()->create();
            ListMember::factory()->forUser($guest)->guest()->create(['list_id' => $list->id]);
        }
        $itemIds = Item::factory()->count($items)->create(['list_id' => $list->id, 'quantity' => $quantity])
            ->map(fn (Item $item): string => $item->id)->all();

        $startAt = microtime(true) + 4.0; // enough for every child to boot Laravel first
        $env = $this->childEnvironment();
        $processes = array_map(function (User $guest) use ($startAt, $itemIds, $env): Process {
            $process = new Process(
                [PHP_BINARY, base_path('tests/Support/MariaDb/claim-worker.php'), (string) $guest->id, sprintf('%.4F', $startAt), '1', implode(',', $itemIds)],
                base_path(),
                $env,
                null,
                60,
            );
            $process->start();

            return $process;
        }, $guests);

        $outcomes = [];
        foreach ($processes as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            $outcomes[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        }

        foreach ($itemIds as $itemId) {
            $results = array_column($outcomes, $itemId);
            $this->assertCount($workers, $results, 'every worker reported every item');
            $this->assertSame([], array_filter($results, fn (string $r): bool => ! in_array($r, ['ok', 'refused'], true)), "item {$itemId}: a worker errored");
            $this->assertSame($quantity, count(array_keys($results, 'ok', true)), "item {$itemId}: exactly {$quantity} claims must succeed");
            $this->assertSame($quantity, (int) Claim::query()->where('item_id', $itemId)->sum('quantity'));
        }

        $this->assertSame($items * $quantity, (int) DB::table('claims')->sum('quantity'));
    }

    /** @return array<string, string> */
    private function childEnvironment(): array
    {
        $config = config('database.connections.mariadb');

        return [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mariadb',
            'DB_URL' => '',
            'DB_HOST' => (string) $config['host'],
            'DB_PORT' => (string) $config['port'],
            'DB_DATABASE' => (string) $config['database'],
            'DB_USERNAME' => (string) $config['username'],
            'DB_PASSWORD' => (string) $config['password'],
            'MARIADB_TEST_LANE' => '1',
        ];
    }
}
