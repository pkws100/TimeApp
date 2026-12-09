<?php

declare(strict_types=1);

namespace App\Domain\Payroll;

use App\Domain\TimeAccounts\AccountJournalService;
use App\Domain\TimeAccounts\EmployeeAccountCutoverService;
use App\Domain\Timesheets\TimesheetWriteGuard;
use App\Infrastructure\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

final class PayrollWorkflowService
{
    private const DECISIONS = ['carry', 'deduction', 'payout', 'waive', 'manual_add', 'manual_sub'];
    private const FINANCIAL = ['deduction', 'payout'];
    private const MANUAL = ['manual_add', 'manual_sub'];
    private const INTENTS = ['draft', 'prepare', 'confirm', 'finalize', 'correct', 'discard', 'manual'];

    public function __construct(
        private DatabaseConnection $connection,
        private PayrollBasisService $basis,
        private EmployeeAccountCutoverService $cutovers,
        private AccountJournalService $journal,
        private TimesheetWriteGuard $guard,
        private ?DateTimeImmutable $now = null,
    ) {
    }

    public function hasRecords(): bool
    {
        return $this->connection->tableExists('payroll_revisions')
            && (bool) $this->connection->fetchColumn('SELECT 1 FROM payroll_revisions LIMIT 1');
    }

    public function revisions(int $userId, string $month): array
    {
        if (!$this->connection->tableExists('payroll_revisions')) {
            return [];
        }

        return array_map($this->record(...), $this->connection->fetchAll(
            $this->selectRevisions() . ' WHERE r.user_id = :user AND r.month = :month
                AND NOT EXISTS (SELECT 1 FROM payroll_revisions successor WHERE successor.previous_revision_id = r.id)
                ORDER BY r.id DESC',
            ['user' => $userId, 'month' => $month],
        ));
    }

    public function revision(int $id, int $userId, string $month): ?array
    {
        if ($id <= 0 || !$this->connection->tableExists('payroll_revisions')) {
            return null;
        }
        $row = $this->connection->fetchOne(
            $this->selectRevisions() . ' WHERE r.id = :id AND r.user_id = :user AND r.month = :month',
            ['id' => $id, 'user' => $userId, 'month' => $month],
        );

        return $row === null ? null : $this->record($row);
    }

    public function history(int $userId, string $month, string $operationKey): array
    {
        if (!$this->connection->tableExists('payroll_revisions')) {
            return [];
        }

        return array_map($this->record(...), $this->connection->fetchAll(
            $this->selectRevisions() . ' WHERE r.user_id = :user AND r.month = :month AND r.operation_key = :operation
                ORDER BY r.revision_no DESC',
            ['user' => $userId, 'month' => $month, 'operation' => $operationKey],
        ));
    }

    public function preview(int $userId, string $month, array $command, int $actor, string $secret): array
    {
        $command = $this->command($command);
        $this->assertContext($userId, $month, $actor, $secret, $command['intent']);
        $plan = $this->plan($userId, $month, $command, $this->now());

        return $plan + ['preview_token' => $plan['errors'] === [] ? $this->token($plan, $actor, $secret) : ''];
    }

