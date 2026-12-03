<?php

declare(strict_types=1);

namespace App\Domain\Timesheets;

use App\Domain\Calendar\CalendarPolicyService;
use App\Domain\TimeAccounts\DailyTargetService;
use App\Infrastructure\Database\DatabaseConnection;
use DateTimeImmutable;
use InvalidArgumentException;

final class AdminBookingService
{
    private const ACCOUNTING_WRITE_LOCK = 'accounting-timesheet-write';
    private const DEFAULT_SORT = 'date';
    private const DEFAULT_DIRECTION = 'desc';
    private const DEFAULT_PAGE = 1;
    private const DEFAULT_PER_PAGE = 100;
    private const PER_PAGE_OPTIONS = [25, 50, 75, 100];
    private TimesheetAuditService $auditService;
    private ?TimesheetPauseService $pauses = null;

    public function __construct(
        private DatabaseConnection $connection,
        private TimesheetCalculator $calculator,
        private ?TimesheetSignatureService $signatureService = null,
        private ?TimesheetWriteGuard $writeGuard = null,
        private ?DailyTargetService $dailyTargetService = null,
        private ?TimesheetDayConflictService $dayConflictService = null,
        ?TimesheetAuditService $auditService = null
    ) {
        $this->writeGuard ??= new TimesheetWriteGuard($connection);
        $this->dailyTargetService ??= new DailyTargetService(new CalendarPolicyService($connection));
        $this->dayConflictService ??= new TimesheetDayConflictService($connection);
        $this->auditService = $auditService ?? new TimesheetAuditService($connection);
    }

    public function setPauseService(TimesheetPauseService $service): void
    {
        $this->pauses = $service;
    }

    public function activeCount(): int
    {
        if (!$this->connection->tableExists('timesheets')) {
            return 0;
        }

        return (int) ($this->connection->fetchColumn(
            'SELECT COUNT(*) FROM timesheets WHERE ' . $this->scopeClause('active')
        ) ?? 0);
    }

    public function normalizeFilters(array $input, ?int $forcedProjectId = null): array
    {
        $scope = (string) ($input['scope'] ?? 'active');
        $scope = in_array($scope, ['active', 'archived', 'all'], true) ? $scope : 'active';

        $entryType = trim((string) ($input['entry_type'] ?? ''));
        $allowedEntryTypes = ['work', 'sick', 'vacation', 'holiday', 'absent'];
        $entryType = in_array($entryType, $allowedEntryTypes, true) ? $entryType : '';

        $projectFilter = $forcedProjectId !== null ? (string) $forcedProjectId : trim((string) ($input['project_id'] ?? ''));
        $userFilter = trim((string) ($input['user_id'] ?? ''));
        $issue = trim((string) ($input['issue'] ?? ''));
        $issue = $issue === 'all' ? 'all' : '';
        $sort = trim((string) ($input['sort'] ?? self::DEFAULT_SORT));
        $sort = array_key_exists($sort, $this->sortOptions()) ? $sort : self::DEFAULT_SORT;
        $direction = strtolower(trim((string) ($input['direction'] ?? self::DEFAULT_DIRECTION)));
        $direction = in_array($direction, ['asc', 'desc'], true) ? $direction : self::DEFAULT_DIRECTION;
        $page = max(self::DEFAULT_PAGE, (int) ($input['page'] ?? self::DEFAULT_PAGE));
        $perPage = (int) ($input['per_page'] ?? self::DEFAULT_PER_PAGE);
        $perPage = in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : self::DEFAULT_PER_PAGE;

        return [
            'date_from' => $this->normalizeDate($input['date_from'] ?? null),
            'date_to' => $this->normalizeDate($input['date_to'] ?? null),
            'project_id' => $this->normalizeProjectFilter($projectFilter),
            'user_id' => $this->normalizePositiveIntOrEmpty($userFilter),
            'entry_type' => $entryType,
            'scope' => $scope,
            'issue' => $issue,
            'sort' => $sort,
            'direction' => $direction,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    public function list(array $filters): array
    {
        return $this->fetchBookings($filters);
    }

    public function paginatedList(array $filters): array
    {
        if (!$this->connection->tableExists('timesheets')) {
            return [
                'items' => [],
                'total' => 0,
                'page' => 1,
                'per_page' => (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE),
                'total_pages' => 1,
            ];
        }

        $perPage = in_array((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), self::PER_PAGE_OPTIONS, true)
            ? (int) $filters['per_page']
            : self::DEFAULT_PER_PAGE;
        $page = max(1, (int) ($filters['page'] ?? self::DEFAULT_PAGE));
        $total = $this->count($filters);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;
        $pageIds = $this->fetchPageIds($filters, $perPage, $offset);

        return [
            'items' => $this->fetchBookingsByIds($pageIds),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
        ];
    }

    public function count(array $filters): int
    {
        if (!$this->connection->tableExists('timesheets')) {
            return 0;
        }

        [$where, $bindings] = $this->buildFilterClause($filters);

        return (int) ($this->connection->fetchColumn(
            'SELECT COUNT(*) FROM timesheets WHERE ' . $where,
            $bindings
        ) ?? 0);
    }

    public function sortOptions(): array
    {
        return [
            'date' => 'Datum',
            'employee' => 'Mitarbeiter',
            'project' => 'Projekt',
            'type' => 'Typ',
            'source' => 'Herkunft',
            'start' => 'Start',
            'end' => 'Ende',
            'net' => 'Netto',
            'status' => 'Status',
            'updated' => 'Letzte Aenderung',
        ];
    }

    public function perPageOptions(): array
    {
        return self::PER_PAGE_OPTIONS;
    }

    private function fetchBookings(array $filters, ?int $limit = null, int $offset = 0): array
    {
        if (!$this->connection->tableExists('timesheets')) {
            return [];
        }

        [$where, $bindings] = $this->buildFilterClause($filters);
        $hasSourceColumn = $this->hasTimesheetSourceColumn();
        $auditSelect = '0 AS change_count, NULL AS last_change_at, NULL AS last_action_type, NULL AS last_change_reason';
        $auditJoin = '';

        if ($this->connection->tableExists('timesheet_change_log')) {
            $auditSelect = 'audit.change_count, audit.last_change_at, audit.last_action_type, audit.last_change_reason';
            [$auditWhere, $auditBindings] = $this->buildFilterClause($filters, 'audit_timesheets', 'audit_');
            $bindings = [...$bindings, ...$auditBindings];
            $auditJoin = 'LEFT JOIN (
                SELECT
                    change_log.timesheet_id,
                    COUNT(*) AS change_count,
                    MAX(change_log.created_at) AS last_change_at,
                    SUBSTRING_INDEX(
                        GROUP_CONCAT(change_log.action_type ORDER BY change_log.created_at DESC SEPARATOR "||"),
                        "||",
                        1
                    ) AS last_action_type,
                    SUBSTRING_INDEX(
                        GROUP_CONCAT(change_log.change_reason ORDER BY change_log.created_at DESC SEPARATOR "||"),
                        "||",
                        1
                    ) AS last_change_reason
                FROM timesheet_change_log AS change_log
                INNER JOIN timesheets AS audit_timesheets ON audit_timesheets.id = change_log.timesheet_id
                WHERE ' . $auditWhere . '
                GROUP BY change_log.timesheet_id
            ) AS audit ON audit.timesheet_id = timesheets.id';
        }

        $sql = 'SELECT
                ' . $this->bookingSelectColumns($auditSelect) . '
            FROM timesheets
            LEFT JOIN users ON users.id = timesheets.user_id
            LEFT JOIN projects ON projects.id = timesheets.project_id
            ' . $auditJoin . '
            WHERE ' . $where . '
            ORDER BY ' . $this->orderClause($filters, $hasSourceColumn);

        if ($limit !== null) {
            $sql .= ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        }

        $rows = $this->connection->fetchAll($sql, $bindings);

        return array_map(fn (array $row): array => $this->hydrateBookingRow($row), $rows);
    }

    private function fetchPageIds(array $filters, int $limit, int $offset): array
    {
        if (!$this->connection->tableExists('timesheets')) {
            return [];
        }

        [$where, $bindings] = $this->buildFilterClause($filters);
        $hasSourceColumn = $this->hasTimesheetSourceColumn();
        $rows = $this->connection->fetchAll(
            'SELECT timesheets.id
             FROM timesheets
             LEFT JOIN users ON users.id = timesheets.user_id
             LEFT JOIN projects ON projects.id = timesheets.project_id
             WHERE ' . $where . '
             ORDER BY ' . $this->orderClause($filters, $hasSourceColumn) . '
             LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $bindings
        );

        return array_values(array_filter(
            array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $rows),
            static fn (int $id): bool => $id > 0
        ));
    }

