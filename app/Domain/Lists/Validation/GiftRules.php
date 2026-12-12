<?php

namespace App\Domain\Lists\Validation;

use Illuminate\Support\Facades\Validator;

/** The input of gifts.create and gifts.update. */
final class GiftRules
{
    /**
     * @param  array<string, mixed>  $input
     * @return array{name?: string, notes?: string|null, dismiss_warning?: string}
     */
    public static function validate(array $input, bool $partial): array
    {
        /** @var array{name?: string, notes?: string|null, dismiss_warning?: string} */
        return Validator::make($input, [
            'dismiss_warning' => [$partial ? 'sometimes' : 'prohibited', 'string', 'size:64', 'alpha_num:ascii'],
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'min:1', 'max:200'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ])->validate();
    }
}
