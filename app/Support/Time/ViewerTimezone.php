<?php

namespace App\Support\Time;

use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Support\Facades\Date;

/**
 * The timezone of whoever is looking at the page.
 *
 * Timestamps are stored in UTC, but "today" and "per day" only mean something in the
 * viewer's own day. The browser reports its timezone in a cookie; without a usable one
 * (first visit, queued job, command) the application timezone applies.
 */
final class ViewerTimezone
{
    /** Written by resources/js/hooks/use-timezone-sync.ts, and exempt from encryption. */
    public const COOKIE = 'timezone';

    /** Names browsers still report for zones that have since been renamed. */
    private const RENAMED = [
        'America/Buenos_Aires' => 'America/Argentina/Buenos_Aires',
        'America/Godthab' => 'America/Nuuk',
        'America/Indianapolis' => 'America/Indiana/Indianapolis',
        'Asia/Calcutta' => 'Asia/Kolkata',
        'Asia/Katmandu' => 'Asia/Kathmandu',
        'Asia/Rangoon' => 'Asia/Yangon',
        'Asia/Saigon' => 'Asia/Ho_Chi_Minh',
        'Atlantic/Faeroe' => 'Atlantic/Faroe',
        'Europe/Kiev' => 'Europe/Kyiv',
    ];

    /**
     * The timezone name, always one PHP knows and therefore safe to place in SQL.
     */
    public static function name(): string
    {
        $cookie = app()->bound('request') ? (request()->cookies->all()[self::COOKIE] ?? null) : null;

        if (! is_string($cookie)) {
            return self::fallback();
        }

        $name = self::RENAMED[$cookie] ?? $cookie;

        return in_array($name, DateTimeZone::listIdentifiers(), true) ? $name : self::fallback();
    }

    /**
     * The current moment on the viewer's clock.
     *
     * Convert back with utc() before binding to a query: the database holds UTC and the
     * offset is dropped when a date is bound.
     */
    public static function now(): CarbonInterface
    {
        return Date::now(self::name());
    }

    /**
     * A stored UTC timestamp as ISO 8601 with the viewer's offset.
     */
    public static function iso(?string $utc): ?string
    {
        return $utc === null
            ? null
            : Date::parse($utc, 'UTC')->setTimezone(self::name())->toIso8601String();
    }

    /**
     * SQL that turns a stored UTC timestamp into the viewer's local one.
     *
     * @param  string  $expression  Trusted SQL, never user input.
     */
    public static function sql(string $expression): string
    {
        $name = self::name();

        // The column carries no zone, so it is first declared UTC, then converted.
        return $name === 'UTC'
            ? $expression
            : "({$expression} AT TIME ZONE 'UTC' AT TIME ZONE '{$name}')";
    }

    /**
     * SQL for the viewer's calendar day of a stored UTC timestamp.
     *
     * @param  string  $expression  Trusted SQL, never user input.
     */
    public static function sqlDate(string $expression): string
    {
        return 'CAST('.self::sql($expression).' AS DATE)';
    }

    /**
     * The timezone used when the browser has not reported one. Laravel sets PHP's
     * default from config('app.timezone').
     */
    private static function fallback(): string
    {
        return date_default_timezone_get();
    }
}
