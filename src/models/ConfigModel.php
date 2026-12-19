<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Models;

use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * Base for the models stored as JSON (targeting).
 *
 * These are populated from two directions and neither hands over well-typed data: a control panel
 * form posts everything as strings (`'3'`, `''`, `'1'`), and `json_decode` of a column written by
 * an older schema may be missing keys or carrying the wrong type entirely.
 *
 * PHP's coercive typing handles some of that and is a trap for the rest — `''` assigned to a
 * typed `int` property is a `TypeError`, not a zero, so an author clearing a number field would
 * otherwise take down the save with a fatal. {@see applyConfig()} casts against each property's
 * declared type and **leaves the default in place when a value cannot be read** rather than
 * inventing a zero. A blank field means "unset", which is what the default is for.
 *
 * @phpstan-consistent-constructor
 */
abstract class ConfigModel extends Model
{
    /** @param array<array-key, mixed>|null $config */
    public static function fromArray(?array $config): static
    {
        $model = new static;
        $model->applyConfig((array) $config);
        $model->normalize();

        return $model;
    }

    /** Overridden by models that have repeatable rows or otherwise need squaring up. */
    public function normalize(): void {}

    /** @param array<array-key, mixed> $config */
    public function applyConfig(array $config): void
    {
        $properties = self::configProperties(static::class);

        foreach ($config as $key => $value) {
            if (! is_string($key) || ! isset($properties[$key])) {
                continue;
            }

            $cast = self::cast($properties[$key], $value);

            if ($cast !== self::class) {
                $this->$key = $cast;
            }
        }
    }

    /**
     * The model's own values — its declared properties and nothing the base classes carry
     * (errors, the ruleset). What goes into JSON and project config.
     *
     * @return array<string, mixed>
     */
    public function toConfig(): array
    {
        $values = [];

        foreach (array_keys(self::configProperties(static::class)) as $name) {
            $values[$name] = $this->$name;
        }

        return $values;
    }

    /**
     * @param  class-string  $class
     * @return array<string, ReflectionProperty>
     */
    private static function configProperties(string $class): array
    {
        static $cache = [];

        if (! isset($cache[$class])) {
            $cache[$class] = [];

            foreach (new ReflectionClass($class)->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->isStatic() || $property->isReadOnly() || $property->hasHooks()) {
                    continue;
                }

                if (! is_subclass_of($property->getDeclaringClass()->getName(), self::class)) {
                    continue;
                }

                $cache[$class][$property->getName()] = $property;
            }
        }

        return $cache[$class];
    }

    /**
     * The value as this property's type, or the class name as a sentinel meaning "leave it alone".
     *
     * A sentinel rather than `null` because `null` is a legitimate value for the nullable
     * properties here, and conflating "no value" with "the value null" is how a cleared time
     * becomes a time of nothing.
     */
    private static function cast(ReflectionProperty $property, mixed $value): mixed
    {
        $type = $property->getType();

        if (! $type instanceof ReflectionNamedType) {
            return $value;
        }

        $nullable = $type->allowsNull();

        if ($value === null) {
            return $nullable ? null : self::class;
        }

        return match ($type->getName()) {
            'int' => is_numeric($value) ? (int) $value : ($nullable && $value === '' ? null : self::class),
            'float' => is_numeric($value) ? (float) $value : ($nullable && $value === '' ? null : self::class),
            'bool' => self::toBool($value),
            'string' => is_scalar($value) ? ($nullable && $value === '' ? null : (string) $value) : self::class,
            'array' => is_array($value) ? $value : self::class,
            default => $value,
        };
    }

    /**
     * A lightswitch posts `''` or `'1'` (or a real boolean through Inertia), and a JSON round trip
     * gives back real booleans — so every shape has to read the same way.
     */
    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
    }
}
