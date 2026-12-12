<?php

declare(strict_types=1);

namespace Chronik;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Work away from the keyboard, entered by hand: calls, meetings, conferences. Each event holds
 * one or more slots. Report merges them with the activity of the PCs, so that time spent on a
 * PC during a meeting counts once.
 */
final class Events
{
    /** @var array<string, array{0: string, 1: string}> singular and plural label of each kind */
    public const KINDS = [
        'meeting' => ['Réunion', 'Réunions'],
        'conference' => ['Conférence', 'Conférences'],
        'call' => ['Appel', 'Appels'],
    ];
    public const MAX_LABEL = 120;
    private const MAX_SLOTS = 12;
    private const MAX_SLOTS_TEXT = 300;
    // A conference day is long; past this, "9h-9h" is a typo rather than a day and a night.
    private const MAX_SLOT_MINUTES = 16 * 60;
    private const TIME = '(\d{1,2})(?:[h:](\d{2})?)?';

    public function __construct(private PDO $db, private Calendar $calendar)
    {
    }

    /**
     * @param string $slots "9h00-12h30, 13h45-15h45" or "16h33+3min", wall-clock times of $date; the event
     * is kept on the logical day of its first slot, so 01:15 lands on the evening before
     * @throws InvalidArgumentException with a message for the form
     */
    public function add(string $kind, string $date, string $slots, string $label, int $nowMs): int
    {
        return $this->save(null, $kind, $date, $slots, $label, $nowMs);
    }

    /**
     * Replaces every field and slot of an event, with the checks of add().
     *
     * @return bool false when the event no longer exists
     * @throws InvalidArgumentException with a message for the form
     */
    public function update(int $id, string $kind, string $date, string $slots, string $label, int $nowMs): bool
    {
        if ($this->find($id) === null) {
            return false;
        }
        $this->save($id, $kind, $date, $slots, $label, $nowMs);
        return true;
    }

    /** @return ?array the event as the form shows it: the date it was typed for, slots as text */
    public function form(int $id): ?array
    {
        $event = $this->find($id);
        if ($event === null || $event['slots'] === []) {
            return null;
        }
        // Slots were typed as minutes of the calendar date of the first one: read them back from it.
        $zone = $this->calendar->zoneOf($event['date']);
        $local = static fn (int $ms): DateTimeImmutable => (new DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone($zone);
        $slots = array_map(
            static fn (array $slot): string => $local($slot['start'])->format('G\\hi') . '-' . $local($slot['end'])->format('G\\hi'),
            $event['slots'],
        );
        return [
            'id' => $event['id'], 'kind' => $event['kind'], 'label' => $event['label'],
            'date' => $local($event['slots'][0]['start'])->format('Y-m-d'), 'slots' => implode(', ', $slots),
        ];
    }

    private function find(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT id, kind, event_date, label FROM events WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $slots = $this->db->prepare('SELECT start_ms, end_ms FROM event_slots WHERE event_id = ? ORDER BY start_ms');
        $slots->execute([$id]);
        return [
            'id' => (int) $row['id'], 'kind' => $row['kind'], 'date' => $row['event_date'], 'label' => $row['label'],
            'slots' => array_map(static fn (array $slot): array => ['start' => (int) $slot['start_ms'], 'end' => (int) $slot['end_ms']], $slots->fetchAll()),
        ];
    }

    private function save(?int $id, string $kind, string $date, string $slots, string $label, int $nowMs): int
    {
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Type d\'événement inconnu.');
        }
        if (Period::date($date) === null) {
            throw new InvalidArgumentException('Date invalide.');
        }
        $label = self::label($label);
        $zone = $this->calendar->zoneOf($date);
        $day = new DateTimeImmutable($date . ' 00:00:00', $zone);
        $rows = [];
        foreach (self::parseSlots($slots) as [$start, $end]) {
            $row = [self::at($day, $start), self::at($day, $end)];
            // The spring clock change skips an hour: "2h50-3h10" would end before it starts.
            if ($row[1] <= $row[0]) {
                throw new InvalidArgumentException('Une plage tombe dans l\'heure sautée par le changement d\'heure.');
            }
            $rows[] = $row;
        }
        // Figures are true only: an event counts once it is over.
        if ($rows[array_key_last($rows)][1] > $nowMs) {
            throw new InvalidArgumentException('Cet événement n\'est pas encore terminé : saisissez-le après sa fin.');
        }
        // Before the day cut, 01:15 belongs to the evening before, as on every page.
        $date = $this->calendar->dateOf($rows[0][0]);

