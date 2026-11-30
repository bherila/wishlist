<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Http\Controllers\NotificationPreferenceController;
use App\Http\Controllers\PushSubscriptionController;
use Illuminate\Http\JsonResponse;

/**
 * notifications.preferences.get/update, push.subscriptions.create/delete: the push
 * layer's own controllers (and their Form Requests) do the work; this only answers in the
 * API's `{data: ...}` shape.
 */
final class NotificationHandler extends Handler
{
    public function show(): JsonResponse
    {
        return $this->preferences(app()->call([app(NotificationPreferenceController::class), 'show']));
    }

    public function update(): JsonResponse
    {
        return $this->preferences(app()->call([app(NotificationPreferenceController::class), 'update']));
    }

    public function subscribe(): JsonResponse
    {
        return $this->wrap(app()->call([app(PushSubscriptionController::class), 'store']));
    }

    public function unsubscribe(): JsonResponse
    {
        $response = $this->wrap(app()->call([app(PushSubscriptionController::class), 'destroy']));

        return $response->getStatusCode() === 204 ? $this->data(null) : $response;
    }

    private function preferences(mixed $response): JsonResponse
    {
        $response = $this->wrap($response);
        $data = $response->getData(true);

        return $response->isSuccessful() && is_array($data['data'] ?? null) && array_key_exists('preferences', $data['data'])
            ? $this->data($data['data']['preferences'], $response->getStatusCode())
            : $response;
    }

    private function wrap(mixed $response): JsonResponse
    {
        if (! $response instanceof JsonResponse) {
            return new JsonResponse(['message' => 'Unexpected response.'], 500);
        }
        if (! $response->isSuccessful() || $response->getStatusCode() === 204) {
            return $response;
        }

        return $this->data($response->getData(true), $response->getStatusCode());
    }
}
