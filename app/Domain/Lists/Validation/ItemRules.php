<?php

namespace App\Domain\Lists\Validation;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Validation for item fields, shared by CreateItem and UpdateItem. */
final class ItemRules
{
    /** Most details ("Size", "Colour", ...) one item can carry. */
    public const MAX_SPECS = 12;

    public const SPEC_NAME_MAX = 40;

    public const SPEC_VALUE_MAX = 200;

    /** Most other options (shops, models, used listings) one item can carry. */
    public const MAX_OPTIONS = 10;

    public const OPTION_NAME_MAX = 200;

    public const OPTION_NOTES_MAX = 300;

    /** How much the owner wants it; `normal` is the default and shows no badge. */
    public const PRIORITIES = ['high', 'normal', 'low'];

    /** Whether something similar will do; null means the owner has not said. */
    public const SUBSTITUTES = ['exact_only', 'similar_ok'];

    /**
     * An item's details as projected: every detail with its `flexible` flag, never null.
     *
     * @param  list<array{name: string, value: string, flexible?: bool}>|null  $specs
     * @return list<array{name: string, value: string, flexible: bool}>
     */
    public static function present(?array $specs): array
    {
        return array_map(
            fn (array $spec): array => ['name' => $spec['name'], 'value' => $spec['value'], 'flexible' => (bool) ($spec['flexible'] ?? false)],
            $specs ?? [],
        );
    }

    /**
     * An item's other options as projected: every key present, never null.
     *
     * @param  list<array{name: string, url?: string|null, price_estimate_cents?: int|null, notes?: string|null}>|null  $options
     * @return list<array{name: string, url: string|null, price_estimate_cents: int|null, notes: string|null}>
     */
    public static function presentOptions(?array $options): array
    {
        return array_map(
            fn (array $option): array => [
                'name' => $option['name'],
                'url' => $option['url'] ?? null,
                'price_estimate_cents' => $option['price_estimate_cents'] ?? null,
                'notes' => $option['notes'] ?? null,
            ],
            $options ?? [],
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validate(array $input, bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $input = self::trimOptions(self::trimSpecs($input));

        $data = Validator::make($input, [
            'name' => $required.'|string|max:200',
            'url' => 'sometimes|nullable|string|max:2048|url:http,https',
            'price_estimate_cents' => 'sometimes|nullable|integer|min:0|max:100000000',
            'self_purchased' => 'sometimes|boolean',
            'amount_paid_cents' => 'required_if:self_purchased,true,1|nullable|integer|min:0|max:100000000',
            'purchase_notes' => 'sometimes|nullable|string|max:1000',
            'currency' => 'sometimes|string|size:3|alpha|uppercase',
            'notes' => 'sometimes|nullable|string|max:5000',
            'specs' => 'sometimes|nullable|list|max:'.self::MAX_SPECS,
            'specs.*' => 'required|array:name,value,flexible|between:2,3',
            'specs.*.name' => 'required|string|max:'.self::SPEC_NAME_MAX.'|distinct:ignore_case',
            'specs.*.value' => 'required|string|max:'.self::SPEC_VALUE_MAX,
            'specs.*.flexible' => 'sometimes|boolean',
            'options' => 'sometimes|nullable|list|max:'.self::MAX_OPTIONS,
            'options.*' => 'required|array:name,url,price_estimate_cents,notes',
            'options.*.name' => 'required|string|max:'.self::OPTION_NAME_MAX,
            'options.*.url' => 'sometimes|nullable|string|max:2048|url:http,https',
            'options.*.price_estimate_cents' => 'sometimes|nullable|integer|min:0|max:100000000',
            'options.*.notes' => 'sometimes|nullable|string|max:'.self::OPTION_NOTES_MAX,
            'priority' => ['sometimes', 'string', Rule::in(self::PRIORITIES)],
            'substitutes' => ['sometimes', 'nullable', 'string', Rule::in(self::SUBSTITUTES)],
            'quantity' => 'sometimes|integer|min:1|max:1000',
        ], [
            'specs.max' => 'An item can have at most '.self::MAX_SPECS.' details.',
            'specs.*.name.required' => 'Give each detail a name, like Size.',
            'specs.*.name.distinct' => 'Each detail name can appear only once.',
            'specs.*.value.required' => 'Give each detail a value, like Medium.',
            'options.max' => 'An item can have at most '.self::MAX_OPTIONS.' other options.',
            'options.*.name.required' => 'Give each option a name, like the model or shop.',
            'options.*.url.url' => 'Option links start with http:// or https://.',
        ])->validate();

        // A non-null amount (including zero) is the single source of truth.
        if (array_key_exists('self_purchased', $data)) {
            if (! $data['self_purchased']) {
                $data['amount_paid_cents'] = null;
            } elseif (! isset($data['amount_paid_cents'])) {
                throw ValidationException::withMessages(['amount_paid_cents' => 'Enter the amount paid per unit.']);
            }
            unset($data['self_purchased']);
        }
        if (array_key_exists('amount_paid_cents', $data) && $data['amount_paid_cents'] === null) {
            $data['purchase_notes'] = null;
        }
        if (! $partial && ! isset($data['amount_paid_cents'])) {
            unset($data['purchase_notes']);
        }

        if (array_key_exists('specs', $data)) {
            // Keep only the known keys, in order; no details is stored as null.
            $specs = array_map(
                fn (array $spec): array => ['name' => (string) $spec['name'], 'value' => (string) $spec['value'], 'flexible' => (bool) ($spec['flexible'] ?? false)],
                is_array($data['specs']) ? array_values($data['specs']) : [],
            );
            $data['specs'] = $specs === [] ? null : $specs;
        }

        if (array_key_exists('options', $data)) {
            // Same shape for every option, in order; no options is stored as null.
            $options = array_map(
                fn (array $option): array => [
                    'name' => (string) $option['name'],
                    'url' => isset($option['url']) ? (string) $option['url'] : null,
                    'price_estimate_cents' => isset($option['price_estimate_cents']) ? (int) $option['price_estimate_cents'] : null,
                    'notes' => isset($option['notes']) ? (string) $option['notes'] : null,
                ],
                is_array($data['options']) ? array_values($data['options']) : [],
            );
            $data['options'] = $options === [] ? null : $options;
        }

        return $data;
    }

    /**
     * Trim each option's text before validation, so "  " fails `required` and a blank
     * link or note is stored as null rather than as an empty string.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function trimOptions(array $input): array
    {
        if (! isset($input['options']) || ! is_array($input['options'])) {
            return $input;
        }

        $input['options'] = array_map(function (mixed $option): mixed {
            if (! is_array($option)) {
                return $option;
            }
            foreach (['name', 'url', 'notes'] as $key) {
                if (isset($option[$key]) && is_string($option[$key])) {
                    $option[$key] = trim($option[$key]);
                    if ($key !== 'name' && $option[$key] === '') {
                        $option[$key] = null;
                    }
                }
            }

            return $option;
        }, $input['options']);

        return $input;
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
