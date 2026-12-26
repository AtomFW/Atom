<?php

declare(strict_types=1);

namespace Atom\Log;

use SensitiveParameter;

/**
 * Hides passwords, tokens and keys written inside the text of a log entry.
 */
final class LogSecretMask
{
    private const string HIDDEN = '[REDACTED]';

    // Works on bytes, because an entry may hold text that is not valid UTF-8; hence the bytes of the Polish "ł".
    private const string SECRET_NAME = '[\w\-]{0,40}(?:passw(?:or)?d|passphrase|secret|token(?!s)|api[_\-]?key|private[_\-]?key|has(?:l|\xC5\x82|\xC5\x81)o)[\w\-]{0,40}|pwd';
    private const string VALUE = '"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\'|[^\s,;&"\')\]}]++';

    private const array PATTERNS = [
        // https://user:password@host
        '~\b([a-z][a-z0-9+.\-]{1,20}://[^/\s:@]{0,128}):(?!\[REDACTED)[^/\s@]++@~i' => '$1:' . self::HIDDEN . '@',
        // Headers
        '~\b(authorization["\']?\s*[:=]\s*["\']?(?:(?:Bearer|Basic|Digest)\s+)?)(?!\[REDACTED|Bearer|Basic|Digest)[^\s"\']++~i' => '$1' . self::HIDDEN,
        '~\b((?:set-)?cookie["\']?\s*+:\s*+["\']?+)(?!\[REDACTED)[^\r\n"\']++~i' => '$1' . self::HIDDEN,
        '~\b(Bearer|Basic)\s+(?!\[REDACTED)[A-Za-z0-9\-._\~+/]{16,}+=*~i' => '$1 ' . self::HIDDEN,
        // password=..., "token": "...", api_key => ...
        '~(?<![\w\-])((?:' . self::SECRET_NAME . ')["\']?\s*(?:=>|[=:])\s*)(?!["\']?\[REDACTED)(?:' . self::VALUE . ')~i' => '$1' . self::HIDDEN,
        // Tokens that are recognised without a name
        '~\beyJ[\w\-]{8,}\.[\w\-]{8,}\.[\w\-]{8,}~' => self::HIDDEN,
        '~\b(?:sk|pk|rk|ghp|gho|glpat|xoxb|xoxp|tk2)[_\-][\w\-]{12,}~' => self::HIDDEN,
    ];

    public static function clean(#[SensitiveParameter] string $text): string
    {
        // Without any of these characters no pattern can match.
        if (\strpbrk($text, '=:._-') === false && \stripos($text, 'bearer') === false && \stripos($text, 'basic') === false) {
            return $text;
        }

        foreach (self::PATTERNS as $pattern => $replacement) {
            $cleaned = \preg_replace($pattern, $replacement, $text);
            if ($cleaned === null) {
                // Better no text than a text that may hold a password.
                return '[text hidden: it could not be checked for secrets]';
            }
            $text = $cleaned;
        }

        return $text;
    }
}
