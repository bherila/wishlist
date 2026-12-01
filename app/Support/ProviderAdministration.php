<?php

namespace App\Support;

use App\Models\User;
use BWH\Auth\OAuth\Reconciliation\ReconciliationFailure;
use BWH\Auth\OAuth\Reconciliation\ReconciliationTransport;

/** Current provider authority, checked once per HTTP request, never persisted as a local role. */
final readonly class ProviderAdministration
{
    public const PERMISSION = 'manage-other-wishlists';

    public function __construct(private ReconciliationTransport $transport) {}

    public function allows(User $user): bool
    {
        if (! config('agent_api.provider_administration_enabled') || ! $user->canLogin()
            || $user->oauth_provider !== config('bherila-auth.oauth_client.provider')
            || ! is_string($user->oauth_subject) || $user->oauth_subject === '') {
            return false;
        }

        $key = self::class.':'.$user->id;
        $request = request();
        if ($request->attributes->has($key)) {
            return $request->attributes->get($key) === true;
        }
        try {
            $data = $this->transport->send('POST', '/api/reconciliation/identity-status', [], ['subject' => $user->oauth_subject], 16_384, 5);
            $allowed = ($data['contract_version'] ?? null) === 1
                && ($data['active'] ?? null) === true
                && ($data['subject'] ?? null) === $user->oauth_subject
                && is_int($data['credential_version'] ?? null) && $data['credential_version'] >= 0
                && is_int($data['recovery_epoch'] ?? null) && $data['recovery_epoch'] >= 1
                && ($data['provider_administrator'] ?? null) === true;
        } catch (ReconciliationFailure) {
            $allowed = false;
        }
        $request->attributes->set($key, $allowed);

        return $allowed;
    }
}
