<?php

declare(strict_types=1);

namespace Chronik;

/**
 * Draws the charts as SVG on the server. Coordinates are percentages, so a chart fills its
 * column at any width while its text keeps its size. The CSP forbids inline styles: position
 * and size stay in SVG attributes, and colour stays in the stylesheet.
 */
final class Chart
{
    private const HOUR_MS = 3_600_000;
    // Labels must not touch on a phone: the charts share their width with nothing.
    private const MAX_LABELS = 7;
    private const MIN_WALL_DAYS = 21;

    /** One day along the hours of $window, with a mark where work happened. */
    public static function strip(array $day, array $window, Calendar $calendar, ?int $nowMs = null): string
    {
        [$from, $to] = $window;
        $x = static fn (int $minute): float => ($minute - $from) / ($to - $from) * 100;
        $svg = '<svg class="strip" width="100%" height="100%" aria-hidden="true">';
        for ($hour = (int) ceil($from / 60); $hour * 60 < $to; $hour += 3) {
            $svg .= self::vertical($x($hour * 60));
        }
        // Events first and a little taller: the PC marks drawn over them leave their outline visible.
        foreach ($day['events'] ?? [] as $slot) {
            $start = $calendar->clock($slot['start'], $day['date']);
            $end = $calendar->clock($slot['end'], $day['date']);
            $svg .= self::rect($x($start), 4, max(0.12, $x($end) - $x($start)), 92, 'class="event"' . self::tip(self::eventTip($slot, $start, $end)));
        }
        foreach ($day['timeline'] as $interval) {
            $start = $calendar->clock($interval['start'], $day['date']);
            $end = $calendar->clock($interval['end'], $day['date']);
            $length = $interval['end'] - $interval['start'];
            $tip = sprintf('%s à %s, %s', Format::clock($start), Format::clock($end), Format::duration($length));
            $tip = $interval['input'] ? $tip : 'Pause courte : ' . $tip;
            $svg .= self::rect($x($start), $interval['input'] ? 14 : 44, max(0.12, $x($end) - $x($start)), $interval['input'] ? 72 : 12, self::mark($interval['input']) . self::tip($tip));
        }
        if ($nowMs !== null) {
            $svg .= sprintf('<line x1="%1$.3f%%" x2="%1$.3f%%" y1="0" y2="100%%" class="now"/>', $x($calendar->clock($nowMs, $day['date'])));
        }
        return $svg . '</svg>';
    }

    /** @return string the hour labels above the strips */
    public static function ruler(array $window): string
    {
        [$from, $to] = $window;
        $svg = '<svg class="ruler" width="100%" height="20" aria-hidden="true">';
        for ($hour = (int) ceil($from / 60); $hour * 60 < $to; $hour += 3) {
            $svg .= sprintf('<text x="%.3f%%" y="15">%02d</text>', ($hour * 60 - $from) / ($to - $from) * 100, $hour % 24);
        }
        return $svg . '</svg>';
    }

    /**
     * Columns on a common hour scale.
     *
     * @param list<array{label: string, ms: int, tip: string, cap?: string}> $bars
     */
    public static function columns(array $bars, string $description, ?int $referenceMs = null, ?string $referenceLabel = null, int $minSlots = 1): string
    {
        $highest = max([...array_column($bars, 'ms'), $referenceMs ?? 0, self::HOUR_MS]);
        $step = self::step($highest / self::HOUR_MS);
        $top = (int) ceil($highest / self::HOUR_MS / $step + 0.1) * $step * self::HOUR_MS;
        $y = static fn (int $ms): float => 100 - $ms / $top * 100;
        $count = count($bars);
        // Few days keep the width of many: one early bar must not fill the chart.
        $slot = 100 / max($count, $minSlots);
        $width = $slot * ($count > 40 ? 0.86 : 0.62);

        $axis = '<svg class="axis" width="100%" height="100%" aria-hidden="true">';
        $plot = sprintf('<svg class="plot" width="100%%" height="100%%" role="img" aria-label="%s">', self::attr($description));
        for ($hours = 0; $hours * self::HOUR_MS <= $top; $hours += $step) {
            $at = $y($hours * self::HOUR_MS);
            $axis .= sprintf('<text x="100%%" y="%.3f%%" dy="4">%dh</text>', $at, $hours);
            $plot .= sprintf('<line x1="0" x2="100%%" y1="%1$.3f%%" y2="%1$.3f%%" class="grid"/>', $at);
        }
        foreach ($bars as $index => $bar) {
            if ($bar['ms'] > 0) {
                $x = $index * $slot + ($slot - $width) / 2;
                $plot .= self::rect($x, $y($bar['ms']), $width, max(0.3, $bar['ms'] / $top * 100), self::mark(true) . self::tip($bar['tip']));
            }
        }
        if ($referenceMs !== null) {
            $at = $y($referenceMs);
            $plot .= sprintf('<line x1="0" x2="100%%" y1="%1$.3f%%" y2="%1$.3f%%" class="reference"/><text x="100%%" y="%1$.3f%%" dy="-5" class="reference-label">%2$s</text>', $at, self::attr((string) $referenceLabel));
        }
        // Last, so that the reference line never crosses a value.
        foreach ($bars as $index => $bar) {
            if (isset($bar['cap']) && $bar['ms'] > 0) {
                $plot .= sprintf('<text x="%.3f%%" y="%.3f%%" dy="-6" class="cap">%s</text>', $index * $slot + $slot / 2, $y($bar['ms']), self::attr($bar['cap']));
            }
        }
        $labels = '<svg class="labels" width="100%" height="100%" aria-hidden="true">';
        $every = max(1, (int) ceil($count / self::MAX_LABELS));
        foreach ($bars as $index => $bar) {
            if ($index % $every === 0) {
                $labels .= sprintf('<text x="%.3f%%" y="15">%s</text>', ($index + 0.5) * $slot, self::attr($bar['label']));
            }
        }
        return '<div class="columns">' . $axis . '</svg>' . $plot . '</svg><span></span>' . $labels . '</svg></div>';
    }

