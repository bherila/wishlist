<?php

declare(strict_types=1);

namespace App\Api\V1;

/**
 * Small builders for the inline JSON Schemas the operation registry declares.
 *
 * Every object is closed (`additionalProperties: false`) and every string and list is
 * bounded, so a tool's output schema bounds what it can carry.
 */
final class Schema
{
    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    public static function object(array $properties, array $required = [], ?string $description = null): array
    {
        $schema = ['type' => 'object', 'properties' => $properties === [] ? (object) [] : $properties, 'additionalProperties' => false];
        if ($required !== []) {
            $schema['required'] = $required;
        }
        if ($description !== null) {
            $schema['description'] = $description;
        }

        return $schema;
    }

    /** @return array<string, mixed> */
    public static function string(int $max, ?string $description = null, bool $nullable = false, int $min = 0): array
    {
        $schema = ['type' => $nullable ? ['string', 'null'] : 'string', 'maxLength' => $max];
        if ($min > 0) {
            $schema['minLength'] = $min;
        }

        return self::described($schema, $description);
    }

    /** @return array<string, mixed> */
    public static function id(string $description): array
    {
        return self::described(['type' => 'string', 'minLength' => 1, 'maxLength' => 26, 'pattern' => '^[0-9A-Za-z]+$'], $description);
    }

    /** @return array<string, mixed> */
    public static function integer(?string $description = null, int $min = 0, ?int $max = null, bool $nullable = false): array
    {
        $schema = ['type' => $nullable ? ['integer', 'null'] : 'integer', 'minimum' => $min];
        if ($max !== null) {
            $schema['maximum'] = $max;
        }

        return self::described($schema, $description);
    }

    /** @return array<string, mixed> */
    public static function boolean(?string $description = null): array
    {
        return self::described(['type' => 'boolean'], $description);
    }

    /**
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    public static function enum(array $values, ?string $description = null, bool $nullable = false): array
    {
        return self::described(['type' => $nullable ? ['string', 'null'] : 'string', 'enum' => $nullable ? [...$values, null] : $values], $description);
    }

    /**
     * @param  array<string, mixed>  $items
     * @return array<string, mixed>
     */
    public static function list(array $items, int $max, ?string $description = null): array
    {
        return self::described(['type' => 'array', 'items' => $items, 'maxItems' => $max], $description);
    }

    /** @return array<string, mixed> */
    public static function dateTime(?string $description = null, bool $nullable = false): array
    {
        return self::described(['type' => $nullable ? ['string', 'null'] : 'string', 'format' => 'date-time', 'maxLength' => 40], $description);
    }

    /** @return array<string, mixed> */
    public static function date(?string $description = null, bool $nullable = false): array
    {
        return self::described(['type' => $nullable ? ['string', 'null'] : 'string', 'format' => 'date', 'maxLength' => 10], $description);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function nullable(array $schema): array
    {
        return ['anyOf' => [$schema, ['type' => 'null']]];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function described(array $schema, ?string $description): array
    {
        if ($description !== null) {
            $schema['description'] = $description;
        }

        return $schema;
    }
}
