<?php

declare(strict_types=1);

namespace Chronik;

use PDO;

final class Report
{
    private const DAY_MS = 86_400_000;
    private const DEFAULT_THRESHOLD_MIN = 5;
    // Long periods are read by chunks: a year of spans does not fit in PHP's memory at once.
    private const CHUNK_DAYS = 31;

    private Events $events;

    public function __construct(
        private PDO $db,
        private Calendar $calendar,
        private SessionEngine $engine = new SessionEngine(),
    ) {
        $this->events = new Events($db, $calendar);
    }

    public static function thresholdMs(?string $minutes): int
    {
        $value = filter_var($minutes, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return ($value === false ? self::DEFAULT_THRESHOLD_MIN : $value) * 60000;
    }

    public function day(string $date): array
    {
        return $this->days($date, $date)[0];
    }

    /**
     * @param bool $timeline false drops the intervals of each day: a long period only needs its hours
     * @return list<array> one entry per date from $from to $to, days without activity included
     */
    public function days(string $from, string $to, bool $timeline = true): array
    {
        $threshold = self::thresholdMs(Db::setting($this->db, 'idle_threshold_min'));
        $days = [];
        foreach (array_chunk($this->calendar->range($from, $to), self::CHUNK_DAYS) as $dates) {
            array_push($days, ...$this->chunk($dates, $threshold, $timeline));
        }
        return $days;
    }

    /** The first day measured by a PC or holding an event entered by hand. */
    public function firstDate(): ?string
    {
        $first = $this->db->query('SELECT MIN(start_ms) FROM spans')->fetchColumn();
        $starts = array_filter([$first === null ? null : (int) $first, $this->events->firstMs()], is_int(...));
        return $starts === [] ? null : $this->calendar->dateOf(min($starts));
    }

    private function chunk(array $dates, int $threshold, bool $timeline): array
    {
        $bounds = array_map($this->calendar->dayBounds(...), $dates);
        // One day of margin: a session crossing the day cut must merge the same way on both sides.
        $spans = $this->spans($bounds[0][0] - self::DAY_MS, $bounds[array_key_last($bounds)][1] + self::DAY_MS);

        $byDay = [];
        foreach ($this->engine->perDevice($spans, $threshold) as $device => $intervals) {
            foreach ($this->engine->split($intervals, $bounds) as $index => $dayIntervals) {
                if ($dayIntervals !== []) {
                    $byDay[$index][$device] = $dayIntervals;
                }
            }
        }

        $events = $this->engine->split($this->events->between($bounds[0][0], $bounds[array_key_last($bounds)][1]), $bounds);

        $days = [];
        foreach ($dates as $index => $date) {
            $day = $this->summarizeDay($date, $byDay[$index] ?? [], $events[$index]);
            $days[] = $timeline ? $day : ['timeline' => [], 'events' => []] + $day;
        }
        return $days;
    }

    /**
     * The day's total is the union of the PCs and the events: a PC used during a meeting counts once.
     * The timeline keeps the PCs only, so that the strip can draw the events apart.
     */
    private function summarizeDay(string $date, array $perDevice, array $events): array
    {
        $devices = [];
        $apps = [];
        $sum = 0;
        foreach ($perDevice as $device => $intervals) {
            $devices[$device] = $this->engine->summarize($intervals);
            $sum += $devices[$device]['active_ms'];
            foreach ($intervals as $interval) {
                $key = $device . "\0" . ($interval['app'] ?? '');
                $apps[$key] = ($apps[$key] ?? 0) + $interval['end'] - $interval['start'];
            }
        }
        $pc = $this->engine->union($perDevice);
        $pcMs = $this->engine->summarize($pc)['active_ms'];
        $all = $events === [] ? $pc : $this->engine->union([$pc, $events]);
        return [
            'date' => $date,
            'weekday' => $this->calendar->weekday($date),
            'total' => $this->engine->summarize($all),
            'pc_ms' => $pcMs,
            'devices' => $devices,
            'overlap_ms' => $sum - $pcMs,
            'timeline' => $pc,
            'events' => $events,
            'events_ms' => $events === [] ? 0 : $this->engine->summarize($this->engine->union([$events]))['active_ms'],
            'kinds' => $this->kinds($events, $pc, $pcMs),
            'hours' => $this->calendar->hours($all, $date),
            'apps' => $apps,
        ];
    }

    /**
     * @return array<string, array{ms: int, away_ms: int, events: list<int>}> per kind of event: its time,
     * the part of it spent away from any PC, and which events it comes from
     */
    private function kinds(array $events, array $pc, int $pcMs): array
    {
        $byKind = [];
        foreach ($events as $slot) {
            $byKind[$slot['kind']][] = $slot;
        }
        $kinds = [];
        foreach ($byKind as $kind => $slots) {
            $union = $this->engine->union([$slots]);
            $kinds[$kind] = [
                'ms' => $this->engine->summarize($union)['active_ms'],
                'away_ms' => $this->engine->summarize($this->engine->union([$union, $pc]))['active_ms'] - $pcMs,
                'events' => array_values(array_unique(array_column($slots, 'event'))),
            ];
        }
        return $kinds;
    }

    private function spans(int $from, int $to): array
    {
        $stmt = $this->db->prepare(
            'SELECT d.name AS device, s.start_ms, s.end_ms, s.input_polls, s.app, s.profile, s.end_reason
             FROM spans s JOIN devices d ON d.id = s.device_id
             WHERE s.end_ms >= ? AND s.start_ms <= ?'
        );
        $stmt->execute([$from, $to]);
        $spans = [];
        foreach ($stmt as $row) {
            $spans[] = [
                'device' => $row['device'], 'start' => (int) $row['start_ms'], 'end' => (int) $row['end_ms'],
                'n' => (int) $row['input_polls'], 'end_reason' => $row['end_reason'],
                'app' => $row['app'] . "\0" . ($row['profile'] ?? ''),
            ];
        }
        return $spans;
    }
}
