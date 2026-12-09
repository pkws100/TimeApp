<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Payroll\PayrollBasisService;
use App\Domain\Payroll\PayrollWorkflowService;
use App\Domain\TimeAccounts\AccountJournalService;
use App\Domain\TimeAccounts\EmployeeAccountCutoverService;
use App\Domain\Timesheets\TimesheetWriteGuard;
use App\Presentation\Admin\PayrollRenderer;
use DateTimeImmutable;
use InvalidArgumentException;
use PDOException;
use Tests\Support\MariaDbTestCase;

final class PayrollWorkflowDatabaseTest extends MariaDbTestCase
{
    private const MONTH = '2026-02';
    private const SECRET = 'synthetic-payroll-session-token';

    public function testPartialDeductionIsConfirmedExactlyOnceAndImmutableAfterFinalization(): void
    {
        [$user, $actor, $cutover, $service, $journal, $cutovers] = $this->fixture();
        $draft = $this->save($service, $user, $actor, [
            'intent' => 'draft', 'decision' => 'deduction', 'hours' => 10, 'request_id' => 'draft-2026-02',
        ]);
        self::assertSame('draft', $draft['state']);
        self::assertSame(0, $this->journalCount($user));

        $prepared = $this->save($service, $user, $actor, $this->prepareCommand('deduction', 10) + ['revision_id' => $draft['id']]);
        self::assertSame('prepared', $prepared['state']);
        self::assertSame(-1080, $prepared['month_before_minutes']);
        self::assertSame(-480, $prepared['month_after_minutes']);
        self::assertSame(-600, $prepared['payroll_minutes']);
        self::assertSame(0, $this->journalCount($user));

        $command = $this->confirmCommand($prepared['id']);
        $quote = $service->preview($user, self::MONTH, $command, $actor, self::SECRET);
        self::assertSame([], $quote['errors']);
        self::assertSame(600, $quote['journal_minutes']);
        // Confirming the generated form sends the server-resolved decision and minutes.
        $submitted = array_replace($quote['command'], ['confirmed' => true]);
        $confirmed = $service->commit($user, self::MONTH, $submitted, $actor, self::SECRET, $quote['preview_token']);
        self::assertSame('confirmed', $confirmed['state']);
        self::assertSame($prepared['reference'], $confirmed['reference']);
        self::assertSame($confirmed, $service->commit($user, self::MONTH, $submitted, $actor, self::SECRET, $quote['preview_token']));
        self::assertSame(1, $this->journalCount($user));
        $entry = $journal->timeEntry($confirmed['journal_entry_id']);
        self::assertSame('payroll_deduction', $entry['entry_type']);
        self::assertSame(AccountJournalService::PAYROLL_SOURCE, $entry['source_type']);
        self::assertSame($confirmed['id'], (int) $entry['source_id']);
        self::assertSame($cutover, (int) $entry['cutover_id']);
        $listed = $journal->timeEntriesForUser($user, '2026-02-01', '2026-02-28', $cutover)[0];
        self::assertSame(self::MONTH, $listed['payroll_month']);
        self::assertSame(0, (int) $listed['is_open']);

        $this->assertBlocked(
            fn () => $service->commit($user, self::MONTH, array_replace($command, ['request_id' => 'simultaneous-confirm', 'confirmed' => true]), $actor, self::SECRET, $quote['preview_token']),
            'inzwischen geändert',
        );
        $this->assertBlocked(fn () => $cutovers->reverse($cutover, $actor, 'Test'), 'bestätigte Lohnvorgänge');
        $this->assertBlocked(fn () => $journal->reverseTimeEntry($confirmed['journal_entry_id'], $actor, 'Test'), 'nur in der Lohnvorbereitung');

        $closure = $this->createClosure($user, $actor);
        $final = $this->save($service, $user, $actor, [
            'intent' => 'finalize', 'revision_id' => $confirmed['id'], 'closure_id' => $closure, 'confirmed' => true, 'request_id' => 'finalize-2026-02',
        ]);
        self::assertSame('finalized', $final['state']);
        self::assertSame($confirmed['journal_entry_id'], $final['journal_entry_id']);
        self::assertSame($closure, $final['closure_id']);
        self::assertSame(-480, $final['month_after_minutes']);
        self::assertSame($confirmed['basis'], $final['basis']);

        $correctionCommand = [
            'intent' => 'correct', 'revision_id' => $final['id'], 'effective_date' => '2026-03-10', 'reason' => 'Korrigierte Stundenabrechnung',
            'external_reference' => 'Test-Korrektur-2026-03', 'confirmed' => true, 'request_id' => 'correction-2026-02',
        ];
        $correctToken = $service->preview($user, self::MONTH, $correctionCommand, $actor, self::SECRET)['preview_token'];
        $correction = $service->commit($user, self::MONTH, $correctionCommand, $actor, self::SECRET, $correctToken);
        self::assertSame($correction, $service->commit($user, self::MONTH, $correctionCommand, $actor, self::SECRET, $correctToken));
        self::assertSame('corrected', $correction['state']);
        self::assertSame(-600, $correction['journal_minutes']);
        self::assertSame(600, $correction['payroll_minutes']);
        self::assertSame(-480, $correction['month_before_minutes']);
        self::assertSame(-480, $correction['month_after_minutes']);
        self::assertSame('2026-03', $correction['effective_month']);
        self::assertSame($confirmed['journal_entry_id'], (int) $journal->timeEntry($correction['journal_entry_id'])['reversal_of_id']);
        self::assertSame([$correction['id']], array_column($service->revisions($user, self::MONTH), 'id'));
        self::assertCount(5, $service->history($user, self::MONTH, $confirmed['operation_key']));
        self::assertSame($final, $service->revision($final['id'], $user, self::MONTH));
        self::assertSame(2, $this->journalCount($user));

        $this->expectException(PDOException::class);
        $this->connection()->execute('UPDATE payroll_revisions SET reason = "changed" WHERE id = :id', ['id' => $final['id']]);
    }

