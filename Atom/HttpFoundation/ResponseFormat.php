<?php

declare(strict_types=1);

namespace Atom\HttpFoundation;

/**
 * Output payload contract enforced on `Atom\HttpFoundation\Response` (for Website, ATPI, and LiveData SSE modes).
 */
enum ResponseFormat: string
{
    case Any = 'any';
    case Html = 'html';
    case Json = 'json';
    case ProblemJson = 'problem+json';
    case NdJson = 'ndjson';
    case EventStream = 'sse';
    case Xml = 'xml';
    case Text = 'text';
    case Binary = 'binary';

    public function isDataFormat(): bool
    {
        return $this !== self::Any && $this !== self::Html;
    }

    public function contentType(): string
    {
        return match ($this) {
            self::Any, self::Html => 'text/html; charset=utf-8',
            self::Json => 'application/json; charset=utf-8',
            self::ProblemJson => 'application/problem+json; charset=utf-8',
            self::NdJson => 'application/x-ndjson; charset=utf-8',
            self::EventStream => 'text/event-stream; charset=utf-8',
            self::Xml => 'application/xml; charset=utf-8',
            self::Text => 'text/plain; charset=utf-8',
            self::Binary => 'application/octet-stream',
        };
    }

    public function isCompatibleWith(self $attempted): bool
    {
        if ($this === self::Any || $attempted === self::Any) {
            return true;
        }

        if ($this === $attempted) {
            return true;
        }

        // RFC 9457 Problem+JSON and NDJSON are valid structured JSON family responses when `Json` is enforced
        if ($this === self::Json && ($attempted === self::ProblemJson || $attempted === self::NdJson)) {
            return true;
        }

        return false;
    }

    public function matchesMime(string $rawHeaderValue): bool
    {
        if ($this === self::Any) {
            return true;
        }

        $mime = \strtolower(\trim(\explode(';', $rawHeaderValue, 2)[0]));
        if ($mime === '') {
            return true;
        }

        return match ($this) {
            self::Json => $mime === 'application/json'
                || $mime === 'application/problem+json'
                || $mime === 'application/x-ndjson'
                || \str_ends_with($mime, '+json'),
            self::ProblemJson => $mime === 'application/problem+json' || $mime === 'application/json',
            self::NdJson => $mime === 'application/x-ndjson',
            self::EventStream => $mime === 'text/event-stream',
            self::Html => $mime === 'text/html' || $mime === 'application/xhtml+xml',
            self::Xml => $mime === 'application/xml' || $mime === 'text/xml' || \str_ends_with($mime, '+xml'),
            self::Text => $mime === 'text/plain',
            self::Binary => $mime === 'application/octet-stream',
        };
    }

    public static function fromName(self|string $format): self
    {
        if ($format instanceof self) {
            return $format;
        }

        return match (\strtolower(\trim($format))) {
            'json', 'application/json' => self::Json,
            'problem+json', 'problem', 'application/problem+json' => self::ProblemJson,
            'ndjson', 'jsonl', 'application/x-ndjson' => self::NdJson,
            'sse', 'livedata', 'event-stream', 'text/event-stream' => self::EventStream,
            'html', 'text/html' => self::Html,
            'xml', 'application/xml', 'text/xml' => self::Xml,
            'text', 'plain', 'text/plain' => self::Text,
            'binary', 'octet-stream', 'application/octet-stream' => self::Binary,
            default => self::Any,
        };
    }
}
