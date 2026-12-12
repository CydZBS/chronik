<?php

declare(strict_types=1);

namespace Chronik;

/** Reads a list of days from Report the way the dashboard shows them. Nothing here touches the database. */
final class Insights
{
    private const HOUR_MS = 3_600_000;
    // Under five minutes a day or an evening is a glance at a screen, not work.
    public const MIN_WORK_MS = 300_000;
    public const NOTES = ['a' => 'Plus de 9h', 'b' => 'Soirée après 20h', 'c' => 'Nuit après minuit', 'd' => 'Week-end travaillé'];

    public function __construct(
        private int $morningHour = 7,
        private int $eveningHour = 20,
        private int $longDayMs = 9 * self::HOUR_MS,
        public readonly int $cutHour = 4,
    ) {
    }

    public function isOffHours(int $weekday, int $hour): bool
    {
        return $weekday >= 6 || $hour < $this->morningHour || $hour >= $this->eveningHour;
    }

    public function offMs(array $day): int
    {
        $off = 0;
        foreach ($day['hours'] as $hour => $ms) {
            $off += $this->isOffHours($day['weekday'], $hour) ? $ms : 0;
        }
        return $off;
    }

    public function worked(array $day): bool
    {
        return $day['total']['active_ms'] >= self::MIN_WORK_MS;
    }

    /** @return list<string> keys of NOTES */
    public function notes(array $day): array
    {
        if (!$this->worked($day)) {
            return [];
        }
        $evening = array_sum(array_slice($day['hours'], $this->eveningHour));
        $night = array_sum(array_slice($day['hours'], 0, $this->cutHour));
        return array_keys(array_filter([
            'a' => $day['total']['active_ms'] > $this->longDayMs,
            'b' => $evening >= self::MIN_WORK_MS,
            'c' => $night >= self::MIN_WORK_MS,
            'd' => $day['weekday'] >= 6,
        ]));
    }

    /** @return array{0: int, 1: int} minutes bounding every strip, never tighter than the working hours */
    public function window(array $days, Calendar $calendar): array
    {
        $start = ($this->morningHour - 1) * 60;
        $end = ($this->eveningHour + 2) * 60;
        foreach ($days as $day) {
            if ($day['total']['first_ms'] !== null) {
                $start = min($start, $calendar->clock($day['total']['first_ms'], $day['date']));
                $end = max($end, $calendar->clock($day['total']['last_ms'], $day['date']));
            }
        }
        return [intdiv($start, 60) * 60, (int) ceil($end / 60) * 60];
    }

    public function summary(array $days): array
    {
        $summary = ['active_ms' => 0, 'off_ms' => 0, 'days' => count($days), 'worked' => 0, 'amplitude_ms' => 0, 'events_ms' => 0, 'away_ms' => 0];
        $notes = array_fill_keys(array_keys(self::NOTES), 0);
        $kinds = [];
        foreach ($days as $day) {
            $summary['active_ms'] += $day['total']['active_ms'];
            $summary['events_ms'] += $day['events_ms'] ?? 0;
            $summary['away_ms'] += $day['total']['active_ms'] - ($day['pc_ms'] ?? $day['total']['active_ms']);
            foreach ($day['kinds'] ?? [] as $kind => $row) {
                $kinds[$kind] ??= ['ms' => 0, 'away_ms' => 0, 'events' => []];
                $kinds[$kind]['ms'] += $row['ms'];
                $kinds[$kind]['away_ms'] += $row['away_ms'];
                $kinds[$kind]['events'] += array_fill_keys($row['events'], true);
            }
            $summary['off_ms'] += $this->offMs($day);
            if ($this->worked($day)) {
                $summary['worked']++;
                $summary['amplitude_ms'] += $day['total']['amplitude_ms'];
            }
            foreach ($this->notes($day) as $note) {
                $notes[$note]++;
            }
        }
        $summary['notes'] = $notes;
        // An event split by the day cut is still one event.
        $summary['kinds'] = array_map(static fn (array $row): array => ['count' => count($row['events'])] + $row, $kinds);
        $summary['per_worked_ms'] = $summary['worked'] === 0 ? 0 : intdiv($summary['active_ms'], $summary['worked']);
        $summary['amplitude_avg_ms'] = $summary['worked'] === 0 ? 0 : intdiv($summary['amplitude_ms'], $summary['worked']);
        return $summary;
    }

