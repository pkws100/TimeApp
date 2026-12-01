<?php

declare(strict_types=1);

namespace App\Domain\Terminals;

use App\Domain\Calendar\CalendarPolicyService;
use App\Domain\TimeAccounts\TimeAccountService;
use App\Domain\Timesheets\AppTimesheetSyncService;
use App\Domain\Timesheets\LiveWorkSession;
use App\Domain\Timesheets\PendingWorkPunchService;
use App\Domain\Timesheets\TimesheetWriteGuard;
use App\Domain\Timesheets\TimesheetWriteLockUnavailable;
use App\Domain\Timesheets\WorkSessionConflict;
use App\Domain\WorkTime\WorkTimeLocalTime;
use App\Infrastructure\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

final class TerminalPunchService
{
    public function __construct(
        private DatabaseConnection $connection,
        private TerminalService $terminalService,
        private NfcTagService $nfcTagService,
        private AppTimesheetSyncService $syncService,
        private TerminalTrustBundleService $trustBundleService,
        private ?TimeAccountService $timeAccountService = null
    ) {
        $this->timeAccountService ??= new TimeAccountService($connection, new CalendarPolicyService($connection));
    }

    public function config(array $terminal): array
    {
        $this->terminalService->assertFeatureEnabled();
        $displaySettings = $this->displaySettings($terminal);

        $response = [
            'ok' => true,
            'terminal' => [
                'id' => (int) ($terminal['id'] ?? 0),
                'terminal_identifier' => (string) ($terminal['terminal_identifier'] ?? ''),
                'name' => (string) ($terminal['name'] ?? ''),
                'welcome_text' => (string) ($terminal['welcome_text'] ?? 'Willkommen'),
                'settings' => $this->settings((string) ($terminal['settings_json'] ?? '')),
            ],
            'display' => [
                'lines' => $this->lcdLines([...$displaySettings['ready_lines'], $this->clockLine()]),
                'hold_ms' => 3000,
            ],
            'signal' => ['led' => 'yellow', 'beep' => 'ready'],
            'server_time' => $this->serverTime(),
        ];

        $bundle = $this->trustBundleMetadata();
        if ($bundle !== null) {
            $response['trust_bundle'] = $bundle;
        }

        return $response;
    }

    public function scan(array $terminal, array $payload): array
    {
        try {
            return (new TimesheetWriteGuard($this->connection))->withAccountingWriteLock(fn (): array => $this->performScan($terminal, $payload));
        } catch (TimesheetWriteLockUnavailable $exception) {
            return $this->failure('accounting_busy', $exception->getMessage(), 503, $terminal, null, null, null, null, $payload);
        }
    }

