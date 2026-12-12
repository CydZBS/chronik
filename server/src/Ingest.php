<?php

declare(strict_types=1);

namespace Chronik;

use PDO;

/** Write-only endpoint: a device token can add spans and never read anything. */
final class Ingest
{
    public const MAX_BYTES = 2_000_000;
    private const MAX_ITEMS = 5000;
    private const MAX_FUTURE_MS = 86_400_000;
    private const MAX_SPAN_MS = 900_000;
    private const FIRST_VALID_MS = 1_767_225_600_000; // 2026-01-01, before any real data
    private const SPAN_FIELDS = ['id', 'start', 'end', 'n', 'app', 'profile', 'end_reason'];
    private const END_REASONS = ['idle', 'app', 'rollover', 'lock', 'sleep', 'stop'];

    public function __construct(private PDO $db)
    {
    }

    /** @return array{0: int, 1: array<string, mixed>} HTTP status and JSON body */
    public function handle(string $authorization, string $body, int $nowMs): array
    {
        $device = $this->device($authorization);
        if ($device === null) {
            return [401, ['error' => 'unauthorized']];
        }
        $batch = json_decode($body, true);
        if (!is_array($batch)) {
            return [400, ['error' => 'invalid json']];
        }
        $error = $this->validate($batch, $nowMs);
        if ($error !== null) {
            return [422, ['error' => $error]];
        }

        $insertSpan = $this->db->prepare(
            'INSERT IGNORE INTO spans (device_id, span_id, start_ms, end_ms, input_polls, app, profile, end_reason)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insertBeat = $this->db->prepare('INSERT IGNORE INTO heartbeats (device_id, minute_ms) VALUES (?, ?)');
        $accepted = 0;

        $this->db->beginTransaction();
        foreach ($batch['spans'] as $span) {
            $insertSpan->execute([
                $device, $span['id'], $span['start'], $span['end'], $span['n'],
                strtolower($span['app']), $span['profile'] ?? null, $span['end_reason'],
            ]);
            $accepted += $insertSpan->rowCount();
        }
        foreach ($batch['heartbeats'] as $minute) {
            $insertBeat->execute([$device, $minute - $minute % 60000]);
        }
        $this->db->prepare('UPDATE devices SET last_seen_ms = ?, agent_version = ?, clock_skew_ms = ? WHERE id = ?')
            ->execute([$nowMs, $batch['agent_version'], $nowMs - $batch['sent_at'], $device]);
        $this->db->commit();

        return [200, ['accepted' => $accepted, 'duplicates' => count($batch['spans']) - $accepted]];
    }

    private function device(string $authorization): ?int
    {
        if (!preg_match('/^Bearer ([A-Za-z0-9_-]{16,128})$/D', $authorization, $m)) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT id FROM devices WHERE token_hash = ?');
        $stmt->execute([hash('sha256', $m[1])]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    private function validate(array $batch, int $nowMs): ?string
    {
        if (array_diff(array_keys($batch), ['agent_version', 'sent_at', 'spans', 'heartbeats']) !== []) {
            return 'unknown batch field';
        }
        if (!is_string($batch['agent_version'] ?? null) || !preg_match('/^[a-z0-9.+-]{1,32}$/D', $batch['agent_version'])) {
            return 'invalid agent_version';
        }
        $sentAt = $batch['sent_at'] ?? null;
        if (!is_int($sentAt) || abs($sentAt - $nowMs) > self::MAX_FUTURE_MS) {
            return 'invalid sent_at';
        }
        $spans = $batch['spans'] ?? null;
        $beats = $batch['heartbeats'] ?? null;
        if (!is_array($spans) || !is_array($beats) || !array_is_list($spans) || !array_is_list($beats)) {
            return 'invalid lists';
        }
        if (count($spans) + count($beats) > self::MAX_ITEMS) {
            return 'too many items';
        }
        foreach ($spans as $span) {
            $error = is_array($span) ? $this->validateSpan($span, $nowMs) : 'invalid span';
            if ($error !== null) {
                return $error;
            }
        }
        foreach ($beats as $minute) {
            if (!is_int($minute) || $minute < self::FIRST_VALID_MS || $minute > $nowMs + self::MAX_FUTURE_MS) {
                return 'invalid heartbeat';
            }
        }
        return null;
    }

    private function validateSpan(array $span, int $nowMs): ?string
    {
        // Strict fields and formats keep titles and URLs out, even from a buggy agent.
        if (array_diff(array_keys($span), self::SPAN_FIELDS) !== []) {
            return 'unknown span field';
        }
        if (!is_string($span['id'] ?? null) || !preg_match('/^[0-9a-f-]{36}$/D', $span['id'])) {
            return 'invalid span id';
        }
        $start = $span['start'] ?? null;
        $end = $span['end'] ?? null;
        if (!is_int($start) || !is_int($end) || $start < self::FIRST_VALID_MS || $end < $start
            || $end - $start > self::MAX_SPAN_MS || $end > $nowMs + self::MAX_FUTURE_MS) {
            return 'invalid span time';
        }
        if (!is_int($span['n'] ?? null) || $span['n'] < 0) {
            return 'invalid span n';
        }
        if (!is_string($span['app'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9._+() -]{0,59}\.exe$/iD', $span['app'])) {
            return 'invalid span app';
        }
        $profile = $span['profile'] ?? null;
        if ($profile !== null && (!is_string($profile) || !preg_match('/^(Default|Profile \d{1,4})$/D', $profile))) {
            return 'invalid span profile';
        }
        if (!in_array($span['end_reason'] ?? null, self::END_REASONS, true)) {
            return 'invalid span end_reason';
        }
        return null;
    }
}
