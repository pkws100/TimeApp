<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Settings\CompanySettingsService;
use App\Domain\Terminals\NfcTagService;
use App\Domain\Terminals\TerminalPunchService;
use App\Domain\Terminals\TerminalService;
use App\Domain\Terminals\TerminalTrustBundleService;
use App\Domain\Timesheets\AppTimesheetSyncService;
use App\Domain\Timesheets\TimesheetCalculator;
use App\Domain\Timesheets\WorkdayStateCalculator;
use App\Http\Controllers\TerminalApiController;
use App\Http\Request;
use App\Http\Response;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\MariaDbTestCase;

final class TerminalStampDatabaseTest extends MariaDbTestCase
{
    private const UID = '04AABBCCDDEE';
    private const TOKEN = 'terminal-test-token';

    public function testTerminalCanCheckInAndOutWithMultipleOlderOpenEntries(): void
    {
        $userId = $this->createUser();
        [$controller] = $this->terminal($userId);
        $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Berlin'));
        $this->openEntry($userId, $today->modify('-3 days')->format('Y-m-d'), '07:00');
        $this->openEntry($userId, $today->modify('-2 days')->format('Y-m-d'), '09:00');
        $this->openEntry($userId, $today->modify('-1 day')->format('Y-m-d'), '00:00:00');
        $existingEntries = 'SELECT t.*, t.row_start AS source_revision FROM timesheets t WHERE t.work_date < :today ORDER BY t.id';
        $bindings = ['today' => $today->format('Y-m-d')];
        $historical = $this->connection()->fetchAll($existingEntries, $bindings);

        $checkIn = $this->json($this->scan($controller, 'check-in'));
        self::assertTrue($checkIn['ok'], $checkIn['message']);
        self::assertSame('check_in', $checkIn['action']);
        self::assertSame($bindings['today'], $checkIn['data']['timesheet']['work_date']);
        self::assertSame($checkIn, $this->json($this->scan($controller, 'check-in')));

        $checkOut = $this->json($this->scan($controller, 'check-out'));
        self::assertTrue($checkOut['ok'], $checkOut['message']);
        self::assertSame('check_out', $checkOut['action']);
        self::assertSame($checkIn['data']['timesheet']['id'], $checkOut['data']['timesheet']['id']);
        self::assertNotNull($checkOut['data']['timesheet']['end_time']);
        self::assertSame($checkOut, $this->json($this->scan($controller, 'check-out')));

        $next = $this->json($this->scan($controller, 'next-check-in'));
        self::assertTrue($next['ok'], $next['message']);
        self::assertSame('check_in', $next['action']);
        self::assertNotSame($checkIn['data']['timesheet']['id'], $next['data']['timesheet']['id']);
        self::assertSame($historical, $this->connection()->fetchAll($existingEntries, $bindings));
    }

    public function testAmbiguousScanStoresOneReceiptWithoutChoosingAWorkSession(): void
    {
        $userId = $this->createUser();
        [$controller, $terminalId] = $this->terminal($userId);
        $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Berlin'));
        $this->openEntry($userId, $today->format('Y-m-d'), '00:00:00');
        $this->openEntry($userId, $today->format('Y-m-d'), '00:00:00');
        $entryId = $this->connection()->lastInsertId();
        $deviceTime = $today->modify('-1 day')->setTime(16, 15, 17);
        $deviceTimeUtc = $deviceTime->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
        $response = $this->scan($controller, 'ambiguous', deviceTime: $deviceTimeUtc);
        self::assertSame(200, $response->status());
        $receipt = $this->json($response);
        self::assertTrue($receipt['ok']);
        self::assertSame('pending_review', $receipt['status']);
        $punch = $receipt['data']['punch'];
        self::assertSame('undetermined', $punch['action']);
        self::assertSame('terminal', $punch['source']);
        self::assertSame($deviceTime->format('Y-m-d H:i:s'), $punch['stamp_at']);
        self::assertSame($deviceTime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $punch['stamp_utc']);
        self::assertSame(2, (int) $this->connection()->fetchColumn('SELECT COUNT(*) FROM timesheets WHERE end_time IS NULL'));

        // Simulate a committed receipt without a terminal audit record, after a correction resolved the ambiguity.
        $this->connection()->execute('DELETE FROM terminal_events WHERE terminal_id = :terminal', ['terminal' => $terminalId]);
        $this->connection()->execute('UPDATE timesheets SET is_deleted = 1 WHERE id = :id', ['id' => $entryId]);
        $replay = $this->json($this->scan($controller, 'ambiguous', deviceTime: $deviceTimeUtc));
        self::assertSame('pending_review', $replay['status']);
        self::assertSame($punch, $replay['data']['punch']);
        self::assertSame(1, (int) $this->connection()->fetchColumn('SELECT COUNT(*) FROM pending_work_punches'));
        self::assertSame(2, (int) $this->connection()->fetchColumn('SELECT COUNT(*) FROM timesheets WHERE end_time IS NULL'));
    }

