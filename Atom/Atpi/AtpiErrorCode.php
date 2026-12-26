<?php

declare(strict_types=1);

namespace Atom\Atpi;

use Atom\HttpFoundation\HttpStatus;

/**
 * Standardized machine-readable ATPI status and error codes with canonical HTTP status mappings.
 */
enum AtpiErrorCode: string
{
    case Ok = 'OK';
    case Created = 'CREATED';
    case Accepted = 'ACCEPTED';
    case BadRequest = 'BAD_REQUEST';
    case ValidationFailed = 'VALIDATION_FAILED';
    case Unauthorized = 'UNAUTHORIZED';
    case InvalidSignature = 'INVALID_SIGNATURE';
    case Forbidden = 'FORBIDDEN';
    case PasswordRequired = 'PASSWORD_REQUIRED';
    case NotFound = 'NOT_FOUND';
    case MethodNotAllowed = 'METHOD_NOT_ALLOWED';
    case NotAcceptable = 'NOT_ACCEPTABLE';
    case Conflict = 'CONFLICT';
    case PayloadTooLarge = 'PAYLOAD_TOO_LARGE';
    case UnsupportedMediaType = 'UNSUPPORTED_MEDIA_TYPE';
    case RateLimited = 'RATE_LIMITED';
    case FormatViolation = 'FORMAT_VIOLATION';
    case InternalError = 'INTERNAL_ERROR';
    case BadGateway = 'BAD_GATEWAY';
    case ServiceUnavailable = 'SERVICE_UNAVAILABLE';
    case GatewayTimeout = 'GATEWAY_TIMEOUT';

    public function httpStatus(): HttpStatus
    {
        return match ($this) {
            self::Ok => HttpStatus::Ok,
            self::Created => HttpStatus::Created,
            self::Accepted => HttpStatus::Accepted,
            self::BadRequest => HttpStatus::BadRequest,
            self::ValidationFailed => HttpStatus::UnprocessableEntity,
            self::Unauthorized, self::InvalidSignature => HttpStatus::Unauthorized,
            self::Forbidden, self::PasswordRequired => HttpStatus::Forbidden,
            self::NotFound => HttpStatus::NotFound,
            self::MethodNotAllowed => HttpStatus::MethodNotAllowed,
            self::NotAcceptable, self::FormatViolation => HttpStatus::NotAcceptable,
            self::Conflict => HttpStatus::Conflict,
            self::PayloadTooLarge => HttpStatus::PayloadTooLarge,
            self::UnsupportedMediaType => HttpStatus::UnsupportedMediaType,
            self::RateLimited => HttpStatus::TooManyRequests,
            self::InternalError => HttpStatus::InternalServerError,
            self::BadGateway => HttpStatus::BadGateway,
            self::ServiceUnavailable => HttpStatus::ServiceUnavailable,
            self::GatewayTimeout => HttpStatus::GatewayTimeout,
        };
    }
}
