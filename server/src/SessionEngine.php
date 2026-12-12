<?php

declare(strict_types=1);

namespace Chronik;

/**
 * Turns raw spans into activity. Nothing is stored: the idle threshold can change
 * and applies to the whole history.
 *
 * A span is ['device', 'start', 'end', 'n', 'end_reason'], times in ms, with an optional 'app'.
 * An interval is ['start', 'end', 'input' => bool, 'app' => ?string].
 */
final class SessionEngine
{
    private const HARD_STOPS = ['lock', 'sleep'];
    // Spans end at the last input and the next one starts at the next poll: a few seconds apart is no pause.
    private const BRIEF_GAP_MS = 60000;

    /** @return array<string, list<array>> intervals per device */
    public function perDevice(array $spans, int $thresholdMs): array
    {
        $byDevice = [];
        foreach ($spans as $span) {
            $byDevice[$span['device']][] = $span;
        }
        $result = [];
        foreach ($byDevice as $device => $deviceSpans) {
            usort($deviceSpans, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
            $result[$device] = $this->deviceIntervals($deviceSpans, $thresholdMs);
        }
        return $result;
    }

    private function deviceIntervals(array $spans, int $thresholdMs): array
    {
        $intervals = [];
        $session = [];
        $polls = 0;
        $previous = null;
        foreach ($spans as $span) {
            $start = $span['start'];
            if ($previous !== null) {
                // Spans are sorted by start: overlaps are cut so that time is never counted twice.
                if ($span['end'] <= $previous['end']) {
                    $polls += $span['n'];
                    continue;
                }
                $start = max($start, $previous['end']);
                $gap = $start - $previous['end'];
                $break = $gap > $thresholdMs || in_array($previous['end_reason'], self::HARD_STOPS, true);
                if ($break) {
                    array_push($intervals, ...$this->keep($session, $polls));
                    $session = [];
                    $polls = 0;
                } elseif ($gap > 0) {
                    $session[] = [
                        'start' => $previous['end'], 'end' => $start,
                        'input' => $gap <= self::BRIEF_GAP_MS, 'app' => $previous['app'] ?? null,
                    ];
                }
            }
            $session[] = ['start' => $start, 'end' => $span['end'], 'input' => true, 'app' => $span['app'] ?? null];
            $polls += $span['n'];
            $previous = $span;
        }
        array_push($intervals, ...$this->keep($session, $polls));
        return $intervals;
    }

    /** A whole session with a single input is a bumped desk, not work; a single quiet span inside a session is reading. */
    private function keep(array $session, int $polls): array
    {
        return $polls >= 2 ? $session : [];
    }

    /** Merges devices so that simultaneous activity counts once, and input beats gap. */
    public function union(array $perDevice): array
    {
        $all = array_merge(...array_values($perDevice) ?: [[]]);
        usort($all, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $points = [];
        foreach ($all as $interval) {
            $points[$interval['start']] = true;
            $points[$interval['end']] = true;
        }
        $points = array_keys($points);
        sort($points);

        $result = [];
        $active = [];
        $next = 0;
        $total = count($all);
        $count = count($points);
        for ($i = 0; $i + 1 < $count; $i++) {
            [$from, $to] = [$points[$i], $points[$i + 1]];
            while ($next < $total && $all[$next]['start'] <= $from) {
                $active[] = $all[$next++];
            }
            $active = array_filter($active, static fn (array $interval): bool => $interval['end'] > $from);
            if ($active === []) {
                continue;
            }
            $input = in_array(true, array_column($active, 'input'), true);
            $last = array_key_last($result);
            if ($last !== null && $result[$last]['end'] === $from && $result[$last]['input'] === $input) {
                $result[$last]['end'] = $to;
            } else {
                $result[] = ['start' => $from, 'end' => $to, 'input' => $input];
            }
        }
        return $result;
    }

    /**
     * Cuts sorted intervals along consecutive days.
     *
     * @param list<array{0: int, 1: int}> $bounds start and end of each day, in order
     * @return array<int, list<array>> intervals per index of $bounds
     */
    public function split(array $intervals, array $bounds): array
    {
        $days = array_fill_keys(array_keys($bounds), []);
        $first = 0;
        $count = count($bounds);
        foreach ($intervals as $interval) {
            while ($first < $count && $bounds[$first][1] <= $interval['start']) {
                $first++;
            }
            for ($i = $first; $i < $count && $bounds[$i][0] < $interval['end']; $i++) {
                $days[$i][] = [
                    'start' => max($interval['start'], $bounds[$i][0]),
                    'end' => min($interval['end'], $bounds[$i][1]),
                ] + $interval;
            }
        }
        return $days;
    }

    public function summarize(array $intervals): array
    {
        $summary = ['active_ms' => 0, 'first_ms' => null, 'last_ms' => null, 'amplitude_ms' => 0, 'pause_ms' => 0];
        foreach ($intervals as $interval) {
            $summary['active_ms'] += $interval['end'] - $interval['start'];
            $summary['first_ms'] = min($summary['first_ms'] ?? PHP_INT_MAX, $interval['start']);
            $summary['last_ms'] = max($summary['last_ms'] ?? 0, $interval['end']);
        }
        if ($summary['first_ms'] !== null) {
            $summary['amplitude_ms'] = $summary['last_ms'] - $summary['first_ms'];
            $summary['pause_ms'] = $summary['amplitude_ms'] - $summary['active_ms'];
        }
        return $summary;
    }
}
