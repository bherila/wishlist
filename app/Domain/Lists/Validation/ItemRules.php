<?php

namespace App\Domain\Lists\Validation;

use Illuminate\Support\Facades\Validator;

/** Validation for item fields, shared by CreateItem and UpdateItem. */
final class ItemRules
{
    /** Most details ("Size", "Colour", ...) one item can carry. */
    public const MAX_SPECS = 12;

    public const SPEC_NAME_MAX = 40;

    public const SPEC_VALUE_MAX = 200;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validate(array $input, bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $input = self::trimSpecs($input);

        $data = Validator::make($input, [
            'name' => $required.'|string|max:200',
            'url' => 'sometimes|nullable|string|max:2048|url:http,https',
            'price_estimate_cents' => 'sometimes|nullable|integer|min:0|max:100000000',
            'currency' => 'sometimes|string|size:3|alpha|uppercase',
            'notes' => 'sometimes|nullable|string|max:5000',
            'specs' => 'sometimes|nullable|list|max:'.self::MAX_SPECS,
            'specs.*' => 'required|array:name,value|size:2',
            'specs.*.name' => 'required|string|max:'.self::SPEC_NAME_MAX.'|distinct:ignore_case',
            'specs.*.value' => 'required|string|max:'.self::SPEC_VALUE_MAX,
            'quantity' => 'sometimes|integer|min:1|max:1000',
        ], [
            'specs.max' => 'An item can have at most '.self::MAX_SPECS.' details.',
            'specs.*.name.required' => 'Give each detail a name, like Size.',
            'specs.*.name.distinct' => 'Each detail name can appear only once.',
            'specs.*.value.required' => 'Give each detail a value, like Medium.',
        ])->validate();

        if (array_key_exists('specs', $data)) {
            // Keep only the two known keys, in order; no details is stored as null.
            $specs = array_map(
                fn (array $spec): array => ['name' => (string) $spec['name'], 'value' => (string) $spec['value']],
                is_array($data['specs']) ? array_values($data['specs']) : [],
            );
            $data['specs'] = $specs === [] ? null : $specs;
        }

        return $data;
    }

    /**
     * Trim each detail's name and value before validation, so "  " fails `required`.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function trimSpecs(array $input): array
    {
        if (! isset($input['specs']) || ! is_array($input['specs'])) {
            return $input;
        }

        $input['specs'] = array_map(function (mixed $spec): mixed {
            if (! is_array($spec)) {
                return $spec;
            }
            foreach (['name', 'value'] as $key) {
                if (isset($spec[$key]) && is_string($spec[$key])) {
                    $spec[$key] = trim($spec[$key]);
                }
            }

            return $spec;
        }, $input['specs']);

        return $input;
    }
}
