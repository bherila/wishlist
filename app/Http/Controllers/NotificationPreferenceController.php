<?php

namespace App\Http\Controllers;

use App\Http\Requests\Push\UpdateNotificationPreferencesRequest;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Push\NotificationType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Operations `notifications.preferences.get` / `notifications.preferences.update`. */
class NotificationPreferenceController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['preferences' => NotificationPreference::forUser($user)->toMatrix()]);
    }

    public function update(UpdateNotificationPreferencesRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $preference = NotificationPreference::forUser($user);

        foreach (NotificationType::cases() as $type) {
            $email = $request->validated("preferences.{$type->value}.email");
            $push = $request->validated("preferences.{$type->value}.push");
            if ($email !== null) {
                $preference->setAttribute($type->emailColumn(), (bool) $email);
            }
            if ($push !== null) {
                $preference->setAttribute($type->pushColumn(), (bool) $push);
            }
        }
        $preference->save();

        return response()->json(['preferences' => $preference->toMatrix()]);
    }
}
