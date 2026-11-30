<?php

declare(strict_types=1);

namespace App\Domain\Exports;

use App\Domain\Timesheets\TimesheetWriteGuard;
use App\Infrastructure\Database\DatabaseConnection;
use InvalidArgumentException;
use RuntimeException;

final class ApprovedTimeExportService
{
    public function __construct(
        private DatabaseConnection $connection,
        public readonly ApprovedTimeExportConfiguration $configuration
    ) {
    }

    public function assertAvailable(): void
    {
        if ($this->connection->fetchColumn('SELECT DATABASE()') !== $this->configuration->database
            || !$this->connection->tableExists('wawi_approved_time_events')) {
            throw new RuntimeException('Der WaWi-Zeitexport ist für diese Datenbank nicht verfügbar.');
        }
    }

    public function feed(int $after, int $limit, bool $withEvidence = false): array
    {
        $this->assertAvailable();
        if ($after < 0 || $limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Ungültiger Leseabschnitt.');
        }

        $evidence = $withEvidence && $this->connection->columnExists('wawi_approved_time_events', 'approved_work_minutes');
        $rows = $this->connection->fetchAll(
            'SELECT id, timesheet_id, revision, operation, project_id, worker_id, work_date, minutes'
                . ($evidence ? ', approved_work_minutes' : '') . '
             FROM wawi_approved_time_events
             WHERE tenant = :tenant AND source = :source AND id > :after
             ORDER BY id ASC LIMIT ' . $limit,
            $this->scope() + ['after' => $after]
        );
        $events = [];
        foreach ($rows as $row) {
            $after = (int) $row['id'];
            $events[] = [
                'sequence' => $after,
                'external_id' => 'timesheet:' . $row['timesheet_id'],
                'revision' => (int) $row['revision'],
                'operation' => $row['operation'],
                'project_ref' => 'project:' . $row['project_id'],
                'worker_ref' => 'user:' . $row['worker_id'],
                'work_date' => $row['work_date'],
                'minutes' => (int) $row['minutes'],
            ];
            if ($evidence && $row['approved_work_minutes'] !== null) {
                $events[array_key_last($events)]['work_evidence'] = [
                    'basis' => 'final_closure_pause_evidence',
                    'actual_work_minutes' => (int) $row['approved_work_minutes'],
                    'accounted_work_minutes' => null,
                ];
            }
        }

        return $this->scope() + ['events' => $events, 'next_after' => $after];
    }

    public function releaseClosure(int $closureId, int $actor): int
    {
        $this->assertAvailable();
        return (new TimesheetWriteGuard($this->connection))->withAccountingWriteLock(
            fn (): int => $this->connection->transaction(fn (): int => $this->recordFinalizedClosure($closureId, $actor))
        );
    }

    // Called inside the same locked transaction that creates the final closure and its immutable snapshot.
    public function recordFinalizedClosure(int $closureId, int $actor): int
    {
        $this->assertAvailable();
        $pdo = $this->connection->pdo();
        if ($pdo === null || !$pdo->inTransaction() || $actor <= 0) {
            throw new RuntimeException('Die WaWi-Freigabe erfordert einen berechtigten Abschlussvorgang.');
        }
        $this->finalClosure($closureId);
        $evidence = $this->connection->columnExists('wawi_approved_time_events', 'approved_work_minutes')
            && $this->connection->columnExists('accounting_closure_items', 'approved_work_minutes');
        $evidenceColumn = $evidence ? ', approved_work_minutes' : '';
        $evidenceValue = $evidence ? ', i.approved_work_minutes' : '';
        $statement = $pdo->prepare(
            "INSERT INTO wawi_approved_time_events (
                tenant, source, closure_id, timesheet_id, revision, operation, project_id, worker_id, work_date, minutes,
                actor_user_id, reason, created_at$evidenceColumn
             )
             SELECT :tenant, :source, i.closure_id, i.timesheet_id, 1, 'upsert', i.project_id, i.user_id,
                    i.work_date, i.net_minutes, :actor, 'Freigabe aus festgeschriebenem Abschluss', UTC_TIMESTAMP()$evidenceValue
             FROM accounting_closure_items i
             LEFT JOIN wawi_approved_time_events e
               ON e.tenant = :prior_tenant AND e.source = :prior_source AND e.timesheet_id = i.timesheet_id AND e.revision = 1
             WHERE i.closure_id = :closure_id AND i.entry_type = 'work' AND i.timesheet_id > 0
               AND i.project_id > 0 AND i.user_id > 0
               AND i.start_time IS NOT NULL AND i.end_time IS NOT NULL
               AND i.net_minutes BETWEEN 1 AND 1440 AND i.work_date >= '1000-01-01' AND e.id IS NULL
             ORDER BY i.id"
        );
        $statement->execute($this->scope() + [
            'actor' => $actor,
            'closure_id' => $closureId,
            'prior_tenant' => $this->configuration->tenant,
            'prior_source' => $this->configuration->source,
        ]);

