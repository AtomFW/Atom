<?php

declare(strict_types=1);

namespace Atom\Atpi;

use Atom\HttpFoundation\HttpStatus;
use Atom\HttpFoundation\Response;
use JsonSerializable;
use Override;

/**
 * Immutable, standardized payload envelope for the Atom ATPI subsystem (`final readonly`, JSON & XML capable).
 */
final readonly class AtpiEnvelope implements JsonSerializable
{
    /**
     * @param array<string, mixed>|null $errors
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public bool $ok,
        public int $status,
        public string $code,
        public mixed $data = null,
        public ?string $message = null,
        public ?array $errors = null,
        public array $meta = [],
    ) {
    }

    /**
     * @param array<string, mixed> $meta
     */
    public static function success(
        mixed $data = null,
        int|HttpStatus $status = HttpStatus::Ok,
        AtpiErrorCode|string $code = AtpiErrorCode::Ok,
        ?string $message = null,
        array $meta = [],
    ): self {
        $numericStatus = $status instanceof HttpStatus ? $status->value : $status;
        $strCode = $code instanceof AtpiErrorCode ? $code->value : $code;

        return new self(
            ok: true,
            status: $numericStatus,
            code: $strCode,
            data: $data,
            message: $message,
            errors: null,
            meta: $meta,
        );
    }

    /**
     * Builds a standardized page-based paginated envelope (`meta.pagination`).
     *
     * @param iterable<mixed> $items
     * @param array<string, mixed> $extraMeta
     */
    public static function paginated(
        iterable $items,
        int $total,
        int $page = 1,
        int $perPage = 20,
        array $extraMeta = [],
    ): self {
        $safePage = \max(1, $page);
        $safePerPage = \max(1, $perPage);
        $safeTotal = \max(0, $total);
        $totalPages = $safeTotal > 0 ? (int) \ceil($safeTotal / $safePerPage) : 0;

        $list = \is_array($items) ? \array_values($items) : \iterator_to_array($items, preserve_keys: false);

        $meta = [
            ...$extraMeta,
            'pagination' => [
                'page' => $safePage,
                'per_page' => $safePerPage,
                'total' => $safeTotal,
                'total_pages' => $totalPages,
                'has_next' => $safePage < $totalPages,
                'has_prev' => $safePage > 1,
            ],
        ];

        return self::success(data: $list, meta: $meta);
    }

    /**
     * Builds a standardized cursor-paginated envelope (`meta.cursor`) for high-volume stateless feeds.
     *
     * @param iterable<mixed> $items
     * @param array<string, mixed> $extraMeta
     */
    public static function cursorPaginated(
        iterable $items,
        ?string $nextCursor,
        ?string $prevCursor = null,
        int $perPage = 20,
        array $extraMeta = [],
    ): self {
        $list = \is_array($items) ? \array_values($items) : \iterator_to_array($items, preserve_keys: false);

        $meta = [
            ...$extraMeta,
            'cursor' => [
                'per_page' => \max(1, $perPage),
                'next_cursor' => $nextCursor,
                'prev_cursor' => $prevCursor,
                'has_more' => $nextCursor !== null && $nextCursor !== '',
            ],
        ];

        return self::success(data: $list, meta: $meta);
    }

    /**
     * @param array<string, mixed>|null $errors
     * @param array<string, mixed> $meta
     */
    public static function error(
        AtpiErrorCode|string $code,
        string $message,
        int|HttpStatus|null $status = null,
        ?array $errors = null,
        array $meta = [],
    ): self {
        $resolvedStatus = $status !== null
            ? ($status instanceof HttpStatus ? $status->value : $status)
            : ($code instanceof AtpiErrorCode ? $code->httpStatus()->value : 400);
        $strCode = $code instanceof AtpiErrorCode ? $code->value : $code;

        return new self(
            ok: false,
            status: $resolvedStatus,
            code: $strCode,
            data: null,
            message: $message,
            errors: $errors,
            meta: $meta,
        );
    }

    /**
     * @param array<string, mixed> $extraMeta
     */
    public function withMeta(array $extraMeta): self
    {
        return new self(
            ok: $this->ok,
            status: $this->status,
            code: $this->code,
            data: $this->data,
            message: $this->message,
            errors: $this->errors,
            meta: [...$extraMeta, ...$this->meta],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'ok' => $this->ok,
            'status' => $this->status,
            'code' => $this->code,
            'message' => $this->message,
            'data' => $this->data,
            'errors' => $this->errors,
        ];

        if ($this->meta !== []) {
            $payload['meta'] = $this->meta;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function toJson(int $flags = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR): string
    {
        return \json_encode($this->toArray(), $flags | \JSON_THROW_ON_ERROR);
    }

    public function toXml(string $rootElement = 'response'): string
    {
        return Response::encodeXml($this->toArray(), $rootElement);
    }
}
