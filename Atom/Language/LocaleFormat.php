<?php

declare(strict_types=1);

namespace Atom\Language;

use Atom\Config\Settings;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use IntlDateFormatter;
use IntlListFormatter;
use InvalidArgumentException;
use LogicException;
use NumberFormatter;

/**
 * Numbers, money and dates written as people write them in one language: `Atom::$app->translator->format()`.
 *
 *     $format->number(1234.5)             // pl: 1234,5       en: 1,234.5
 *     $format->money('1234.50', 'PLN')    // pl: 1234,50 zł   en: PLN 1,234.50
 *     $format->date($order->createdAt)    // pl: 26 gru 2026  en: Dec 26, 2026
 *     $format->ago($comment->addedAt)     // pl: 3 godziny temu
 *
 * It needs the PHP extension intl. Results are not escaped for HTML and may contain spaces that do not break a line.
 */
final class LocaleFormat
{
    private const array STYLES = [
        'none' => IntlDateFormatter::NONE,
        'short' => IntlDateFormatter::SHORT,
        'medium' => IntlDateFormatter::MEDIUM,
        'long' => IntlDateFormatter::LONG,
        'full' => IntlDateFormatter::FULL,
    ];

    /** @var array<string, IntlDateFormatter> */
    private array $dates = [];

    private readonly DateTimeZone $zone;

    /**
     * @param string $zone Time zone in which dates are shown; empty means the one from `app.toTimezone`
     */
    public function __construct(
        public readonly string $locale,
        private readonly TranslatorInterface $translator,
        string $zone = '',
    ) {
        if (!\extension_loaded('intl')) {
            throw new LogicException('Numbers and dates in many languages need the PHP extension intl. Switch it on in php.ini.');
        }
        try {
            $this->zone = new DateTimeZone(self::zoneToShow($zone));
        } catch (Exception $e) {
            throw new InvalidArgumentException("\"{$zone}\" is not a time zone. Write for example Europe/Warsaw.", previous: $e);
        }
    }

    /**
     * @return string Name of the time zone in which the application shows dates
     */
    public static function zoneToShow(string $zone): string
    {
        // PHP itself always works in UTC, so its default zone is not the one people should see.
        return $zone !== '' ? $zone : (\defined('ATOM_TIMEZONE') ? Settings::text(\ATOM_TIMEZONE) : \date_default_timezone_get());
    }

    /**
     * @param int|float|string $number A text must be a number with a dot, as from a database
     * @param int|null $decimals Exactly so many digits after the comma; null leaves up to three that are needed
     */
    public function number(int|float|string $number, ?int $decimals = null): string
    {
        return $this->write(new NumberFormatter($this->locale, NumberFormatter::DECIMAL), $number, $decimals);
    }

    /**
     * @param int|float|string $share 0.25 means 25%
     */
    public function percent(int|float|string $share, int $decimals = 0): string
    {
        return $this->write(new NumberFormatter($this->locale, NumberFormatter::PERCENT), $share, $decimals);
    }

    /**
     * @param int|float|string $amount In whole units, not in cents
     * @param string $currency Three letters, such as `PLN`
     */
    public function money(int|float|string $amount, string $currency): string
    {
        if (\preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new InvalidArgumentException("\"{$currency}\" is not a currency. Write three letters, for example PLN.");
        }
        $written = new NumberFormatter($this->locale, NumberFormatter::CURRENCY)->formatCurrency(self::toNumber($amount), $currency);

        return $written === false ? throw new LogicException("The currency {$currency} cannot be written in the language {$this->locale}.") : $written;
    }

    /**
     * @param DateTimeInterface|int|string $date An object, Unix time or a text. A text with a time is in UTC,
     *     as in the database; a text with a date only stays on the same day
     * @param 'short'|'medium'|'long'|'full' $style
     */
    public function date(DateTimeInterface|int|string $date, string $style = 'medium'): string
    {
        return $this->writeDate($date, $style, 'none');
    }

    /**
     * @param 'short'|'medium'|'long'|'full' $style
     */
    public function time(DateTimeInterface|int|string $date, string $style = 'short'): string
    {
        return $this->writeDate($date, 'none', $style);
    }