        return $statement->rowCount();
    }

    public function closure(int $closureId, int $after): array
    {
        $this->assertAvailable();
        $closure = $this->finalClosure($closureId);
        $entries = $this->connection->fetchAll(
            'SELECT e.timesheet_id, e.revision, e.operation, e.project_id, e.worker_id, e.work_date, e.minutes
             FROM wawi_approved_time_events e
             WHERE e.tenant = :tenant AND e.source = :source AND e.closure_id = :closure
               AND e.timesheet_id > :after
               AND NOT EXISTS (
                   SELECT 1 FROM wawi_approved_time_events newer
                   WHERE newer.tenant = e.tenant AND newer.source = e.source
                     AND newer.timesheet_id = e.timesheet_id AND newer.revision > e.revision
               )
             ORDER BY e.timesheet_id LIMIT 101',
            $this->scope() + ['closure' => $closureId, 'after' => $after]
        );
        $hasMore = count($entries) > 100;
        if ($hasMore) {
            array_pop($entries);
        }
        return [
            'closure' => $closure,
            'entries' => $entries,
            'next_after' => $hasMore ? (int) end($entries)['timesheet_id'] : null,
        ];
    }

    public function amend(
        int $closureId,
        int $timesheetId,
        int $expectedRevision,
        string $operation,
        int $minutes,
        string $reason,
        int $actor
    ): int {
        $this->assertAvailable();
        $reason = trim($reason);
        if ($closureId <= 0 || $timesheetId <= 0 || $expectedRevision <= 0 || $actor <= 0
            || !in_array($operation, ['upsert', 'void'], true)
            || ($operation === 'void' ? $minutes !== 0 : ($minutes < 1 || $minutes > 1440))
            || strlen($reason) < 3 || strlen($reason) > 500 || preg_match('/\A[^\p{C}]+\z/uD', $reason) !== 1) {
            throw new InvalidArgumentException('Bitte Vorgang, Minuten und eine Begründung prüfen.');
        }

        return (new TimesheetWriteGuard($this->connection))->withAccountingWriteLock(
            fn (): int => $this->connection->transaction(function () use (
                $closureId, $timesheetId, $expectedRevision, $operation, $minutes, $reason, $actor
            ): int {
                $previous = $this->connection->fetchOne(
                    'SELECT revision, operation, project_id, worker_id, work_date, minutes, actor_user_id, reason
                     FROM wawi_approved_time_events WHERE tenant = :tenant AND source = :source
                       AND closure_id = :closure AND timesheet_id = :timesheet ORDER BY revision DESC LIMIT 1',
                    $this->scope() + ['closure' => $closureId, 'timesheet' => $timesheetId]
                );
                if ($previous === null) {
                    throw new InvalidArgumentException('Die Arbeitszeit wurde noch nicht für die WaWi freigegeben.');
                }
                $revision = (int) $previous['revision'];
                $sameValue = $previous['operation'] === $operation && (int) $previous['minutes'] === $minutes;
                if ($revision !== $expectedRevision) {
                    if ($revision === $expectedRevision + 1 && $sameValue
                        && (int) $previous['actor_user_id'] === $actor && $previous['reason'] === $reason) {
                        return $revision;
                    }
                    throw new InvalidArgumentException('Die Freigabe wurde inzwischen geändert. Bitte neu laden.');
                }
                if ($sameValue) {
                    throw new InvalidArgumentException('Die Korrektur muss den freigegebenen Wert ändern.');
                }

                $this->connection->execute(
                    'INSERT INTO wawi_approved_time_events (
                        tenant, source, closure_id, timesheet_id, revision, operation, project_id, worker_id,
                        work_date, minutes, actor_user_id, reason, created_at
                     ) VALUES (
                        :tenant, :source, :closure, :timesheet, :revision, :operation, :project, :worker,
                        :work_date, :minutes, :actor, :reason, UTC_TIMESTAMP()
                     )',
                    $this->scope() + [
                        'closure' => $closureId,
                        'timesheet' => $timesheetId,
                        'revision' => $revision + 1,
                        'operation' => $operation,
                        'project' => $previous['project_id'],
                        'worker' => $previous['worker_id'],
                        'work_date' => $previous['work_date'],
                        'minutes' => $minutes,
                        'actor' => $actor,
                        'reason' => $reason,
                    ]
                );
                return $revision + 1;
            })
        );
    }

    private function finalClosure(int $closureId): array
    {
        $sourceType = $this->connection->columnExists('accounting_closures', 'source_type')
            ? ' AND (source_type IS NULL OR source_type <> :internal_source)' : '';
        $bindings = ['id' => $closureId];
        if ($sourceType !== '') {
            $bindings['internal_source'] = 'employee_account_cutover';
        }
        $closure = $this->connection->fetchOne(
            "SELECT id, closure_number, period_start, period_end, snapshot_hash FROM accounting_closures
             WHERE id = :id AND status = 'final' AND finalized_at IS NOT NULL
               AND closure_number NOT LIKE 'ZK-%'" . $sourceType,
            $bindings
        );
        if ($closure === null || preg_match('/\A[0-9a-f]{64}\z/D', (string) $closure['snapshot_hash']) !== 1) {
            throw new InvalidArgumentException('Für die WaWi ist ein festgeschriebener Abschluss erforderlich.');
        }
        return $closure;
    }

    private function scope(): array
    {
        return ['tenant' => $this->configuration->tenant, 'source' => $this->configuration->source];
    }
}
