<?php

declare(strict_types=1);

namespace Chronik;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Logical days: a day starts at the cut hour, local time, so 01:00 stays on the evening before.
 * Local time is the zone the owner was in that day: the default one, or the last change on or
 * before the date. A day that changes zone is shorter or longer, never overlapping its neighbours.
 */
final class Calendar
{
    private DateTimeZone $zone;
    /** @var array<string, DateTimeZone> zone from each date on, oldest first */
    private array $changes = [];

    /** @param array<string, string> $changes zone name from each date on */
    public function __construct(string $timezone, private int $cutHour, array $changes = [])
    {
        $this->zone = new DateTimeZone($timezone);
        ksort($changes);
        foreach ($changes as $date => $zone) {
            $this->parse($date);
            $this->changes[$date] = new DateTimeZone($zone);
        }
    }

    public function zoneOf(string $date): DateTimeZone
    {
        $zone = $this->zone;
        foreach ($this->changes as $from => $changed) {
            if ($from > $date) {
                break;
            }
            $zone = $changed;
        }
        return $zone;
    }

    /** @return array{0: int, 1: int} start and end in ms, 23 or 25 hours long around clock changes */
    public function dayBounds(string $date): array
    {
        $next = $this->addDays($date, 1);
        return [$this->cutOf($date), $this->cutOf($next)];
    }

    public function dateOf(int $ms): string
    {
        $local = (new DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone($this->zone);
        $date = $local->modify(sprintf('-%d hours', $this->cutHour))->format('Y-m-d');
        // The default zone gives a first guess; another zone moves it by a day at most.
        while ($ms < $this->cutOf($date)) {
            $date = $this->addDays($date, -1);
        }
        while ($ms >= $this->cutOf($this->addDays($date, 1))) {
            $date = $this->addDays($date, 1);
        }
        return $date;
    }

    public function addDays(string $date, int $days): string
    {
        return $this->parse($date)->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    /** @return list<string> every date from $from to $to included */
    public function range(string $from, string $to): array
    {
        $dates = [];
        for ($date = $from; $date <= $to; $date = $this->addDays($date, 1)) {
            $dates[] = $date;
        }
        return $dates;
    }

    /** @return int 1 for Monday to 7 for Sunday */
    public function weekday(string $date): int
    {
        return (int) $this->parse($date)->format('N');
    }

    /** Wall-clock minutes since midnight of $date: 01:00 the next morning is 1500, on a clock-change day too. */
    public function clock(int $ms, string $date): int
    {
        $local = (new DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone($this->zoneOf($date));
        $days = (int) $this->parse($date)->diff($this->parse($local->format('Y-m-d')))->format('%r%a');
        return $days * 1440 + (int) $local->format('G') * 60 + (int) $local->format('i');
    }

    /**
     * @param list<array{start: int, end: int}> $intervals
     * @return array<int, int> ms per wall-clock hour, 0 to 23. Each hour boundary is read from the
     * clock again: around a clock change, real time and wall-clock time part ways. The day back from
     * a zone further east runs past the next cut: those extra hours go to the last night hour rather
     * than onto the morning of the same day.
     */
    public function hours(array $intervals, string $date): array
    {
        $hours = array_fill(0, 24, 0);
        foreach ($intervals as $interval) {
            $cursor = $interval['start'];
            while ($cursor < $interval['end']) {
                $minute = $this->clock($cursor, $date);
                $next = min($interval['end'], $cursor + 3_600_000 - ($minute % 60) * 60000 - $cursor % 60000);
                $hours[min(intdiv($minute, 60), 23 + $this->cutHour) % 24] += $next - $cursor;
                $cursor = $next;
            }
        }
        return $hours;
    }

    public function formatTime(int $ms): string
    {
        return (new DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone($this->zoneOf($this->dateOf($ms)))->format('H:i');
    }

    /** "Bangkok" when the date is not in the default zone, empty otherwise. */
    public function placeOf(string $date): string
    {
        $name = $this->zoneOf($date)->getName();
        if ($name === $this->zone->getName()) {
            return '';
        }
        $city = strrchr($name, '/');
        return str_replace('_', ' ', $city === false ? $name : substr($city, 1));
    }

    /** The cut hour of $date in the zone of that date. */
    private function cutOf(string $date): int
    {
        $this->parse($date);
        return (new DateTimeImmutable(sprintf('%s %02d:00:00', $date, $this->cutHour), $this->zoneOf($date)))->getTimestamp() * 1000;
    }

    private function parse(string $date): DateTimeImmutable
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->zone);
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('invalid date');
        }
        return $day;
    }
}
