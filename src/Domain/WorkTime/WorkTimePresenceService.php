<?php

declare(strict_types=1);

namespace App\Domain\WorkTime;

use App\Domain\Timesheets\LiveWorkSession;
use App\Infrastructure\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Presence is evidence of attendance, never an inferred work start. */
final class WorkTimePresenceService
{
    public function __construct(private DatabaseConnection $connection, private WorkTimePolicyService $policies)
    {
    }

    public function enabled(): bool
    {
        return $this->policies->enabled();
    }

    public function appliesToUser(int $userId, string $date): bool
    {
        return $this->enabled() && ($this->policies->policyFor($userId, $date) !== null || $this->openForUser($userId, LiveWorkSession::referenceDate($date)) !== null);
    }

    public function openForUser(int $userId, ?string $referenceDate = null, ?string $stampTime = null): ?array
    {
        if (!$this->enabled()) {
            return null;
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
        $referenceDate ??= LiveWorkSession::referenceDate(now: $now);
        $stamp = LiveWorkSession::stampBindings($referenceDate, $stampTime ?? $now->format('H:i:s'));
        return $this->connection->fetchOne(
            'SELECT s.* FROM work_time_presence_sessions s
             WHERE s.user_id = :user_id AND s.ended_at IS NULL AND s.work_started_at IS NULL
             AND ' . LiveWorkSession::isCurrentSql('s.user_id', 's.work_date') . '
             AND s.work_date BETWEEN :stamp_previous_day AND :stamp_day
             AND DATE_ADD(s.started_at, INTERVAL 1 DAY) > :stamp_at ORDER BY s.id DESC LIMIT 1',
            ['user_id' => $userId, 'live_reference_date' => $referenceDate] + $stamp
        );
    }

    /** Called only inside the central timesheet write lock and transaction. */
    public function handle(int $userId, array $payload, string $action, ?array $workEntry): ?array
    {
        if (!$this->enabled()) {
            return null;
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
        $date = (string) ($payload['work_date'] ?? $now->format('Y-m-d'));
        $referenceDate = LiveWorkSession::referenceDate($date, $now);
        $lookupTime = in_array($action, ['check_in', 'work_start'], true) ? trim((string) ($payload['start_time'] ?? '')) : '';
        $open = $this->openForUser($userId, $referenceDate, $lookupTime !== '' ? $lookupTime : $now->format('H:i:s'));
        if ($action === 'presence_end') {
            if ($open === null) {
                throw new RuntimeException('Es gibt keine offene Anwesenheit. Bitte neu laden.');
            }
            $this->connection->execute('UPDATE work_time_presence_sessions SET ended_at = NOW() WHERE id = :id', ['id' => $open['id']]);

            return $this->response('presence_ended', null);
        }
        if ($action === 'work_start') {
            if ($open === null) {
                throw new RuntimeException('Bitte die offene Anwesenheit neu laden, bevor Sie den Arbeitsbeginn bestaetigen.');
            }
            $start = trim((string) ($payload['start_time'] ?? ''));
            if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::00)?$/D', $start)) {
                throw new RuntimeException('Bitte den tatsaechlichen Arbeitsbeginn ausdruecklich angeben.');
            }
            $startedAt = WorkTimeLocalTime::parse((string) ($payload['work_date'] ?? '') . ' ' . (strlen($start) === 5 ? $start . ':00' : $start));
            $presenceStarted = new DateTimeImmutable($open['started_at'], new DateTimeZone('Europe/Berlin'));
            if ($startedAt < $presenceStarted || $startedAt > $now || $startedAt->getTimestamp() - $presenceStarted->getTimestamp() > 86400) {
                throw new RuntimeException('Der Arbeitsbeginn muss innerhalb von 24 Stunden nach der Anwesenheit liegen und darf nicht in der Zukunft liegen.');
            }

            return null;
        }

        if ($open !== null && $action === 'check_in') {
            return $this->response('presence_only', $open);
        }
        if ($open !== null && in_array($action, ['upsert', 'check_out', 'day_close', 'pause_start', 'pause_end', 'pause'], true)) {
            throw new RuntimeException('Bitte zuerst den tatsaechlichen Arbeitsbeginn bestaetigen.');
        }
        if ($action !== 'check_in' || ($workEntry !== null && !empty($workEntry['start_time']) && empty($workEntry['end_time']))) {
            return null;
        }

        $policy = $this->policies->policyFor($userId, $date);
        if ($policy === null || ($policy['early_check_in_mode'] ?? 'work_started') !== 'presence_only') {
            return null;
        }
        $startTime = (string) ($payload['start_time'] ?? $now->format('H:i'));
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $startTime)) {
            throw new RuntimeException('Die Anwesenheitszeit ist ungueltig.');
        }
        $start = WorkTimeLocalTime::parse($date . ' ' . (strlen($startTime) === 5 ? $startTime . ':00' : $startTime));
        $previousDay = $start->modify('-1 day');
        $previousPolicy = $this->policies->policyFor($userId, $previousDay->format('Y-m-d'));
        if (WorkTimeEventWindows::carriedWindowEnd($previousPolicy, $start) !== null) {
            return null;
        }
        $windows = $policy['windows'][(int) $start->format('N')] ?? [];
        $earliest = $windows === [] ? null : min(array_column($windows, 'start'));
        if ($earliest !== null && $start->format('H:i') >= $earliest) {
            return null;
        }

        $this->connection->execute(
            'INSERT INTO work_time_presence_sessions (user_id, policy_version_id, work_date, started_at, request_id, source, project_id, created_at) VALUES (:user_id, :version_id, :work_date, :started_at, :request_id, :source, :project_id, NOW())',
            ['user_id' => $userId, 'version_id' => $policy['policy_version_id'], 'work_date' => $date, 'started_at' => $start->format('Y-m-d H:i:s'), 'request_id' => $payload['client_request_id'], 'source' => ($payload['source'] ?? '') === 'terminal' ? 'terminal' : 'app', 'project_id' => !empty($payload['project_id']) ? (int) $payload['project_id'] : null]
        );

        return $this->response('presence_only', $this->openForUser($userId, $referenceDate, $startTime));
    }

    public function markWorkStarted(int $userId, int $timesheetId, string $date, string $time): void
    {
        $open = $this->openForUser($userId, LiveWorkSession::referenceDate($date), $time);
        if ($open !== null) {
            $this->connection->execute('UPDATE work_time_presence_sessions SET work_started_at = :started_at, work_timesheet_id = :timesheet_id WHERE id = :id', ['started_at' => $date . ' ' . $time, 'timesheet_id' => $timesheetId, 'id' => $open['id']]);
        }
    }

    private function response(string $status, ?array $session): array
    {
        return ['ok' => true, 'status' => $status, 'presence_session' => $session, 'timesheet' => null, 'message' => $status === 'presence_only' ? 'Außerhalb der Kernarbeitszeit anwesend. Bitte den tatsaechlichen Arbeitsbeginn bestaetigen, sobald Sie arbeiten.' : 'Anwesenheit beendet.', 'server_time' => date(DATE_ATOM)];
    }
}