    private function performScan(array $terminal, array $payload): array
    {
        $this->terminalService->assertFeatureEnabled();

        $requestId = trim((string) ($payload['request_id'] ?? ''));

        if ($requestId === '' || strlen($requestId) > 120) {
            return $this->failure('request_id_missing', 'Request-ID fehlt.', 422, $terminal, null, null, null, null, $payload);
        }

        $existing = $this->existingEventResponse((int) ($terminal['id'] ?? 0), $requestId);

        if ($existing !== null) {
            return $existing;
        }

        $uid = trim((string) ($payload['nfc_uid'] ?? ''));

        if ($uid === '') {
            return $this->failure('nfc_uid_missing', 'NFC-UID fehlt.', 422, $terminal, null, null, null, null, $payload);
        }

        try {
            $this->nfcTagService->normalizeUid($uid);
        } catch (RuntimeException $exception) {
            return $this->failure('invalid_uid', $exception->getMessage(), 422, $terminal, null, null, null, null, $payload);
        }

        try {
            $learnedTag = $this->nfcTagService->captureLearnScan($terminal, $uid);
        } catch (RuntimeException $exception) {
            return $this->failure('nfc_learn_failed', $exception->getMessage(), 422, $terminal, null, null, null, null, $payload);
        }

        if ($learnedTag !== null) {
            $response = $this->learningResponse($terminal, $learnedTag);
            $this->recordEvent($terminal, $learnedTag, null, null, null, 'learned', $response['message'], $requestId, $payload, $response);

            return $response;
        }

        try {
            $tag = $this->nfcTagService->findActiveByUid($uid);
        } catch (RuntimeException $exception) {
            return $this->failure('nfc_lookup_failed', $exception->getMessage(), 422, $terminal, null, null, null, null, $payload);
        }

        if ($tag === null) {
            return $this->failure('unknown_tag', 'NFC-Tag unbekannt.', 404, $terminal, null, null, null, null, $payload);
        }

        $user = $this->activeUser((int) ($tag['user_id'] ?? 0));

        if ($user === null) {
            return $this->failure('unassigned_tag', 'NFC-Tag ist keinem aktiven User zugeordnet.', 422, $terminal, $tag, null, null, null, $payload);
        }

        $projectId = $this->projectId($terminal, $tag);
        $userId = (int) $user['id'];
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
        $today = LiveWorkSession::referenceDate(now: $now);
        $syncRequestId = $this->syncRequestId($terminal, $requestId);
        $pendingPunches = new PendingWorkPunchService($this->connection);
        $pending = $pendingPunches->find($userId, $syncRequestId, 'terminal');
        if ($pending !== null) {
            return $this->pendingPunchResponse($terminal, $tag, $user, $requestId, $payload, $pending);
        }
        $committed = $this->committedSync($userId, $syncRequestId);
        if ($committed !== null) {
            // The stamp may have committed before the terminal response was recorded.
            return $this->completeScan($terminal, $tag, $user, $projectId, $committed['action'], $committed['response'], $today, $requestId, $payload);
        }

        $workDate = $today;
        $action = 'check_in';
        $expectedTimesheetId = null;
        $presence = $this->syncService->openPresenceForUser($userId, $today);
        if ($presence !== null) {
            $action = 'presence_end';
            $workDate = (string) $presence['work_date'];
        } else {
            $activeEntries = $this->connection->fetchAll(
                'SELECT t.id, t.work_date FROM timesheets t WHERE t.user_id = :user_id
                 AND ' . LiveWorkSession::isOpenSql('t') . ' AND ' . LiveWorkSession::overlapsStampSql('t') . '
                 ORDER BY t.work_date, t.id LIMIT 2',
                ['user_id' => $userId, 'live_reference_date' => $today] + LiveWorkSession::stampBindings($today, $now->format('H:i:s'))
            );
            if (count($activeEntries) > 1) {
                $stampAt = $this->pendingStampTime($payload['device_time'] ?? null, $now);
                $pending = $pendingPunches->record($userId, $syncRequestId, 'terminal', 'undetermined', $stampAt, $projectId, (int) $terminal['id']);

                return $this->pendingPunchResponse($terminal, $tag, $user, $requestId, $payload, $pending);
            }
            if ($activeEntries !== []) {
                $action = 'check_out';
                $workDate = (string) $activeEntries[0]['work_date'];
                $expectedTimesheetId = (int) $activeEntries[0]['id'];
            }
        }
        if ($action === 'check_in' && $projectId !== null && !$this->projectIsBookable($projectId)) {
            return $this->failure('project_unavailable', 'Projekt ist nicht aktiv.', 422, $terminal, $tag, $user, $projectId, null, $payload);
        }

        try {
            $sync = $this->syncService->sync(
                [
                    'id' => (int) $user['id'],
                    'permissions' => ['timesheets.manage'],
                ],
                [
                    'client_request_id' => $syncRequestId,
                    'action' => $action,
                    'work_date' => $workDate,
                    'project_id' => $action === 'check_in' ? $projectId : null,
                    'source' => 'terminal',
                    'note' => 'Terminal: ' . (string) ($terminal['name'] ?? ''),
                    ...($expectedTimesheetId !== null ? ['expected_timesheet_id' => $expectedTimesheetId, 'end_time' => $now->format('H:i')] : []),
                    ...($expectedTimesheetId !== null && $workDate < $today ? ['actual_end_at' => $now->format('Y-m-d H:i:00')] : []),
                ]
            );
        } catch (WorkSessionConflict $exception) {
            return $this->failure($exception->reason, $exception->getMessage(), 409, $terminal, $tag, $user, $projectId, $action, $payload);
        } catch (RuntimeException|InvalidArgumentException $exception) {
            return $this->failure('booking_failed', $exception->getMessage(), 422, $terminal, $tag, $user, $projectId, $action, $payload);
        }

        return $this->completeScan($terminal, $tag, $user, $projectId, $action, $sync, $workDate, $requestId, $payload);
    }

    private function pendingStampTime(mixed $deviceTime, DateTimeImmutable $now): string
    {
        if (is_string($deviceTime)) {
            try {
                $reported = WorkTimeLocalTime::fromInput($deviceTime);
                if ($reported <= $now) {
                    return $reported->format(DATE_ATOM);
                }
            } catch (InvalidArgumentException) {
                // Terminals without a reliable clock can still submit a receipt.
            }
        }

        return $now->format(DATE_ATOM);
    }