    /**
     * @param 'short'|'medium'|'long'|'full' $dateStyle
     * @param 'short'|'medium'|'long'|'full' $timeStyle
     */
    public function dateTime(DateTimeInterface|int|string $date, string $dateStyle = 'medium', string $timeStyle = 'short'): string
    {
        return $this->writeDate($date, $dateStyle, $timeStyle);
    }

    /**
     * How long ago, or in how much time: `3 godziny temu`, `za 2 dni`.
     */
    public function ago(DateTimeInterface|int|string $date, ?int $now = null): string
    {
        $seconds = ($now ?? \time()) - $this->toDate($date)->getTimestamp();
        $age = \abs($seconds);
        [$unit, $count] = match (true) {
            $age < 60 => ['', 0],
            $age < 3600 => ['minute', \intdiv($age, 60)],
            $age < 86_400 => ['hour', \intdiv($age, 3600)],
            $age < 2_592_000 => ['day', \intdiv($age, 86_400)],
            $age < 31_536_000 => ['month', \intdiv($age, 2_592_000)],
            default => ['year', \intdiv($age, 31_536_000)],
        };

        return $unit === ''
            ? $this->translator->text('atom.relative.now', [], $this->locale)
            : $this->translator->text('atom.relative.' . ($seconds > 0 ? 'past' : 'future') . ".{$unit}", ['count' => $count], $this->locale);
    }

    /**
     * @param list<string> $items
     * @return string For example `jabłka, gruszki i śliwki`
     */
    public function list(array $items): string
    {
        $written = $items === [] ? '' : new IntlListFormatter($this->locale)->format($items);

        return $written === false ? throw new LogicException("A list cannot be written in the language {$this->locale}.") : $written;
    }

    private function write(NumberFormatter $formatter, int|float|string $number, ?int $decimals): string
    {
        if ($decimals !== null) {
            $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, \clamp($decimals, 0, 20));
        }
        $written = $formatter->format(self::toNumber($number));

        return $written === false ? throw new LogicException("The number {$number} cannot be written in the language {$this->locale}.") : $written;
    }

    private function writeDate(DateTimeInterface|int|string $date, string $dateStyle, string $timeStyle): string
    {
        foreach ([$dateStyle, $timeStyle] as $style) {
            if (!isset(self::STYLES[$style])) {
                throw new InvalidArgumentException("There is no style of dates \"{$style}\". Use short, medium, long or full.");
            }
        }
        $written = ($this->dates["{$dateStyle}|{$timeStyle}"] ??= new IntlDateFormatter(
            $this->locale,
            self::STYLES[$dateStyle],
            self::STYLES[$timeStyle],
            $this->zone,
        ))->format($this->toDate($date));

        return $written === false ? throw new LogicException("The date cannot be written in the language {$this->locale}.") : $written;
    }

    private function toDate(DateTimeInterface|int|string $date): DateTimeInterface
    {
        if ($date instanceof DateTimeInterface) {
            return $date;
        }
        if (\is_int($date)) {
            return new DateTimeImmutable("@{$date}");
        }
        if (\preg_match('/^\d{4}-\d{2}-\d{2}/', $date) !== 1) {
            // Words such as "tomorrow" or an empty text would silently give some date.
            throw new InvalidArgumentException("\"{$date}\" is not a date. Write it as 2026-12-31 or 2026-12-31 18:00.");
        }

        try {
            return new DateTimeImmutable($date, \strlen($date) === 10 ? $this->zone : null);
        } catch (Exception $e) {
            throw new InvalidArgumentException("\"{$date}\" is not a date. Write it as 2026-12-31 or 2026-12-31 18:00.", previous: $e);
        }
    }

    private static function toNumber(int|float|string $number): int|float
    {
        if (!\is_numeric($number) || !\is_finite((float) $number)) {
            throw new InvalidArgumentException(\var_export($number, true) . ' is not a number.');
        }

        return \is_string($number) ? $number + 0 : $number;
    }
}