    public function testStoredLegacyAmbiguityReplaysWithoutLockingFirmware(): void
    {
        $userId = $this->createUser();
        [$controller, $terminalId] = $this->terminal($userId);
        $legacy = ['ok' => false, 'code' => 'ambiguous_work_session', 'message' => 'Mehrere Arbeitseinsätze sind offen.',
            'signal' => ['led' => 'red', 'beep' => 'error']];
        $this->connection()->execute(
            'INSERT INTO terminal_events (terminal_id, request_id, result, response_json)
             VALUES (:terminal, "legacy-ambiguity", "ambiguous_work_session", :response)',
            ['terminal' => $terminalId, 'response' => json_encode($legacy + ['http_status' => 409], JSON_THROW_ON_ERROR)]
        );

        $refused = $this->scan($controller, 'legacy-ambiguity');
        self::assertSame(200, $refused->status());
        self::assertSame($legacy, $this->json($refused));
        self::assertSame(0, (int) $this->connection()->fetchColumn('SELECT COUNT(*) FROM timesheets'));

        $unauthenticated = $this->scan($controller, 'legacy-ambiguity', 'incorrect-token');
        self::assertSame(401, $unauthenticated->status());
        self::assertSame('terminal_auth_failed', $this->json($unauthenticated)['code']);
    }

    public function testOverlappingCompletedBookingIsStillRejectedWithoutLockingFirmware(): void
    {
        $userId = $this->createUser();
        [$controller] = $this->terminal($userId);
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
        $start = $now->modify('-10 minutes');
        $this->connection()->execute(
            'INSERT INTO timesheets (user_id, work_date, start_time, end_time, entry_type, source)
             VALUES (:user, :work_date, :start_time, :end_time, "work", "admin")',
            [
                'user' => $userId,
                'work_date' => $start->format('Y-m-d'),
                'start_time' => $start->format('H:i:s'),
                'end_time' => $now->modify('+10 minutes')->format('H:i:s'),
            ]
        );

        $response = $this->scan($controller, 'overlap');
        self::assertSame(200, $response->status());
        $conflict = $this->json($response);
        self::assertFalse($conflict['ok']);
        self::assertSame('overlapping_work_session', $conflict['code']);
        self::assertSame(1, (int) $this->connection()->fetchColumn('SELECT COUNT(*) FROM timesheets'));
    }

    /** @return array{TerminalApiController, int} */
    private function terminal(int $userId): array
    {
        $connection = $this->connection();
        $connection->execute('INSERT INTO company_settings (id, company_name, terminal_enabled) VALUES (1, "Test", 1)');
        $settings = new CompanySettingsService($connection, []);
        $service = new TerminalService($connection, $settings);
        $connection->execute(
            'INSERT INTO terminals (terminal_identifier, name, token_hash, is_active)
             VALUES ("test-terminal", "Testterminal", :token_hash, 1)',
            ['token_hash' => password_hash(self::TOKEN, PASSWORD_DEFAULT)]
        );
        $terminalId = $connection->lastInsertId();
        $tags = new NfcTagService($connection, 'test-only-hash-key');
        $connection->execute(
            'INSERT INTO nfc_tags (uid_hash, uid_masked, user_id, status) VALUES (:hash, "test", :user, "active")',
            ['hash' => $tags->hashUid(self::UID), 'user' => $userId]
        );
        $sync = new AppTimesheetSyncService($connection, new TimesheetCalculator(), $settings, new WorkdayStateCalculator());
        $trust = new TerminalTrustBundleService('/nonexistent/test-bundle', '/nonexistent/test-key');
        $punch = new TerminalPunchService($connection, $service, $tags, $sync, $trust);

        return [new TerminalApiController($service, $punch, $trust), $terminalId];
    }

    private function openEntry(int $userId, string $date, string $startTime): void
    {
        $this->connection()->execute(
            'INSERT INTO timesheets (user_id, work_date, start_time, entry_type, source)
             VALUES (:user, :work_date, :start_time, "work", "admin")',
            ['user' => $userId, 'work_date' => $date, 'start_time' => $startTime]
        );
    }

    private function scan(TerminalApiController $controller, string $id, string $token = self::TOKEN, ?string $deviceTime = null): Response
    {
        return $controller->scan(new Request('POST', '/api/v1/terminal/scan', [], [
            'request_id' => $id,
            'nfc_uid' => self::UID,
            'device_time' => $deviceTime,
        ], ['X-Terminal-ID' => 'test-terminal', 'Authorization' => 'Bearer ' . $token], [], []));
    }

    private function json(Response $response): array
    {
        ob_start();
        $response->send();

        return json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    }
}