    public function testBasisChangesAndJournalFailureCannotCommitConfirmation(): void
    {
        [$user, $actor, $cutover, $service, $journal] = $this->fixture();
        $prepared = $this->save($service, $user, $actor, $this->prepareCommand('deduction', 10));
        $confirm = $this->confirmCommand($prepared['id']) + ['confirmed' => true];
        $before = $service->preview($user, self::MONTH, $confirm, $actor, self::SECRET);
        $journal->addTimeEntry($user, '2026-02-12', 15, 'manual_adjustment', null, null, 'Testkorrektur', $actor, $actor, null, $cutover);
        $this->assertBlocked(fn () => $service->commit($user, self::MONTH, $confirm, $actor, self::SECRET, $before['preview_token']), 'Berechnungsbasis hat sich geändert');
        self::assertSame(1, $this->journalCount($user));
        $reprepared = $this->save($service, $user, $actor, array_replace($this->prepareCommand('deduction', 10), [
            'request_id' => 'reprepare-existing', 'revision_id' => $prepared['id'],
        ]));
        $confirm = $this->confirmCommand($reprepared['id']) + ['confirmed' => true];
        $quote = $service->preview($user, self::MONTH, $confirm, $actor, self::SECRET);
        self::assertSame([], $quote['errors']);

        $this->connection()->execute('CREATE TRIGGER payroll_test_reject_insert BEFORE INSERT ON time_account_entries
            FOR EACH ROW SIGNAL SQLSTATE "45000" SET MESSAGE_TEXT = "Synthetic journal failure"');
        try {
            $service->commit($user, self::MONTH, $confirm, $actor, self::SECRET, $quote['preview_token']);
            self::fail('Journal failure did not roll back the confirmation.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('Synthetic journal failure', $exception->getMessage());
        } finally {
            $this->connection()->execute('DROP TRIGGER payroll_test_reject_insert');
        }
        self::assertSame([$reprepared['id']], array_column($service->revisions($user, self::MONTH), 'id'));
        self::assertSame(1, $this->journalCount($user));
        $confirmed = $service->commit($user, self::MONTH, $confirm, $actor, self::SECRET, $quote['preview_token']);
        self::assertSame('confirmed', $confirmed['state']);
        self::assertSame(2, $this->journalCount($user));
    }

    public function testTwoParallelConfirmationsOfOnePreparationProduceOnlyOneJournalEntry(): void
    {
        [$user, $actor, , $service, , $cutovers] = $this->fixture();
        $prepared = $this->save($service, $user, $actor, $this->prepareCommand('deduction', 10));
        $commands = [];
        foreach (['concurrent-first', 'concurrent-second'] as $requestId) {
            $command = array_replace($this->confirmCommand($prepared['id']), ['request_id' => $requestId, 'confirmed' => true]);
            $token = $service->preview($user, self::MONTH, $command, $actor, self::SECRET)['preview_token'];
            self::assertNotEmpty($token);
            $commands[] = ['user' => $user, 'actor' => $actor, 'command' => $command, 'token' => $token];
        }

        $children = [];
        $results = [];
        try {
            $cutovers->withAccountWriteLocks($user, function () use (&$children, $commands): void {
                foreach ($commands as $intent) {
                    $children[] = $this->startConcurrentConfirmation($intent);
                }
                foreach ($children as [, $output]) {
                    self::assertSame("ready\n", fgets($output));
                }
            });
            foreach ($children as [, $output]) {
                $results[] = json_decode((string) fgets($output), true, flags: JSON_THROW_ON_ERROR);
            }
        } finally {
            foreach ($children as [$process, $output, $errors]) {
                fclose($output);
                fclose($errors);
                proc_close($process);
            }
        }

        $statuses = array_column($results, 'state');
        sort($statuses);
        self::assertSame(['confirmed', 'stale'], $statuses);
        self::assertSame(1, $this->journalCount($user));
        self::assertSame('confirmed', $service->revisions($user, self::MONTH)[0]['state']);
    }

    public function testOppositeCarryBlocksFinancialTreatmentAndManualCorrectionHasNoPayrollEffect(): void
    {
        [$user, $actor, $cutover, $service, $journal] = $this->fixture(opening: 1200);
        $quote = $service->preview($user, self::MONTH, $this->prepareCommand('deduction', 10), $actor, self::SECRET);
        self::assertSame(-1080, $quote['month_before_minutes']);
        self::assertSame(120, $quote['cumulative_before_minutes']);
        self::assertSame('', $quote['preview_token']);
        self::assertNotEmpty($quote['errors']);

        $manual = $this->save($service, $user, $actor, [
            'intent' => 'manual', 'decision' => 'manual_sub', 'hours' => 1, 'minutes' => 40, 'effective_date' => '2026-02-28',
            'reason' => 'Nachvollziehbare Kontokorrektur', 'confirmed' => true, 'request_id' => 'manual-2026-02',
        ]);
        self::assertTrue($manual['is_manual']);
        self::assertSame(-100, $manual['journal_minutes']);
        self::assertSame(0, $manual['payroll_minutes']);
        self::assertSame(AccountJournalService::PAYROLL_MANUAL_SOURCE, $journal->timeEntry($manual['journal_entry_id'])['source_type']);
        self::assertGreaterThan(0, $journal->reverseTimeEntry($manual['journal_entry_id'], $actor, 'Korrektur prüfen'));
        $this->assertBlocked(fn () => $journal->addTimeEntry($user, '2026-02-28', 30, 'payroll_deduction', null, null, 'Test', $actor, $actor, null, $cutover), 'bestätigten Vorgang');
    }

    public function testDraftWithoutCutoverCanBeAdoptedAfterSetupAndCarryDoesNotWriteNullJournal(): void
    {
        [$user, $actor, , $service, , $cutovers] = $this->fixture(withCutover: false);
        $draft = $this->save($service, $user, $actor, ['intent' => 'draft', 'decision' => 'carry', 'request_id' => 'uncut-draft-test']);
        self::assertNull($draft['cutover_id']);
        $cutover = $this->createCutover($user, $actor, 0);
        $prepared = $this->save($service, $user, $actor, [
            'intent' => 'prepare', 'revision_id' => $draft['id'], 'request_id' => 'new-cutover-prepare',
        ]);
        self::assertSame($cutover, $prepared['cutover_id']);
        self::assertSame($draft['operation_key'], $prepared['operation_key']);
        $confirmed = $this->save($service, $user, $actor, [
            'intent' => 'confirm', 'revision_id' => $prepared['id'], 'confirmed' => true, 'request_id' => 'carry-confirm-2026',
        ]);
        self::assertNull($confirmed['journal_entry_id']);
        self::assertSame(0, $this->journalCount($user));

        $final = $this->save($service, $user, $actor, [
            'intent' => 'finalize', 'revision_id' => $confirmed['id'], 'confirmed' => true, 'request_id' => 'carry-finalize-2026',
        ]);
        foreach ([$confirmed, $final] as $entry) {
            $html = (new PayrollRenderer())->detail(
                $user, self::MONTH, $entry['basis'], [$entry], $entry, [], null, [], '', 'synthetic-csrf',
                ['correct' => true, 'export' => true], null, true,
            );
            self::assertStringContainsString('Stundenbehandlung berichtigen', $html);
            self::assertStringContainsString('name="intent" value="correct"', $html);
            self::assertStringNotContainsString('Wirksamkeitsdatum der Korrektur', $html);
            self::assertStringNotContainsString('Externe Referenz oder Belegnummer', $html);
            self::assertStringContainsString('format=pdf', $html);
            self::assertStringNotContainsString('format=csv', $html);
        }
        $this->assertBlocked(fn () => $cutovers->reverse($cutover, $actor, 'Test'), 'bestätigte Lohnvorgänge');
        $corrected = $this->save($service, $user, $actor, [
            'intent' => 'correct', 'revision_id' => $final['id'], 'reason' => 'Stundenbehandlung erneut prüfen',
            'confirmed' => true, 'request_id' => 'carry-correction-2026',
        ]);
        self::assertSame('corrected', $corrected['state']);
        self::assertNull($corrected['effective_date']);
        self::assertSame(0, $corrected['payroll_minutes']);
        self::assertSame(0, $corrected['journal_minutes']);
        self::assertNull($corrected['journal_entry_id']);
        self::assertSame($final, $service->revision($final['id'], $user, self::MONTH));
        self::assertSame('reversed', $cutovers->reverse($cutover, $actor, 'Test')['status']);
        self::assertSame(0, $this->journalCount($user));
    }

    public function testPayoutRequiresPreparationAndWaiverCanBeConfirmedDirectly(): void
    {
        [$user, $actor, , $service, $journal] = $this->fixture(weeklyTarget: 2.5);
        $bypass = $service->preview($user, self::MONTH, [
            'intent' => 'confirm', 'decision' => 'payout', 'hours' => 7, 'reason' => 'Testauszahlung',
            'external_reference' => 'Synthetische Abrechnung', 'confirmed' => true, 'request_id' => 'unprepared-payout',
        ], $actor, self::SECRET);
        self::assertSame('', $bypass['preview_token']);
        self::assertStringContainsString('bereiten Sie die finanzielle Position vor', implode(' ', $bypass['errors']));
        $prepared = $this->save($service, $user, $actor, $this->prepareCommand('payout', 7));
        $paid = $this->save($service, $user, $actor, $this->confirmCommand($prepared['id']) + ['confirmed' => true]);
        self::assertSame(720, $paid['month_before_minutes']);
        self::assertSame(300, $paid['month_after_minutes']);
        self::assertSame(-420, $paid['journal_minutes']);
        self::assertSame(420, $paid['payroll_minutes']);
        self::assertSame('payroll_payout', $journal->timeEntry($paid['journal_entry_id'])['entry_type']);

        [$user, $actor, , $service, $journal] = $this->fixture();
        $waiver = $this->save($service, $user, $actor, [
            'intent' => 'confirm', 'decision' => 'waive', 'hours' => 18, 'reason' => 'Dokumentierter Erlass',
            'confirmed' => true, 'request_id' => 'direct-waiver-test',
        ]);
        self::assertSame(0, $waiver['month_after_minutes']);
        self::assertSame(0, $waiver['payroll_minutes']);
        self::assertSame('payroll_waiver', $journal->timeEntry($waiver['journal_entry_id'])['entry_type']);
    }

    public function testFullDeductionSettlesOnlyTheSelectedMonthAndOpposingCarryBlocksPayout(): void
    {
        [$user, $actor, , $service] = $this->fixture(opening: -300);
        $prepared = $this->save($service, $user, $actor, $this->prepareCommand('deduction', 18));
        $confirmed = $this->save($service, $user, $actor, $this->confirmCommand($prepared['id']) + ['confirmed' => true]);
        self::assertSame(-1380, $confirmed['cumulative_before_minutes']);
        self::assertSame(-300, $confirmed['cumulative_after_minutes']);
        self::assertSame(0, $confirmed['month_after_minutes']);
        self::assertSame(1080, $confirmed['journal_minutes']);
        self::assertSame(-1080, $confirmed['payroll_minutes']);

        [$user, $actor, , $service] = $this->fixture(opening: -1200, weeklyTarget: 2.5);
        $opposed = $service->preview($user, self::MONTH, $this->prepareCommand('payout', 7), $actor, self::SECRET);
        self::assertSame(720, $opposed['month_before_minutes']);
        self::assertSame(-480, $opposed['cumulative_before_minutes']);
        self::assertStringContainsString('kumulierter Zeitkontostand', implode(' ', $opposed['errors']));
        self::assertSame('', $opposed['preview_token']);
        self::assertSame(0, $this->journalCount($user));
    }

    public function testConsecutivePartialDeductionsRespectTheRemainingBalanceAndDiscardIsIdempotent(): void
    {
        [$user, $actor, , $service] = $this->fixture();
        $prepared = $this->save($service, $user, $actor, $this->prepareCommand('deduction', 10));
        $discard = [
            'intent' => 'discard', 'revision_id' => $prepared['id'], 'reason' => 'Extern nicht abgerechnet',
            'request_id' => 'discard-2026-02', 'confirmed' => true,
        ];
        $token = $service->preview($user, self::MONTH, $discard, $actor, self::SECRET)['preview_token'];
        $void = $service->commit($user, self::MONTH, $discard, $actor, self::SECRET, $token);
        self::assertSame('void', $void['state']);
        self::assertSame($void, $service->commit($user, self::MONTH, $discard, $actor, self::SECRET, $token));
        self::assertSame(0, $this->journalCount($user));

        foreach ([10, 7] as $hours) {
            $prepared = $this->save($service, $user, $actor, array_replace($this->prepareCommand('deduction', $hours), ['request_id' => 'partial-prepare-' . $hours]));
            $confirmed = $this->save($service, $user, $actor, array_replace($this->confirmCommand($prepared['id']), [
                'request_id' => 'partial-confirm-' . $hours, 'confirmed' => true,
            ]));
            self::assertSame(-$hours * 60, $confirmed['payroll_minutes']);
        }
        self::assertSame(-480, $confirmed['month_before_minutes']);
        self::assertSame(-60, $confirmed['month_after_minutes']);
        $overbook = $service->preview($user, self::MONTH, array_replace($this->prepareCommand('deduction', 2), ['request_id' => 'reject-overbooking']), $actor, self::SECRET);
        self::assertSame('', $overbook['preview_token']);
        self::assertStringContainsString('Restbasis', implode(' ', $overbook['errors']));
        self::assertSame(2, $this->journalCount($user));
    }

    private function fixture(int $opening = 0, bool $withCutover = true, float $weeklyTarget = 10): array
    {
        $employee = $this->createUser(['target_hours_mode' => 'week', 'target_hours_week' => $weeklyTarget, 'workdays_mask' => '1']);
        $actor = $this->createUser();
        $project = $this->createProject();
        $cutover = $withCutover ? $this->createCutover($employee, $actor, $opening) : null;
        foreach (['2026-02-02', '2026-02-09', '2026-02-16', '2026-02-23'] as $date) {
            $this->connection()->execute(
                'INSERT INTO timesheets (user_id,project_id,work_date,start_time,end_time,gross_minutes,break_minutes,net_minutes,entry_type,source)
                 VALUES(:user,:project,:work_date,"08:00","13:30",330,0,330,"work","app")',
                ['user' => $employee, 'project' => $project, 'work_date' => $date],
            );
        }
        $journal = new AccountJournalService($this->connection());
        $guard = new TimesheetWriteGuard($this->connection());
        $cutovers = new EmployeeAccountCutoverService($this->connection(), $journal, $guard);
        $service = new PayrollWorkflowService(
            $this->connection(), new PayrollBasisService($this->connection()), $cutovers, $journal, $guard, new DateTimeImmutable('2026-03-10T12:00:00+01:00'),
        );

        return [$employee, $actor, $cutover, $service, $journal, $cutovers];
    }

    private function createCutover(int $user, int $actor, int $opening): int
    {
        $this->connection()->execute(
            'INSERT INTO employee_account_cutovers (user_id,active_final_user_id,effective_from,opening_time_balance_minutes,leave_year,
                annual_leave_entitlement_days,leave_carryover_days,opening_remaining_leave_days,status,created_by_user_id,finalized_by_user_id,finalized_at)
             VALUES(:user,:active,"2026-02-01",:opening,2026,0,0,0,"final",:creator,:finisher,NOW())',
            ['user' => $user, 'active' => $user, 'opening' => $opening, 'creator' => $actor, 'finisher' => $actor],
        );

        return $this->connection()->lastInsertId();
    }

    private function createClosure(int $user, int $actor): int
    {
        $this->connection()->execute(
            'INSERT INTO accounting_closures (closure_number,closure_type,status,period_start,period_end,user_id,snapshot_hash,item_count,
                 total_net_minutes,created_by_user_id,finalized_by_user_id,finalized_at)
             VALUES ("PAYROLL-TEST","month","final","2026-02-01","2026-02-28",:user,:hash,4,1320,:creator,:finisher,NOW())',
            ['user' => $user, 'hash' => str_repeat('a', 64), 'creator' => $actor, 'finisher' => $actor],
        );

        return $this->connection()->lastInsertId();
    }

