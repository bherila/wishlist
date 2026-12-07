<?php

namespace App\Domain\Lists;

use App\Models\ListEvent;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * An administrator's change to a list made as its owner (admin.* operations, the
 * `lists:members` command): the change and its `admin_setup` audit commit together, so an
 * audit failure rolls the change back. The audit names the owner and, when known, the
 * administrator; a console run without one records `via: console`.
 */
final class AdminSetup
{
    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @param  bool|Closure(T): bool  $audit  whether the change did anything worth auditing
     * @return T
     */
    public static function run(?User $admin, User $owner, string $listId, string $operation, Closure $change, bool|Closure $audit = true, ?string $via = null): mixed
    {
        return DB::transaction(function () use ($admin, $owner, $listId, $operation, $change, $audit, $via): mixed {
            $result = $change();
            if ($audit === true || ($audit instanceof Closure && $audit($result))) {
                self::audit($admin, $owner, $listId, $operation, $via);
            }

            return $result;
        });
    }

    public static function audit(?User $admin, User $owner, string $listId, string $operation, ?string $via = null): void
    {
        ListEvent::record(ListEventType::AdminSetup, $listId, $admin, data: array_filter([
            'operation' => $operation,
            'owner_id' => $owner->id,
            'via' => $via,
        ], static fn (mixed $value): bool => $value !== null));
    }
}
