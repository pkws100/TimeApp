<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Auth\AuthService;
use App\Domain\Auth\CsrfService;
use App\Domain\Payroll\PayrollBasisService;
use App\Domain\Payroll\PayrollAccessDenied;
use App\Domain\Payroll\PayrollWorkflowService;
use App\Http\Request;
use App\Http\Response;
use App\Presentation\Admin\AdminView;
use App\Presentation\Admin\PayrollRenderer;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

final class AdminPayrollController
{
    private const PERMISSIONS = [
        'draft' => ['payroll.prepare'],
        'prepare' => ['payroll.prepare'],
        'discard' => ['payroll.prepare'],
        'confirm' => ['payroll.confirm', 'time_accounts.manage'],
        'finalize' => ['payroll.confirm', 'accounting.finalize'],
        'manual' => ['payroll.correct', 'time_accounts.manage'],
        'correct' => ['payroll.correct', 'time_accounts.manage'],
    ];

    private const RESOLVE_PERMISSIONS = [
        'bookings' => ['timesheets.view'],
        'absence' => ['timesheets.view'],
        'work_time' => ['work_time_deviations.view', 'work_time_deviations.manage'],
        'pause' => ['work_time_deviations.manage'],
        'cutover' => ['time_accounts.view', 'time_accounts.manage'],
        'journal' => ['time_accounts.view'],
        'closure' => ['reports.accounting.export'],
    ];

    public function __construct(
        private AdminView $view,
        private PayrollBasisService $basis,
        private PayrollWorkflowService $workflow,
        private AuthService $auth,
        private CsrfService $csrf,
        private bool $enabled,
    ) {
    }

    public function index(Request $request): Response
    {
        if ($problem = $this->accessError()) {
            return $problem;
        }
        try {
            $month = $this->month($request);
            $employeeFilter = $this->positiveIdentifier($request->query('user_id'));
            $search = mb_substr($this->text($request->query('q')), 0, 100);
            $status = $this->text($request->query('status'));
            $employees = $this->basis->employees($month);
            $items = [];
            foreach ($employees as $employee) {
                $id = (int) $employee['user_id'];
                if ($employeeFilter !== null && $id !== $employeeFilter) {
                    continue;
                }
                $searchable = $employee['employee_name'] . ' ' . $employee['employee_number'];
                if ($search !== '' && mb_stripos($searchable, $search) === false) {
                    continue;
                }
                $revisions = $this->visibleRevisions($id, $month);
                if (!$this->enabled && $revisions === []) {
                    continue;
                }
                $items[] = [
                    'employee' => $employee,
                    'basis' => $this->enabled ? $this->basis->month($id, $month) : ($revisions[0]['basis'] ?? []),
                    'revisions' => $revisions,
                ];
            }

            return $this->page((new PayrollRenderer())->overview($month, $employees, $items, $employeeFilter, $search, $status, $this->enabled));
        } catch (InvalidArgumentException $exception) {
            return $this->problem($exception->getMessage(), 422);
        }
    }

    public function show(Request $request, array $params): Response
    {
        if ($problem = $this->accessError()) {
            return $problem;
        }
        try {
            $userId = $this->employeeId($params);
            $month = $this->month($request);
            $marker = $_SESSION['payroll_return'] ?? [];
            if (($marker['actor_id'] ?? null) === (int) ($this->auth->currentUser()['id'] ?? 0)
                && ($marker['url'] ?? null) === PayrollRenderer::detailUrl($userId, $month)) {
                unset($_SESSION['payroll_return']);
            }
            $notice = $_SESSION['payroll_notice'] ?? [];
            if (($notice['user_id'] ?? null) === $userId && ($notice['month'] ?? null) === $month) {
                unset($_SESSION['payroll_notice']);
            } else {
                $notice = [];
            }
            $selectedRevision = $this->positiveIdentifier($request->query('revision_id'));

            return $this->detail($userId, $month, notice: (string) ($notice['message'] ?? ''), selectedRevision: $selectedRevision);
        } catch (InvalidArgumentException $exception) {
            return $this->problem($exception->getMessage(), 422);
        }
    }

