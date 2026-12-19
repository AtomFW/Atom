<?php

declare(strict_types=1);

namespace Atom\Atpi\Exception;

use Atom\Atpi\AtpiErrorCode;
use Atom\HttpFoundation\HttpStatus;
use Atom\Model;

/**
 * Thrown when incoming ATPI request payload validation fails (`422 Unprocessable Content`).
 */
final class AtpiValidationException extends AtpiException
{
    /**
     * @param array<string, mixed> $fieldErrors
     */
    public function __construct(
        array $fieldErrors,
        string $message = 'Validation failed.',
    ) {
        parent::__construct(
            errorCode: AtpiErrorCode::ValidationFailed,
            message: $message,
            httpStatus: HttpStatus::UnprocessableEntity,
            details: $fieldErrors,
        );
    }

    public static function fromModel(Model $model, string $message = 'Validation failed.'): self
    {
        return new self($model->errors, $message);
    }
}