    public function commit(int $userId, string $month, array $command, int $actor, string $secret, string $token, ?callable $authorize = null): array
    {
        $command = $this->command($command);
        $this->assertContext($userId, $month, $actor, $secret, $command['intent']);
        $requestHash = $this->hash([$userId, $month, $command]);

        return $this->cutovers->withAccountWriteLocks($userId, function () use ($userId, $month, $command, $actor, $secret, $token, $requestHash, $authorize): array {
            $old = $this->connection->fetchOne(
                'SELECT id, request_hash FROM payroll_revisions WHERE actor_user_id = :actor AND request_id = :request',
                ['actor' => $actor, 'request' => $command['request_id']],
            );
            if ($old !== null) {
                if (!hash_equals($old['request_hash'], $requestHash)) {
                    throw new InvalidArgumentException('Diese Anfragekennung gehört zu einer anderen Änderung. Bitte erneut prüfen.');
                }

                return $this->connection->transaction(function () use ($authorize, $old, $userId, $month): array {
                    $this->assertWriteAuthority($authorize);
                    return $this->revision((int) $old['id'], $userId, $month) ?? throw new RuntimeException('Die gespeicherte Lohnrevision ist nicht verfügbar.');
                });
            }

            $now = $this->now();
            $plan = $this->plan($userId, $month, $command, $now);
            if ($plan['errors'] !== []) {
                throw new InvalidArgumentException(implode(' ', $plan['errors']));
            }
            if ($command['intent'] !== 'draft' && ($token === '' || !hash_equals($this->token($plan, $actor, $secret), $token))) {
                throw new InvalidArgumentException('Die Vorschau ist nicht mehr aktuell. Bitte berechnen und prüfen Sie die Werte erneut.');
            }
            if ($command['intent'] === 'prepare' && $this->financial($plan['decision']) && !$command['eligibility_confirmed']) {
                throw new InvalidArgumentException('Bitte bestätigen Sie die Prüfung der Zulässigkeit und die Freigabe der gewählten Stunden.');
            }
            if (in_array($command['intent'], ['confirm', 'finalize', 'correct', 'manual'], true) && !$command['confirmed']
                || ($command['intent'] === 'discard' && $plan['previous_state'] === 'prepared' && !$command['confirmed'])) {
                throw new InvalidArgumentException('Bitte bestätigen Sie diesen Schritt ausdrücklich.');
            }

            return $this->connection->transaction(function () use ($authorize, $plan, $actor, $requestHash, $now): array {
                $this->assertWriteAuthority($authorize);
                return $this->persist($plan, $actor, $requestHash, $now);
            });
        });
    }

    private function assertWriteAuthority(?callable $authorize): void
    {
        if ($authorize !== null && !$authorize()) {
            throw new PayrollAccessDenied();
        }
    }

