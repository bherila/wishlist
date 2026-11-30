<?php

declare(strict_types=1);

namespace App\Api\V1\TypeScript;

/**
 * An operation as a TypeScript declaration (Code Mode): the input and output
 * JSON Schemas the tool already declares, rendered as the types a model writes
 * code against, with the description as the doc comment.
 *
 * Covers the subset the agent tools emit: `type` (one or a nullable list),
 * `properties`/`required`, `additionalProperties`, `patternProperties`,
 * `items`, `enum` and `anyOf`. Anything else is `unknown`, never a guess.
 */
final class TypeScriptSignature
{
    private const int MAX_DEPTH = 12;

    /**
     * `name(input: {...}): Promise<{...}>;` with its doc comment.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $output
     */
    public static function declaration(string $name, string $description, array $input, ?array $output): string
    {
        $method = preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $name) === 1 ? $name : self::quoted($name);
        $properties = $input['properties'] ?? [];
        $hasArguments = is_object($properties) ? get_object_vars($properties) !== [] : $properties !== [];
        $parameter = $hasArguments ? 'input: '.self::type($input, 1) : '';

        return self::comment($description, '')
            .$method.'('.$parameter.'): Promise<'.($output === null ? 'unknown' : self::type($output, 1)).'>;';
    }

    /** @param array<string, mixed>|bool $schema */
    public static function type(array|bool $schema, int $depth = 0): string
    {
        if (! is_array($schema)) {
            return $schema ? 'unknown' : 'never';
        }
        if ($depth > self::MAX_DEPTH) {
            return 'unknown';
        }

        if (isset($schema['anyOf']) && is_array($schema['anyOf'])) {
            return self::union(array_map(fn (mixed $part): string => is_array($part) ? self::type($part, $depth) : 'unknown', $schema['anyOf']));
        }
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            return self::union(array_map(static fn (mixed $value): string => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'unknown', $schema['enum']));
        }

        $types = $schema['type'] ?? null;
        $types = is_array($types) ? $types : ($types === null ? [] : [$types]);
        if ($types === []) {
            return 'unknown';
        }

        return self::union(array_map(fn (mixed $type): string => self::single(is_string($type) ? $type : '', $schema, $depth), $types));
    }

    /** @param array<string, mixed> $schema */
    private static function single(string $type, array $schema, int $depth): string
    {
        return match ($type) {
            'string' => 'string',
            'integer', 'number' => 'number',
            'boolean' => 'boolean',
            'null' => 'null',
            'array' => self::arrayType($schema, $depth),
            'object' => self::objectType($schema, $depth),
            default => 'unknown',
        };
    }

    /** @param array<string, mixed> $schema */
    private static function arrayType(array $schema, int $depth): string
    {
        $items = $schema['items'] ?? null;
        // The items sit at the array's own depth: `Array<{` opens no extra level.
        $item = is_array($items) ? self::type($items, $depth) : 'unknown';

        return str_contains($item, ' ') || str_contains($item, '|') ? 'Array<'.$item.'>' : $item.'[]';
    }

    /** @param array<string, mixed> $schema */
    private static function objectType(array $schema, int $depth): string
    {
        $properties = $schema['properties'] ?? [];
        $properties = is_object($properties) ? get_object_vars($properties) : $properties;
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $indent = str_repeat('  ', $depth);
        $members = [];

        foreach (is_array($properties) ? $properties : [] as $key => $property) {
            $key = (string) $key;
            $description = is_array($property) && is_string($property['description'] ?? null) ? $property['description'] : '';
            $members[] = self::comment($description, $indent)
                .$indent.(preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $key) === 1 ? $key : self::quoted($key))
                .(in_array($key, $required, true) ? '' : '?').': '
                .(is_array($property) ? self::type($property, $depth + 1) : 'unknown').';';
        }

        foreach (is_array($schema['patternProperties'] ?? null) ? $schema['patternProperties'] : [] as $pattern => $property) {
            $members[] = $indent.'/** Keys match '.self::commentText((string) $pattern).' */'."\n"
                .$indent.'[key: string]: '.(is_array($property) ? self::type($property, $depth + 1) : 'unknown').';';
        }

        $additional = $schema['additionalProperties'] ?? true;
        if (is_array($additional)) {
            $members[] = $indent.'[key: string]: '.self::type($additional, $depth + 1).';';
        } elseif ($additional !== false && $members === []) {
            return 'Record<string, unknown>';
        }

        if ($members === []) {
            return 'Record<string, never>';
        }

        return "{\n".implode("\n", $members)."\n".str_repeat('  ', max(0, $depth - 1)).'}';
    }

    /** @param array<array-key, string> $parts */
    private static function union(array $parts): string
    {
        $parts = array_values(array_unique($parts));

        return $parts === [] ? 'unknown' : implode(' | ', $parts);
    }

    private static function comment(string $text, string $indent): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        $text = self::commentText($text);
        if (! str_contains($text, "\n") && mb_strlen($text) <= 100) {
            return $indent.'/** '.$text." */\n";
        }

        $lines = array_map(static fn (string $line): string => rtrim($indent.' * '.$line), explode("\n", $text));

        return $indent."/**\n".implode("\n", $lines)."\n".$indent." */\n";
    }

    /** Text that cannot close the comment it sits in. */
    private static function commentText(string $text): string
    {
        return str_replace('*/', '*\/', $text);
    }

    private static function quoted(string $key): string
    {
        return json_encode($key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '"?"';
    }
}
