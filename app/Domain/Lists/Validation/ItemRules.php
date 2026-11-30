<?php

namespace App\Domain\Lists\Validation;

use Illuminate\Support\Facades\Validator;

/** Validation for item fields, shared by CreateItem and UpdateItem. */
final class ItemRules
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validate(array $input, bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return Validator::make($input, [
            'name' => $required.'|string|max:200',
            'url' => 'sometimes|nullable|string|max:2048|url:http,https',
            'price_estimate_cents' => 'sometimes|nullable|integer|min:0|max:100000000',
            'currency' => 'sometimes|string|size:3|alpha|uppercase',
            'notes' => 'sometimes|nullable|string|max:5000',
            'quantity' => 'sometimes|integer|min:1|max:1000',
        ])->validate();
    }
}