    private function plan(int $userId, string $month, array $command, DateTimeImmutable $now): array
    {
        $basis = $this->basis->month($userId, $month, $now);
        $heads = $this->revisions($userId, $month);
        $cutoverId = isset($basis['cutover_id']) ? (int) $basis['cutover_id'] : null;
        $head = $this->selectedHead($heads, $command, $cutoverId);
        $intent = $command['intent'];
        $previousState = $head['state'] ?? null;
        $decision = $command['decision'] ?? $head['decision'] ?? 'carry';
        $amount = $command['amount_minutes'] ?? $head['amount_minutes'] ?? 0;
        $effectiveDate = $command['effective_date'] ?? $head['effective_date'] ?? null;
        $reason = $command['reason'];
        $external = $command['external_reference'];
        $original = null;
        $closure = null;
        $errors = [];
        $today = $now->format('Y-m-d');
        $state = match ($intent) {
            'prepare' => 'prepared',
            'confirm', 'manual' => 'confirmed',
            'finalize' => 'finalized',
            'correct' => 'corrected',
            'discard' => 'void',
            default => 'draft',
        };
        $confirmPrepared = $intent === 'confirm' && $previousState === 'prepared';
        if ($confirmPrepared || in_array($intent, ['finalize', 'correct', 'discard'], true)) {
            $decision = $head['decision'];
            $amount = $head['amount_minutes'];
        }
        if (in_array($intent, ['prepare', 'confirm'], true) && $decision !== 'carry') {
            $effectiveDate ??= $basis['period_end'];
        }
        if ($intent === 'correct' && $decision === 'carry') {
            $effectiveDate = null;
        } elseif ($intent === 'manual' || $intent === 'correct') {
            $effectiveDate = $command['effective_date'] ?? $today;
        } elseif ($confirmPrepared || $intent === 'finalize' || $intent === 'discard') {
            $effectiveDate = $head['effective_date'];
        }
        if ($intent === 'discard' || $intent === 'finalize') {
            $external = $head['external_reference'];
        }
        if ($intent === 'finalize') {
            $reason = $reason === '' ? $head['reason'] : $reason;
            $original = $head;
            $closure = $this->closure($basis, $userId, $command['closure_id']);
        } elseif ($intent === 'correct') {
            $original = $head['state'] === 'finalized'
                ? $this->revision((int) $head['origin_revision_id'], $userId, $month)
                : $head;
            if ($original === null || $original['state'] !== 'confirmed') {
                throw new InvalidArgumentException('Der bestätigte Ursprungsvorgang wurde nicht gefunden.');
            }
        }

        $isManual = in_array($decision, self::MANUAL, true);
        if (($intent === 'manual') !== $isManual) {
            throw new InvalidArgumentException('Bitte verwenden Sie die passende Aktion für diese Zeitkontoentscheidung.');
        }

        $effectMonth = $effectiveDate === null ? $month : substr($effectiveDate, 0, 7);
        $effectBasis = $effectMonth === $month ? $basis : $this->basis->month($userId, $effectMonth, $now);
        if ($intent === 'manual') {
            $cutoverId = isset($effectBasis['cutover_id']) ? (int) $effectBasis['cutover_id'] : null;
        }
        $this->assertGeneration($head, $cutoverId, $intent);

        [$journalMinutes, $payrollMinutes, $journalType] = $this->movements($intent, $decision, $amount, $original);
        if ($intent === 'prepare' || $intent === 'confirm') {
            $errors = $this->settlementErrors($basis, $decision, $amount, $effectiveDate, $today);
            if ($decision !== 'carry' && $reason === '') {
                $errors[] = 'Bitte geben Sie einen Grund für die Entscheidung an.';
            }
        }
        if ($intent === 'confirm' && $this->financial($decision) && !$confirmPrepared) {
            $errors[] = 'Bitte bereiten Sie die finanzielle Position vor, bevor Sie die externe Lohnabrechnung bestätigen.';
        }
        if ($confirmPrepared && $this->financial($decision) && in_array('period_closed', array_column($basis['blockers'], 'code'), true)) {
            $errors[] = 'Gleichen Sie die vorbereitete Position mit der Lohnstelle ab. Lassen Sie eine bereits umgesetzte Position extern berichtigen und dokumentieren Sie den Abgleich bei der Rücknahme.';
        } elseif ($confirmPrepared && !hash_equals($head['source_hash'], (string) $basis['source_hash'])) {
            $errors[] = 'Die vorbereitete Berechnungsbasis hat sich geändert. Bitte bereiten Sie dieselbe Position erneut vor und prüfen Sie die externe Abrechnung.';
        }
        if ($intent === 'prepare' && $previousState === 'prepared'
            && [$decision, $amount, $effectiveDate] !== [$head['decision'], $head['amount_minutes'], $head['effective_date']]) {
            $errors[] = 'Die vorbereitete Position darf nicht ausgetauscht werden. Verwerfen Sie den vorbereiteten Vorgang ausdrücklich, bevor Sie eine andere Position anlegen.';
        }
        if (in_array($intent, ['confirm', 'correct'], true) && $this->financial($decision) && $external === '') {
            $errors[] = 'Bitte geben Sie eine nachvollziehbare Referenz zur externen Lohnabrechnung an.';
        }
        if ((in_array($intent, ['correct', 'manual'], true) || $intent === 'discard' && $previousState === 'prepared') && $reason === '') {
            $errors[] = 'Bitte geben Sie einen Grund an.';
        }
        if ($intent === 'manual' && $amount === 0) {
            $errors[] = 'Bitte geben Sie einen positiven Stundenbetrag ein.';
        }
        if ($intent === 'correct' && $original['journal_minutes'] !== 0
            && $original['effective_date'] !== null && $effectiveDate < $original['effective_date']) {
            $errors[] = 'Die Berichtigung muss am oder nach dem Wirksamkeitsdatum des Ursprungsvorgangs liegen.';
        }
        if ($journalMinutes !== 0 && !in_array($intent, ['draft', 'discard', 'finalize'], true)) {
            $errors = [...$errors, ...$this->effectiveDateErrors($userId, $cutoverId, $effectBasis, $effectiveDate, $today)];
        }
        if ($errors === [] && $this->financial($decision) && in_array($intent, ['prepare', 'confirm'], true)) {
            $carryBlocker = $this->basis->priorWorkEvidenceBlocker($basis);
            if ($carryBlocker !== null) {
                $basis['blockers'][] = $carryBlocker;
                $errors[] = $carryBlocker['message'];
            }
        }

        $writtenType = in_array($intent, ['confirm', 'correct', 'manual'], true) ? $journalType : null;
        $snapshotBasis = $intent === 'finalize' ? $head['basis'] : $basis;
        $reference = $head['reference'] ?? null;
        $balances = $intent === 'finalize' ? $this->storedBalances($head) : $this->balances($basis, $effectBasis, $journalMinutes, $month, $effectMonth);
        $resolvedCommand = array_replace($command, [
            'decision' => $decision, 'amount_minutes' => $amount, 'hours' => intdiv($amount, 60), 'minutes' => $amount % 60,
            'effective_date' => $effectiveDate, 'reason' => $reason, 'external_reference' => $external,
        ]);

        return [
            'user_id' => $userId, 'month' => $month, 'cutover_id' => $cutoverId,
            'state' => $state, 'previous_state' => $previousState, 'decision' => $decision,
            'amount_minutes' => $amount, 'hours' => intdiv($amount, 60), 'minutes' => $amount % 60,
            'journal_minutes' => $journalMinutes, 'payroll_minutes' => $payrollMinutes, 'journal_entry_type' => $writtenType,
            'effective_date' => $effectiveDate, 'reason' => $reason, 'external_reference' => $external,
            'operation_key' => $head['operation_key'] ?? null, 'revision_no' => 1 + ($head['revision_no'] ?? 0),
            'previous_revision_id' => $head['id'] ?? null, 'origin_revision_id' => $original['id'] ?? null,
            'original_journal_entry_id' => $original['journal_entry_id'] ?? null, 'reference' => $reference,
            'closure_id' => $closure['id'] ?? null, 'closure_hash' => $closure['snapshot_hash'] ?? null,
            'source_hash' => $intent === 'finalize' ? $head['source_hash'] : $basis['source_hash'],
            'effect_source_hash' => $intent === 'finalize' ? ($head['effect_source_hash'] ?? $head['source_hash']) : $effectBasis['source_hash'],
            'basis' => $snapshotBasis, 'command' => $resolvedCommand,
            'errors' => array_values(array_unique($errors)), 'is_manual' => $isManual,
        ] + $balances;
    }