    private function fetchBookingsByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $ids),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids === [] || !$this->connection->tableExists('timesheets')) {
            return [];
        }

        $mainPlaceholders = [];
        $bindings = [];

        foreach ($ids as $index => $id) {
            $key = 'id_' . $index;
            $mainPlaceholders[] = ':' . $key;
            $bindings[$key] = $id;
        }

        $auditSelect = '0 AS change_count, NULL AS last_change_at, NULL AS last_action_type, NULL AS last_change_reason';
        $auditJoin = '';

        if ($this->connection->tableExists('timesheet_change_log')) {
            $auditPlaceholders = [];

            foreach ($ids as $index => $id) {
                $key = 'audit_id_' . $index;
                $auditPlaceholders[] = ':' . $key;
                $bindings[$key] = $id;
            }

            $auditSelect = 'audit.change_count, audit.last_change_at, audit.last_action_type, audit.last_change_reason';
            $auditJoin = 'LEFT JOIN (
                SELECT
                    change_log.timesheet_id,
                    COUNT(*) AS change_count,
                    MAX(change_log.created_at) AS last_change_at,
                    SUBSTRING_INDEX(
                        GROUP_CONCAT(change_log.action_type ORDER BY change_log.created_at DESC SEPARATOR "||"),
                        "||",
                        1
                    ) AS last_action_type,
                    SUBSTRING_INDEX(
                        GROUP_CONCAT(change_log.change_reason ORDER BY change_log.created_at DESC SEPARATOR "||"),
                        "||",
                        1
                    ) AS last_change_reason
                FROM timesheet_change_log AS change_log
                WHERE change_log.timesheet_id IN (' . implode(', ', $auditPlaceholders) . ')
                GROUP BY change_log.timesheet_id
            ) AS audit ON audit.timesheet_id = timesheets.id';
        }

        $orderIds = implode(',', $ids);
        $rows = $this->connection->fetchAll(
            'SELECT
                ' . $this->bookingSelectColumns($auditSelect) . '
             FROM timesheets
             LEFT JOIN users ON users.id = timesheets.user_id
             LEFT JOIN projects ON projects.id = timesheets.project_id
             ' . $auditJoin . '
             WHERE timesheets.id IN (' . implode(', ', $mainPlaceholders) . ')
             ORDER BY FIELD(timesheets.id, ' . $orderIds . ')',
            $bindings
        );

        return array_map(fn (array $row): array => $this->hydrateBookingRow($row), $rows);
    }

    public function find(int $id): ?array
    {
        if ($id <= 0 || !$this->connection->tableExists('timesheets')) {
            return null;
        }

        $auditSelect = '0 AS change_count, NULL AS last_change_at, NULL AS last_action_type, NULL AS last_change_reason';
        $auditJoin = '';
        $bindings = ['id' => $id];

        if ($this->connection->tableExists('timesheet_change_log')) {
            $auditSelect = 'audit.change_count, audit.last_change_at, audit.last_action_type, audit.last_change_reason';
            $auditJoin = 'LEFT JOIN (
                SELECT
                    change_log.timesheet_id,
                    COUNT(*) AS change_count,
                    MAX(change_log.created_at) AS last_change_at,
                    SUBSTRING_INDEX(
                        GROUP_CONCAT(change_log.action_type ORDER BY change_log.created_at DESC SEPARATOR "||"),
                        "||",
                        1
                    ) AS last_action_type,
                    SUBSTRING_INDEX(
                        GROUP_CONCAT(change_log.change_reason ORDER BY change_log.created_at DESC SEPARATOR "||"),
                        "||",
                        1
                    ) AS last_change_reason
                FROM timesheet_change_log AS change_log
                WHERE change_log.timesheet_id = :audit_id
                GROUP BY change_log.timesheet_id
             ) AS audit ON audit.timesheet_id = timesheets.id';
            $bindings['audit_id'] = $id;
        }

        $rows = $this->connection->fetchAll(
            'SELECT
                ' . $this->bookingSelectColumns($auditSelect) . '
             FROM timesheets
             LEFT JOIN users ON users.id = timesheets.user_id
             LEFT JOIN projects ON projects.id = timesheets.project_id
             ' . $auditJoin . '
             WHERE timesheets.id = :id
             LIMIT 1',
            $bindings
        );

        if ($rows === []) {
            return null;
        }

        return $this->hydrateBookingRow($rows[0]);
    }

    public function createManual(array $payload, int $adminUserId, ?int $forcedProjectId = null): array
    {
        $reason = trim((string) ($payload['change_reason'] ?? ''));

        if ($reason === '') {
            throw new InvalidArgumentException('Bitte eine fachliche Begruendung angeben.');
        }

        $normalized = $this->normalizeManualCreatePayload($payload, $forcedProjectId);
        if ((string) $normalized['entry_type'] !== 'work') {
            throw new InvalidArgumentException('Ganztagige Abwesenheiten muessen ueber einen Von-bis-Zeitraum gebucht werden.');
        }
        $this->assertActiveUserExists((int) $normalized['user_id']);

        if (!$this->connection->tableExists('timesheets')) {
            throw new InvalidArgumentException('Die Buchungstabelle ist nicht verfuegbar.');
        }

        return $this->withAccountingWriteLock(function () use ($normalized, $payload, $adminUserId, $reason): array {
            $this->assertAccountingPeriodOpen(
                (int) $normalized['user_id'],
                $normalized['project_id'],
                (string) $normalized['work_date']
            );
            $this->assertDayConflictFree($normalized, null);

            $policy = $this->pauses?->configuredPolicy((int) $normalized['user_id'], $normalized['work_date']);
            $documented = $policy === null ? 0 : max(0, (int) ($payload['break_minutes'] ?? 0));
            if ($policy !== null) {
                $breaks = $documented === 0 ? [] : [['duration_minutes' => $documented]];
                if ($breaks !== []) {
                    $this->pauses->validateEvidence($normalized, $breaks);
                }
                $normalized = array_replace($normalized, $this->calculator->calculateDocumented($normalized['work_date'], $normalized['start_time'], $normalized['end_time'], $breaks));
            }

            $bookingId = 0;

            $this->connection->transaction(function () use ($normalized, $adminUserId, $reason, $policy, $documented, &$bookingId): void {
                $this->assertWorkOverlapFree($normalized);
                $this->connection->execute(
                    'INSERT INTO timesheets (
                        user_id, project_id, created_by_user_id, work_date, start_time, end_time, gross_minutes, break_minutes, net_minutes' . $this->insertColumnSql('credited_minutes') . ', expenses_amount, entry_type' . $this->insertColumnSql('absence_reason_code') . ', source, note, created_at, updated_at
                    ) VALUES (
                        :user_id, :project_id, :created_by_user_id, :work_date, :start_time, :end_time, :gross_minutes, :break_minutes, :net_minutes' . $this->insertValueSql('credited_minutes') . ', 0, :entry_type' . $this->insertValueSql('absence_reason_code') . ', "admin", :note, NOW(), NOW()
                    )',
                    $this->bookingWriteBindings([
                        ...$normalized,
                        'created_by_user_id' => $adminUserId > 0 ? $adminUserId : null,
                    ])
                );

                $bookingId = $this->connection->lastInsertId();
                if ($policy !== null) {
                    $this->pauses->attachSnapshot($bookingId, $policy);
                    if ($documented > 0) {
                        $this->pauses->addDuration($bookingId, $adminUserId, $documented, 'admin_manual', null);
                    }
                }
                $this->pauses?->recalculateAutomaticDay((int) $normalized['user_id'], $normalized['work_date'], $adminUserId);
                $after = $this->find($bookingId);
                $this->logChange($bookingId, 'manual_created', $adminUserId, $reason, null, $after);
            });

            $booking = $this->find($bookingId);

            if ($booking === null) {
                throw new InvalidArgumentException('Die nacherfasste Buchung konnte nicht geladen werden.');
            }

            return $booking;
        });
    }

    public function update(int $id, array $payload, int $changedByUserId, string $reason): ?array
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Bitte eine fachliche Begruendung angeben.');
        }

        $before = $this->find($id);

        if ($before === null) {
            throw new InvalidArgumentException('Die Buchung wurde nicht gefunden.');
        }
        $this->assertStandaloneBooking($before);

        return $this->withAccountingWriteLock(function () use ($id, $payload, $changedByUserId, $reason): ?array {
            // A pause attestation or another writer may have committed while this
            // request was waiting for the global accounting lock.
            $before = $this->find($id);
            if ($before === null) {
                throw new InvalidArgumentException('Die Buchung wurde nicht gefunden.');
            }
            $this->assertStandaloneBooking($before);
            $this->assertNotLockedByAccountingClosure($id);

            $normalized = $this->normalizeBookingPayload($payload, $before);
            $pausePolicy = $this->pauses?->snapshot($id);
            $recordedBreaks = $this->pauses?->breaks($id) ?? [];
            if ($pausePolicy !== null || $recordedBreaks !== []) {
                if ((int) ($payload['break_minutes'] ?? $before['break_minutes']) !== (int) $before['break_minutes']
                    || $normalized['work_date'] !== $before['work_date'] || $normalized['entry_type'] !== $before['entry_type']) {
                    throw new InvalidArgumentException('Das Datum, die Buchungsart und dokumentierte Pausen dieser Buchung können nur über den passenden Korrekturweg geändert werden.');
                }
                if (($normalized['start_time'] !== $before['start_time'] || $normalized['end_time'] !== $before['end_time']) && $recordedBreaks !== []) {
                    $this->pauses->validateEvidence($normalized, $recordedBreaks);
                }
                if ($pausePolicy !== null && !empty($normalized['start_time'])) {
                    $normalized = array_replace($normalized, $this->calculator->calculateDocumented($normalized['work_date'], $normalized['start_time'], $normalized['end_time'], $recordedBreaks));
                    if (($pausePolicy['capture_mode'] ?? '') === 'automatic') {
                        $modelled = min($normalized['net_minutes'], (int) ($before['modelled_break_minutes'] ?? 0));
                        $normalized['break_minutes'] += $modelled;
                        $normalized['net_minutes'] -= $modelled;
                    }
                }
            }
            $this->assertAccountingPeriodOpen(
                (int) ($before['user_id'] ?? 0),
                $normalized['project_id'],
                (string) $normalized['work_date']
            );
            $this->assertDayConflictFree(['user_id' => (int) ($before['user_id'] ?? 0)] + $normalized, $id);

            $this->connection->transaction(function () use ($id, $normalized, $changedByUserId, $reason, $before): void {
                (new TimesheetPauseEvidenceGuard($this->connection))->assertChangeAllowed($id, $normalized);
                if (empty($before['is_deleted']) && ($normalized['work_date'] !== $before['work_date']
                    || $normalized['start_time'] !== $before['start_time'] || $normalized['end_time'] !== $before['end_time'])) {
                    $this->assertWorkOverlapFree(['user_id' => $before['user_id']] + $normalized, $id);
                }
                if ($this->signatureRelevantChanges($before, $normalized)) {
                    $this->signatureService?->archiveActiveForTimesheet($id, $changedByUserId);
                }

                $this->connection->execute(
                    'UPDATE timesheets SET
                        project_id = :project_id,
                        work_date = :work_date,
                        start_time = :start_time,
                        end_time = :end_time,
                        gross_minutes = :gross_minutes,
                        break_minutes = :break_minutes,
                        net_minutes = :net_minutes,
                        entry_type = :entry_type,
                        ' . $this->updateAssignmentSql('absence_reason_code') . '
                        ' . $this->updateAssignmentSql('credited_minutes') . '
                        note = :note,
                        updated_at = NOW()
                     WHERE id = :id',
                    $this->bookingWriteBindings([
                        ...$normalized,
                        'id' => $id,
                    ])
                );

                $this->pauses?->recalculateAutomaticDay((int) $before['user_id'], $normalized['work_date'], $changedByUserId);
                $after = $this->find($id);
                $this->logChange($id, 'updated', $changedByUserId, $reason, $before, $after);
            });

            return $this->find($id);
        });
    }

    public function bulkAssign(array $bookingIds, ?int $projectId, int $changedByUserId, string $reason): int
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Bitte eine fachliche Begruendung angeben.');
        }

        $bookingIds = array_values(array_unique(array_filter(array_map(static fn ($id): int => (int) $id, $bookingIds), static fn (int $id): bool => $id > 0)));

        if ($bookingIds === []) {
            throw new InvalidArgumentException('Bitte mindestens eine Buchung auswaehlen.');
        }

        $this->assertProjectExists($projectId);

        return $this->withAccountingWriteLock(function () use ($bookingIds, $projectId, $changedByUserId, $reason): int {
            $updated = 0;

            $this->connection->transaction(function () use ($bookingIds, $projectId, $changedByUserId, $reason, &$updated): void {
                foreach ($bookingIds as $bookingId) {
                    $before = $this->find($bookingId);

                    if ($before === null) {
                        continue;
                    }
                    $this->assertStandaloneBooking($before);

                    $this->assertNotLockedByAccountingClosure($bookingId);
                    $this->assertAccountingPeriodOpen(
                        (int) ($before['user_id'] ?? 0),
                        $projectId,
                        (string) ($before['work_date'] ?? '')
                    );

                    if ((int) ($before['project_id'] ?? 0) !== (int) ($projectId ?? 0)) {
                        $this->signatureService?->archiveActiveForTimesheet($bookingId, $changedByUserId);
                    }

                    $this->connection->execute(
                        'UPDATE timesheets SET project_id = :project_id, updated_at = NOW() WHERE id = :id',
                        [
                            'id' => $bookingId,
                            'project_id' => $projectId,
                        ]
                    );

                    $after = $this->find($bookingId);
                    $this->logChange($bookingId, 'bulk_project_reassigned', $changedByUserId, $reason, $before, $after);
                    $updated++;
                }
            });

            return $updated;
        });
    }

    public function archive(int $id, int $changedByUserId, string $reason): void
    {
        $this->setArchivedState($id, true, $changedByUserId, $reason);
    }

    public function restore(int $id, int $changedByUserId, string $reason): void
    {
        $this->setArchivedState($id, false, $changedByUserId, $reason);
    }

    public function exportRows(array $filters): array
    {
        $rows = $this->list($filters);
        $timesheetIds = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $rows);
        $signatures = $this->signatureService?->listForTimesheetsGrouped($timesheetIds) ?? [];
        $assessments = $this->pauses?->assessmentsForEntries($rows) ?? [];

        return array_map(
            function (array $row) use ($signatures, $assessments): array {
                $export = $this->exportRow($row, $signatures[(int) ($row['id'] ?? 0)] ?? null);
                if ($assessments === []) {
                    return $export;
                }
                $day = $assessments[$row['id']] ?? [];
                return $export + [
                    'Pausenprüfung Arbeitstage' => implode(', ', $day['linked_work_dates'] ?? []),
                    'Dokumentierte Tagespause (Min)' => $day['documented_break_minutes'] ?? '',
                    'Pflichtpause am Arbeitstag (Min)' => $day['required_break_minutes'] ?? '',
                    'Fehlende Pflichtpause am Arbeitstag (Min)' => $day['missing_break_minutes'] ?? '',
                    'Legacy-Pausenabzug ohne Nachweis (Min)' => $day['legacy_deduction_minutes'] ?? '',
                    'Pausenprüfung' => match ($day['calculation_status'] ?? null) {
                        'resolved' => 'Geprüft', 'pending' => 'Laufend', 'needs_clarification' => 'Klärungsbedarf', default => '',
                    },
                ];
            },
            $rows
        );
    }

    private function exportRow(array $row, ?array $signature): array
    {
        return [
                'Datum' => (string) ($row['work_date'] ?? ''),
                'Mitarbeiter' => (string) ($row['employee_name'] ?? ''),
                'Mitarbeiter-Nr' => (string) ($row['employee_number'] ?? ''),
                'Projekt' => (string) ($row['project_name_display'] ?? ''),
                'Projekt-Nr' => (string) ($row['project_number'] ?? ''),
                'Typ' => (string) ($row['semantic_entry_type'] ?? $row['entry_type'] ?? ''),
                'Herkunft' => (string) ($row['source_label'] ?? $this->sourceLabel((string) ($row['source'] ?? 'app'))),
                'Start' => (string) ($row['start_time'] ?? ''),
                'Ende' => (string) ($row['end_time'] ?? ''),
                'Pause (Min)' => empty($row['booking_overlap']) ? (int) ($row['break_minutes'] ?? 0) : '',
                'Netto (Min)' => empty($row['booking_overlap']) ? (int) ($row['net_minutes'] ?? 0) : '',
                'Gutschrift (Min)' => isset($row['credited_minutes']) ? (int) $row['credited_minutes'] : '',
                'Abwesenheitsgrund' => (string) ($row['absence_reason_label'] ?? ''),
                'Status' => (int) ($row['is_deleted'] ?? 0) === 1 ? 'Archiviert' : 'Aktiv',
                'Kundenbestaetigung' => $signature !== null ? 'Ja' : 'Nein',
                'Kundenbestaetigung Name' => (string) ($signature['customer_name'] ?? ''),
                'Kundenbestaetigung Datum/Uhrzeit' => (string) ($signature['signed_at'] ?? ''),
                'Aenderungen' => (int) ($row['change_count'] ?? 0),
                'Hinweis' => !empty($row['booking_overlap']) ? TimesheetOverlap::MESSAGE : (string) ($row['version_hint'] ?? ''),
                'Notiz' => (string) ($row['note'] ?? ''),
        ];
    }

    public function accountingRows(string $period, string $profile = 'basic', bool $includeArchived = false): array
    {
        if ($profile !== 'basic') {
            throw new InvalidArgumentException('Nur das Exportprofil "basic" wird aktuell unterstuetzt.');
        }

        $range = $this->periodRange($period);
        $rows = $this->list([
            'date_from' => $range['start']->format('Y-m-d'),
            'date_to' => $range['end']->format('Y-m-d'),
            'project_id' => '',
            'user_id' => '',
            'entry_type' => '',
            'scope' => $includeArchived ? 'all' : 'active',
        ]);
        $assessments = $this->pauses?->assessmentsForEntries($rows) ?? [];

        return array_map(
            static fn (array $row): array => [
                'work_date' => (string) ($row['work_date'] ?? ''),
                'employee_number' => (string) ($row['employee_number'] ?? ''),
                'employee_name' => (string) ($row['employee_name'] ?? ''),
                'project_number' => (string) ($row['project_number'] ?? ''),
                'project_name' => (string) ($row['project_name_display'] ?? ''),
                'entry_type' => (string) ($row['semantic_entry_type'] ?? $row['entry_type'] ?? ''),
                'source' => (string) ($row['source'] ?? 'app'),
                'source_label' => (string) ($row['source_label'] ?? 'App'),
                'gross_minutes' => empty($row['booking_overlap']) ? (int) ($row['gross_minutes'] ?? 0) : null,
                'break_minutes' => empty($row['booking_overlap']) ? (int) ($row['break_minutes'] ?? 0) : null,
                'net_minutes' => empty($row['booking_overlap']) ? (int) ($row['net_minutes'] ?? 0) : null,
                'credited_minutes' => isset($row['credited_minutes']) ? (int) $row['credited_minutes'] : null,
                'absence_reason_code' => $row['absence_reason_code'] ?? null,
                'expenses_amount' => (string) ($row['expenses_amount'] ?? '0.00'),
                'note' => (string) ($row['note'] ?? ''),
                'booking_status' => match (true) {
                    !empty($row['booking_overlap']) => 'overlapping',
                    (int) ($row['is_deleted'] ?? 0) === 1 => 'archived',
                    default => 'active',
                },
                ...($assessments === [] ? [] : [
                    'break_assessment_work_dates' => implode(', ', $assessments[$row['id']]['linked_work_dates'] ?? []),
                    'documented_day_break_minutes' => $assessments[$row['id']]['documented_break_minutes'] ?? null,
                    'required_day_break_minutes' => $assessments[$row['id']]['required_break_minutes'] ?? null,
                    'missing_day_break_minutes' => $assessments[$row['id']]['missing_break_minutes'] ?? null,
                    'legacy_day_deduction_minutes' => $assessments[$row['id']]['legacy_deduction_minutes'] ?? null,
                    'break_assessment_status' => $assessments[$row['id']]['calculation_status'] ?? null,
                ]),
            ],
            $rows
        );
    }

    public function entryTypeOptions(): array
    {
        return [
            'work' => 'Arbeit',
            'sick' => 'Krank',
            'vacation' => 'Urlaub',
            'holiday' => 'Feiertag',
            'absent' => 'Fehlt',
        ];
    }

    public function absenceReasonOptions(): array
    {
        return [
            'vacation_paid' => 'Bezahlter Urlaub',
            'sick_paid' => 'Bezahlte Krankheit',
            'sick_unpaid' => 'Unbezahlte Krankheit',
            'paid_leave' => 'Bezahlte Freistellung',
            'employer_release_paid' => 'Bezahlte Arbeitgeberfreistellung',
            'unpaid_leave' => 'Unbezahlte Abwesenheit (kein Erholungsurlaub)',
            'unexcused_absence' => 'Unentschuldigtes Fehlen',
        ];
    }

    private function bookingSelectColumns(string $auditSelect): string
    {
        return implode(",\n                ", [
            'timesheets.id',
            'timesheets.user_id',
            'timesheets.project_id',
            'timesheets.work_date',
            'timesheets.start_time',
            'timesheets.end_time',
            'timesheets.gross_minutes',
            'timesheets.break_minutes',
            'timesheets.net_minutes',
            $this->connection->columnExists('timesheets', 'modelled_break_minutes') ? 'timesheets.modelled_break_minutes' : '0 AS modelled_break_minutes',
            TimesheetOverlap::disputedSql('timesheets') . ' AS booking_overlap',
            $this->creditedMinutesSelect(),
            'timesheets.expenses_amount',
            'timesheets.entry_type',
            $this->absenceReasonSelect(),
            $this->sourceSelect(),
            $this->absencePeriodSelect(),
            $this->vacationRequestSelect(),
            $this->absencePeriodDateSelect('date_from'),
            $this->absencePeriodDateSelect('date_to'),
            $this->absencePeriodSourceSelect(),
            'timesheets.note',
            'timesheets.updated_at',
            'COALESCE(timesheets.is_deleted, 0) AS is_deleted',
            'timesheets.deleted_at',
            'timesheets.deleted_by_user_id',
            'users.employee_number',
            'users.first_name',
            'users.last_name',
            'COALESCE(users.is_deleted, 0) AS user_is_deleted',
            'projects.project_number',
            'projects.name AS project_name',
            'COALESCE(projects.is_deleted, 0) AS project_is_deleted',
            $auditSelect,
        ]);
    }

    private function creditedMinutesSelect(): string
    {
        return $this->connection->columnExists('timesheets', 'credited_minutes')
            ? 'timesheets.credited_minutes'
            : 'NULL AS credited_minutes';
    }

    private function absenceReasonSelect(): string
    {
        return $this->connection->columnExists('timesheets', 'absence_reason_code')
            ? 'timesheets.absence_reason_code'
            : 'NULL AS absence_reason_code';
    }

    private function sourceSelect(): string
    {
        return $this->hasTimesheetSourceColumn()
            ? 'COALESCE(timesheets.source, "app") AS source'
            : '"app" AS source';
    }

    private function absencePeriodSelect(): string
    {
        return $this->connection->columnExists('timesheets', 'absence_period_id')
            ? 'timesheets.absence_period_id'
            : 'NULL AS absence_period_id';
    }

    private function vacationRequestSelect(): string
    {
        return $this->connection->columnExists('timesheets', 'vacation_request_id')
            ? 'timesheets.vacation_request_id'
            : 'NULL AS vacation_request_id';
    }

    private function absencePeriodDateSelect(string $column): string
    {
        return $this->connection->tableExists('absence_periods')
            ? '(SELECT absence_periods.' . $column . ' FROM absence_periods WHERE absence_periods.id = timesheets.absence_period_id) AS absence_period_' . $column
            : 'NULL AS absence_period_' . $column;
    }

    private function absencePeriodSourceSelect(): string
    {
        return $this->connection->tableExists('absence_periods')
            ? '(SELECT absence_periods.source FROM absence_periods WHERE absence_periods.id = timesheets.absence_period_id) AS absence_period_source'
            : 'NULL AS absence_period_source';
    }

    private function insertColumnSql(string $column): string
    {
        return $this->connection->columnExists('timesheets', $column) ? ', ' . $column : '';
    }

    private function insertValueSql(string $column): string
    {
        return $this->connection->columnExists('timesheets', $column) ? ', :' . $column : '';
    }

    private function updateAssignmentSql(string $column): string
    {
        return $this->connection->columnExists('timesheets', $column) ? $column . ' = :' . $column . ',' : '';
    }

    private function bookingWriteBindings(array $bindings): array
    {
        foreach (['credited_minutes', 'absence_reason_code'] as $column) {
            if (!$this->connection->columnExists('timesheets', $column)) {
                unset($bindings[$column]);
            }
        }

        return $bindings;
    }

    private function setArchivedState(int $id, bool $archived, int $changedByUserId, string $reason): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Bitte eine fachliche Begruendung angeben.');
        }

        $before = $this->find($id);

        if ($before === null) {
            throw new InvalidArgumentException('Die Buchung wurde nicht gefunden.');
        }
        $this->assertStandaloneBooking($before);

        $this->withAccountingWriteLock(function () use ($id, $archived, $changedByUserId, $reason, $before): void {
            $current = $this->find($id);

            if ($current === null) {
                throw new InvalidArgumentException('Die Buchung wurde nicht gefunden.');
            }

            $this->assertNotLockedByAccountingClosure($id);
            $this->assertAccountingPeriodOpen(
                (int) ($current['user_id'] ?? 0),
                isset($current['project_id']) ? (int) $current['project_id'] : null,
                (string) ($current['work_date'] ?? '')
            );

            if (!$archived) {
                $this->assertDayConflictFree($current, $id);
            }

            $this->connection->transaction(function () use ($id, $archived, $changedByUserId, $reason, $current): void {
                if (!$archived) {
                    $this->assertWorkOverlapFree($current, $id);
                }
                $this->connection->execute(
                    'UPDATE timesheets SET
                        is_deleted = :is_deleted,
                        deleted_at = :deleted_at,
                        deleted_by_user_id = :deleted_by_user_id,
                        updated_at = NOW()
                     WHERE id = :id',
                    [
                        'id' => $id,
                        'is_deleted' => $archived ? 1 : 0,
                        'deleted_at' => $archived ? (new DateTimeImmutable())->format('Y-m-d H:i:s') : null,
                        'deleted_by_user_id' => $archived ? $changedByUserId : null,
                    ]
                );

                if ($archived) {
                    $this->signatureService?->archiveActiveForTimesheet($id, $changedByUserId);
                }

                $this->pauses?->recalculateAutomaticDay((int) $current['user_id'], $current['work_date'], $changedByUserId);
                $after = $this->find($id);
                $this->logChange($id, $archived ? 'archived' : 'restored', $changedByUserId, $reason, $current, $after);
            });
        });
    }

    private function normalizeManualCreatePayload(array $payload, ?int $forcedProjectId = null): array
    {
        $userId = (int) $this->normalizePositiveIntOrEmpty((string) ($payload['user_id'] ?? ''));

        if ($userId <= 0) {
            throw new InvalidArgumentException('Bitte einen Mitarbeiter auswaehlen.');
        }

        $entryType = trim((string) ($payload['entry_type'] ?? 'work'));
        $entryType = array_key_exists($entryType, $this->entryTypeOptions()) ? $entryType : 'work';
        if ($entryType === 'vacation' && trim((string) ($payload['absence_reason_code'] ?? '')) === 'unpaid_leave') {
            $entryType = 'absent';
        }
        $workDate = $this->normalizeDate($payload['work_date'] ?? null);

        if ($workDate === null) {
            throw new InvalidArgumentException('Bitte ein gueltiges Datum angeben.');
        }

        $startTime = $this->normalizeTime($payload['start_time'] ?? null);
        $endTime = $this->normalizeTime($payload['end_time'] ?? null);
        $manualBreakMinutes = max(0, (int) ($payload['break_minutes'] ?? 0));
        $note = self::nullableTrimmed($payload['note'] ?? null);

        if ($entryType === 'work') {
            if ($startTime === null || $endTime === null) {
                throw new InvalidArgumentException('Start- und Endzeit sind fuer Arbeitsbuchungen erforderlich.');
            }

            $calculation = $this->calculator->calculate($workDate, $startTime, $endTime, $manualBreakMinutes, $entryType);
            $grossMinutes = (int) ($calculation['gross_minutes'] ?? 0);
            $breakMinutes = (int) ($calculation['break_minutes'] ?? $manualBreakMinutes);
            $netMinutes = (int) ($calculation['net_minutes'] ?? 0);
            $absenceReasonCode = null;
            $creditedMinutes = null;
        } else {
            $startTime = null;
            $endTime = null;
            $grossMinutes = 0;
            $breakMinutes = 0;
            $netMinutes = 0;
            $absenceReasonCode = $this->normalizeAbsenceReason($entryType, $payload['absence_reason_code'] ?? null);
            $creditedMinutes = $this->creditedMinutesForAbsence($userId, $workDate, $absenceReasonCode);
        }

        $projectId = $forcedProjectId ?? $this->normalizeProjectValue($payload['project_id'] ?? null);
        $this->assertProjectExists($projectId);

        return [
            'user_id' => $userId,
            'project_id' => $projectId,
            'work_date' => $workDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'gross_minutes' => $grossMinutes,
            'break_minutes' => $breakMinutes,
            'net_minutes' => $netMinutes,
            'entry_type' => $entryType,
            'absence_reason_code' => $absenceReasonCode,
            'credited_minutes' => $creditedMinutes,
            'note' => $note,
        ];
    }

    private function assertNotLockedByAccountingClosure(int $timesheetId): void
    {
        if ($timesheetId <= 0
            || !$this->connection->tableExists('accounting_closures')
            || !$this->connection->tableExists('accounting_closure_items')) {
            return;
        }

        $locked = (int) ($this->connection->fetchColumn(
            'SELECT COUNT(*)
             FROM accounting_closure_items
             INNER JOIN accounting_closures ON accounting_closures.id = accounting_closure_items.closure_id
             WHERE accounting_closure_items.timesheet_id = :timesheet_id
               AND accounting_closures.status IN ("final", "correction")',
            ['timesheet_id' => $timesheetId]
        ) ?? 0) > 0;

        if ($locked) {
            throw new InvalidArgumentException('Diese Buchung ist Teil eines festgeschriebenen Abrechnungsabschlusses. Normale Aenderungen sind gesperrt.');
        }
    }

    private function assertAccountingPeriodOpen(int $userId, ?int $projectId, string $workDate): void
    {
        $this->writeGuard?->assertAccountingPeriodOpen($userId, $projectId, $workDate);
    }

    private function assertDayConflictFree(array $booking, ?int $excludeTimesheetId): void
    {
        $userId = (int) ($booking['user_id'] ?? 0);
        $workDate = (string) ($booking['work_date'] ?? '');
        $entryType = (string) ($booking['entry_type'] ?? 'work');

        if ($entryType === 'work') {
            $this->dayConflictService?->assertNoConflictForWork($userId, $workDate, $excludeTimesheetId);

            return;
        }

        $user = $this->userForTarget($userId);
        $target = $user === null ? 0 : (int) ($this->dailyTargetService?->effectiveTargetForDate($user, $workDate) ?? 0);

        if ($target <= 0) {
            throw new InvalidArgumentException('Am gewaehlten Datum liegt fuer diesen Mitarbeiter kein anrechenbarer Arbeitstag vor.');
        }

        $this->dayConflictService?->assertNoConflictForFullDayAbsence($userId, $workDate, $excludeTimesheetId);
    }

    private function assertWorkOverlapFree(array $booking, ?int $excludeTimesheetId = null): void
    {
        if ($booking['entry_type'] !== 'work') {
            return;
        }

        try {
            $this->dayConflictService?->assertNoWorkOverlap(
                (int) $booking['user_id'], $booking['work_date'], $booking['start_time'], $booking['end_time'],
                $excludeTimesheetId
            );
        } catch (WorkSessionConflict $exception) {
            throw new InvalidArgumentException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withAccountingWriteLock(callable $callback): mixed
    {
        // A legitimate void result must not run the mutation a second time
        // after the accounting lock has already been released.
        return $this->writeGuard !== null
            ? $this->writeGuard->withAccountingWriteLock($callback)
            : $callback();
    }

    private function normalizeBookingPayload(array $payload, array $before): array
    {
        $entryType = trim((string) ($payload['entry_type'] ?? ($before['entry_type'] ?? 'work')));
        $entryType = array_key_exists($entryType, $this->entryTypeOptions()) ? $entryType : 'work';
        $beforeEntryType = (string) ($before['entry_type'] ?? 'work');
        if (($beforeEntryType === 'work') !== ($entryType === 'work')) {
            throw new InvalidArgumentException('Arbeitszeit und ganztagige Abwesenheit koennen nicht ineinander umgewandelt werden.');
        }
        $requestedReason = trim((string) ($payload['absence_reason_code'] ?? ($before['absence_reason_code'] ?? '')));
        $absenceContextChanged = $entryType !== (string) ($before['entry_type'] ?? '')
            || $requestedReason !== trim((string) ($before['absence_reason_code'] ?? ''));
        if ($absenceContextChanged && $entryType === 'vacation' && $requestedReason === 'unpaid_leave') {
            $entryType = 'absent';
        }
        $workDate = $this->normalizeDate($payload['work_date'] ?? ($before['work_date'] ?? null));

        if ($workDate === null) {
            throw new InvalidArgumentException('Bitte ein gueltiges Datum angeben.');
        }

        $projectId = $this->normalizeProjectValue($payload['project_id'] ?? ($before['project_id'] ?? null));
        $this->assertProjectExists($projectId);
        $startInput = $payload['start_time'] ?? ($before['start_time'] ?? null);
        $endInput = $payload['end_time'] ?? ($before['end_time'] ?? null);
        $startTime = $this->normalizeTime($startInput);
        $endTime = $this->normalizeTime($endInput);

        if ($this->hasFilledTimeInput($startInput) && $startTime === null) {
            throw new InvalidArgumentException('Bitte eine gueltige Startzeit angeben.');
        }

        if ($this->hasFilledTimeInput($endInput) && $endTime === null) {
            throw new InvalidArgumentException('Bitte eine gueltige Endzeit angeben.');
        }

        $manualBreakMinutes = max(0, (int) ($payload['break_minutes'] ?? ($before['break_minutes'] ?? 0)));
        $note = self::nullableTrimmed($payload['note'] ?? ($before['note'] ?? null));

        if ($entryType === 'work' && $startTime !== null && $endTime !== null) {
            $calculation = $this->calculator->calculate($workDate, $startTime, $endTime, $manualBreakMinutes, $entryType);
            $grossMinutes = (int) ($calculation['gross_minutes'] ?? 0);
            $breakMinutes = (int) ($calculation['break_minutes'] ?? $manualBreakMinutes);
            $netMinutes = (int) ($calculation['net_minutes'] ?? 0);
            $absenceReasonCode = null;
            $creditedMinutes = null;
        } elseif ($entryType === 'work') {
            $grossMinutes = 0;
            $breakMinutes = $manualBreakMinutes;
            $netMinutes = 0;
            $absenceReasonCode = null;
            $creditedMinutes = null;
        } else {
            $startTime = null;
            $endTime = null;
            $grossMinutes = 0;
            $breakMinutes = 0;
            $netMinutes = 0;
            $reasonInput = $payload['absence_reason_code'] ?? ($before['absence_reason_code'] ?? null);
            $absenceContextUnchanged = $entryType === (string) ($before['entry_type'] ?? '')
                && $workDate === (string) ($before['work_date'] ?? '')
                && trim((string) ($reasonInput ?? '')) === trim((string) ($before['absence_reason_code'] ?? ''));
            $isLegacyUnchangedAbsence = $absenceContextUnchanged && trim((string) ($before['absence_reason_code'] ?? '')) === '';
            $absenceReasonCode = $absenceContextUnchanged
                ? (trim((string) ($before['absence_reason_code'] ?? '')) === '' ? null : (string) $before['absence_reason_code'])
                : $this->normalizeAbsenceReason($entryType, $reasonInput);
            $creditedMinutes = $absenceContextUnchanged || $isLegacyUnchangedAbsence
                ? (isset($before['credited_minutes']) ? (int) $before['credited_minutes'] : null)
                : $this->creditedMinutesForAbsence((int) ($before['user_id'] ?? 0), $workDate, $absenceReasonCode);
        }

        return [
            'project_id' => $projectId,
            'work_date' => $workDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'gross_minutes' => $grossMinutes,
            'break_minutes' => $breakMinutes,
            'net_minutes' => $netMinutes,
            'entry_type' => $entryType,
            'absence_reason_code' => $absenceReasonCode,
            'credited_minutes' => $creditedMinutes,
            'note' => $note,
        ];
    }

    private function normalizeAbsenceReason(string $entryType, mixed $value): ?string
    {
        if ($entryType === 'work') {
            return null;
        }

        $reason = trim((string) ($value ?? ''));
        $allowed = array_keys($this->absenceReasonOptions());
        $validForType = match ($entryType) {
            'vacation' => ['vacation_paid'],
            'sick' => ['sick_paid', 'sick_unpaid'],
            'absent' => ['paid_leave', 'employer_release_paid', 'unpaid_leave', 'unexcused_absence'],
            'holiday' => ['employer_release_paid'],
            default => $allowed,
        };

        if ($reason === '' || !in_array($reason, $validForType, true)) {
            throw new InvalidArgumentException('Bitte einen eindeutigen Abwesenheitsgrund auswaehlen.');
        }

        return $reason;
    }

    private function creditedMinutesForAbsence(int $userId, string $workDate, ?string $absenceReasonCode): int
    {
        if (!in_array($absenceReasonCode, ['vacation_paid', 'sick_paid', 'paid_leave', 'employer_release_paid'], true)) {
            return 0;
        }

        $user = $this->userForTarget($userId);

        return $user === null ? 0 : (int) ($this->dailyTargetService?->effectiveTargetForDate($user, $workDate) ?? 0);
    }

    private function userForTarget(int $userId): ?array
    {
        if ($userId <= 0 || !$this->connection->tableExists('users')) {
            return null;
        }

        $columns = [
            'id',
            $this->userColumnOrLiteral('target_hours_month', '0', 'target_hours_month'),
            $this->userColumnOrLiteral('target_hours_mode', '"month"', 'target_hours_mode'),
            $this->userColumnOrLiteral('target_hours_week', 'NULL', 'target_hours_week'),
            $this->userColumnOrLiteral('workdays_mask', '"1,2,3,4,5"', 'workdays_mask'),
            $this->userColumnOrLiteral('employment_start_date', 'NULL', 'employment_start_date'),
        ];

        return $this->connection->fetchOne(
            'SELECT ' . implode(', ', $columns) . ' FROM users WHERE id = :id LIMIT 1',
            ['id' => $userId]
        );
    }

    private function userColumnOrLiteral(string $column, string $literal, string $alias): string
    {
        return $this->connection->columnExists('users', $column)
            ? $column . ' AS ' . $alias
            : $literal . ' AS ' . $alias;
    }

    private function buildFilterClause(array $filters, string $alias = 'timesheets', string $bindingPrefix = ''): array
    {
        $clauses = [$this->scopeClause((string) ($filters['scope'] ?? 'active'), $alias)];
        $bindings = [];

        if (($filters['date_from'] ?? null) !== null) {
            $key = $bindingPrefix . 'date_from';
            $clauses[] = $alias . '.work_date >= :' . $key;
            $bindings[$key] = $filters['date_from'];
        }

        if (($filters['date_to'] ?? null) !== null) {
            $key = $bindingPrefix . 'date_to';
            $clauses[] = $alias . '.work_date <= :' . $key;
            $bindings[$key] = $filters['date_to'];
        }

        if (($filters['project_id'] ?? '') === '__none__') {
            $clauses[] = $alias . '.project_id IS NULL';
        } elseif (($filters['project_id'] ?? '') !== '') {
            $key = $bindingPrefix . 'project_id';
            $clauses[] = $alias . '.project_id = :' . $key;
            $bindings[$key] = (int) $filters['project_id'];
        }

        if (($filters['user_id'] ?? '') !== '') {
            $key = $bindingPrefix . 'user_id';
            $clauses[] = $alias . '.user_id = :' . $key;
            $bindings[$key] = (int) $filters['user_id'];
        }

        if (($filters['entry_type'] ?? '') !== '') {
            $entryType = (string) $filters['entry_type'];
            if ($this->connection->columnExists('timesheets', 'absence_reason_code') && $entryType === 'vacation') {
                $clauses[] = $alias . '.entry_type = "vacation"';
                $clauses[] = '(' . $alias . '.absence_reason_code = "vacation_paid" OR ' . $alias . '.absence_reason_code IS NULL)';
            } elseif ($this->connection->columnExists('timesheets', 'absence_reason_code') && $entryType === 'absent') {
                $clauses[] = '(' . $alias . '.entry_type = "absent" OR (' . $alias . '.entry_type = "vacation" AND ' . $alias . '.absence_reason_code = "unpaid_leave"))';
            } else {
                $key = $bindingPrefix . 'entry_type';
                $clauses[] = $alias . '.entry_type = :' . $key;
                $bindings[$key] = $entryType;
            }
        }

        if (($filters['issue'] ?? '') === 'all') {
            $clauses[] = 'COALESCE(' . $alias . '.is_deleted, 0) = 0';
            $clauses[] = $alias . '.entry_type = "work"';
            $clauses[] = '(' . $alias . '.project_id IS NULL OR ' . $alias . '.start_time IS NULL OR ' . $alias . '.end_time IS NULL OR ' . TimesheetOverlap::disputedSql($alias) . ')';
        }

        return [implode(' AND ', $clauses), $bindings];
    }

    private function orderClause(array $filters, bool $hasSourceColumn): string
    {
        $direction = strtoupper((string) ($filters['direction'] ?? self::DEFAULT_DIRECTION));
        $direction = in_array($direction, ['ASC', 'DESC'], true) ? $direction : strtoupper(self::DEFAULT_DIRECTION);
        $sourceExpression = $hasSourceColumn ? 'COALESCE(timesheets.source, "app")' : '"app"';

        $order = match ((string) ($filters['sort'] ?? self::DEFAULT_SORT)) {
            'employee' => 'users.last_name ' . $direction . ', users.first_name ' . $direction . ', users.employee_number ' . $direction,
            'project' => 'projects.project_number ' . $direction . ', projects.name ' . $direction,
            'type' => 'timesheets.entry_type ' . $direction,
            'source' => $sourceExpression . ' ' . $direction,
            'start' => 'timesheets.start_time ' . $direction,
            'end' => 'timesheets.end_time ' . $direction,
            'net' => 'timesheets.net_minutes ' . $direction,
            'status' => 'COALESCE(timesheets.is_deleted, 0) ' . $direction,
            'updated' => 'timesheets.updated_at ' . $direction,
            default => 'timesheets.work_date ' . $direction,
        };

        return $order . ', timesheets.work_date DESC, timesheets.start_time DESC, timesheets.id DESC';
    }

    private function scopeClause(string $scope, string $alias = 'timesheets'): string
    {
        return match ($scope) {
            'archived' => 'COALESCE(' . $alias . '.is_deleted, 0) = 1',
            'all' => '1 = 1',
            default => 'COALESCE(' . $alias . '.is_deleted, 0) = 0',
        };
    }

    private function hydrateBookingRow(array $row): array
    {
        $employeeName = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
        $employeeName = $employeeName !== '' ? $employeeName : 'Unbekannter Benutzer';
        $projectId = isset($row['project_id']) ? (int) $row['project_id'] : null;
        $entryType = (string) ($row['entry_type'] ?? 'work');
        $semanticEntryType = $entryType === 'vacation' && (string) ($row['absence_reason_code'] ?? '') === 'unpaid_leave'
            ? 'absent'
            : $entryType;
        $isDeleted = (int) ($row['is_deleted'] ?? 0);

        if ((int) ($row['user_is_deleted'] ?? 0) === 1) {
            $employeeName .= ' (archiviert)';
        }

        $rawProjectName = trim((string) ($row['project_name'] ?? ''));
        $projectName = $rawProjectName;

        if ($projectName === '') {
            $projectName = 'Nicht zugeordnet';
        } elseif ((int) ($row['project_is_deleted'] ?? 0) === 1) {
            $projectName .= ' (archiviert)';
        }

        $changeCount = (int) ($row['change_count'] ?? 0);
        $versionHint = $changeCount > 0
            ? $changeCount . ' Aenderung(en), zuletzt ' . (string) ($row['last_change_at'] ?? '')
            : 'Originalstand';

        return [
            'id' => (int) ($row['id'] ?? 0),
            'user_id' => isset($row['user_id']) ? (int) $row['user_id'] : null,
            'project_id' => $projectId,
            'work_date' => (string) ($row['work_date'] ?? ''),
            'start_time' => $row['start_time'] ?? null,
            'end_time' => $row['end_time'] ?? null,
            'gross_minutes' => (int) ($row['gross_minutes'] ?? 0),
            'break_minutes' => (int) ($row['break_minutes'] ?? 0),
            'net_minutes' => (int) ($row['net_minutes'] ?? 0),
            'modelled_break_minutes' => (int) ($row['modelled_break_minutes'] ?? 0),
            'booking_overlap' => !empty($row['booking_overlap']),
            'credited_minutes' => isset($row['credited_minutes']) ? (int) $row['credited_minutes'] : null,
            'expenses_amount' => (string) ($row['expenses_amount'] ?? '0.00'),
            'entry_type' => $entryType,
            'semantic_entry_type' => $semanticEntryType,
            'absence_reason_code' => $row['absence_reason_code'] ?? null,
            'absence_reason_label' => $this->absenceReasonOptions()[(string) ($row['absence_reason_code'] ?? '')] ?? '',
            'source' => (string) ($row['source'] ?? 'app'),
            'source_label' => $this->sourceLabel((string) ($row['source'] ?? 'app')),
            'absence_period_id' => isset($row['absence_period_id']) ? (int) $row['absence_period_id'] : null,
            'vacation_request_id' => isset($row['vacation_request_id']) ? (int) $row['vacation_request_id'] : null,
            'absence_period_date_from' => $row['absence_period_date_from'] ?? null,
            'absence_period_date_to' => $row['absence_period_date_to'] ?? null,
            'absence_period_source' => $row['absence_period_source'] ?? null,
            'is_period_managed' => (int) ($row['absence_period_id'] ?? 0) > 0
                || (int) ($row['vacation_request_id'] ?? 0) > 0,
            'absence_period_edit_url' => (int) ($row['absence_period_id'] ?? 0) > 0
                ? '/admin/absence-periods/' . (int) $row['absence_period_id']
                : null,
            'note' => self::nullableTrimmed($row['note'] ?? null),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
            'is_deleted' => $isDeleted,
            'deleted_at' => $row['deleted_at'] ?? null,
            'deleted_by_user_id' => isset($row['deleted_by_user_id']) ? (int) $row['deleted_by_user_id'] : null,
            'employee_number' => (string) ($row['employee_number'] ?? ''),
            'employee_name' => $employeeName,
            'project_number' => (string) ($row['project_number'] ?? ''),
            'project_name' => $rawProjectName !== '' ? $rawProjectName : 'Nicht zugeordnet',
            'project_name_display' => $projectName,
            'project_is_deleted' => (int) ($row['project_is_deleted'] ?? 0),
            'needs_project_assignment' => $projectId === null && $entryType === 'work' && $isDeleted === 0,
            'change_count' => $changeCount,
            'last_change_at' => (string) ($row['last_change_at'] ?? ''),
            'last_action_type' => (string) ($row['last_action_type'] ?? ''),
            'last_change_reason' => (string) ($row['last_change_reason'] ?? ''),
            'version_hint' => $versionHint,
        ];
    }

    private function signatureRelevantChanges(array $before, array $after): bool
    {
        if (!$this->signatureService instanceof TimesheetSignatureService) {
            return false;
        }

        foreach (['project_id', 'work_date', 'start_time', 'end_time', 'break_minutes', 'net_minutes', 'credited_minutes', 'entry_type', 'absence_reason_code'] as $key) {
            $beforeValue = $before[$key] ?? null;
            $afterValue = $after[$key] ?? null;

            if (in_array($key, ['break_minutes', 'net_minutes'], true)) {
                if ((int) $beforeValue !== (int) $afterValue) {
                    return true;
                }

                continue;
            }

            if ($this->normalizedComparableValue($beforeValue) !== $this->normalizedComparableValue($afterValue)) {
                return true;
            }
        }

        return false;
    }

    private function normalizedComparableValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    private function sourceLabel(string $source): string
    {
        return match ($source) {
            'admin' => 'Admin-Nacherfassung',
            'terminal' => 'Terminal',
            'vacation_request' => 'Urlaubsantrag',
            default => 'App',
        };
    }

    private function logChange(int $timesheetId, string $actionType, int $changedByUserId, string $reason, ?array $before, ?array $after): void
    {
        $this->auditService->log($timesheetId, $actionType, $changedByUserId, $reason, $before, $after);
    }

    private function assertStandaloneBooking(array $booking): void
    {
        if ((int) ($booking['absence_period_id'] ?? 0) > 0 || (int) ($booking['vacation_request_id'] ?? 0) > 0) {
            throw new InvalidArgumentException('Diese Buchung gehoert zu einem Abwesenheitszeitraum und kann nur ueber "Gesamten Zeitraum bearbeiten" geaendert werden.');
        }
    }

    private function normalizeDate(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();

        if ($date instanceof DateTimeImmutable && $date->format('Y-m-d') === $value && ($errors === false || ((int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0))) {
            return $date->format('Y-m-d');
        }

        try {
            $fallback = new DateTimeImmutable($value);

            return $fallback->format('Y-m-d') === $value ? $fallback->format('Y-m-d') : null;
        } catch (\Exception) {
            return null;
        }
    }

    private function normalizeTime(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return null;
        }

        foreach (['!H:i:s', '!H:i'] as $format) {
            $time = DateTimeImmutable::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();
            $expected = $format === '!H:i:s' ? 'H:i:s' : 'H:i';

            if ($time instanceof DateTimeImmutable && $time->format($expected) === $value && ($errors === false || ((int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0))) {
                return $time->format('H:i:s');
            }
        }

        return null;
    }

    private function hasFilledTimeInput(mixed $value): bool
    {
        return trim((string) ($value ?? '')) !== '';
    }

    private function normalizeProjectFilter(string $value): string
    {
        if ($value === '__none__') {
            return '__none__';
        }

        $intValue = $this->normalizePositiveIntOrEmpty($value);

        return $intValue === '' ? '' : (string) $intValue;
    }

    private function normalizeProjectValue(mixed $value): ?int
    {
        if ($value === '__none__' || $value === null || $value === '') {
            return null;
        }

        $normalized = $this->normalizePositiveIntOrEmpty((string) $value);

        return $normalized === '' ? null : (int) $normalized;
    }

    private function assertProjectExists(?int $projectId): void
    {
        if ($projectId === null || !$this->connection->tableExists('projects')) {
            return;
        }

        $exists = (int) ($this->connection->fetchColumn(
            'SELECT COUNT(*) FROM projects WHERE id = :id',
            ['id' => $projectId]
        ) ?? 0);

        if ($exists === 0) {
            throw new InvalidArgumentException('Das gewaehlte Projekt ist nicht vorhanden.');
        }
    }

    private function assertActiveUserExists(int $userId): void
    {
        if ($userId <= 0 || !$this->connection->tableExists('users')) {
            throw new InvalidArgumentException('Bitte einen aktiven Mitarbeiter auswaehlen.');
        }

        $exists = (int) ($this->connection->fetchColumn(
            'SELECT COUNT(*) FROM users WHERE id = :id AND COALESCE(is_deleted, 0) = 0 AND employment_status = "active"',
            ['id' => $userId]
        ) ?? 0);

        if ($exists === 0) {
            throw new InvalidArgumentException('Bitte einen aktiven Mitarbeiter auswaehlen.');
        }
    }

    private function hasTimesheetSourceColumn(): bool
    {
        if (!$this->connection->tableExists('timesheets')) {
            return false;
        }

        return (int) ($this->connection->fetchColumn(
            'SELECT COUNT(*)
             FROM information_schema.columns
             WHERE table_schema = DATABASE()
               AND table_name = "timesheets"
               AND column_name = "source"'
        ) ?? 0) > 0;
    }

    private function normalizePositiveIntOrEmpty(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        $intValue = (int) $value;

        return $intValue > 0 ? (string) $intValue : '';
    }

    private function periodRange(string $period): array
    {
        $today = new DateTimeImmutable('today');

        return match ($period) {
            'day' => ['start' => $today, 'end' => $today],
            'week' => ['start' => $today->modify('monday this week'), 'end' => $today->modify('sunday this week')],
            'year' => [
                'start' => new DateTimeImmutable($today->format('Y-01-01')),
                'end' => new DateTimeImmutable($today->format('Y-12-31')),
            ],
            default => [
                'start' => new DateTimeImmutable($today->format('Y-m-01')),
                'end' => new DateTimeImmutable($today->format('Y-m-t')),
            ],
        };
    }

    private static function nullableTrimmed(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }
}