    private function pendingPunchResponse(array $terminal, array $tag, array $user, string $requestId, array $payload, array $punch): array
    {
        $response = [
            'ok' => true,
            'status' => 'pending_review',
            'action' => 'undetermined',
            'message' => 'Stempelung gespeichert und zur Prüfung vorgemerkt.',
            'display' => [
                'lines' => ['Stempelung gesichert', 'Zur Pruefung', '', ''],
                'hold_ms' => $this->displaySettings($terminal)['hold_ms']['learning'],
            ],
            'signal' => ['led' => 'yellow', 'beep' => 'ready'],
            'data' => ['punch' => $punch],
            'server_time' => $this->serverTime(),
        ];
        $this->recordEvent($terminal, $tag, $user, $punch['project_id'], 'undetermined', 'pending_review', $response['message'], $requestId, $payload, $response);

        return $response;
    }

    /** @return array{action:string,response:array}|null */
    private function committedSync(int $userId, string $requestId): ?array
    {
        if (!$this->connection->tableExists('app_sync_operations')) {
            return null;
        }

        $operation = $this->connection->fetchOne(
            'SELECT operation_type, response_json FROM app_sync_operations
             WHERE user_id = :user_id AND client_request_id = :request_id
               AND operation_type IN ("check_in", "check_out", "presence_end")',
            ['user_id' => $userId, 'request_id' => $requestId]
        );
        $response = json_decode((string) ($operation['response_json'] ?? ''), true);
        if (!is_array($response) || empty($response['ok'])) {
            return null;
        }

        return ['action' => $operation['operation_type'], 'response' => $response];
    }

    private function completeScan(array $terminal, array $tag, array $user, ?int $projectId, string $action, array $sync, string $workDate, string $requestId, array $payload): array
    {
        $monthly = [];
        if (isset($sync['timesheet'])) {
            $projectId = isset($sync['timesheet']['project_id']) ? (int) $sync['timesheet']['project_id'] : null;
            $monthly = $this->monthlySummary((int) $user['id'], (string) ($sync['timesheet']['work_date'] ?? $workDate));
        }
        $response = $this->successResponse($terminal, $user, $action, $sync, $monthly);
        $this->recordEvent($terminal, $tag, $user, $projectId, $action, 'synced', $response['message'], $requestId, $payload, $response);

        return $response;
    }

    private function existingEventResponse(int $terminalId, string $requestId): ?array
    {
        if (!$this->connection->tableExists('terminal_events')) {
            return null;
        }

        $event = $this->connection->fetchOne(
            'SELECT response_json FROM terminal_events WHERE terminal_id = :terminal_id AND request_id = :request_id LIMIT 1',
            [
                'terminal_id' => $terminalId,
                'request_id' => $requestId,
            ]
        );

        if ($event === null || trim((string) ($event['response_json'] ?? '')) === '') {
            return null;
        }

        $decoded = json_decode((string) $event['response_json'], true);

        return is_array($decoded) ? $decoded : null;
    }

    private function learningResponse(array $terminal, array $tag): array
    {
        $wasRelearned = trim((string) ($tag['relearned_from_archive_at'] ?? '')) !== '';
        $displaySettings = $this->displaySettings($terminal);

        return [
            'ok' => true,
            'action' => 'learn',
            'message' => $wasRelearned
                ? 'Bereits verwendeter NFC-Tag erneut erfasst. Im Admin konfigurieren.'
                : 'NFC-Tag erfasst.',
            'display' => [
                'lines' => $this->lcdLines($wasRelearned
                    ? ['Tag reaktiviert', 'Bisher verwendet', 'Im Admin', 'pruefen']
                    : ['Tag erfasst', (string) ($tag['uid_masked'] ?? ''), 'Im Admin', 'zuordnen']),
                'hold_ms' => $displaySettings['hold_ms']['learning'],
            ],
            // NFC-Anlernen ist keine bestätigte Arbeitsbuchung: Grün und der
            // Erfolgston bleiben ausschließlich der erfolgreichen Buchung vorbehalten.
            'signal' => ['led' => 'yellow', 'beep' => 'ready'],
            'server_time' => $this->serverTime(),
            'tag' => [
                'id' => (int) ($tag['id'] ?? 0),
                'uid_masked' => (string) ($tag['uid_masked'] ?? ''),
                'status' => (string) ($tag['status'] ?? 'pending'),
                'relearned_from_archive' => $wasRelearned,
            ],
        ];
    }

