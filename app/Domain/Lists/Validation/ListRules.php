<?php

namespace App\Domain\Lists\Validation;

use App\Domain\Lists\Occasion;
use Illuminate\Support\Facades\Validator;

/** Validation for list fields, shared by CreateList and UpdateList. */
final class ListRules
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validate(array $input, bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return Validator::make($input, [
            'title' => $required.'|string|max:120',
            'occasion' => $required.'|string|in:'.implode(',', Occasion::values()),
            'event_date' => 'sometimes|nullable|date_format:Y-m-d|after:1900-01-01|before:2200-01-01',
            'description' => 'sometimes|nullable|string|max:2000',
            'linked_url' => 'sometimes|nullable|string|max:2048|url:https',
        ])->validate();
    }
}