    /** @param array<int, array<int, int>> $heat average ms per weekday and hour, from Insights::heat */
    public static function heat(array $heat, Insights $insights, array $days): string
    {
        $highest = max(1, ...array_merge(...array_values($heat)));
        $column = 100 / 24;
        $row = 100 / 7;
        $count = array_count_values(array_column($days, 'weekday'));
        $hours = '<svg class="heat-hours" width="100%" height="20" aria-hidden="true">';
        $names = '<svg class="heat-days" width="100%" height="100%" aria-hidden="true">';
        $plot = '<svg class="heat" width="100%" height="100%" role="img" aria-label="Temps moyen par jour de la semaine et par heure">';
        for ($slot = 0; $slot < 24; $slot += 3) {
            $hours .= sprintf('<text x="%.3f%%" y="15">%02d</text>', $slot * $column, ($slot + $insights->cutHour) % 24);
        }
        foreach ($heat as $weekday => $values) {
            $top = ($weekday - 1) * $row;
            $names .= sprintf('<text x="0" y="%.3f%%" dy="5">%s</text>', $top + $row / 2, Format::LONG_DAYS[$weekday]);
            for ($slot = 0; $slot < 24; $slot++) {
                $hour = ($slot + $insights->cutHour) % 24;
                $ms = $values[$hour];
                if ($ms > 0) {
                    $tip = sprintf('%s, %dh à %dh : %s en moyenne', Format::LONG_DAYS[$weekday], $hour, ($hour + 1) % 24, Format::duration($ms));
                    $height = ($row - 1) * max(0.1, $ms / $highest);
                    $plot .= self::rect($slot * $column + 0.15, $top + $row - 0.5 - $height, $column - 0.3, $height, 'class="cell"' . self::tip($tip));
                }
            }
        }
        $empty = ($count ?? []) === [] ? ' is-empty' : '';
        return '<div class="heat-grid' . $empty . '"><span></span>' . $hours . '</svg>' . $names . '</svg>' . $plot . '</svg></div>';
    }