    public function preview(Request $request, array $params): Response
    {
        return $this->submit($request, $params, false);
    }

    public function transition(Request $request, array $params): Response
    {
        return $this->submit($request, $params, true);
    }

    public function resolve(Request $request, array $params): Response
    {
        if ($problem = $this->accessError(write: true)) {
            return $problem;
        }
        try {
            $userId = $this->employeeId($params);
            $month = $this->month($request);
            $basis = $this->basis->month($userId, $month);
            $kind = $this->text($request->query('kind'));
            $date = $this->text($request->query('date'));
            $firstDate = $basis['period_start'];
            if (in_array($kind, ['work_time', 'pause', 'journal'], true) && isset($basis['cutover_date'])) {
                $firstDate = min($firstDate, $basis['cutover_date']);
            }
            if ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                || $date < $firstDate || $date > $basis['period_end'])) {
                throw new InvalidArgumentException('Das gewählte Datum liegt außerhalb der prüfbaren Zeitkontoperiode.');
            }
            if (!isset(self::RESOLVE_PERMISSIONS[$kind]) || !$this->hasEach(self::RESOLVE_PERMISSIONS[$kind])) {
                return $this->problem('Für die Klärung wird die zuständige Stelle benötigt. Geben Sie ihr Mitarbeiter, Monat und betroffenen Tag weiter.', 403);
            }
            $bookingId = $this->positiveIdentifier($request->query('booking_id'));
            $knownBooking = false;
            foreach ($basis['blockers'] as $blocker) {
                if ($bookingId !== null && $bookingId === (int) ($blocker['timesheet_id'] ?? 0)
                    && $date === ($blocker['date'] ?? null)) {
                    $knownBooking = true;
                }
            }
            $scope = ['user_id' => $userId];
            $targetMonth = $date === '' ? $month : substr($date, 0, 7);
            [$path, $query, $anchor] = match ($kind) {
                'bookings', 'absence' => [
                    '/admin/bookings',
                    $scope + ['date_from' => $date ?: $basis['period_start'], 'date_to' => $date ?: $basis['period_end']]
                        + ($knownBooking ? ['booking_id' => $bookingId, 'modal' => 'edit'] : []),
                    '',
                ],
                'work_time' => ['/admin/work-time', $scope + ['work_month' => $targetMonth], ''],
                'pause' => ['/admin/work-time', $scope + ['pause_month' => $targetMonth], '#pausenlage'],
                'cutover', 'journal' => [
                    '/admin/time-accounts',
                    $scope + ['year' => (int) substr($targetMonth, 0, 4), 'month' => (int) substr($targetMonth, 5)],
                    $kind === 'cutover' ? '#time-account-cutover-form' : '',
                ],
                'closure' => ['/admin/accounting', $scope + ['type' => 'month', 'period' => $month], ''],
            };
            $_SESSION['payroll_return'] = [
                'actor_id' => (int) $this->auth->currentUser()['id'],
                'url' => PayrollRenderer::detailUrl($userId, $month),
                'target' => $path,
            ];