    private function successResponse(array $terminal, array $user, string $action, array $sync, array $monthly): array
    {
        if (in_array($sync['status'] ?? '', ['presence_only', 'presence_ended'], true)) {
            return ['ok' => true, 'action' => $sync['status'], 'message' => $sync['message'],
                'display' => ['lines' => $this->lcdLines(($sync['status'] === 'presence_only')
                    ? ['Anwesend', 'Ausserhalb Kernzeit', 'Arbeitsbeginn in', 'App bestaetigen']
                    : ['Anwesenheit beendet', '', '', '']), 'hold_ms' => 7000],
                'signal' => ['led' => 'yellow', 'beep' => 'ready'], 'sync' => $sync,
                'server_time' => $this->serverTime()];
        }
        $firstName = trim((string) ($user['first_name'] ?? ''));
        $time = (new DateTimeImmutable())->format('H:i:s');
        $displaySettings = $this->displaySettings($terminal);
        $templates = $action === 'check_out' ? $displaySettings['check_out_lines'] : $displaySettings['check_in_lines'];
        $lines = TerminalDisplaySettings::renderLines($templates, [
            '{vorname}' => $firstName,
            '{zeit}' => $time,
            '{sollzeit}' => $this->minutesToHours((int) $monthly['target_minutes']),
        ]);

        return [
            'ok' => true,
            'action' => $action,
            'message' => ($action === 'check_out' ? 'Auf Wiedersehen ' : 'Willkommen ') . $firstName,
            'display' => [
                'lines' => $this->lcdLines($lines),
                'hold_ms' => $displaySettings['hold_ms']['success'],
            ],
            'signal' => ['led' => 'green', 'beep' => 'success'],
            'server_time' => $this->serverTime(),
            'monthly' => $monthly,
            'data' => $sync,
            'terminal' => [
                'id' => (int) ($terminal['id'] ?? 0),
                'terminal_identifier' => (string) ($terminal['terminal_identifier'] ?? ''),
            ],
        ];
    }

    private function failure(
        string $code,
        string $message,
        int $status,
        array $terminal,
        ?array $tag,
        ?array $user,
        ?int $projectId,
        ?string $action,
        array $payload
    ): array {
        $displaySettings = $this->displaySettings($terminal);
        $response = [
            'ok' => false,
            'code' => $code,
            'action' => $action,
            'message' => $message,
            'display' => [
                'lines' => $this->lcdLines(['Fehler', $message, 'Bitte Admin', 'informieren']),
                'hold_ms' => $displaySettings['hold_ms']['error'],
            ],
            'signal' => ['led' => 'red', 'beep' => 'error'],
            'server_time' => $this->serverTime(),
            'http_status' => $status,
        ];

        if ($status < 500) {
            $this->recordEvent($terminal, $tag, $user, $projectId, $action, $code, $message, (string) ($payload['request_id'] ?? ''), $payload, $response);
        }

        return $response;
    }

    private function activeUser(int $userId): ?array
    {
        if ($userId <= 0 || !$this->connection->tableExists('users')) {
            return null;
        }

        return $this->connection->fetchOne(
            'SELECT id, employee_number, first_name, last_name, target_hours_month
             FROM users
             WHERE id = :id
               AND COALESCE(is_deleted, 0) = 0
               AND employment_status = "active"
             LIMIT 1',
            ['id' => $userId]
        );
    }

    private function projectId(array $terminal, array $tag): ?int
    {
        $terminalProjectId = (int) ($terminal['default_project_id'] ?? 0);

        if ($terminalProjectId > 0) {
            return $terminalProjectId;
        }

        $tagProjectId = (int) ($tag['project_id'] ?? 0);

        return $tagProjectId > 0 ? $tagProjectId : null;
    }

    private function syncRequestId(array $terminal, string $requestId): string
    {
        $terminalIdentifier = (string) ($terminal['terminal_identifier'] ?? (string) ($terminal['id'] ?? ''));

        return 'terminal:' . hash('sha256', $terminalIdentifier . ':' . $requestId);
    }

    private function projectIsBookable(int $projectId): bool
    {
        if (!$this->connection->tableExists('projects')) {
            return false;
        }

        return (int) ($this->connection->fetchColumn(
            'SELECT COUNT(*)
             FROM projects
             WHERE id = :id
               AND COALESCE(is_deleted, 0) = 0
               AND status <> "archived"
             LIMIT 1',
            ['id' => $projectId]
        ) ?? 0) > 0;
    }

