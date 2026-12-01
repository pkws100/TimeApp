<?php

declare(strict_types=1);

namespace App\Domain\App;

use App\Domain\Calendar\CalendarPolicyProvider;
use App\Domain\Files\FileAttachmentService;
use App\Domain\Personnel\PersonnelEventService;
use App\Domain\Personnel\PersonnelLabelService;
use App\Domain\Projects\ProjectService;
use App\Domain\Settings\CompanySettingsService;
use App\Domain\Terminals\NfcTagService;
use App\Domain\Timesheets\LiveWorkSession;
use App\Domain\Timesheets\TimesheetOverlap;
use App\Domain\Timesheets\TimesheetGeoLocationService;
use App\Domain\Timesheets\TimesheetSignatureService;
use App\Domain\Timesheets\WorkdayStateCalculator;
use App\Domain\Timesheets\TimesheetPauseIntervals;
use App\Domain\Timesheets\TimesheetPauseService;
use App\Domain\Users\UserWorkdayPolicy;
use App\Infrastructure\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class MobileAppService
{
    private UserWorkdayPolicy $userWorkdayPolicy;

    public function __construct(
        private DatabaseConnection $connection,
        private ProjectService $projectService,
        private CompanySettingsService $companySettingsService,
        private WorkdayStateCalculator $workdayStateCalculator,
        private FileAttachmentService $fileAttachmentService,
        private ?TimesheetGeoLocationService $geoLocationService = null,
        private ?CalendarPolicyProvider $calendarPolicyService = null,
        private ?TimesheetSignatureService $signatureService = null,
        private ?PersonnelEventService $personnelEventService = null,
        private ?PersonnelLabelService $personnelLabelService = null,
        private ?NfcTagService $nfcTagService = null,
        ?UserWorkdayPolicy $userWorkdayPolicy = null,
        private ?TimesheetPauseService $pauses = null
    ) {
        $this->userWorkdayPolicy = $userWorkdayPolicy ?? new UserWorkdayPolicy();
    }

    public function dayContext(array $user, ?DateTimeImmutable $now = null): array
    {
        $zone = new DateTimeZone('Europe/Berlin');
        $now = ($now ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
        $today = LiveWorkSession::referenceDate(now: $now);
        $asOf = $now->format('Y-m-d H:i:s');
        $todayWorkEntries = $this->findTodayWorkEntries((int) $user['id'], $today, $asOf);
        $workEntry = $this->findLatestEntry((int) $user['id'], $today, 'work');
        $lastStatusEntry = $this->findLatestStatusEntry((int) $user['id'], $today);
        $timeTrackingRequired = (int) ($user['time_tracking_required'] ?? 1) === 1;
        $appUiSettings = AppUiSettings::normalize($user['app_ui_settings'] ?? null);
        $dayPolicy = $this->dayPolicy($today);
        $isScheduledWorkday = $this->userWorkdayPolicy->isScheduledWorkday($user, $today);
        $bookingRequired = $timeTrackingRequired
            && $isScheduledWorkday
            && (!$this->calendarPolicyService instanceof CalendarPolicyProvider
                || $this->calendarPolicyService->requiresTimeTracking($today));
        $isMissing = $this->isMissingWorkday($today, $workEntry, $lastStatusEntry, $bookingRequired);
        $breaksToday = $workEntry !== null ? $this->findBreaksForTimesheet((int) $workEntry['id']) : [];
        $currentBreak = $this->workdayStateCalculator->currentBreak($breaksToday);
        $status = $isMissing
            ? 'missing'
            : $this->workdayStateCalculator->status($workEntry, $lastStatusEntry, $currentBreak);
        $trackedMinutesLiveBasis = $this->workdayStateCalculator->trackedMinutesLiveBasis($today, $workEntry, $breaksToday);
        $attachments = $workEntry !== null ? $this->fileAttachmentService->listForTimesheet((int) $workEntry['id']) : [];
        $projects = array_map(
            static fn (array $project): array => [
                'id' => (int) ($project['id'] ?? 0),
                'project_number' => (string) ($project['project_number'] ?? ''),
                'name' => (string) ($project['name'] ?? ''),
                'address_line_1' => (string) ($project['address_line_1'] ?? ''),
                'postal_code' => (string) ($project['postal_code'] ?? ''),
                'city' => (string) ($project['city'] ?? ''),
                'work_instructions' => $project['work_instructions'] ?? null,
                'work_instructions_updated_at' => $project['work_instructions_updated_at'] ?? null,
                'customer_signature_required' => (int) ($project['customer_signature_required'] ?? 0) === 1,
                'customer_signature_name' => (string) ($project['customer_signature_name'] ?? ''),
                'customer_name' => (string) ($project['customer_name'] ?? ''),
            ],
            $this->activeProjectsForUser($user)
        );
        $projectsById = array_column($projects, null, 'id');
        if ($workEntry !== null && $workEntry['start_time'] !== null && $workEntry['end_time'] === null) {
            $workEntry = $this->withVisibleProjectLabel($workEntry, $projectsById);
        }
        foreach ($todayWorkEntries as &$todayEntry) {
            if ($todayEntry['start_time'] !== null && $todayEntry['end_time'] === null) {
                $todayEntry = $this->withVisibleProjectLabel($todayEntry, $projectsById);
            }
        }
        unset($todayEntry);
        $overlappingEntries = array_filter($todayWorkEntries, static fn (array $entry): bool => !empty($entry['booking_overlap']));
        if ($workEntry !== null && in_array($workEntry['id'], array_column($overlappingEntries, 'id'), true)) {
            $workEntry['booking_overlap'] = true;
        }
        $projectDaySummaries = $this->buildProjectDaySummaries($today, $todayWorkEntries);
        $openEntries = $this->findOpenWorkEntries((int) $user['id'], $today, $asOf);
        $historicalOpenWorkEntryCount = $this->countHistoricalOpenWorkEntries((int) $user['id'], $today, $asOf);
        $activeEntry = null;
        if (count($openEntries) === 1 && $openEntries[0]['work_date'] < $today) {
            $activeEntry = $this->withVisibleProjectLabel($openEntries[0], $projectsById);
            $activeEntry['id'] = (int) $activeEntry['id'];
            $activeEntry['project_id'] = isset($activeEntry['project_id']) ? (int) $activeEntry['project_id'] : null;
            $activeEntry['booking_overlap'] = !empty($activeEntry['booking_overlap']);
            $activeEntry['breaks'] = $this->findBreaksForTimesheet($activeEntry['id']);
            $activeEntry['current_break'] = $this->workdayStateCalculator->currentBreak($activeEntry['breaks']);
            $activeEntry['attachments'] = $this->fileAttachmentService->listForTimesheet($activeEntry['id']);
        }
        $pauseActiveEntry = $this->pauses?->openCarryover((int) $user['id'], $today, $now);
        $profile = $this->companySettingsService->publicProfile();
        $showPersonnelOverview = ($appUiSettings['show_personnel_overview'] ?? true) !== false;

        return [
            'today' => $today,
            'server_time' => $now->format(DATE_ATOM),
            'user' => [
                'id' => (int) ($user['id'] ?? 0),
                'employee_number' => $user['employee_number'] ?? null,
                'display_name' => trim(((string) ($user['first_name'] ?? '')) . ' ' . ((string) ($user['last_name'] ?? ''))),
                'email' => (string) ($user['email'] ?? ''),
                'time_tracking_required' => $timeTrackingRequired,
                'app_ui_settings' => $appUiSettings,
                'roles' => $user['roles'] ?? [],
            ],
            'today_state' => [
                'work_entry' => $workEntry !== null ? [
                    ...$workEntry,
                    'attachments' => $attachments,
                ] : null,
                'status_entry' => $lastStatusEntry,
                'current_break' => $currentBreak,
                'status' => $status,
                'is_missing' => $isMissing,
                'booking_required' => $bookingRequired,
                'status_source' => $isMissing ? 'derived_missing' : ($lastStatusEntry !== null ? 'stored' : null),
                'calendar_policy' => $dayPolicy,
            ],
            'current_break' => $currentBreak,
            'breaks_today' => $breaksToday,
            'booking_overlap' => $overlappingEntries !== [] || !empty($activeEntry['booking_overlap']),
            'active_work_entry' => $activeEntry,
            'active_work_entry_conflict' => count($openEntries) > 1,
            'historical_open_work_entry_count' => $historicalOpenWorkEntryCount,
            ...(!$this->pauses?->available() ? [] : [
                'break_assessment' => $this->pauses->assessmentForDay((int) $user['id'], $today),
                'pause_active_entry' => $pauseActiveEntry !== null ? $this->withVisibleProjectLabel($pauseActiveEntry, $projectsById) : null,
            ]),
            'tracked_minutes_live_basis' => $trackedMinutesLiveBasis,
            'attachments' => $attachments,
            'project_day_summaries' => $projectDaySummaries,
            'app_ui_settings' => $appUiSettings,
            'mandatory_app_widgets' => AppUiSettings::MANDATORY_WIDGETS,
            'projects' => $projects,
            'sync' => [
                'server_pending_count' => 0,
            ],
            'geo_policy' => [
                'enabled' => (bool) ($profile['geo_capture_enabled'] ?? false),
                'notice_text' => (string) ($profile['geo_notice_text'] ?? ''),
                'requires_acknowledgement' => (bool) ($profile['geo_requires_acknowledgement'] ?? false),
            ],
            'company' => [
                'app_display_name' => (string) ($profile['app_display_name'] ?? ''),
                'company_name' => (string) ($profile['company_name'] ?? ''),
            ],
            'personnel_events' => $showPersonnelOverview ? $this->personnelEventsForUser((int) ($user['id'] ?? 0)) : [],
            'personnel_labels' => $showPersonnelOverview ? $this->personnelLabelsForUser((int) ($user['id'] ?? 0)) : [],
            'nfc_tags' => $this->nfcTagsForUser((int) ($user['id'] ?? 0)),
        ];
    }

    /** @return list<array{uid_masked: string, label: string, status: string}> */
    private function nfcTagsForUser(int $userId): array
    {
        if (!$this->nfcTagService instanceof NfcTagService || $userId <= 0) {
            return [];
        }

        return array_map(static fn (array $tag): array => [
            'uid_masked' => (string) ($tag['uid_masked'] ?? ''),
            'label' => (string) ($tag['label'] ?? ''),
            'status' => (string) ($tag['status'] ?? 'pending'),
        ], $this->nfcTagService->listForUser($userId));
    }

    private function personnelEventsForUser(int $userId): array
    {
        if (!$this->personnelEventService instanceof PersonnelEventService || $userId <= 0) {
            return [];
        }

        return array_map(static fn (array $event): array => [
            'id' => (int) ($event['id'] ?? 0),
            'title' => (string) ($event['display_title'] ?? ''),
            'event_type' => (string) ($event['event_type_name'] ?? ''),
            'due_on' => (string) ($event['due_on'] ?? ''),
            'valid_until' => $event['valid_until'] ?? null,
            'status' => (string) ($event['status'] ?? 'ok'),
            'status_label' => (string) ($event['status_label'] ?? 'OK'),
            'days_until_due' => $event['days_until_due'] ?? null,
        ], $this->personnelEventService->upcomingForUser($userId, 6));
    }

    private function personnelLabelsForUser(int $userId): array
    {
        if (!$this->personnelLabelService instanceof PersonnelLabelService || $userId <= 0) {
            return [];
        }

        return array_map(static fn (array $label): array => [
            'id' => (int) ($label['id'] ?? 0),
            'name' => (string) ($label['name'] ?? ''),
            'color' => (string) ($label['color'] ?? '#2563eb'),
            'icon' => (string) ($label['icon'] ?? 'award'),
            'description' => $label['description'] ?? null,
        ], $this->personnelLabelService->labelsForUser($userId));
    }

    public function timesheetList(
        array $user,
        string $scope = 'project',
        ?int $projectId = null,
        ?string $month = null,
        string $entryType = 'all'
    ): array {
        $scope = $scope === 'all' ? 'all' : 'project';
        $month = $this->normalizeHistoryMonth($month);
        $entryType = $this->normalizeHistoryEntryType($entryType);
        [$monthStart, $monthEnd] = $this->timesheetHistoryBounds($month);
        $items = [];

        if ($this->connection->tableExists('timesheets')) {
            $signatureColumns = $this->projectSignatureColumns();
            $absenceReasonSelect = $this->connection->columnExists('timesheets', 'absence_reason_code')
                ? 'timesheets.absence_reason_code'
                : 'NULL AS absence_reason_code';
            $sql = 'SELECT
                    timesheets.id,
                    timesheets.project_id,
                    timesheets.work_date,
                    timesheets.start_time,
                    timesheets.end_time,
                    timesheets.break_minutes,
                    timesheets.net_minutes,
                    ' . TimesheetOverlap::disputedSql('timesheets') . ' AS booking_overlap,
                    timesheets.entry_type,
                    ' . $absenceReasonSelect . ',
                    timesheets.note,
                    timesheets.updated_at,
                    projects.name AS project_name,
                    projects.customer_name AS project_customer_name,
                    ' . $signatureColumns['required'] . ' AS customer_signature_required,
                    ' . $signatureColumns['name'] . ' AS customer_signature_name
                 FROM timesheets
                 LEFT JOIN projects ON projects.id = timesheets.project_id
                 WHERE timesheets.user_id = :user_id';
            $sql .= ' AND COALESCE(timesheets.is_deleted, 0) = 0';
            $bindings = [
                'user_id' => (int) ($user['id'] ?? 0),
            ];

            if ($monthStart !== null && $monthEnd !== null) {
                $sql .= ' AND timesheets.work_date BETWEEN :month_start AND :month_end';
                $bindings['month_start'] = $monthStart;
                $bindings['month_end'] = $monthEnd;
            }

            if ($entryType !== 'all') {
                if ($this->connection->columnExists('timesheets', 'absence_reason_code') && $entryType === 'vacation') {
                    $sql .= ' AND timesheets.entry_type = "vacation"
                              AND (timesheets.absence_reason_code = "vacation_paid" OR timesheets.absence_reason_code IS NULL)';
                } elseif ($this->connection->columnExists('timesheets', 'absence_reason_code') && $entryType === 'absent') {
                    $sql .= ' AND (timesheets.entry_type = "absent" OR timesheets.absence_reason_code = "unpaid_leave")';
                } else {
                    $sql .= ' AND timesheets.entry_type = :entry_type';
                    $bindings['entry_type'] = $entryType;
                }
            }

            if ($scope === 'project') {
                if ($projectId === null) {
                    $sql .= ' AND timesheets.project_id IS NULL';
                } else {
                    $sql .= ' AND timesheets.project_id = :project_id';
                    $bindings['project_id'] = $projectId;
                }
            }

            $sql .= ' ORDER BY timesheets.work_date DESC, timesheets.start_time DESC, timesheets.id DESC';

            if ($month === null) {
                $sql .= ' LIMIT 500';
            }

            $rows = $this->connection->fetchAll($sql, $bindings);
            $timesheetIds = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $rows);
            $attachmentsByTimesheet = $this->fileAttachmentService->listForTimesheetsGrouped($timesheetIds);
            $breaksByTimesheet = $this->findBreaksForTimesheets($timesheetIds);
            $geoByTimesheet = $this->geoLocationService?->listForTimesheetsGrouped($timesheetIds, (int) ($user['id'] ?? 0)) ?? [];
            $signatureByTimesheet = $this->signatureService?->listForTimesheetsGrouped($timesheetIds, false) ?? [];
            $dates = array_column($rows, 'work_date');
            $breakAssessments = $dates === [] ? [] : ($this->pauses?->assessmentsForPeriod((int) $user['id'], min($dates), max($dates), true) ?? []);
            $items = array_map(
                fn (array $row): array => $this->normalizeHistoryItem(
                    $row,
                    $attachmentsByTimesheet[(int) ($row['id'] ?? 0)] ?? [],
                    $breaksByTimesheet[(int) ($row['id'] ?? 0)] ?? [],
                    $geoByTimesheet[(int) ($row['id'] ?? 0)] ?? [],
                    $signatureByTimesheet[(int) ($row['id'] ?? 0)] ?? null,
                    $breakAssessments[$row['work_date']] ?? null
                ),
                $rows
            );
        }

        $history = $this->buildTimesheetHistoryPayload($items);

        return [
            'items' => $items,
            'summary' => $history['summary'],
            'days' => $history['days'],
            'projects' => $history['projects'],
            'filters' => [
                'scope' => $scope,
                'project_id' => $scope === 'project' ? $projectId : null,
                'month' => $month,
                'entry_type' => $entryType,
            ],
            'scope' => $scope,
            'project_id' => $scope === 'project' ? $projectId : null,
            'server_time' => (new \DateTimeImmutable())->format(DATE_ATOM),
        ];
    }

    private function normalizeHistoryItem(array $row, array $attachments, array $breaks, array $geoRecords = [], ?array $customerSignature = null, ?array $breakAssessment = null): array
    {
        $id = (int) ($row['id'] ?? 0);
        $storedEntryType = (string) ($row['entry_type'] ?? 'work');
        $absenceReason = $row['absence_reason_code'] ?? null;
        $entryType = $storedEntryType === 'vacation' && $absenceReason === 'unpaid_leave'
            ? 'absent'
            : $storedEntryType;
        $projectName = trim((string) ($row['project_name'] ?? ''));

        return [
            'id' => $id,
            'project_id' => isset($row['project_id']) ? (int) $row['project_id'] : null,
            'project_name' => $projectName !== '' ? $projectName : 'Nicht zugeordnet',
            'project_label' => $projectName !== '' ? $projectName : 'Nicht zugeordnet',
            'work_date' => (string) ($row['work_date'] ?? ''),
            'date_label' => self::dateLabel($row['work_date'] ?? null),
            'weekday' => self::weekdayLabel($row['work_date'] ?? null),
            'start_time' => $row['start_time'] ?? null,
            'end_time' => $row['end_time'] ?? null,
            'break_minutes' => (int) ($row['break_minutes'] ?? 0),
            'net_minutes' => (int) ($row['net_minutes'] ?? 0),
            'booking_overlap' => !empty($row['booking_overlap']),
            'entry_type' => $entryType,
            'entry_type_label' => self::entryTypeLabel($entryType),
            'absence_reason_code' => $absenceReason,
            'note' => self::nullableTrimmed($row['note'] ?? null),
            'updated_at' => self::dateTimeOrNull($row['updated_at'] ?? null),
            'breaks' => $breaks,
            ...($entryType === 'work' && $breakAssessment !== null ? ['break_assessment' => $breakAssessment] : []),
            'attachments' => $attachments,
            'attachment_count' => count($attachments),
            'geo_records' => $geoRecords,
            'geo_count' => count($geoRecords),
            'latest_geo' => $geoRecords[0] ?? null,
            'customer_signature' => $customerSignature,
            'customer_signature_present' => $customerSignature !== null,
            'customer_signature_required' => (int) ($row['customer_signature_required'] ?? 0) === 1,
            'customer_signature_name' => (string) ($row['customer_signature_name'] ?? ''),
            'project_customer_name' => (string) ($row['project_customer_name'] ?? ''),
        ];
    }

    private function normalizeHistoryMonth(?string $month): ?string
    {
        $month = trim((string) ($month ?? ''));

        if ($month === '') {
            return null;
        }

        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            throw new InvalidArgumentException('Bitte einen gueltigen Monat im Format JJJJ-MM angeben.');
        }

        try {
            $date = new \DateTimeImmutable($month . '-01');
        } catch (\Exception) {
            throw new InvalidArgumentException('Bitte einen gueltigen Monat im Format JJJJ-MM angeben.');
        }

        if ($date->format('Y-m') !== $month) {
            throw new InvalidArgumentException('Bitte einen gueltigen Monat im Format JJJJ-MM angeben.');
        }

        return $month;
    }

    private function normalizeHistoryEntryType(string $entryType): string
    {
        $entryType = trim($entryType) === '' ? 'all' : trim($entryType);
        $allowed = ['all', 'work', 'sick', 'vacation', 'holiday', 'absent'];

        if (!in_array($entryType, $allowed, true)) {
            throw new InvalidArgumentException('Bitte einen gueltigen Buchungstyp auswaehlen.');
        }

        return $entryType;
    }

    private function timesheetHistoryBounds(?string $month): array
    {
        if ($month === null) {
            return [null, null];
        }

        $start = new \DateTimeImmutable($month . '-01');
        $end = $start->modify('last day of this month');

        return [$start->format('Y-m-d'), $end->format('Y-m-d')];
    }

    private function buildTimesheetHistoryPayload(array $items): array
    {
        $summary = $this->emptyTimesheetHistorySummary();
        $days = [];
        $projectKeys = [];
        $projects = [];

        foreach ($items as $item) {
            $entryType = (string) ($item['entry_type'] ?? 'work');
            $date = (string) ($item['work_date'] ?? '');
            $bookingOverlap = !empty($item['booking_overlap']);
            $breakMinutes = $bookingOverlap ? 0 : (int) ($item['break_minutes'] ?? 0);
            $netMinutes = $bookingOverlap ? 0 : (int) ($item['net_minutes'] ?? 0);
            $attachmentCount = (int) ($item['attachment_count'] ?? (is_array($item['attachments'] ?? null) ? count($item['attachments']) : 0));

            $summary['entry_count']++;
            $summary['total_net_minutes'] += $netMinutes;
            $summary['total_break_minutes'] += $breakMinutes;
            $summary['booking_overlap'] = $summary['booking_overlap'] || $bookingOverlap;
            $summary['attachment_count'] += $attachmentCount;

            if ($entryType === 'work') {
                $summary['work_entry_count']++;
            } elseif (in_array($entryType, ['sick', 'vacation', 'holiday', 'absent'], true)) {
                $summary['absence_entry_count']++;
            }

            if (($item['project_id'] ?? null) === null) {
                $projectKeys['none'] = true;
            } else {
                $projectId = (int) $item['project_id'];
                $projectKeys['project:' . $projectId] = true;
                $projects[$projectId] = [
                    'id' => $projectId,
                    'project_number' => '',
                    'name' => (string) ($item['project_name'] ?? $item['project_label'] ?? ''),
                ];
            }

            if (!isset($days[$date])) {
                $days[$date] = [
                    'date' => $date,
                    'date_label' => self::dateLabel($date),
                    'weekday' => self::weekdayLabel($date),
                    'total_net_minutes' => 0,
                    'total_break_minutes' => 0,
                    'booking_overlap' => false,
                    'entry_count' => 0,
                    'status_counts' => [
                        'work' => 0,
                        'sick' => 0,
                        'vacation' => 0,
                        'holiday' => 0,
                        'absent' => 0,
                    ],
                    'attachment_count' => 0,
                    'items' => [],
                ];
            }

            $days[$date]['total_net_minutes'] += $netMinutes;
            $days[$date]['total_break_minutes'] += $breakMinutes;
            $days[$date]['booking_overlap'] = $days[$date]['booking_overlap'] || $bookingOverlap;
            $days[$date]['entry_count']++;
            $days[$date]['attachment_count'] += $attachmentCount;

            if (isset($days[$date]['status_counts'][$entryType])) {
                $days[$date]['status_counts'][$entryType]++;
            }

            $days[$date]['items'][] = $item;
        }

        $summary['project_count'] = count($projectKeys);
        krsort($days);

        return [
            'summary' => $summary,
            'days' => array_values($days),
            'projects' => array_values($projects),
        ];
    }

    private function emptyTimesheetHistorySummary(): array
    {
        return [
            'total_net_minutes' => 0,
            'total_break_minutes' => 0,
            'booking_overlap' => false,
            'entry_count' => 0,
            'work_entry_count' => 0,
            'absence_entry_count' => 0,
            'attachment_count' => 0,
            'project_count' => 0,
        ];
    }

    private function findBreaksForTimesheet(int $timesheetId): array
    {
        return $this->findBreaksForTimesheets([$timesheetId])[$timesheetId] ?? [];
    }

    private function findBreaksForTimesheets(array $timesheetIds): array
    {
        if ($this->pauses !== null) {
            return $this->pauses->groupedBreaks($timesheetIds);
        }
        $timesheetIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $timesheetIds),
            static fn (int $id): bool => $id > 0
        )));

        $grouped = [];

        foreach ((new TimesheetPauseIntervals($this->connection))->rows($timesheetIds) as $row) {
            $grouped[$row['timesheet_id']][] = [
                'id' => (int) ($row['id'] ?? 0),
                'break_started_at' => TimesheetPauseIntervals::forDisplay($row['break_started_at']),
                'break_ended_at' => TimesheetPauseIntervals::forDisplay($row['break_ended_at']),
                'source' => (string) ($row['source'] ?? 'app'),
                'note' => self::nullableTrimmed($row['note'] ?? null),
            ];
        }

        return $grouped;
    }

    private function activeProjectsForUser(array $user): array
    {
        return $this->projectService->listForUser($user, includeTrackedTotals: false);
    }

    private function findOpenWorkEntries(int $userId, string $today, string $asOf): array
    {
        if (!$this->connection->tableExists('timesheets')) {
            return [];
        }

        return $this->connection->fetchAll('SELECT t.id, t.project_id, t.work_date, t.start_time, t.end_time, t.break_minutes, t.net_minutes,
                ' . TimesheetOverlap::disputedSql('t', includeLive: true) . ' AS booking_overlap
             FROM timesheets t WHERE t.user_id = :user_id AND ' . LiveWorkSession::isOpenSql('t') . '
                AND ' . LiveWorkSession::overlapsStampSql('t') . ' ORDER BY t.work_date, t.id LIMIT 2',
            ['user_id' => $userId, 'live_reference_date' => $today, 'overlap_live_start' => $asOf, 'overlap_live_end' => $asOf]
                + LiveWorkSession::stampBindings($today, substr($asOf, 11)));
    }

    private function countHistoricalOpenWorkEntries(int $userId, string $today, string $asOf): int
    {
        if (!$this->connection->tableExists('timesheets')) {
            return 0;
        }

        return (int) $this->connection->fetchColumn(
            'SELECT COUNT(*) FROM timesheets t WHERE t.user_id = :user_id AND ' . LiveWorkSession::isOpenSql('t') . '
                AND t.work_date < :today AND NOT ' . LiveWorkSession::overlapsStampSql('t'),
            ['user_id' => $userId, 'live_reference_date' => $today, 'today' => $today]
                + LiveWorkSession::stampBindings($today, substr($asOf, 11))
        );
    }

    private function withVisibleProjectLabel(array $entry, array $projectsById): array
    {
        $project = $projectsById[$entry['project_id'] ?? 0] ?? null;
        $unavailable = $entry['project_id'] !== null && $project === null;

        return [
            ...$entry,
            'project_id' => $unavailable ? null : $entry['project_id'],
            ...($unavailable ? ['project_unavailable' => true] : []),
            'project_number' => $project['project_number'] ?? null,
            'project_name' => $project['name'] ?? null,
            'project_customer_name' => $project['customer_name'] ?? null,
            'customer_signature_required' => $project['customer_signature_required'] ?? false,
            'customer_signature_name' => $project['customer_signature_name'] ?? null,
        ];
    }

    private function findLatestEntry(int $userId, string $workDate, string $entryType): ?array
    {
        if (!$this->connection->tableExists('timesheets')) {
            return null;
        }

        $signatureColumns = $this->projectSignatureColumns();
        $entry = $this->connection->fetchOne(
            'SELECT
                timesheets.id,
                timesheets.project_id,
                timesheets.work_date,
                timesheets.start_time,
                timesheets.end_time,
                timesheets.break_minutes,
                timesheets.net_minutes,
                timesheets.note,
                projects.name AS project_name,
                projects.customer_name AS project_customer_name,
                ' . $signatureColumns['required'] . ' AS customer_signature_required,
                ' . $signatureColumns['name'] . ' AS customer_signature_name
             FROM timesheets
             LEFT JOIN projects ON projects.id = timesheets.project_id
             WHERE timesheets.user_id = :user_id
               AND COALESCE(timesheets.is_deleted, 0) = 0
               AND timesheets.work_date = :work_date
               AND timesheets.entry_type = :entry_type
             ORDER BY
                CASE WHEN timesheets.start_time IS NOT NULL AND timesheets.end_time IS NULL THEN 0 ELSE 1 END ASC,
                COALESCE(timesheets.end_time, timesheets.start_time, "00:00:00") DESC,
                timesheets.updated_at DESC,
                timesheets.id DESC
             LIMIT 1',
            [
                'user_id' => $userId,
                'work_date' => $workDate,
                'entry_type' => $entryType,
            ]
        );

        if ($entry === null) {
            return null;
        }

        return [
            'id' => (int) ($entry['id'] ?? 0),
            'project_id' => isset($entry['project_id']) ? (int) $entry['project_id'] : null,
            'project_name' => $entry['project_name'] ?? null,
            'project_customer_name' => $entry['project_customer_name'] ?? null,
            'customer_signature_required' => (int) ($entry['customer_signature_required'] ?? 0) === 1,
            'customer_signature_name' => $entry['customer_signature_name'] ?? null,
            'work_date' => (string) ($entry['work_date'] ?? ''),
            'start_time' => $entry['start_time'] ?? null,
            'end_time' => $entry['end_time'] ?? null,
            'break_minutes' => (int) ($entry['break_minutes'] ?? 0),
            'net_minutes' => (int) ($entry['net_minutes'] ?? 0),
            'note' => $entry['note'] ?? null,
        ];
    }

    private function findLatestStatusEntry(int $userId, string $workDate): ?array
    {
        if (!$this->connection->tableExists('timesheets')) {
            return null;
        }

        $absenceReasonSelect = $this->connection->columnExists('timesheets', 'absence_reason_code')
            ? 'absence_reason_code'
            : 'NULL AS absence_reason_code';
        $entry = $this->connection->fetchOne(
            'SELECT id, entry_type, ' . $absenceReasonSelect . ', note
             FROM timesheets
             WHERE user_id = :user_id
               AND COALESCE(is_deleted, 0) = 0
               AND work_date = :work_date
               AND entry_type IN ("sick", "vacation", "holiday", "absent")
             ORDER BY updated_at DESC, id DESC
             LIMIT 1',
            [
                'user_id' => $userId,
                'work_date' => $workDate,
            ]
        );

        if ($entry === null) {
            return null;
        }

        $entryType = (string) ($entry['entry_type'] ?? '');
        if ($entryType === 'vacation' && (string) ($entry['absence_reason_code'] ?? '') === 'unpaid_leave') {
            $entryType = 'absent';
        }

        return [
            'id' => (int) ($entry['id'] ?? 0),
            'entry_type' => $entryType,
            'absence_reason_code' => $entry['absence_reason_code'] ?? null,
            'note' => $entry['note'] ?? null,
            'is_derived' => false,
            'status_source' => 'stored',
        ];
    }

    private function isMissingWorkday(string $workDate, ?array $workEntry, ?array $statusEntry, bool $bookingRequired = true): bool
    {
        if (!$bookingRequired) {
            return false;
        }

        if ($workEntry !== null || $statusEntry !== null) {
            return false;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate) !== 1) {
            return false;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $workDate);
        $errors = \DateTimeImmutable::getLastErrors();

        if (!$date instanceof \DateTimeImmutable
            || $date->format('Y-m-d') !== $workDate
            || ($errors !== false && ((int) $errors['warning_count'] > 0 || (int) $errors['error_count'] > 0))) {
            return false;
        }

        $today = new \DateTimeImmutable('today');

        return $date <= $today;
    }

    private function dayPolicy(string $date): array
    {
        if (!$this->calendarPolicyService instanceof CalendarPolicyProvider) {
            return [
                'date' => $date,
                'is_public_holiday' => false,
                'holiday_name' => null,
                'is_company_closure' => false,
                'closure_titles' => [],
                'time_tracking_required' => true,
            ];
        }

        return $this->calendarPolicyService->dayPolicy($date);
    }

    private function findTodayWorkEntries(int $userId, string $workDate, string $asOf): array
    {
        if (!$this->connection->tableExists('timesheets')) {
            return [];
        }

        $signatureColumns = $this->projectSignatureColumns();
        $rows = $this->connection->fetchAll(
            'SELECT
                timesheets.id,
                timesheets.project_id,
                timesheets.work_date,
                timesheets.start_time,
                timesheets.end_time,
                timesheets.gross_minutes,
                timesheets.break_minutes,
                timesheets.net_minutes,
                ' . TimesheetOverlap::disputedSql('timesheets', includeLive: true) . ' AS booking_overlap,
                timesheets.note,
                timesheets.updated_at,
                projects.name AS project_name,
                projects.customer_name AS project_customer_name,
                ' . $signatureColumns['required'] . ' AS customer_signature_required,
                ' . $signatureColumns['name'] . ' AS customer_signature_name
             FROM timesheets
             LEFT JOIN projects ON projects.id = timesheets.project_id
             WHERE timesheets.user_id = :user_id
               AND COALESCE(timesheets.is_deleted, 0) = 0
               AND timesheets.work_date = :work_date
               AND timesheets.entry_type = "work"
             ORDER BY
                CASE WHEN timesheets.start_time IS NOT NULL AND timesheets.end_time IS NULL THEN 0 ELSE 1 END ASC,
                COALESCE(timesheets.end_time, timesheets.start_time, "00:00:00") DESC,
                timesheets.updated_at DESC,
                timesheets.id DESC',
            [
                'user_id' => $userId,
                'work_date' => $workDate,
                'overlap_live_start' => $asOf,
                'overlap_live_end' => $asOf,
            ]
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) ($row['id'] ?? 0),
                'project_id' => isset($row['project_id']) ? (int) $row['project_id'] : null,
                'project_name' => trim((string) ($row['project_name'] ?? '')) !== '' ? (string) $row['project_name'] : 'Nicht zugeordnet',
                'project_customer_name' => (string) ($row['project_customer_name'] ?? ''),
                'customer_signature_required' => (int) ($row['customer_signature_required'] ?? 0) === 1,
                'customer_signature_name' => (string) ($row['customer_signature_name'] ?? ''),
                'work_date' => (string) ($row['work_date'] ?? ''),
                'start_time' => $row['start_time'] ?? null,
                'end_time' => $row['end_time'] ?? null,
                'gross_minutes' => (int) ($row['gross_minutes'] ?? 0),
                'break_minutes' => (int) ($row['break_minutes'] ?? 0),
                'net_minutes' => (int) ($row['net_minutes'] ?? 0),
                'booking_overlap' => !empty($row['booking_overlap']),
                'note' => self::nullableTrimmed($row['note'] ?? null),
                'updated_at' => self::dateTimeOrNull($row['updated_at'] ?? null),
            ],
            $rows
        );
    }

    private function buildProjectDaySummaries(string $workDate, array $entries): array
    {
        $summaries = [];

        foreach ($entries as $entry) {
            $projectId = $entry['project_id'] ?? null;
            $projectUnavailable = !empty($entry['project_unavailable']);
            $key = $projectUnavailable ? 'unavailable' : $this->projectSummaryKey($projectId);
            $breaks = $this->findBreaksForTimesheet((int) ($entry['id'] ?? 0));
            $currentBreak = $this->workdayStateCalculator->currentBreak($breaks);
            $completedBreakMinutes = $this->workdayStateCalculator->effectiveBreakMinutes($entry, $breaks);
            $trackedMinutesLiveBasis = $this->workdayStateCalculator->trackedMinutesLiveBasis($workDate, $entry, $breaks);
            $attachments = $this->fileAttachmentService->listForTimesheet((int) ($entry['id'] ?? 0));
            $normalizedEntry = [
                ...$entry,
                'attachments' => $attachments,
            ];

            if (!isset($summaries[$key])) {
                $summaries[$key] = [
                    'project_id' => $projectId,
                    ...($projectUnavailable ? ['project_unavailable' => true] : []),
                    'project_name' => $projectUnavailable ? 'Projekt nicht verfügbar' : ($entry['project_name'] ?? 'Nicht zugeordnet'),
                    'status' => $this->workdayStateCalculator->status($entry, null, $currentBreak),
                    'start_time' => $entry['start_time'] ?? null,
                    'end_time' => $entry['end_time'] ?? null,
                    'total_break_minutes' => 0,
                    'total_net_minutes' => 0,
                    'booking_overlap' => false,
                    'current_break' => $currentBreak,
                    'tracked_minutes_live_basis' => $trackedMinutesLiveBasis,
                    'work_entry' => $normalizedEntry,
                    'breaks_today' => $breaks,
                    'attachments' => $attachments,
                ];
            }

            if (!empty($entry['booking_overlap'])) {
                $summaries[$key]['booking_overlap'] = true;
            } else {
                $summaries[$key]['total_break_minutes'] += $completedBreakMinutes;
                $summaries[$key]['total_net_minutes'] += (int) ($entry['net_minutes'] ?? 0);
            }
        }

        return array_values($summaries);
    }

    private function projectSummaryKey(?int $projectId): string
    {
        return $projectId === null ? 'project:none' : 'project:' . $projectId;
    }

    private function projectSignatureColumns(): array
    {
        $required = $this->connection->columnExists('projects', 'customer_signature_required')
            ? 'COALESCE(projects.customer_signature_required, 0)'
            : '0';
        $name = $this->connection->columnExists('projects', 'customer_signature_name')
            ? 'projects.customer_signature_name'
            : 'NULL';

        return [
            'required' => $required,
            'name' => $name,
        ];
    }

    private static function dateTimeOrNull(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->format(DATE_ATOM);
        } catch (\Exception) {
            return null;
        }
    }

    private static function dateLabel(mixed $value): string
    {
        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return '-';
        }

        try {
            return (new \DateTimeImmutable($value))->format('d.m.Y');
        } catch (\Exception) {
            return $value;
        }
    }

    private static function weekdayLabel(mixed $value): string
    {
        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return '-';
        }

        try {
            $index = (int) (new \DateTimeImmutable($value))->format('N');
        } catch (\Exception) {
            return '-';
        }

        return [
            1 => 'Montag',
            2 => 'Dienstag',
            3 => 'Mittwoch',
            4 => 'Donnerstag',
            5 => 'Freitag',
            6 => 'Samstag',
            7 => 'Sonntag',
        ][$index] ?? '-';
    }

    private static function entryTypeLabel(string $entryType): string
    {
        return [
            'work' => 'Arbeit',
            'sick' => 'Krank',
            'vacation' => 'Urlaub',
            'holiday' => 'Feiertag',
            'absent' => 'Fehlt',
        ][$entryType] ?? 'Unbekannt';
    }

    private static function nullableTrimmed(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }
}