    private function prepareCommand(string $decision, int $hours): array
    {
        return [
            'intent' => 'prepare', 'decision' => $decision, 'hours' => $hours, 'eligibility_confirmed' => true,
            'reason' => 'Freigabe der fiktiven Abrechnung', 'request_id' => 'prepare-2026-02',
        ];
    }

    private function confirmCommand(int $revisionId): array
    {
        return [
            'intent' => 'confirm', 'revision_id' => $revisionId, 'reason' => 'Bestätigter Teilausgleich',
            'external_reference' => 'Test-Abrechnung-2026-02', 'request_id' => 'confirm-2026-02',
        ];
    }

    private function save(PayrollWorkflowService $service, int $user, int $actor, array $command): array
    {
        $quote = $service->preview($user, self::MONTH, $command, $actor, self::SECRET);
        self::assertSame([], $quote['errors']);
        self::assertNotEmpty($quote['preview_token']);
        return $service->commit($user, self::MONTH, $command, $actor, self::SECRET, $quote['preview_token']);
    }

    private function journalCount(int $user): int
    {
        return (int) $this->connection()->fetchColumn('SELECT COUNT(*) FROM time_account_entries WHERE user_id = :user', ['user' => $user]);
    }

    private function startConcurrentConfirmation(array $intent): array
    {
        $program = <<<'PHP'
require $argv[1];
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$db = new \App\Infrastructure\Database\DatabaseConnection($input['db']);
$basis = new \App\Domain\Payroll\PayrollBasisService($db);
$journal = new \App\Domain\TimeAccounts\AccountJournalService($db);
$guard = new \App\Domain\Timesheets\TimesheetWriteGuard($db);
$cutovers = new \App\Domain\TimeAccounts\EmployeeAccountCutoverService($db, $journal, $guard);
$service = new \App\Domain\Payroll\PayrollWorkflowService($db, $basis, $cutovers, $journal, $guard, new DateTimeImmutable($input['now']));
fwrite(STDOUT, "ready\n");
fflush(STDOUT);
try {
    $result = $service->commit($input['user'], $input['month'], $input['command'], $input['actor'], $input['secret'], $input['token']);
    $status = ['state' => $result['state']];
} catch (InvalidArgumentException $exception) {
    $status = ['state' => str_contains($exception->getMessage(), 'inzwischen geändert') ? 'stale' : 'error'];
}
fwrite(STDOUT, json_encode($status, JSON_THROW_ON_ERROR) . "\n");
PHP;
        $process = proc_open([PHP_BINARY, '-r', $program, base_path('bootstrap/autoload.php')], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($intent + [
            'db' => $this->connectionConfig(), 'month' => self::MONTH, 'secret' => self::SECRET, 'now' => '2026-03-10T12:00:00+01:00',
        ], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 12);

        return [$process, $pipes[1], $pipes[2]];
    }

    private function assertBlocked(callable $action, string $reason): void
    {
        try {
            $action();
            self::fail('Expected operation to be blocked.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString($reason, $exception->getMessage());
        }
    }
}
