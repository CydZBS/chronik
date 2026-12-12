<?php

declare(strict_types=1);

namespace Chronik;

use DateTimeImmutable;

/** French labels for durations and dates. */
final class Format
{
    private const DAYS = [1 => 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.', 'dim.'];
    public const LONG_DAYS = [1 => 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];
    public const SHORT_DAYS = [1 => 'Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];
    private const MONTHS = [1 => 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];

    public static function duration(int $ms): string
    {
        $minutes = (int) round($ms / 60000);
        return sprintf('%dh%02d', intdiv($minutes, 60), $minutes % 60);
    }

    public static function weekday(string $date): string
    {
        return self::DAYS[(int) (new DateTimeImmutable($date))->format('N')];
    }

    /** "26 oct.", "1er nov." */
    public static function shortDate(string $date): string
    {
        $day = new DateTimeImmutable($date);
        $number = (int) $day->format('j');
        return ($number === 1 ? '1er' : $number) . ' ' . self::MONTHS[(int) $day->format('n')];
    }

    /** "lun. 26 oct." */
    public static function date(string $date): string
    {
        return self::weekday($date) . ' ' . self::shortDate($date);
    }

    /** "26 oct. au 1er nov." */
    public static function range(string $from, string $to): string
    {
        return self::shortDate($from) . ' au ' . self::shortDate($to);
    }

    /** Minutes of a logical day as a clock reading: 1500 is 01:00. */
    public static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60) % 24, $minutes % 60);
    }

    /** "12 %", "moins de 1 %" */
    public static function percent(int $part, int $whole): string
    {
        if ($whole <= 0 || $part <= 0) {
            return "0\u{a0}%";
        }
        $value = (int) round($part / $whole * 100);
        return $value === 0 ? "moins de 1\u{a0}%" : $value . "\u{a0}%";
    }

    public static function plural(int $count, string $word): string
    {
        return $count . ' ' . $word . ($count > 1 ? 's' : '');
    }

    /** "1 jour travaillé", "2 jours travaillés" */
    public static function workedDays(int $count): string
    {
        return self::plural($count, 'jour') . ' ' . ($count > 1 ? 'travaillés' : 'travaillé');
    }

    /** "il y a 40 s", "il y a 3h" */
    public static function ago(int $ms): string
    {
        $seconds = (int) round($ms / 1000);
        return match (true) {
            $seconds < 60 => 'il y a ' . max(0, $seconds) . ' s',
            $seconds < 3600 => 'il y a ' . intdiv($seconds, 60) . ' min',
            $seconds < 172800 => 'il y a ' . intdiv($seconds, 3600) . 'h',
            default => 'il y a ' . intdiv($seconds, 86400) . ' jours',
        };
    }
}