    private function selectedHead(array $heads, array $command, ?int $cutoverId): ?array
    {
        $head = null;
        foreach ($heads as $candidate) {
            if ($candidate['id'] === $command['revision_id']) {
                $head = $candidate;
                break;
            }
        }
        if ($command['revision_id'] !== null && $head === null) {
            throw new InvalidArgumentException('Dieser Vorgang wurde inzwischen geändert oder gehört zu einer anderen Abrechnung. Bitte öffnen Sie die aktuelle Revision.');
        }
        $previousState = $head['state'] ?? null;
        $allowed = match ($command['intent']) {
            'draft' => [null, 'draft'],
            'prepare' => [null, 'draft', 'prepared'],
            'confirm' => [null, 'draft', 'prepared'],
            'finalize' => ['confirmed'],
            'correct' => ['confirmed', 'finalized'],
            'discard' => ['draft', 'prepared'],
            'manual' => [null],
        };
        if (!in_array($previousState, $allowed, true)) {
            throw new InvalidArgumentException('Diese Aktion ist für den aktuellen Stand des Vorgangs nicht verfügbar.');
        }
        if ($head === null && $command['intent'] !== 'manual') {
            foreach ($heads as $candidate) {
                if (in_array($candidate['state'], ['draft', 'prepared'], true)
                    && ($candidate['cutover_id'] === $cutoverId || ($candidate['state'] === 'draft' && $candidate['cutover_id'] === null))) {
                    throw new InvalidArgumentException('Für diesen Monat liegt bereits ein offener Vorgang vor. Bitte öffnen Sie ihn.');
                }
            }
        }

        return $head;
    }

    private function assertGeneration(?array $head, ?int $cutoverId, string $intent): void
    {
        if ($head === null || $head['cutover_id'] === $cutoverId
            || ($head['state'] === 'draft' && $head['cutover_id'] === null && in_array($intent, ['prepare', 'confirm', 'draft', 'discard'], true))) {
            return;
        }

        throw new InvalidArgumentException('Dieser Vorgang gehört zu einer früheren Zeitkonto-Generation und ist nur noch lesbar.');
    }