    /** Every day side by side, as vertical strips: the same marks as the agenda, turned a quarter. */
    public static function wall(array $days, array $window, Insights $insights, Calendar $calendar): string
    {
        [$from, $to] = $window;
        $y = static fn (int $minute): float => ($minute - $from) / ($to - $from) * 100;
        $count = count($days);
        $slot = 100 / max(1, $count, self::MIN_WALL_DAYS);
        $width = $slot * ($count > 120 ? 1 : 0.76);
        $axis = '<svg class="axis" width="100%" height="100%" aria-hidden="true">';
        for ($hour = (int) ceil($from / 60); $hour * 60 < $to; $hour += 3) {
            $axis .= sprintf('<text x="100%%" y="%.3f%%" dy="4">%02d</text>', $y($hour * 60), $hour % 24);
        }
        $plot = '<svg class="plot" width="100%" height="100%" role="img" aria-label="Toutes les journées de la période, heure par heure">';
        for ($hour = (int) ceil($from / 60); $hour * 60 < $to; $hour += 3) {
            $plot .= sprintf('<line x1="0" x2="100%%" y1="%1$.3f%%" y2="%1$.3f%%" class="grid"/>', $y($hour * 60));
        }
        foreach ($days as $index => $day) {
            $x = $index * $slot + ($slot - $width) / 2;
            $tip = sprintf('%s : %s', Format::date($day['date']), Format::duration($day['total']['active_ms']));
            // A long period comes without timelines: each hour is then a block as tall as its work.
            // A day with events but no PC has a detail too: its hours would draw the events as PC work.
            foreach ($day['timeline'] === [] && ($day['events'] ?? []) === [] ? $day['hours'] : [] as $hour => $ms) {
                if ($ms > 0) {
                    $start = ($hour < $insights->cutHour ? $hour + 24 : $hour) * 60;
                    $height = max(0.25, ($y($start + 60) - $y($start)) * $ms / self::HOUR_MS);
                    $plot .= self::rect($x, $y($start), $width, $height, 'class="cell"' . self::tip($tip));
                }
            }
            foreach ($day['events'] ?? [] as $event) {
                $start = $calendar->clock($event['start'], $day['date']);
                $end = $calendar->clock($event['end'], $day['date']);
                $plot .= self::rect($x, $y($start), $width, max(0.25, $y($end) - $y($start)), 'class="event"' . self::tip(self::eventTip($event, $start, $end)));
            }
            foreach ($day['timeline'] as $interval) {
                $start = $calendar->clock($interval['start'], $day['date']);
                $end = $calendar->clock($interval['end'], $day['date']);
                [$left, $thin] = $interval['input'] ? [$x, $width] : [$x + $width * 0.44, $width * 0.12];
                $plot .= self::rect($left, $y($start), $thin, max(0.25, $y($end) - $y($start)), self::mark($interval['input']) . self::tip($tip));
            }
        }
        $labels = '<svg class="labels" width="100%" height="100%" aria-hidden="true">';
        $every = max(1, (int) ceil($count / self::MAX_LABELS));
        foreach ($days as $index => $day) {
            if ($index % $every === 0) {
                $labels .= sprintf('<text x="%.3f%%" y="15">%s</text>', ($index + 0.5) * $slot, self::attr(Format::shortDate($day['date'])));
            }
        }
        return '<div class="columns wall">' . $axis . '</svg>' . $plot . '</svg><span></span>' . $labels . '</svg></div>';
    }

    /** The hatching of the events, once per page: every chart refers to it. */
    public static function defs(): string
    {
        return '<svg class="defs" width="0" height="0" aria-hidden="true"><defs>'
            . '<pattern id="hatch" width="5" height="5" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">'
            . '<line x1="0" y1="0" x2="0" y2="5" class="hatch"/></pattern></defs></svg>';
    }

    /** A hatched square for the legend of the events. */
    public static function key(): string
    {
        return '<svg class="swatch" width="16" height="16" aria-hidden="true"><rect x="0.5" y="0.5" width="15" height="15" class="event"/></svg>';
    }

    /** "Réunion, Review Day : 09:00 à 12:30, 3h30" */
    private static function eventTip(array $slot, int $start, int $end): string
    {
        $what = Events::KINDS[$slot['kind']][0] ?? $slot['kind'];
        $what .= $slot['label'] === '' ? '' : ', ' . $slot['label'];
        return sprintf('%s : %s à %s, %s', $what, Format::clock($start), Format::clock($end), Format::duration($slot['end'] - $slot['start']));
    }

    private static function step(float $hours): int
    {
        foreach ([1, 2, 3, 5, 10, 20, 50] as $step) {
            if ($hours / $step <= 6) {
                return $step;
            }
        }
        return 100;
    }

    private static function mark(bool $input): string
    {
        return $input ? 'class="cell"' : 'class="cell short-pause"';
    }

    private static function tip(string $text): string
    {
        return ' data-tip="' . self::attr($text) . '"';
    }

    private static function rect(float $x, float $y, float $width, float $height, string $attributes): string
    {
        return sprintf('<rect x="%.3f%%" y="%.3f%%" width="%.3f%%" height="%.3f%%" %s/>', $x, $y, $width, $height, $attributes);
    }

    private static function vertical(float $x): string
    {
        return sprintf('<line x1="%1$.3f%%" x2="%1$.3f%%" y1="0" y2="100%%" class="grid"/>', $x);
    }

    private static function attr(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