            return Response::redirect($path . '?' . http_build_query($query) . $anchor, 303)
                ->withHeaders(['Cache-Control' => 'no-store']);
        } catch (InvalidArgumentException $exception) {
            return $this->problem($exception->getMessage(), 422);
        }
    }

    private function submit(Request $request, array $params, bool $commit): Response
    {
        if ($problem = $this->accessError(write: true)) {
            return $problem;
        }
        try {
            $userId = $this->employeeId($params);
            $month = $this->month($request);
        } catch (InvalidArgumentException $exception) {
            return $this->problem($exception->getMessage(), 422);
        }
        $command = array_intersect_key($request->input(), array_fill_keys([
            'intent', 'decision', 'hours', 'minutes', 'revision_id', 'request_id', 'effective_date',
            'reason', 'external_reference', 'confirmed', 'eligibility_confirmed', 'closure_id',
        ], true));
        $intent = $this->text($command['intent'] ?? '');
        if (!$commit && $intent === 'treatment') {
            $intent = 'prepare';
            $command['intent'] = $intent;
        }
        if (in_array($intent, ['draft', 'prepare'], true) && ($command['decision'] ?? null) === 'carry') {
            $command['hours'] = $command['minutes'] = 0;
        }
        if (!$this->csrf->isValid($request->csrfToken())) {
            return $this->detail($userId, $month, $command, errors: ['Die Sitzung konnte nicht bestätigt werden. Melden Sie sich erneut an und prüfen Sie die Eingaben.'], status: 419);
        }
        if (!isset(self::PERMISSIONS[$intent]) || !$this->hasEach(self::PERMISSIONS[$intent])) {
            return $this->detail($userId, $month, $command, errors: ['Für diese Aktion fehlt die Berechtigung. Übergeben Sie sie an die zuständige Lohnstelle.'], status: 403);
        }
        $actor = (int) $this->auth->currentUser()['id'];
        $secret = $this->secret($actor);
        try {
            if (!$commit) {
                $quote = $this->workflow->preview($userId, $month, $command, $actor, $secret);
                return $this->detail($userId, $month, $command, $quote, status: empty($quote['errors']) ? 200 : 422);
            }
            $token = $intent === 'draft' ? '' : $this->text($request->input('preview_token'));
            $requiredPermissions = ['payroll.view', 'time_accounts.view', ...self::PERMISSIONS[$intent]];
            $result = $this->workflow->commit(
                $userId, $month, $command, $actor, $secret, $token,
                fn (): bool => $this->auth->lockPayrollAuthority($actor, $requiredPermissions),
            );
            $_SESSION['payroll_notice'] = [
                'user_id' => $userId,
                'month' => $month,
                'message' => match ($intent) {
                    'draft' => 'Entwurf gespeichert.',
                    'prepare' => in_array($result['decision'] ?? null, ['deduction', 'payout'], true)
                        ? 'Für die Lohnabrechnung vorbereitet.' : 'Entscheidung vorbereitet.',
                    'confirm' => 'Ausgleich bestätigt.',
                    'finalize' => 'Lohnnachweis festgeschrieben.',
                    'discard' => 'Vorgang zurückgenommen.',
                    'manual' => 'Zeitkontokorrektur gebucht.',
                    'correct' => 'Ausgleich berichtigt.',
                },
            ];
            $url = PayrollRenderer::detailUrl($userId, $month);
            if (in_array($intent, ['correct', 'finalize'], true) && isset($result['id'])) {
                $url .= '&revision_id=' . (int) $result['id'];
            }

            return Response::redirect($url, 303)->withHeaders(['Cache-Control' => 'no-store']);
        } catch (PayrollAccessDenied $exception) {
            return $this->problem($exception->getMessage(), 403);
        } catch (InvalidArgumentException $exception) {
            return $this->detail($userId, $month, $command, errors: [$exception->getMessage()], status: 422);
        } catch (RuntimeException $exception) {
            $message = $exception instanceof \PDOException
                ? 'Der Vorgang konnte gerade nicht gespeichert werden. Prüfen Sie den gespeicherten Stand und versuchen Sie es erneut.'
                : $exception->getMessage();

            return $this->detail($userId, $month, $command, errors: [$message], status: 409);
        }
    }

    private function detail(
        int $userId,
        string $month,
        array $command = [],
        ?array $preview = null,
        array $errors = [],
        string $notice = '',
        int $status = 200,
        ?int $selectedRevision = null,
    ): Response {
        try {
            $revisions = $this->visibleRevisions($userId, $month);
            if (!$this->enabled && $revisions === []) {
                return $this->problem('Für diesen Mitarbeiter und Monat ist kein Lohnnachweis verfügbar.', 404);
            }
            $revision = $selectedRevision === null ? null : $this->workflow->revision($selectedRevision, $userId, $month);
            if ($selectedRevision !== null && ($revision === null
                || (!$this->enabled && !$this->historicalRecord($revision)))) {
                return $this->problem('Der Lohnnachweis ist für diesen Mitarbeiter und Monat nicht verfügbar.', 404);
            }
            $basis = $this->enabled ? $this->basis->month($userId, $month) : ($revision['basis'] ?? $revisions[0]['basis'] ?? []);
            foreach ($preview['basis']['blockers'] ?? [] as $blocker) {
                if (!empty($blocker['in_carry'])) {
                    $basis['blockers'][] = $blocker;
                }
            }
            $next = null;
            if ($this->enabled) {
                $employees = array_column($this->basis->employees($month), 'user_id');
                $index = array_search($userId, array_map('intval', $employees), true);
                if ($index !== false && isset($employees[$index + 1])) {
                    $next = (int) $employees[$index + 1];
                }
            }

            return $this->page((new PayrollRenderer())->detail(
                $userId, $month, $basis, $revisions, $revision, $command, $preview, $errors, $notice,
                $this->csrf->token(), $this->capabilities(), $next, $this->enabled,
            ), $status);
        } catch (InvalidArgumentException) {
            return $this->problem('Für diesen Mitarbeiter und Monat sind keine Informationen verfügbar.', 404);
        }
    }

    private function visibleRevisions(int $userId, string $month): array
    {
        $records = $this->workflow->revisions($userId, $month);

        return $this->enabled ? $records : array_values(array_filter($records, $this->historicalRecord(...)));
    }

    private function historicalRecord(array $record): bool
    {
        return empty($record['is_manual']) && in_array($record['state'] ?? '', ['confirmed', 'finalized', 'corrected', 'reversed'], true);
    }

    private function capabilities(): array
    {
        $map = [];
        foreach (self::PERMISSIONS as $intent => $permissions) {
            $map[$intent] = $this->enabled && $this->hasEach($permissions);
        }
        foreach (self::RESOLVE_PERMISSIONS as $kind => $permissions) {
            $map['resolve_' . $kind] = $this->enabled && $this->hasEach($permissions);
        }
        $map['export'] = $this->auth->hasPermission('reports.accounting.export');

        return $map;
    }

    private function accessError(bool $write = false): ?Response
    {
        if (!$this->hasEach(['payroll.view', 'time_accounts.view'])) {
            return $this->problem('Wenden Sie sich für die Lohnvorbereitung an die zuständige Lohnstelle.', 403);
        }
        if (!$this->enabled && ($write || !$this->workflow->hasRecords())) {
            return $this->problem('Die Lohnvorbereitung ist deaktiviert.', 404);
        }

        return null;
    }

    private function hasEach(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (!$this->auth->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    private function month(Request $request): string
    {
        $month = $request->query('month');
        if ($month === null || $month === '') {
            return (new DateTimeImmutable('first day of previous month', new DateTimeZone('Europe/Berlin')))->format('Y-m');
        }
        if (!is_string($month) || !preg_match('/^(20\d{2}|2100)-(0[1-9]|1[0-2])$/D', $month)) {
            throw new InvalidArgumentException('Bitte wählen Sie einen gültigen Abrechnungsmonat.');
        }

        return $month;
    }

    private function employeeId(array $params): int
    {
        $id = $this->positiveIdentifier($params['id'] ?? null);
        if ($id === null) {
            throw new InvalidArgumentException('Bitte wählen Sie einen gültigen Mitarbeiter.');
        }

        return $id;
    }

    private function positiveIdentifier(mixed $value): ?int
    {
        $id = is_string($value) || is_int($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        return $id === false ? null : $id;
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function secret(int $actor): string
    {
        $secret = $_SESSION['payroll_preview_secret'] ?? [];
        if (($secret['actor_id'] ?? null) !== $actor || !is_string($secret['key'] ?? null)) {
            $secret = ['actor_id' => $actor, 'key' => bin2hex(random_bytes(32))];
            $_SESSION['payroll_preview_secret'] = $secret;
        }

        return $secret['key'];
    }

    private function problem(string $message, int $status): Response
    {
        return $this->page('<div data-payroll-page><h1>Lohnvorbereitung</h1><p class="notice error" role="alert" data-payroll-focus tabindex="-1">'
            . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p></div>', $status);
    }

    private function page(string $markup, int $status = 200): Response
    {
        return Response::html($this->view->render(
            'Lohnvorbereitung', $markup,
            '<link rel="stylesheet" href="/assets/css/admin-payroll.css"><script src="/assets/js/admin-payroll.js"></script>',
        ), $status, ['Cache-Control' => 'no-store, private']);
    }
}