    private function settlementErrors(array $basis, string $decision, int $amount, ?string $date, string $today): array
    {
        $errors = [];
        foreach ($basis['blockers'] ?? [] as $blocker) {
            if ($decision === 'carry' && in_array($blocker['code'] ?? '', ['period_closed', 'work_time_rejected'], true)) {
                continue;
            }
            $errors[] = (string) $blocker['message'];
        }
        if (($basis['cutover_id'] ?? null) === null) {
            $errors[] = 'Das Zeitkonto ist noch nicht eingerichtet.';
        }
        if ($basis['period_end'] >= $today) {
            $errors[] = 'Eine Monatsentscheidung ist erst nach Ende des Kalendermonats möglich.';
        }
        if ($decision === 'carry') {
            return $amount === 0 ? $errors : [...$errors, 'Für Übertrag oder Belassen von Stunden geben Sie keinen Ausgleichsbetrag ein.'];
        }
        $monthly = $basis['monthly_balance_minutes'] ?? null;
        $cumulative = $basis['cumulative_balance_minutes'] ?? null;
        $limit = match ($decision) {
            'deduction' => $monthly < 0 && $cumulative < 0 ? min(abs($monthly), abs($cumulative)) : 0,
            'payout' => $monthly > 0 && $cumulative > 0 ? min($monthly, $cumulative) : 0,
            'waive' => $monthly < 0 ? abs($monthly) : 0,
        };
        if ($this->financial($decision) && $limit === 0) {
            $errors[] = 'Monatsdifferenz und kumulierter Zeitkontostand erlauben diese finanzielle Entscheidung nicht.';
        }
        if ($amount === 0 || $amount > $limit) {
            $errors[] = 'Bitte wählen Sie einen positiven Betrag innerhalb der verfügbaren monatlichen Restbasis.';
        }
        if ($date === null || $date < $basis['period_start'] || $date > $basis['period_end']) {
            $errors[] = 'Der Ausgleich muss innerhalb des ausgewählten Abrechnungsmonats wirksam werden.';
        }

        return $errors;
    }

    private function effectiveDateErrors(int $userId, ?int $cutoverId, array $basis, ?string $date, string $today): array
    {
        if ($cutoverId === null || $cutoverId !== ($basis['cutover_id'] ?? null)) {
            return ['Für dieses Wirksamkeitsdatum fehlt eine gültige aktive Zeitkonto-Generation.'];
        }
        if ($date === null || $date > $today || $date < (string) ($basis['cutover_date'] ?? '')) {
            return ['Wählen Sie ein Datum ab dem wirksamen Zeitkonto-Stichtag bis einschließlich heute.'];
        }
        try {
            $this->guard->assertAccountingPeriodOpen($userId, null, $date);
        } catch (InvalidArgumentException) {
            return ['Das Wirksamkeitsdatum ist festgeschrieben. Wählen Sie für eine Berichtigung einen zulässigen offenen Zeitraum.'];
        }

        return [];
    }

    private function closure(array $basis, int $userId, ?int $closureId): ?array
    {
        if ($closureId === null) {
            return null;
        }
        $closure = $this->connection->fetchOne(
            'SELECT id, snapshot_hash FROM accounting_closures WHERE id = :id AND status = "final" AND closure_type = "month"
             AND project_id IS NULL AND (user_id IS NULL OR user_id = :user)
             AND period_start = :date_from AND period_end = :date_to
             AND (source_type IS NULL OR source_type <> "employee_account_cutover")',
            ['id' => $closureId, 'user' => $userId, 'date_from' => $basis['period_start'], 'date_to' => $basis['period_end']],
        );
        if ($closure === null || preg_match('/\A[0-9a-f]{64}\z/D', (string) $closure['snapshot_hash']) !== 1) {
            throw new InvalidArgumentException('Der gewählte Abschluss ist kein festgeschriebener Monatsnachweis für diesen Mitarbeiter.');
        }

        return ['id' => (int) $closure['id'], 'snapshot_hash' => $closure['snapshot_hash']];
    }

