<?php

namespace App\Http\Requests\Push;

use App\Push\NotificationType;
use Illuminate\Foundation\Http\FormRequest;

class UpdateNotificationPreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $types = array_map(fn (NotificationType $t): string => $t->value, NotificationType::cases());
        $rules = ['preferences' => ['required', 'array:'.implode(',', $types), 'max:'.count($types)]];
        foreach ($types as $type) {
            $rules["preferences.$type"] = ['sometimes', 'array:email,push', 'max:2'];
            $rules["preferences.$type.email"] = ['sometimes', 'boolean'];
            $rules["preferences.$type.push"] = ['sometimes', 'boolean'];
        }

        return $rules;
    }
}
