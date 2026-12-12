<?php

declare(strict_types=1);

namespace Chronik;

use DateTimeImmutable;

/** The period chosen in the address bar: a preset in days, or two dates. */
final class Period
{
    public const PRESETS = [7 => '7 jours', 30 => '30 jours', 90 => '90 jours', 365 => '12 mois'];
    private const DEFAULT_PRESET = 30;
    private const MAX_DAYS = 366;
    private const EARLIEST = '2000-01-01';

    private function __construct(public string $from, public string $to, public ?int $preset)
    {
    }

    /** $last is the last day a period may reach: yesterday, since today is unfinished. */
    public static function parse(array $query, string $last, Calendar $calendar): self
    {
        $from = self::date($query['du'] ?? null);
        $to = self::date($query['au'] ?? null);
        if ($from !== null && $to !== null) {
            [$from, $to] = $from <= $to ? [$from, $to] : [$to, $from];
            $to = min($to, $last);
            $from = min($from, $to);
            return new self(max($from, $calendar->addDays($to, 1 - self::MAX_DAYS)), $to, null);
        }
        $preset = filter_var($query['p'] ?? null, FILTER_VALIDATE_INT);
        $preset = isset(self::PRESETS[$preset]) ? $preset : self::DEFAULT_PRESET;
        return new self($calendar->addDays($last, 1 - $preset), $last, $preset);
    }

    public static function date(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value && $value >= self::EARLIEST ? $value : null;
    }

    public function query(): string
    {
        return $this->preset === null
            ? http_build_query(['du' => $this->from, 'au' => $this->to])
            : http_build_query(['p' => $this->preset]);
    }
}