    private function movements(string $intent, string $decision, int $amount, ?array $original): array
    {
        if ($intent === 'correct') {
            $reverse = -$original['journal_minutes'];
            return [$reverse, -$original['payroll_minutes'], $reverse === 0 ? null : 'reversal'];
        }
        if ($intent === 'finalize') {
            return [$original['journal_minutes'], $original['payroll_minutes'], null];
        }
        if ($intent === 'discard') {
            return [0, 0, null];
        }

        return match ($decision) {
            'deduction' => [$amount, -$amount, 'payroll_deduction'],
            'payout' => [-$amount, $amount, 'payroll_payout'],
            'waive' => [$amount, 0, 'payroll_waiver'],
            'manual_add' => [$amount, 0, 'manual_adjustment'],
            'manual_sub' => [-$amount, 0, 'manual_adjustment'],
            default => [0, 0, null],
        };
    }

    private function balances(array $basis, array $effectBasis, int $minutes, string $month, string $effectMonth): array
    {
        $monthly = $basis['monthly_balance_minutes'] ?? null;
        $cumulative = $basis['cumulative_balance_minutes'] ?? null;
        $effectiveMonthly = $effectBasis['monthly_balance_minutes'] ?? null;
        $effectiveCumulative = $effectBasis['cumulative_balance_minutes'] ?? null;
        $selectedEffect = $effectMonth === $month ? $minutes : 0;

        return [
            'month_before_minutes' => $monthly, 'month_after_minutes' => $monthly === null ? null : $monthly + $selectedEffect,
            'cumulative_before_minutes' => $cumulative, 'cumulative_after_minutes' => $cumulative === null ? null : $cumulative + ($effectMonth <= $month ? $minutes : 0),
            'effective_month' => $effectMonth,
            'effective_month_before_minutes' => $effectiveMonthly, 'effective_month_after_minutes' => $effectiveMonthly === null ? null : $effectiveMonthly + $minutes,
            'effective_cumulative_before_minutes' => $effectiveCumulative, 'effective_cumulative_after_minutes' => $effectiveCumulative === null ? null : $effectiveCumulative + $minutes,
        ];
    }

    private function storedBalances(array $revision): array
    {
        return array_intersect_key($revision, array_fill_keys([
            'month_before_minutes', 'month_after_minutes', 'cumulative_before_minutes', 'cumulative_after_minutes',
            'effective_month', 'effective_month_before_minutes', 'effective_month_after_minutes',
            'effective_cumulative_before_minutes', 'effective_cumulative_after_minutes',
        ], true));
    }