        $this->db->beginTransaction();
        try {
            if ($id === null) {
                $this->db->prepare('INSERT INTO events (kind, event_date, label, created_ms) VALUES (?, ?, ?, ?)')
                    ->execute([$kind, $date, $label, $nowMs]);
                $id = (int) $this->db->lastInsertId();
            } else {
                $this->db->prepare('UPDATE events SET kind = ?, event_date = ?, label = ? WHERE id = ?')
                    ->execute([$kind, $date, $label, $id]);
                $this->db->prepare('DELETE FROM event_slots WHERE event_id = ?')->execute([$id]);
            }
            $insert = $this->db->prepare('INSERT INTO event_slots (event_id, start_ms, end_ms) VALUES (?, ?, ?)');
            foreach ($rows as [$start, $end]) {
                $insert->execute([$id, $start, $end]);
            }
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return $id;
    }

    public function remove(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM events WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() === 1;
    }

    /** @return list<array> the latest events, newest first, each with its slots in order */
    public function recent(int $limit = 100): array
    {
        $stmt = $this->db->prepare('SELECT id, kind, event_date, label FROM events ORDER BY event_date DESC, id DESC LIMIT ?');
        $stmt->bindValue(1, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        $events = [];
        foreach ($stmt as $row) {
            $events[(int) $row['id']] = ['id' => (int) $row['id'], 'kind' => $row['kind'], 'date' => $row['event_date'], 'label' => $row['label'], 'slots' => []];
        }
        if ($events !== []) {
            $marks = implode(',', array_fill(0, count($events), '?'));
            $slots = $this->db->prepare("SELECT event_id, start_ms, end_ms FROM event_slots WHERE event_id IN ({$marks}) ORDER BY start_ms");
            $slots->execute(array_keys($events));
            foreach ($slots as $slot) {
                $events[(int) $slot['event_id']]['slots'][] = ['start' => (int) $slot['start_ms'], 'end' => (int) $slot['end_ms']];
            }
        }
        return array_values($events);
    }

    /** @return list<array{start: int, end: int, input: true, event: int, kind: string, label: string}> slots crossing [$from, $to), by start */
    public function between(int $from, int $to): array
    {
        $stmt = $this->db->prepare(
            'SELECT e.id, e.kind, e.label, s.start_ms, s.end_ms
             FROM event_slots s JOIN events e ON e.id = s.event_id
             WHERE s.end_ms > ? AND s.start_ms < ? ORDER BY s.start_ms'
        );
        $stmt->execute([$from, $to]);
        $slots = [];
        foreach ($stmt as $row) {
            $slots[] = [
                'start' => (int) $row['start_ms'], 'end' => (int) $row['end_ms'], 'input' => true,
                'event' => (int) $row['id'], 'kind' => $row['kind'], 'label' => $row['label'],
            ];
        }
        return $slots;
    }

    public function firstMs(): ?int
    {
        $first = $this->db->query('SELECT MIN(start_ms) FROM event_slots')->fetchColumn();
        return $first === null ? null : (int) $first;
    }

    /**
     * Reads slots written the way one says them: "9h00-12h30, 13h45-15h45", "10h à 12h30 puis 14h-17h",
     * "16h33+3min", "9:52+3". An end before its start is the next morning. Overlapping slots merge.
     *
     * @return non-empty-list<array{0: int, 1: int}> start and end in minutes from midnight of the day
     */
    public static function parseSlots(string $text): array
    {
        // Twelve slots fit in far less: a longer text is a paste gone wrong, and costs the regexes.
        if (strlen($text) > self::MAX_SLOTS_TEXT || !mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('Horaires trop longs ou illisibles.');
        }
        $text = ' ' . mb_strtolower($text) . ' ';
        $text = (string) preg_replace(['/\s(?:et|puis|de)(?=\s)/u', '/\s+(?:à|a)\s+/u'], [' ', '-'], $text);
        $text = (string) preg_replace(['/\s*([-+–])\s*/u', '/(\d)\s+(min|mn)\b/u'], ['$1', '$1$2'], $text);
        $tokens = preg_split('/[\s,;]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens === []) {
            throw new InvalidArgumentException('Indiquez au moins un horaire, par exemple 9h00-12h30.');
        }
        if (count($tokens) > self::MAX_SLOTS) {
            throw new InvalidArgumentException('Pas plus de ' . self::MAX_SLOTS . ' plages par événement.');
        }
        $slots = [];
        foreach ($tokens as $token) {
            $time = self::TIME;
            if (preg_match("/^{$time}[-–]{$time}$/uD", $token, $m)) {
                $start = self::minute($m[1], $m[2] ?? '', $token);
                $end = self::minute($m[3], $m[4] ?? '', $token);
                $end += $end <= $start ? 1440 : 0;
            } elseif (preg_match("/^{$time}(?:\+(\d{1,4})(?:min|mn|m)?|[-–](\d{1,4})(?:min|mn))$/uD", $token, $m)) {
                // "16h33+3", "16h33+3min" and "16h33 - 3min": a start and a length in minutes.
                $start = self::minute($m[1], $m[2] ?? '', $token);
                $end = $start + (int) (($m[3] ?? '') !== '' ? $m[3] : $m[4]);
            } elseif (preg_match("/^{$time}\+(\d{1,2})h(\d{2})?$/uD", $token, $m)) {
                $start = self::minute($m[1], $m[2] ?? '', $token);
                $end = $start + (int) $m[3] * 60 + (int) ($m[4] ?? 0);
            } else {
                throw new InvalidArgumentException("Horaire illisible : « {$token} ». Écrivez 9h00-12h30 ou 16h33+3min.");
            }
            if ($end <= $start || $end - $start > self::MAX_SLOT_MINUTES) {
                throw new InvalidArgumentException("Durée invalide : « {$token} ».");
            }
            $slots[] = [$start, $end];
        }
        sort($slots);
        $merged = [array_shift($slots)];
        foreach ($slots as [$start, $end]) {
            $last = &$merged[array_key_last($merged)];
            if ($start <= $last[1]) {
                $last[1] = max($last[1], $end);
            } else {
                $merged[] = [$start, $end];
            }
            unset($last);
        }
        return $merged;
    }

    /** Trims the label and refuses what a form field should not hold. */
    public static function label(string $label): string
    {
        if (!mb_check_encoding($label, 'UTF-8')) {
            throw new InvalidArgumentException('Le motif contient des caractères invalides.');
        }
        $label = trim((string) preg_replace('/\s+/u', ' ', $label));
        if (preg_match('/^\P{C}*$/uD', $label) !== 1) {
            throw new InvalidArgumentException('Le motif contient des caractères invalides.');
        }
        if (mb_strlen($label) > self::MAX_LABEL) {
            throw new InvalidArgumentException('Le motif dépasse ' . self::MAX_LABEL . ' caractères.');
        }
        return $label;
    }

    private static function minute(string $hour, string $minute, string $token): int
    {
        $h = (int) $hour;
        $m = $minute === '' ? 0 : (int) $minute;
        if ($h > 23 || $m > 59) {
            throw new InvalidArgumentException("Heure invalide : « {$token} ».");
        }
        return $h * 60 + $m;
    }

    /** Wall-clock minutes of the day, read again from the clock: a clock change does not shift them. */
    private static function at(DateTimeImmutable $day, int $minutes): int
    {
        $date = $day->modify(sprintf('+%d days', intdiv($minutes, 1440)));
        return $date->setTime(intdiv($minutes % 1440, 60), $minutes % 60)->getTimestamp() * 1000;
    }
}
