<?php

declare(strict_types=1);

namespace Atom\Atpi;

use Atom\Atpi\Exception\AtpiException;
use Atom\Config\Settings;
use Atom\HttpFoundation\Request;

/**
 * Reads fields of a JSON body, a form or an address in the expected type. A field of another type gives the status 422.
 */
final readonly class RequestFields
{
    public function __construct(private Request $request)
    {
    }

    /**
     * @param string $default Used also when the field is null
     */
    public function text(string $field, string $default = ''): string
    {
        $value = $this->request->input($field) ?? $default;

        return \is_scalar($value) && !\is_bool($value) ? (string) $value : throw self::wrong($field, 'a text');
    }

    /**
     * @return string|null Null when the field was not sent
     */
    public function optionalText(string $field): ?string
    {
        return $this->request->input($field) === null ? null : $this->text($field);
    }

    /**
     * @return int|null Null when the field was not sent or is empty
     */
    public function number(string $field): ?int
    {
        $value = $this->request->input($field);
        if ($value === null || $value === '') {
            return null;
        }

        return \is_scalar($value) && !\is_bool($value) && \preg_match('/^\d{1,15}$/D', (string) $value) === 1
            ? (int) $value
            : throw self::wrong($field, 'a whole number');
    }

    public function flag(string $field): bool
    {
        $value = $this->request->input($field);

        return (\is_scalar($value) ? \filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) : null)
            ?? throw self::wrong($field, 'true or false');
    }

    /**
     * @return list<string>|null Null when the field was not sent
     */
    public function names(string $field): ?array
    {
        $value = $this->request->input($field);
        if ($value === null) {
            return null;
        }
        $written = \is_string($value) ? \explode(',', $value) : $value;
        $names = \is_array($written) ? \array_filter($written, \is_string(...)) : [];
        if (!\is_array($written) || \count($names) !== \count($written)) {
            throw self::wrong($field, 'a list of names');
        }

        return \array_values(\array_diff(\array_map(\trim(...), $names), ['']));
    }

    /**
     * Value from the address, such as `{user}`.
     */
    public function fromRoute(string $name): string
    {
        return Settings::text($this->request->getRouteParam($name));
    }

    public static function wrong(string $field, string $expected): AtpiException
    {
        return new AtpiException(AtpiErrorCode::ValidationFailed, "The field \"{$field}\" must be {$expected}.");
    }
}