    private function persist(array $plan, int $actor, string $requestHash, DateTimeImmutable $now): array
    {
        $operation = $plan['operation_key'] ?? bin2hex(random_bytes(16));
        $snapshot = $this->json([
            'version' => 1, 'user_id' => $plan['user_id'], 'month' => $plan['month'], 'cutover_id' => $plan['cutover_id'],
            'operation_key' => $operation, 'revision_no' => $plan['revision_no'], 'previous_revision_id' => $plan['previous_revision_id'],
            'state' => $plan['state'], 'decision' => $plan['decision'],
            'basis' => $plan['basis'], 'effect_source_hash' => $plan['effect_source_hash'],
            'journal_minutes' => $plan['journal_minutes'], 'payroll_minutes' => $plan['payroll_minutes'],
            'effective_date' => $plan['effective_date'], 'reason' => $plan['reason'], 'external_reference' => $plan['external_reference'],
            'closure_id' => $plan['closure_id'], 'closure_hash' => $plan['closure_hash'],
            'actor_user_id' => $actor, 'origin_revision_id' => $plan['origin_revision_id'],
            'original_journal_entry_id' => $plan['original_journal_entry_id'],
            'eligibility_confirmed' => $plan['command']['eligibility_confirmed'], 'confirmed' => $plan['command']['confirmed'],
        ] + $this->storedBalances($plan));
        $fields = array_intersect_key($plan, array_fill_keys([
            'revision_no', 'previous_revision_id', 'origin_revision_id', 'user_id', 'cutover_id', 'month', 'state', 'decision', 'amount_minutes',
            'journal_minutes', 'payroll_minutes', 'journal_entry_type', 'effective_date', 'reason', 'external_reference',
            'closure_id', 'closure_hash', 'source_hash',
        ], true)) + [
            'operation_key' => $operation,
            'actor_user_id' => $actor,
            'request_id' => $plan['command']['request_id'],
            'request_hash' => $requestHash,
            'snapshot_json' => $snapshot,
            'snapshot_hash' => hash('sha256', $snapshot),
            'eligibility_confirmed' => $plan['command']['eligibility_confirmed'] ? 1 : 0,
            'confirmed' => $plan['command']['confirmed'] ? 1 : 0,
            'created_at' => $now->format('Y-m-d H:i:s'),
        ];
        $columns = array_keys($fields);
        $this->connection->execute(
            'INSERT INTO payroll_revisions (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')',
            $fields,
        );
        $id = $this->connection->lastInsertId();
        if ($plan['journal_entry_type'] !== null) {
            $this->journal->addTimeEntry(
                $plan['user_id'], $plan['effective_date'], $plan['journal_minutes'], $plan['journal_entry_type'],
                $plan['is_manual'] ? AccountJournalService::PAYROLL_MANUAL_SOURCE : AccountJournalService::PAYROLL_SOURCE,
                $id, $plan['reason'], $actor, $actor,
                $plan['journal_entry_type'] === 'reversal' ? $plan['original_journal_entry_id'] : null, $plan['cutover_id'],
            );
        }