    /** @return array<int, array> per weekday, 1 to 7: averages over every such day, worked or not */
    public function weekdays(array $days): array
    {
        $rows = array_fill(1, 7, ['days' => 0, 'worked' => 0, 'active_ms' => 0]);
        foreach ($days as $day) {
            $row = &$rows[$day['weekday']];
            $row['days']++;
            $row['worked'] += $this->worked($day) ? 1 : 0;
            $row['active_ms'] += $day['total']['active_ms'];
            unset($row);
        }
        foreach ($rows as &$row) {
            $row['per_worked_ms'] = $row['worked'] === 0 ? 0 : intdiv($row['active_ms'], $row['worked']);
            $row['active_ms'] = $row['days'] === 0 ? 0 : intdiv($row['active_ms'], $row['days']);
        }
        return $rows;
    }

    /** @return array<int, array<int, int>> average active ms per weekday, then per wall-clock hour */
    public function heat(array $days): array
    {
        $heat = array_fill(1, 7, array_fill(0, 24, 0));
        $counts = array_fill(1, 7, 0);
        foreach ($days as $day) {
            $counts[$day['weekday']]++;
            foreach ($day['hours'] as $hour => $ms) {
                $heat[$day['weekday']][$hour] += $ms;
            }
        }
        foreach ($heat as $weekday => $hours) {
            foreach ($hours as $hour => $ms) {
                $heat[$weekday][$hour] = $counts[$weekday] === 0 ? 0 : intdiv($ms, $counts[$weekday]);
            }
        }
        return $heat;
    }

    /** @return list<array> one summary per ISO week, oldest first, with its date range */
    public function weeks(array $days): array
    {
        $groups = [];
        foreach ($days as $day) {
            $groups[(new \DateTimeImmutable($day['date']))->format('o-\SW')][] = $day;
        }
        $weeks = [];
        foreach ($groups as $key => $group) {
            $weeks[] = $this->summary($group) + [
                'label' => substr($key, 5), 'from' => $group[0]['date'], 'to' => $group[array_key_last($group)]['date'],
            ];
        }
        return $weeks;
    }

    /** @return array<string, int> worked days in a row: the longest, and the one still running at the end */
    public function streaks(array $days): array
    {
        $longest = 0;
        $current = 0;
        foreach ($days as $day) {
            $current = $this->worked($day) ? $current + 1 : 0;
            $longest = max($longest, $current);
        }
        return ['longest' => $longest, 'current' => $current];
    }

    /** @return array{longest: ?array, latest: ?array, earliest: ?array} */
    public function records(array $days, Calendar $calendar): array
    {
        $records = ['longest' => null, 'latest' => null, 'earliest' => null];
        foreach (array_filter($days, $this->worked(...)) as $day) {
            $last = $calendar->clock($day['total']['last_ms'], $day['date']);
            $first = $calendar->clock($day['total']['first_ms'], $day['date']);
            if ($records['longest'] === null || $day['total']['active_ms'] > $records['longest']['total']['active_ms']) {
                $records['longest'] = $day;
            }
            if ($records['latest'] === null || $last > $calendar->clock($records['latest']['total']['last_ms'], $records['latest']['date'])) {
                $records['latest'] = $day;
            }
            if ($records['earliest'] === null || $first < $calendar->clock($records['earliest']['total']['first_ms'], $records['earliest']['date'])) {
                $records['earliest'] = $day;
            }
        }
        return $records;
    }

    /**
     * @return list<array> time per application, most used first. Simultaneous time on two PCs
     * counts for both here: an application has no single owner across devices.
     */
    public function apps(array $days): array
    {
        $totals = [];
        foreach ($days as $day) {
            foreach ($day['apps'] as $key => $ms) {
                $totals[$key] = ($totals[$key] ?? 0) + $ms;
            }
        }
        $rows = [];
        foreach ($totals as $key => $ms) {
            [$device, $app, $profile] = array_pad(explode("\0", $key), 3, '');
            // A Chrome profile folder means something else on each PC; any other application adds up.
            $device = $profile === '' ? '' : $device;
            $id = $device . "\0" . $app . "\0" . $profile;
            $rows[$id] ??= ['device' => $device, 'app' => $app, 'profile' => $profile, 'ms' => 0];
            $rows[$id]['ms'] += $ms;
        }
        usort($rows, static fn (array $a, array $b): int => $b['ms'] <=> $a['ms']);
        return $rows;
    }
}
