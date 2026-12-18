<?php

namespace App\Domain\Lists\Invitations;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * One provider conversation per invited address at a time.
 *
 * The provider keeps one pending invitation per address, which every pending row of that address
 * shares (SendInvitation). Deciding what to do with it and doing it must not interleave between
 * workers: a revoke that found no other list waiting must not land after another list's resend of
 * the same invitation, and two lists' issues must not cross. SendInvitation and
 * RevokeProviderInvitation each hold this lock from their read of the rows to their write.
 *
 * The key is a hash, so the cache never holds the address. The lock outlives the longest
 * conversation (three provider calls of at most 30 seconds each); a worker that dies holding it
 * frees it when it expires.
 *
 * Not final: tests extend it to act as another worker that takes the address during a wait.
 */
class AddressInvitationLock
{
    public const SECONDS = 120;

    public function __construct(private readonly int $waitSeconds = 15) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws LockTimeoutException another worker held the address for longer than the wait
     */
    public function hold(string $email, Closure $callback): mixed
    {
        return Cache::lock('provider-invitation:'.hash('sha256', mb_strtolower($email)), self::SECONDS)
            ->block($this->waitSeconds, $callback);
    }
}