        return $this->revision($id, $plan['user_id'], $plan['month']) ?? throw new RuntimeException('Die neue Lohnrevision konnte nicht gelesen werden.');
    }

    private function selectRevisions(): string
    {
        return 'SELECT r.*, COALESCE(own.id, CASE WHEN r.state = "finalized" THEN original.id END) AS journal_entry_id
                FROM payroll_revisions r
                LEFT JOIN time_account_entries own ON own.source_id = r.id AND own.entry_type = r.journal_entry_type
                    AND own.source_type IN ("payroll_revision", "payroll_manual_correction")
                LEFT JOIN time_account_entries original ON original.source_id = r.origin_revision_id AND original.source_type = "payroll_revision"
                    AND original.entry_type IN ("payroll_deduction", "payroll_payout", "payroll_waiver")';
    }

    private function record(array $row): array
    {
        if (!hash_equals($row['snapshot_hash'], hash('sha256', $row['snapshot_json']))) {
            throw new RuntimeException('Der gespeicherte Lohnnachweis konnte nicht verifiziert werden.');
        }
        $snapshot = json_decode($row['snapshot_json'], true, 64, JSON_THROW_ON_ERROR);
        foreach (['id', 'revision_no', 'user_id', 'cutover_id', 'amount_minutes', 'journal_minutes', 'payroll_minutes',
                  'previous_revision_id', 'origin_revision_id', 'journal_entry_id', 'closure_id', 'actor_user_id'] as $name) {
            $row[$name] = isset($row[$name]) ? (int) $row[$name] : null;
        }
        $row['reference'] = 'LV-' . str_replace('-', '', $row['month']) . '-' . strtoupper($row['operation_key']);
        $row['hours'] = intdiv($row['amount_minutes'], 60);
        $row['minutes'] = $row['amount_minutes'] % 60;
        $row['is_manual'] = in_array($row['decision'], self::MANUAL, true);
        $row['eligibility_confirmed'] = (bool) $row['eligibility_confirmed'];
        $row['confirmed'] = (bool) $row['confirmed'];
        unset($row['request_hash'], $row['snapshot_json']);

        return $row + $snapshot;
    }

    private function command(array $input): array
    {
        $intent = $input['intent'] ?? null;
        $decision = $input['decision'] ?? null;
        $request = strtolower($this->text($input['request_id'] ?? '', 80));
        if (!in_array($intent, self::INTENTS, true) || ($decision !== null && !in_array($decision, self::DECISIONS, true))
            || preg_match('/\A[a-z0-9][a-z0-9._:-]{7,79}\z/D', $request) !== 1) {
            throw new InvalidArgumentException('Bitte wählen Sie eine gültige Aktion und laden Sie die Lohnvorbereitung bei Bedarf neu.');
        }
        $hours = $this->wholeNumber($input['hours'] ?? null, intdiv(2147483647 - 59, 60));
        $minutes = $this->wholeNumber($input['minutes'] ?? null, 59);
        $date = $this->text($input['effective_date'] ?? '', 10);
        if ($date !== '' && !preg_match('/\A(20[0-9]{2}|2100)-([0-9]{2})-([0-9]{2})\z/D', $date, $parts)
            || ($date !== '' && !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
            throw new InvalidArgumentException('Bitte geben Sie ein gültiges Wirksamkeitsdatum ein.');
        }
        $positiveId = static fn (?int $value): ?int => $value === 0 ? null : $value;

        return [
            'intent' => $intent, 'decision' => $decision,
            'amount_minutes' => $hours === null && $minutes === null ? null : ($hours ?? 0) * 60 + ($minutes ?? 0),
            'effective_date' => $date === '' ? null : $date,
            'reason' => $this->text($input['reason'] ?? '', 2000),
            'external_reference' => $this->text($input['external_reference'] ?? '', 250),
            'eligibility_confirmed' => in_array($input['eligibility_confirmed'] ?? null, [true, 1, '1'], true),
            'confirmed' => in_array($input['confirmed'] ?? null, [true, 1, '1'], true),
            'revision_id' => $positiveId($this->wholeNumber($input['revision_id'] ?? null, 4294967295)),
            'closure_id' => $positiveId($this->wholeNumber($input['closure_id'] ?? null, 4294967295)),
            'request_id' => $request,
        ];
    }

    private function wholeNumber(mixed $value, int $max): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) && preg_match('/\A[0-9]{1,10}\z/D', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 0 || $value > $max) {
            throw new InvalidArgumentException('Bitte geben Sie ganze positive Stunden und Minuten von 0 bis 59 ein.');
        }

        return $value;
    }

    private function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || preg_match('//u', $value) !== 1 || mb_strlen(trim($value)) > $limit) {
            throw new InvalidArgumentException('Bitte prüfen Sie die Eingaben und die zulässige Textlänge.');
        }

        return trim($value);
    }

    private function assertContext(int $userId, string $month, int $actor, string $secret, string $intent): void
    {
        if ($userId <= 0 || $actor <= 0 || $secret === '' || preg_match('/\A(20[0-9]{2}|2100)-(0[1-9]|1[0-2])\z/D', $month) !== 1
            || !$this->connection->tableExists('payroll_revisions')) {
            throw new InvalidArgumentException('Die Lohnvorbereitung ist für diesen Mitarbeiter und Monat nicht verfügbar.');
        }
        $allowArchived = in_array($intent, ['correct', 'finalize', 'discard'], true);
        if (!$this->connection->fetchColumn(
            'SELECT 1 FROM users WHERE id = :id AND (:allow_archived = 1 OR COALESCE(is_deleted, 0) = 0)',
            ['id' => $userId, 'allow_archived' => $allowArchived ? 1 : 0],
        )) {
            throw new InvalidArgumentException('Der Mitarbeiter kann nur noch in vorhandenen Nachweisen eingesehen werden.');
        }
    }

    private function financial(string $decision): bool
    {
        return in_array($decision, self::FINANCIAL, true);
    }

    private function token(array $plan, int $actor, string $secret): string
    {
        $command = $plan['command'];
        unset($command['confirmed'], $command['eligibility_confirmed']);

        return hash_hmac('sha256', $this->json([
            1, $actor, $plan['user_id'], $plan['month'], $plan['cutover_id'], $plan['previous_revision_id'],
            $plan['source_hash'], $plan['effect_source_hash'], $plan['closure_hash'], $command,
        ]), $secret);
    }

    private function hash(array $value): string
    {
        return hash('sha256', $this->json($value));
    }

    private function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function now(): DateTimeImmutable
    {
        $zone = new DateTimeZone('Europe/Berlin');

        return ($this->now ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
    }
}
