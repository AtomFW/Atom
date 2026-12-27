<?php

declare(strict_types=1);

namespace Atom\DateTime;

use Atom\Config\Settings;
use Carbon\Carbon;
use Carbon\Month;
use Carbon\WeekDay;
use Closure;
use DateTimeInterface;
use Override;
use Stringable;
use Time\Duration;

/**
 * Atom DateTime wrapper around Carbon with native PHP 8.6 `\Time\Duration` interoperability.
 *
 * @method string native(DateTimeInterface|WeekDay|Month|string|int|float|null $other = null)
 * @method string atom(DateTimeInterface|WeekDay|Month|string|int|float|null $other = null)
 * @method string toAtom(DateTimeInterface|WeekDay|Month|string|int|float|null $other = null)
 * @method string nativeDate(DateTimeInterface|WeekDay|Month|string|int|float|null $other = null)
 * @method string atomDate(DateTimeInterface|WeekDay|Month|string|int|float|null $other = null)
 * @method string toAtomDate(DateTimeInterface|WeekDay|Month|string|int|float|null $other = null)
 * @method string nativeTime(DateTimeInterface|WeekDay|Month|string|int|float|null $other = null)
 * @method string atomTime(DateTimeInterface|WeekDay|Month|string|int|float|null $other = null)
 * @method string toAtomTime(DateTimeInterface|WeekDay|Month|string|int|float|null $other = null)
 * @method string sqlDatetime(DateTimeInterface|WeekDay|Month|string|int|float|null $other = null)
 * @method string toSQL(DateTimeInterface|WeekDay|Month|string|int|float|null $other = null)
 */
final class DateTime extends Carbon implements Stringable
{
    private static bool $isSetConfig = false;
    private static bool $isSetDefine = false;
    private static bool $isSetMacro = false;

    public static function setGlobalDefine(object $config): void
    {
        if (self::$isSetDefine) {
            return;
        }

        $settings = Settings::of(\get_object_vars($config));
        if (!\defined('ATOM_TIMEZONE')) {
            \define('ATOM_TIMEZONE', $settings->string('timezone'));
        }
        if (!\defined('ATOM_DATETIME')) {
            \define('ATOM_DATETIME', $settings->string('datetime'));
        }
        if (!\defined('ATOM_DATE')) {
            \define('ATOM_DATE', $settings->string('date'));
        }
        if (!\defined('ATOM_TIME')) {
            \define('ATOM_TIME', $settings->string('time'));
        }
        if (!\defined('ATOM_LOCAE')) {
            \define('ATOM_LOCAE', $settings->string('locale'));
        }
        if (!\defined('ATOM_LOCALE')) {
            \define('ATOM_LOCALE', $settings->string('locale'));
        }

        self::$isSetDefine = true;
    }

    public static function setDefaultLocale(): void
    {
        if (self::$isSetConfig) {
            return;
        }

        \date_default_timezone_set('UTC');

        $locale = self::globalLocale('');
        if ($locale !== '') {
            parent::setLocale($locale);
        }

        self::$isSetConfig = true;
    }

    public function setDefaultTimezone(): bool
    {
        if (\defined('ATOM_TIMEZONE')) {
            $timezone = self::globalSetting('ATOM_TIMEZONE', 'UTC');
            $this->timezone($timezone);
            $this->settings([
                'toStringFormat' => self::globalSetting('ATOM_DATETIME', 'Y-m-d H:i:s'),
                'dateFormat' => self::globalSetting('ATOM_DATE', 'Y-m-d'),
                'timeFormat' => self::globalSetting('ATOM_TIME', 'H:i:s'),
                'locale' => self::globalLocale('en'),
                'timezone' => $timezone,
            ]);
            return true;
        }

        return false;
    }

    public static function setMacro(): bool
    {
        if (self::$isSetMacro) {
            return false;
        }

        $formatter = static function (string $constant, string $default): Closure {
            return function (DateTimeInterface|WeekDay|Month|string|int|float|null $other = null) use ($constant, $default): string {
                $date = self::parse($other);
                $date->locale(self::globalLocale('en'));

                return $date->timezone(self::globalSetting('ATOM_TIMEZONE', 'UTC'))->format(self::globalSetting($constant, $default));
            };
        };
        $formatDateTime = $formatter('ATOM_DATETIME', 'Y-m-d H:i:s');
        $formatDate = $formatter('ATOM_DATE', 'Y-m-d');
        $formatTime = $formatter('ATOM_TIME', 'H:i:s');

        $formatSql = function (DateTimeInterface|WeekDay|Month|string|int|float|null $other = null): string {
            return self::parse($other)->format('Y-m-d H:i:s.u');
        };

        foreach (['native', 'atom', 'toAtom'] as $macroName) {
            parent::macro($macroName, $formatDateTime);
        }
        foreach (['nativeDate', 'atomDate', 'toAtomDate'] as $macroName) {
            parent::macro($macroName, $formatDate);
        }
        foreach (['nativeTime', 'atomTime', 'toAtomTime'] as $macroName) {
            parent::macro($macroName, $formatTime);
        }
        foreach (['sqlDatetime', 'toSQL'] as $macroName) {
            parent::macro($macroName, $formatSql);
        }

        self::$isSetMacro = true;
        return true;
    }

    /**
     * Computes the exact elapsed PHP 8.6 `\Time\Duration` between `$this` and `$other`.
     */
    public function durationUntil(DateTimeInterface $other): Duration
    {
        $microDiff = ((int) $other->format('U')) * 1_000_000 + (int) $other->format('u')
            - (((int) $this->format('U')) * 1_000_000 + (int) $this->format('u'));

        return Duration::fromMicroseconds($microDiff);
    }

    #[Override]
    public function __toString(): string
    {
        return $this->format(self::globalSetting('ATOM_DATETIME', 'Y-m-d H:i:s'));
    }

    /**
     * Value of a constant made by `setGlobalDefine()`, or the default when it does not exist.
     */
    private static function globalSetting(string $constant, string $default): string
    {
        return \defined($constant) ? Settings::of([\constant($constant)])->string('0', $default) : $default;
    }

    private static function globalLocale(string $default): string
    {
        return self::globalSetting('ATOM_LOCALE', self::globalSetting('ATOM_LOCAE', $default));
    }
}