    private function monthlySummary(int $userId, string $workDate): array
    {
        $date = new DateTimeImmutable($workDate);
        $monthly = $this->timeAccountService?->monthlyAccount(
            $userId,
            (int) $date->format('Y'),
            (int) $date->format('m'),
            $workDate
        ) ?? [];
        $targetMinutes = (int) ($monthly['target_minutes'] ?? 0);
        $tracked = (int) ($monthly['actual_minutes'] ?? 0);
        $creditedMinutes = (int) ($monthly['credited_absence_minutes'] ?? 0);
        $manualAdjustmentMinutes = (int) ($monthly['manual_adjustment_minutes'] ?? 0);
        $balanceMinutes = !empty($monthly['booking_overlap']) && $monthly['period_delta_minutes'] === null
            ? null : (int) ($monthly['period_delta_minutes'] ?? 0);
        $provisional = (bool) ($monthly['balance_is_provisional'] ?? false);

        return [
            'target_minutes' => $targetMinutes,
            'tracked_minutes' => $tracked,
            'credited_minutes' => $creditedMinutes,
            'manual_adjustment_minutes' => $manualAdjustmentMinutes,
            'balance_minutes' => $balanceMinutes,
            'target_label' => $this->minutesToHours($targetMinutes),
            'tracked_label' => $this->minutesToHours($tracked),
            'credited_label' => $this->minutesToHours($creditedMinutes),
            'manual_adjustment_label' => $this->signedMinutesToHours($manualAdjustmentMinutes),
            'balance_label' => $balanceMinutes === null
                ? 'Klaerungsbedarf'
                : $this->signedMinutesToHours($balanceMinutes) . ($provisional ? ' (vorlaeufig)' : ''),
            ...(isset($monthly['work_time_window_preview']) ? ['balance_is_provisional' => $provisional, 'window_accounting_message' => $monthly['window_accounting_message'] ?? ''] : []),
        ];
    }

    private function recordEvent(
        array $terminal,
        ?array $tag,
        ?array $user,
        ?int $projectId,
        ?string $action,
        string $result,
        string $message,
        string $requestId,
        array $payload,
        array $response
    ): void {
        if ($requestId === '' || !$this->connection->tableExists('terminal_events')) {
            return;
        }

        try {
            $this->connection->execute(
                'INSERT INTO terminal_events (
                    terminal_id, nfc_tag_id, user_id, project_id, request_id, action, result, message,
                    firmware_version, device_time, response_json, created_at
                 ) VALUES (
                    :terminal_id, :nfc_tag_id, :user_id, :project_id, :request_id, :action, :result, :message,
                    :firmware_version, :device_time, :response_json, NOW()
                 )',
                [
                    'terminal_id' => (int) ($terminal['id'] ?? 0),
                    'nfc_tag_id' => isset($tag['id']) ? (int) $tag['id'] : null,
                    'user_id' => isset($user['id']) ? (int) $user['id'] : null,
                    'project_id' => $projectId,
                    'request_id' => $requestId,
                    'action' => $action,
                    'result' => $result,
                    'message' => mb_substr($message, 0, 255),
                    'firmware_version' => $this->nullableString($payload['firmware_version'] ?? null),
                    'device_time' => $this->deviceTime($payload['device_time'] ?? null),
                    'response_json' => json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]
            );
        } catch (\Throwable) {
            // Duplicate request IDs are answered from the stored event before processing.
        }
    }

    private function settings(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array{ready_lines:list<string>, check_in_lines:list<string>, check_out_lines:list<string>, hold_ms:array{success:int,error:int,learning:int}} */
    private function displaySettings(array $terminal): array
    {
        return TerminalDisplaySettings::forTerminal($terminal);
    }

    private function trustBundleMetadata(): ?array
    {
        return $this->trustBundleService->metadata();
    }

    private function deviceTime(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return null;
        }

        try {
            return (new DateTimeImmutable($value))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    private function serverTime(): string
    {
        return (new DateTimeImmutable())->format(DATE_ATOM);
    }

    private function clockLine(): string
    {
        return (new DateTimeImmutable())->format('d.m.Y H:i');
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function lcdLines(array $lines): array
    {
        $normalized = array_slice(array_map(
            static fn (string $line): string => mb_substr(trim(preg_replace('/\s+/', ' ', $line) ?? ''), 0, 20),
            $lines
        ), 0, 4);

        while (count($normalized) < 4) {
            $normalized[] = '';
        }

        return $normalized;
    }

    private function minutesToHours(int $minutes): string
    {
        $hours = intdiv(max(0, $minutes), 60);
        $remaining = max(0, $minutes) % 60;

        return sprintf('%d:%02d', $hours, $remaining);
    }

    private function signedMinutesToHours(int $minutes): string
    {
        $sign = $minutes < 0 ? '-' : '+';
        $absolute = abs($minutes);

        return $sign . sprintf('%d:%02d', intdiv($absolute, 60), $absolute % 60);
    }
}
