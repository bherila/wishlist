<?php

namespace App\Domain\Lists\Validation;

use Illuminate\Support\Facades\Validator;

/** The input of already_have.create and already_have.update. */
final class AlreadyHaveRules
{
    /** Most entries on one list. */
    public const int MAX_PER_LIST = 100;

    public const int NAME_MAX = 200;

    public const int NOTES_MAX = 500;

    /**
     * @param  array<string, mixed>  $input
     * @return array{name?: string, url?: string|null, notes?: string|null}
     */
    public static function validate(array $input, bool $partial): array
    {
        foreach (['name', 'url', 'notes'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = trim($input[$field]);
                if ($field !== 'name' && $input[$field] === '') {
                    $input[$field] = null;
                }
            }
        }

        /** @var array{name?: string, url?: string|null, notes?: string|null} */
        return Validator::make($input, [
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'min:1', 'max:'.self::NAME_MAX],
            'url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url:http,https'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:'.self::NOTES_MAX],
        ])->validate();
    }
}
