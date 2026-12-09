<?php

declare(strict_types=1);

namespace App\Presentation\Admin;

use App\Domain\Exports\PayrollDocumentExportService;
use DateTimeImmutable;
use DateTimeZone;

final class PayrollRenderer
{
    private const BASE = '/admin/accounting/payroll';
    private const STATUSES = [
        'review' => 'Zu prüfen',
        'blocked' => 'Klärung nötig',
        'ready' => 'Bereit',
        'draft' => 'Entwurf',
        'prepared' => 'Zur Lohnabrechnung vorbereitet',
        'confirmed' => 'Ausgleich bestätigt',
        'finalized' => 'Festgeschrieben',
        'corrected' => 'Korrigiert',
        'reversed' => 'Korrigiert',
        'void' => 'Zurückgenommen',
        'open' => 'Laufender Monat · Vorschau',
    ];

    private const DECISIONS = [
        'carry' => 'Auf Zeitkonto übertragen',
        'deduction' => 'Minusstunden in der Lohnabrechnung abziehen',
        'waive' => 'Minusstunden bei voller Vergütung ausgleichen',
        'payout' => 'Genehmigte Stunden auszahlen',
        'manual_add' => 'Stunden hinzufügen',
        'manual_sub' => 'Stunden abziehen',
    ];

    private const BLOCKER_ACTIONS = [
        'cutover_missing' => ['cutover', 'Zeitkonto einrichten'],
        'cutover_not_active' => ['cutover', 'Kontostichtag prüfen'],
        'booking_missing' => ['bookings', 'Tagesbuchungen öffnen'],
        'booking_open' => ['bookings', 'Offene Buchung prüfen'],
        'booking_overlap' => ['bookings', 'Überschneidungen prüfen'],
        'absence_invalid' => ['absence', 'Abwesenheit prüfen'],
        'absence_conflict' => ['absence', 'Abwesenheit prüfen'],
        'pause_unresolved' => ['pause', 'Pausenlage prüfen'],
        'work_time_unresolved' => ['work_time', 'Zeitabweichungen prüfen'],
        'work_time_rejected' => ['work_time', 'Abgelehnte Außenzeit prüfen'],
        'journal_ambiguous' => ['journal', 'Zeitkonto prüfen'],
        'basis_mismatch' => ['journal', 'Zeitkontobasis prüfen'],
        'prior_balance_unresolved' => ['journal', 'Vortrag prüfen'],
        'period_closed' => ['closure', 'Festschreibung ansehen'],
    ];

    public static function detailUrl(int $id, string $month): string
    {
        return self::BASE . '/users/' . $id . '?month=' . rawurlencode($month);
    }

    public function overview(
        string $month,
        array $employees,
        array $items,
        ?int $employeeFilter,
        string $search,
        string $status,
        bool $enabled,
    ): string {
        $options = '<option value="">Alle Mitarbeiter</option>';
        foreach ($employees as $employee) {
            $id = (int) $employee['user_id'];
            $options .= '<option value="' . $id . '"' . ($id === $employeeFilter ? ' selected' : '') . '>'
                . $this->e($employee['employee_name']) . '</option>';
        }
        $statusOptions = '<option value="">Alle Status</option>';
        foreach (array_diff_key(self::STATUSES, array_flip(['reversed', 'void'])) as $key => $label) {
            $statusOptions .= '<option value="' . $key . '"' . ($status === $key ? ' selected' : '') . '>' . $this->e($label) . '</option>';
        }
        $cards = '';
        $counts = ['offen' => 0, 'Klärung nötig' => 0, 'vorbereitet' => 0, 'erledigt' => 0];
        foreach ($items as $item) {
            $basis = $item['basis'];
            $revisions = $item['revisions'];
            $state = $this->status($basis, $revisions);
            $counts[match ($state) {
                'blocked' => 'Klärung nötig',
                'prepared' => 'vorbereitet',
                'confirmed', 'corrected', 'finalized' => 'erledigt',
                default => 'offen',
            }]++;
            if ($status === '' || $status === $state) {
                $cards .= $this->employeeCard($month, $item['employee'], $basis, $revisions, $state);
            }
        }
        $summary = '';
        foreach ($counts as $label => $count) {
            $summary .= '<li><strong>' . $count . '</strong> ' . $this->e($label) . '</li>';
        }
        $cards = $cards !== '' ? $cards : '<p>Für diese Auswahl sind keine Mitarbeiterabrechnungen vorhanden.</p>';
        $previewNotice = !$enabled ? '<p class="notice">Gespeicherte Lohnnachweise stehen zur Einsicht bereit.</p>'
            : ($this->monthOpen($month) ? '<p class="notice warn">Dieser Monat ist noch offen. Die Zeitwerte sind eine Vorschau bis zum Standdatum.</p>' : '');

        return <<<HTML
<div class="payroll-page stack" data-payroll-page>
    <header class="page-header">
        <div><h1>Lohnvorbereitung</h1><p>Monatswerte prüfen und Zeitkontoausgleich vorbereiten.</p></div>
        <a class="button button-secondary" href="/admin/accounting">Zur Abrechnung</a>
    </header>
    {$previewNotice}
    <section class="card stack" aria-label="Monat und Mitarbeiter filtern">
        <form method="get" action="/admin/accounting/payroll" class="form-grid">
            <label><span>Monat</span><input type="month" name="month" value="{$this->e($month)}" required></label>
            <label><span>Mitarbeiter</span><select name="user_id">{$options}</select></label>
            <label><span>Name oder Personalnummer</span><input type="search" name="q" value="{$this->e($search)}" maxlength="100"></label>
            <label><span>Status</span><select name="status">{$statusOptions}</select></label>
            <div class="toolbar-actions full-span"><button class="button" type="submit">Monat anzeigen</button></div>
        </form>
        <ul class="payroll-summary" aria-label="Anzahl der Vorgänge">{$summary}</ul>
    </section>
    <div class="payroll-cards">{$cards}</div>
</div>
HTML;
    }

    public function detail(
        int $userId,
        string $month,
        array $basis,
        array $revisions,
        ?array $revision,
        array $command,
        ?array $preview,
        array $errors,
        string $notice,
        string $csrf,
        array $capabilities,
        ?int $next,
        bool $enabled,
    ): string {
        $name = $this->e($basis['employee_name'] ?? 'Mitarbeiter');
        $number = $this->e($basis['employee_number'] ?? '');
        $overview = $this->e(self::BASE . '?month=' . $month . '#payroll-user-' . $userId);
        $nextLink = $next === null ? '' : '<a class="button button-secondary" href="'
            . $this->e(self::detailUrl($next, $month)) . '">Nächsten Mitarbeiter prüfen</a>';
        $payrollRecords = array_values(array_filter($revisions, static fn (array $record): bool => empty($record['is_manual'])));
        $status = $this->badge($this->status($basis, $payrollRecords), $this->latest($payrollRecords, ['prepared']));
        $monthLabel = $this->monthLabel($month);
        $stand = $this->date($basis['as_of_date'] ?? null);
        $messages = $this->messages($errors, $notice);
        $timeValues = $this->timeValues($basis);
        $blocks = $this->blockers($userId, $month, $basis, $payrollRecords, $capabilities);
        $journal = $this->journal($userId, $month, $basis['journal_entries'] ?? [], !empty($capabilities['manual']));
        $absence = $this->absences($basis, true);
        $evidence = $this->evidence($userId, $month, $basis, $payrollRecords, $revision, $capabilities, $enabled);
        $actionable = array_values(array_filter($payrollRecords, static fn (array $record): bool =>
            ($record['cutover_id'] ?? null) === ($basis['cutover_id'] ?? null)
            || ($record['state'] === 'draft' && $record['cutover_id'] === null)));
        $draft = $this->latest($actionable, ['draft']);
        $prepared = $this->latest($actionable, ['prepared']);
        $open = $this->monthOpen($month);
        $stepTwo = $this->stepTwo($userId, $month, $basis, $draft, $prepared, $command, $csrf, $capabilities, $enabled && !$open);
        $stepThree = $preview === null
            ? '<section class="card stack"><h2>3. Prüfen und übernehmen</h2><p>Die Vorschau zeigt hier die Zeitkontobewegung und gegebenenfalls die Lohnposition.</p></section>'
            : $this->stepThree($userId, $month, $preview, $csrf);
        if ($enabled) {
            $stepThree .= $this->operationForms($userId, $month, $basis, $actionable, $command, $csrf, $capabilities, $open);
        }
        $automatic = $enabled ? $this->windowNotice($basis) : '';

        return <<<HTML
<div class="payroll-page stack" data-payroll-page>
    <header class="page-header">
        <div><p class="eyebrow">Lohnvorbereitung · {$monthLabel}</p><h1>{$name}</h1><p>Personalnummer {$number} · Stand {$stand} {$status}</p></div>
        <nav class="toolbar-actions" aria-label="Mitarbeiterabrechnung wechseln">
            <a class="button button-secondary" href="{$overview}">Zurück zur Monatsübersicht</a>
            {$nextLink}
        </nav>
    </header>
    {$messages}
    <section class="card stack" id="payroll-times" aria-labelledby="payroll-times-heading">
        <h2 id="payroll-times-heading">1. Zeiten prüfen</h2>
        {$timeValues}
        {$automatic}
        {$absence}
        {$journal}
        {$blocks}
    </section>
    {$stepTwo}
    {$stepThree}
    {$evidence}
</div>
HTML;
    }

    private function employeeCard(string $month, array $employee, array $basis, array $revisions, string $state): string
    {
        $id = (int) $employee['user_id'];
        $name = $this->e($employee['employee_name']);
        $number = $this->e($employee['employee_number']);
        $badge = $this->badge($state, $this->latest($revisions, ['prepared']));
        $settled = $this->latest(array_filter($revisions, static fn (array $record): bool => empty($record['is_manual'])), ['confirmed', 'finalized', 'corrected', 'reversed']);
        $before = $this->time($settled['month_before_minutes'] ?? $basis['monthly_balance_minutes'] ?? null, true);
        $after = $this->time($basis['monthly_balance_minutes'] ?? $settled['month_after_minutes'] ?? null, true);
        $target = $this->time($basis['effective_minutes'] ?? null);
        $actual = $this->time($basis['actual_minutes'] ?? null);
        $accounted = $this->time($basis['accounted_minutes'] ?? null);
        $balance = $this->time($basis['cumulative_balance_minutes'] ?? null, true);
        $prior = $this->time($basis['prior_balance_minutes'] ?? null, true);
        $details = $this->absences($basis);
        $url = $this->e(self::detailUrl($id, $month));
        $label = match ($state) {
            'confirmed', 'finalized', 'corrected' => 'Nachweis ansehen',
            'draft', 'prepared' => 'Ausgleich bearbeiten',
            default => 'Abrechnung prüfen',
        };

        return <<<HTML
<article class="card stack" id="payroll-user-{$id}" aria-labelledby="payroll-name-{$id}">
    <div><h2 id="payroll-name-{$id}">{$name}</h2><p class="muted">Personalnummer {$number}</p>{$badge}</div>
    <dl class="payroll-values">
        <dt>Monat vor Ausgleich</dt><dd>{$before}</dd>
        <dt>Monatssaldo</dt><dd><strong>{$after}</strong></dd>
        <dt>Zeitkonto gesamt</dt><dd>{$balance}</dd>
        <dt>Vortrag vom Vormonat</dt><dd>{$prior}</dd>
        <dt>Effektives Soll</dt><dd>{$target}</dd>
        <dt>Nettoarbeit</dt><dd>{$actual}</dd>
        <dt>Angerechnete Gesamtzeit</dt><dd>{$accounted}</dd>
    </dl>
    {$details}
    <a class="button button-secondary" href="{$url}" aria-label="{$label}: {$name}">{$label}</a>
</article>
HTML;
    }

    private function timeValues(array $basis): string
    {
        $formula = $this->time($basis['actual_minutes'] ?? null) . ' Arbeit + '
            . $this->time($basis['credited_minutes'] ?? null) . ' Abwesenheitsgutschrift − '
            . $this->time($basis['effective_minutes'] ?? null) . ' effektives Soll = '
            . $this->time($basis['raw_delta_minutes'] ?? null, true) . ' Rohdifferenz';
        $values = [
            'Vertragliches Soll' => $this->time($basis['contract_minutes'] ?? null),
            'Reduktion durch Feiertage' => $this->time($basis['holiday_minutes'] ?? null),
            'Reduktion durch Betriebsschließungen' => $this->time($basis['closure_minutes'] ?? null),
            'Effektives Soll' => $this->time($basis['effective_minutes'] ?? null),
            'Tatsächliche Nettoarbeit' => $this->time($basis['actual_minutes'] ?? null),
            'Gutschrift bezahlter Abwesenheiten' => $this->time($basis['credited_minutes'] ?? null),
            'Angerechnete Gesamtzeit' => $this->time($basis['accounted_minutes'] ?? null),
            'Rohdifferenz' => $this->time($basis['raw_delta_minutes'] ?? null, true),
            'Bisher gebuchte Zeitkontobewegungen' => $this->time($basis['journal_minutes'] ?? null, true),
            'Monatssaldo vor neuer Entscheidung' => $this->time($basis['monthly_balance_minutes'] ?? null, true),
            'Vortrag vom Vormonat' => $this->time($basis['prior_balance_minutes'] ?? null, true),
            'Zeitkontostand gesamt' => $this->time($basis['cumulative_balance_minutes'] ?? null, true),
        ];

        return '<p class="notice">' . $this->e($formula) . '</p>' . $this->values($values);
    }

    private function absences(array $basis, bool $includeDays = false): string
    {
        $categories = $basis['absence_categories'] ?? [];
        $labels = [
            'paid_sick' => 'Bezahlte Krankheit', 'paid_vacation' => 'Bezahlter Urlaub',
            'paid_other' => 'Sonstige bezahlte Abwesenheit', 'unpaid' => 'Unbezahlte Abwesenheit',
        ];
        $values = [];
        foreach ($labels as $key => $label) {
            $category = $categories[$key] ?? [];
            $count = (int) ($category['days'] ?? 0);
            $values[$label] = $count . ($count === 1 ? ' Tag' : ' Tage') . ' · ' . $this->time($category['minutes'] ?? 0) . ' Gutschrift';
        }
        $dates = '';
        foreach ($includeDays ? ($basis['absence_days'] ?? []) : [] as $day) {
            $dates .= '<li>' . $this->e($this->date($day['date'] ?? null)) . ' · '
                . $this->e($labels[$day['category'] ?? ''] ?? 'Abwesenheitsart klären') . ' · '
                . $this->e(!empty($day['counted']) ? $this->time($day['credited_minutes'] ?? 0) . ' Gutschrift' : 'Nicht angerechnet') . '</li>';
        }

        return '<details><summary>Abwesenheiten und Gutschriften</summary>' . $this->values($values)
            . ($dates === '' ? '' : '<ul class="list">' . $dates . '</ul>') . '</details>';
    }

    private function journal(int $userId, string $month, array $entries, bool $canCorrect): string
    {
        $items = '';
        $url = $this->e('/admin/time-accounts/users/' . $userId . '/entries?view=html&year=' . substr($month, 0, 4));
        foreach ($entries as $entry) {
            $label = $entry['entry_label'] ?? match ($entry['entry_type'] ?? '') {
                'payroll_deduction' => 'Bestätigter Lohnabzug',
                'payroll_payout', 'payout' => 'Auszahlung',
                'payroll_waiver' => 'Ausgleich bei voller Vergütung',
                'time_off_compensation' => 'Freizeitausgleich',
                'manual_adjustment' => 'Zeitkontokorrektur',
                'opening_balance' => 'Übernommener Kontostand',
                'reversal' => 'Gegenbuchung',
                default => 'Zeitkontobewegung',
            };
            $actor = trim(($entry['creator_first_name'] ?? '') . ' ' . ($entry['creator_last_name'] ?? ''));
            $source = '';
            if (($entry['source_type'] ?? '') === 'payroll_revision' && (int) ($entry['source_id'] ?? 0) > 0) {
                $against = self::detailUrl($userId, $entry['payroll_month'] ?? $month) . '&revision_id=' . (int) $entry['source_id'] . '#lohnnachweis';
                $source = ' <a href="' . $this->e($against) . '">Lohnnachweis ansehen</a>';
            } elseif ($canCorrect && !empty($entry['is_open']) && ($entry['entry_type'] ?? '') === 'manual_adjustment') {
                $source = ' <a href="' . $url . '">Gegenbuchung im Journal prüfen</a>';
            }
            $items .= '<li><strong>' . $this->e($label . ' · ' . $this->time($entry['minutes'] ?? null, true))
                . '</strong> · ' . $this->e($this->date($entry['effective_date'] ?? null))
                . ($actor === '' ? '' : ' · ' . $this->e($actor)) . ' ' . $this->e($entry['description'] ?? '') . $source . '</li>';
        }

        return '<details><summary>Bisherige Zeitkontobewegungen</summary>'
            . ($items === '' ? '<p>Für diesen Monat sind keine Journalbewegungen vorhanden.</p>' : '<ul class="list">' . $items . '</ul>')
            . '<p><a href="' . $url . '">Vollständiges Zeitkonto-Journal ansehen</a></p></details>';
    }

    private function blockers(int $userId, string $month, array $basis, array $revisions, array $capabilities): string
    {
        $blockers = $basis['blockers'] ?? [];
        if ($blockers === []) {
            return '';
        }
        $items = '';
        foreach ($blockers as $blocker) {
            $code = $blocker['code'] ?? '';
            $date = $blocker['date'] ?? '';
            $description = $code === 'cutover_missing' ? 'Zeitkonto noch nicht eingerichtet.' : ($blocker['message'] ?? 'Der Vorgang benötigt Klärung.');
            $action = '';
            if (isset(self::BLOCKER_ACTIONS[$code])) {
                [$kind, $label] = self::BLOCKER_ACTIONS[$code];
                $parameters = ['month' => $month, 'kind' => $kind, 'date' => $kind === 'cutover' ? '' : $date, 'booking_id' => $blocker['timesheet_id'] ?? null];
                $url = self::BASE . '/users/' . $userId . '/resolve?' . http_build_query($parameters);
                $action = !empty($capabilities['resolve_' . $kind])
                    ? ' <a href="' . $this->e($url) . '" data-payroll-resolve>' . $this->e($label) . '</a>'
                    : ' <span>Bitte an die zuständige Stelle weitergeben.</span>';
            }
            if ($code === 'period_closed' && !empty($capabilities['export'])) {
                foreach ($basis['closures'] ?? [] as $closure) {
                    $action .= ' <a href="/admin/accounting/closures/' . (int) $closure['id'] . '/download?format=pdf">Zeitnachweis '
                        . $this->e($closure['number'] ?? '') . ' öffnen</a>';
                }
                if ($this->latest($revisions, ['confirmed', 'finalized', 'corrected']) === null) {
                    $action .= ' <span>Historische Lohnbasis nicht verfügbar.</span>';
                }
            }
            $items .= '<li>' . ($date !== '' ? '<strong>' . $this->e($this->date($date)) . '</strong> · ' : '')
                . $this->e($description) . $action . '</li>';
        }

        return '<section class="notice warn" aria-label="Klärungsbedarf"><h3>Klärung nötig</h3><ul class="list">' . $items . '</ul></section>';
    }

    private function windowNotice(array $basis): string
    {
        $windows = $basis['work_time'] ?? null;
        if (!is_array($windows) || $windows === [] || (isset($windows['enabled']) && !$windows['enabled'])) {
            return '';
        }
        $accountable = $this->time($windows['accountable_work_minutes'] ?? null);

        return '<details><summary>Kernarbeitszeit und Pausen</summary><p>Kernzeitvorschau der anrechenbaren Arbeit: '
            . $this->e($accountable) . '. Das Zeitkonto verwendet die oben ausgewiesene Nettoarbeit und die belegten Zeitgutschriften.</p></details>';
    }

    private function stepTwo(
        int $userId, string $month, array $basis, ?array $draft, ?array $prepared,
        array $posted, string $csrf, array $capabilities, bool $actionable,
    ): string {
        $section = '<section class="card stack" aria-labelledby="payroll-treatment-heading"><h2 id="payroll-treatment-heading">2. Stunden behandeln</h2>';
        if (!$actionable) {
            return $section . '<p>Für diesen Monat steht die Ansicht zur Prüfung bereit.</p></section>';
        }
        if ($prepared !== null) {
            return $section . '<p>Für diesen Monat ist ein Vorgang vorbereitet. Sie finden ihn unter „Prüfen und übernehmen“.</p></section>';
        }
        if (empty($capabilities['prepare'])) {
            return $section . '<p>Für die weitere Bearbeitung ist die zuständige Lohnstelle erforderlich.</p></section>';
        }
        $postedIntent = $this->text($posted['intent'] ?? null);
        $input = [];
        if (in_array($postedIntent, ['treatment', 'draft', 'prepare'], true)
            || ($postedIntent === 'confirm' && (int) ($posted['revision_id'] ?? 0) === 0)) {
            $input = $posted;
        }
        $command = $input + ($draft ?? []);
        $balance = $basis['monthly_balance_minutes'] ?? null;
        $decision = $this->text($command['decision'] ?? 'carry');
        $choices = ['carry' => $balance > 0 ? 'Stunden auf Zeitkonto belassen' : self::DECISIONS['carry']];
        if ($balance < 0 || in_array($decision, ['deduction', 'waive'], true)) {
            $choices['deduction'] = self::DECISIONS['deduction'];
            $choices['waive'] = self::DECISIONS['waive'];
        }
        if ($balance > 0 || $decision === 'payout') {
            $choices['payout'] = self::DECISIONS['payout'];
        }
        $revisionId = $command['id'] ?? $command['revision_id'] ?? 0;
        $requestId = $this->requestId($input);
        $effective = $command['effective_date'] ?? $basis['period_end'] ?? '';
        $reason = $this->e($command['reason'] ?? '');
        $previewAction = $this->e($this->action($userId, $month, 'preview'));
        $draftAction = $this->e($this->action($userId, $month, 'transition'));
        $options = $this->decisionInputs($choices, $decision);
        $amount = $this->amountFields($command);
        $hidden = $this->hidden(['csrf_token' => $csrf, 'revision_id' => $revisionId, 'request_id' => $requestId]);
        $saveDraft = empty($capabilities['draft']) ? '' : '<button type="submit" class="button button-secondary" name="intent" value="draft" formaction="' . $draftAction . '">Als Entwurf speichern</button>';
        $draftNotice = $draft === null ? '' : '<p class="notice">Der gespeicherte Entwurf wurde geladen.</p>';
        $explanation = 'Der Übertrag belässt den Monatsrest auf dem Zeitkonto. Freizeitausgleich läuft separat über die bestehenden Abwesenheits- und Zeitkontoverfahren.';

        return $section . <<<HTML
{$draftNotice}
<form method="post" action="{$previewAction}" class="stack" data-payroll-submit data-payroll-editor data-payroll-intent="treatment">
    {$hidden}
    <fieldset class="payroll-fields"><legend>Umgang mit dem Monatssaldo</legend>{$options}</fieldset>
    <p class="muted">{$explanation}</p>
    <div class="form-grid">
        {$amount}
        <label><span>Wirksamkeitsdatum</span><input type="date" name="effective_date" value="{$this->e($effective)}"></label>
        <label class="full-span"><span>Begründung</span><textarea name="reason" rows="2" maxlength="2000">{$reason}</textarea></label>
    </div>
    <div class="toolbar-actions">
        <button type="submit" class="button" name="intent" value="treatment">Ausgleich prüfen</button>
        {$saveDraft}
    </div>
</form></section>
HTML;
    }

    private function stepThree(int $userId, string $month, ?array $preview, string $csrf): string
    {
        if ($preview === null) {
            return '';
        }
        $command = $preview['command'] ?? [];
        $intent = $this->text($command['intent'] ?? '');
        $decision = $this->text($command['decision'] ?? '');
        $payroll = (int) ($preview['payroll_minutes'] ?? 0);
        $carryCorrection = $intent === 'correct' && $decision === 'carry';
        $token = $preview['preview_token'] ?? '';
        $label = self::DECISIONS[$decision] ?? 'Geprüfter Vorgang';
        $data = [
            'Monatssaldo vorher' => $this->time($preview['month_before_minutes'] ?? null, true),
            'Bewegung im Zeitkonto' => $this->time($preview['journal_minutes'] ?? 0, true),
            'Verbleibender Monatssaldo' => $this->time($preview['month_after_minutes'] ?? null, true),
            'Zeitkontostand vorher' => $this->time($preview['cumulative_before_minutes'] ?? null, true),
            'Zeitkontostand danach' => $this->time($preview['cumulative_after_minutes'] ?? null, true),
            'Lohnposition (Stunden)' => $this->time($payroll, true),
            'Wirksamkeitsdatum' => $this->date($preview['effective_date'] ?? null),
        ];
        if (!empty($preview['effective_month']) && $preview['effective_month'] !== $month) {
            $effectiveMonth = $this->monthLabel($preview['effective_month']);
            $data['Monatssaldo ' . $effectiveMonth . ' vorher'] = $this->time($preview['effective_month_before_minutes'] ?? null, true);
            $data['Monatssaldo ' . $effectiveMonth . ' danach'] = $this->time($preview['effective_month_after_minutes'] ?? null, true);
            $data['Zeitkontostand ' . $effectiveMonth . ' vorher'] = $this->time($preview['effective_cumulative_before_minutes'] ?? null, true);
            $data['Zeitkontostand ' . $effectiveMonth . ' danach'] = $this->time($preview['effective_cumulative_after_minutes'] ?? null, true);
        }
        $values = $this->values($data);
        $reason = $this->e($command['reason'] ?? '');
        $reference = $this->text($command['external_reference'] ?? '');
        $referenceMarkup = $reference === '' ? '' : '<p>Externe Referenz: ' . $this->e($reference) . '</p>';
        $errors = $this->messages($preview['errors'] ?? [], '');
        $form = '';
        if (is_string($token) && $token !== '' && empty($preview['errors'])) {
            $fields = array_intersect_key($command, array_fill_keys([
                'intent', 'decision', 'hours', 'minutes', 'request_id', 'revision_id', 'effective_date',
                'reason', 'external_reference', 'closure_id',
            ], true));
            $hidden = $this->hidden($fields + ['csrf_token' => $csrf, 'preview_token' => $token]);
            $approval = match ($intent) {
                'prepare' => $payroll === 0 ? '' : $this->approval('eligibility_confirmed', 'Ich habe Zulässigkeit und genehmigte Stunden für diese Lohnposition geprüft.'),
                'confirm' => $this->approval('confirmed', $payroll === 0
                    ? 'Ich bestätige diese Behandlung der Stunden und die angezeigte Zeitkontowirkung.'
                    : 'Ich habe die arbeitsvertraglichen, tariflichen und gesetzlichen Voraussetzungen geprüft und den Ausgleich in der externen Lohnabrechnung bestätigt.'),
                'correct' => $this->approval('confirmed', $payroll === 0
                    ? ($carryCorrection ? 'Ich bestätige die Berichtigung der dokumentierten Stundenbehandlung.' : 'Ich bestätige die angezeigte Gegenbuchung.')
                    : 'Ich bestätige die externe Lohnkorrektur und die angezeigte Gegenbuchung.'),
                'manual' => $this->approval('confirmed', 'Ich bestätige die angezeigte Korrekturbuchung.'),
                'finalize' => $this->approval('confirmed', 'Ich bestätige die Festschreibung dieses Lohnnachweises.'),
                'discard' => $this->approval('confirmed', 'Ich bestätige die Rücknahme dieses Vorgangs.'),
                default => '',
            };
            $submitLabel = match ($intent) {
                'prepare' => $payroll === 0 ? 'Entscheidung vorbereiten' : 'Für Lohnabrechnung vorbereiten',
                'confirm' => $payroll === 0 ? 'Ausgleich bestätigen' : 'Lohnausgleich bestätigen',
                'correct' => $carryCorrection ? 'Stundenbehandlung berichtigen' : 'Lohnausgleich berichtigen',
                'manual' => 'Zeitkontokorrektur buchen',
                'finalize' => 'Lohnnachweis festschreiben',
                'discard' => 'Vorgang zurücknehmen',
                default => 'Als Entwurf speichern',
            };
            $form = '<form method="post" action="' . $this->e($this->action($userId, $month, 'transition'))
                . '" class="stack" data-payroll-submit data-payroll-approval>' . $hidden . $approval
                . '<p class="notice warn" data-payroll-expired hidden>Die Eingaben haben sich geändert. Bitte prüfen Sie den Vorgang erneut.</p>'
                . '<div class="toolbar-actions"><button type="submit" class="button">' . $this->e($submitLabel) . '</button>'
                . '<a class="button button-secondary" href="' . $this->e(self::detailUrl($userId, $month)) . '">Vorschau verlassen</a></div></form>';
        }

        return <<<HTML
<section class="card stack" aria-labelledby="payroll-preview-heading" id="payroll-preview">
    <h2 id="payroll-preview-heading" data-payroll-focus tabindex="-1">3. Prüfen und übernehmen</h2>
    <p><strong>{$this->e($label)}</strong></p>
    {$errors}
    {$values}
    <p>Begründung: {$reason}</p>
    {$referenceMarkup}
    {$form}
</section>
HTML;
    }

    private function operationForms(
        int $userId, string $month, array $basis, array $revisions, array $posted,
        string $csrf, array $capabilities, bool $open,
    ): string {
        $forms = '';
        if (!$open) {
            $prepared = $this->latest($revisions, ['prepared']);
            if ($prepared !== null && !empty($capabilities['confirm'])) {
                $forms .= $this->operation($userId, $month, 'confirm', $prepared, $posted, $csrf);
            }
            if ($prepared !== null && !empty($capabilities['prepare'])) {
                $forms .= $this->operation($userId, $month, 'prepare', $prepared, $posted, $csrf);
            }
            $draft = $prepared ?? $this->latest($revisions, ['draft']);
            if ($draft !== null && !empty($capabilities['discard'])) {
                $forms .= $this->operation($userId, $month, 'discard', $draft, $posted, $csrf);
            }
            foreach ($revisions as $revision) {
                if (!in_array($revision['state'] ?? '', ['confirmed', 'finalized'], true)) {
                    continue;
                }
                if (!empty($capabilities['finalize']) && $revision['state'] === 'confirmed') {
                    $forms .= $this->operation($userId, $month, 'finalize', $revision, $posted, $csrf, $basis['closures'] ?? []);
                }
                if (!empty($capabilities['correct'])
                    && ((int) ($revision['journal_entry_id'] ?? 0) > 0 || ($revision['decision'] ?? '') === 'carry')) {
                    $forms .= $this->operation($userId, $month, 'correct', $revision, $posted, $csrf);
                }
            }
        }
        if (!empty($capabilities['manual']) && !empty($basis['cutover_id'])) {
            $forms .= $this->manualForm($userId, $month, $basis, $posted, $csrf);
        }

        return $forms === '' ? '' : '<section class="card stack" aria-labelledby="payroll-actions-heading">'
            . '<h2 id="payroll-actions-heading">Abrechnung übernehmen oder korrigieren</h2>' . $forms . '</section>';
    }

    private function operation(
        int $userId, string $month, string $intent, array $revision, array $posted, string $csrf, array $closures = [],
    ): string {
        $id = (int) $revision['id'];
        $input = ($posted['intent'] ?? null) === $intent && (int) ($posted['revision_id'] ?? 0) === $id ? $posted : [];
        $opened = $input !== [] || $intent === 'confirm' ? ' open' : '';
        $hidden = $this->hidden(['csrf_token' => $csrf, 'intent' => $intent, 'revision_id' => $id, 'request_id' => $this->requestId($input)]);
        $date = $intent === 'correct'
            ? $this->today()->format('Y-m-d')
            : ($revision['effective_date'] ?? '');
        $effective = $this->e($input['effective_date'] ?? $date);
        $reason = $this->e($input['reason'] ?? ($intent === 'prepare' ? ($revision['reason'] ?? '') : ''));
        $reference = $this->e($input['external_reference'] ?? '');
        $financial = (int) ($revision['payroll_minutes'] ?? 0) !== 0;
        $carryCorrection = $intent === 'correct' && ($revision['decision'] ?? '') === 'carry';
        $title = match ($intent) {
            'confirm' => $financial ? 'Externe Lohnabrechnung bestätigen' : 'Stundenbehandlung bestätigen',
            'prepare' => 'Vorbereitete Position erneut prüfen',
            'correct' => $carryCorrection ? 'Stundenbehandlung berichtigen' : 'Bestätigten Lohnausgleich berichtigen',
            'finalize' => 'Lohnnachweis festschreiben',
            default => 'Entwurf oder Vorbereitung zurücknehmen',
        };
        $description = $this->e(self::DECISIONS[$revision['decision'] ?? ''] ?? 'Zeitkontobewegung')
            . ' · ' . $this->e($this->time($revision['payroll_minutes'] ?? 0, true)) . ' Lohnstunden';
        if ($carryCorrection) {
            $description = 'Sie berichtigen die gespeicherte Entscheidung zur Stundenbehandlung. Die Bewegung im Zeitkonto und in der Lohnabrechnung beträgt jeweils 0 Stunden.';
        }
        $dateField = $intent === 'correct' && !$carryCorrection
            ? '<label><span>Wirksamkeitsdatum der Korrektur</span><input type="date" name="effective_date" value="' . $effective . '" required></label>' : '';
        $referenceField = in_array($intent, ['confirm', 'correct'], true) && $financial
            ? '<label><span>Externe Referenz oder Belegnummer</span><input name="external_reference" maxlength="250" value="' . $reference . '" required></label>' : '';
        $choices = '';
        if ($intent === 'finalize') {
            $options = '<option value="">Eigenständiger Lohnnachweis</option>';
            foreach ($closures as $closure) {
                if (empty($closure['covers_period']) || ($closure['type'] ?? '') !== 'month') {
                    continue;
                }
                $closureId = (int) $closure['id'];
                $options .= '<option value="' . $closureId . '"' . ((int) ($input['closure_id'] ?? 0) === $closureId ? ' selected' : '')
                    . '>' . $this->e($closure['number'] ?? $closureId) . '</option>';
            }
            $choices = '<label><span>Zugehöriger Zeitnachweis (optional)</span><select name="closure_id">' . $options . '</select></label>'
                . '<p class="muted"><a href="' . $this->e(self::BASE . '/users/' . $userId . '/resolve?' . http_build_query(['month' => $month, 'kind' => 'closure']))
                . '">Zur Festschreibung in der Abrechnung</a></p>';
        }
        $required = match ($intent) {
            'confirm', 'prepare' => ($revision['decision'] ?? '') !== 'carry',
            'correct' => true,
            'discard' => ($revision['state'] ?? '') === 'prepared',
            default => false,
        } ? ' required' : '';
        $url = $this->e($this->action($userId, $month, 'preview'));

        return <<<HTML
<details{$opened}>
    <summary>{$this->e($title)}</summary>
    <p>{$description}</p>
    <form method="post" action="{$url}" data-payroll-submit data-payroll-editor class="form-grid">
        {$hidden}
        {$choices}
        {$dateField}
        {$referenceField}
        <label class="full-span"><span>Begründung</span><textarea name="reason" maxlength="2000" rows="2"{$required}>{$reason}</textarea></label>
        <div class="toolbar-actions full-span"><button class="button button-secondary" type="submit">Vorgang prüfen</button></div>
    </form>
</details>
HTML;
    }

    private function manualForm(int $userId, string $month, array $basis, array $posted, string $csrf): string
    {
        $input = ($posted['intent'] ?? '') === 'manual' ? $posted : [];
        $opened = $input === [] ? '' : ' open';
        $choices = $this->decisionInputs(array_intersect_key(self::DECISIONS, array_flip(['manual_add', 'manual_sub'])), $this->text($input['decision'] ?? 'manual_add'));
        $amount = $this->amountFields($input);
        $reason = $this->e($input['reason'] ?? '');
        $suggested = ($this->monthOpen($month) || $this->hasBlocker($basis, 'period_closed'))
            ? $this->today()->format('Y-m-d') : ($basis['period_end'] ?? $this->today()->format('Y-m-d'));
        $effective = $this->e($input['effective_date'] ?? $suggested);
        $hidden = $this->hidden(['csrf_token' => $csrf, 'intent' => 'manual', 'request_id' => $this->requestId($input)]);
        $url = $this->e($this->action($userId, $month, 'preview'));

        return <<<HTML
<details id="zeitkonto-korrigieren"{$opened}>
    <summary>Zeitkonto korrigieren</summary>
    <p>Die Korrektur verändert den Zeitkontostand. Sie erzeugt keine Lohnposition.</p>
    <form method="post" action="{$url}" class="form-grid" data-payroll-submit data-payroll-editor>
        {$hidden}
        <fieldset class="payroll-fields full-span"><legend>Richtung</legend>{$choices}</fieldset>
        {$amount}
        <label><span>Wirksamkeitsdatum</span><input name="effective_date" type="date" value="{$effective}" required></label>
        <label class="full-span"><span>Begründung</span><textarea name="reason" rows="2" maxlength="2000" required>{$reason}</textarea></label>
        <div class="toolbar-actions full-span"><button class="button button-secondary" type="submit">Korrektur prüfen</button></div>
    </form>
</details>
HTML;
    }

    private function evidence(
        int $userId, string $month, array $basis, array $revisions, ?array $selected, array $capabilities, bool $enabled,
    ): string {
        if ($revisions === [] && $selected === null) {
            return '';
        }
        $rows = '';
        foreach ($revisions as $record) {
            $id = (int) $record['id'];
            $link = self::detailUrl($userId, $month) . '&revision_id=' . $id . '#lohnnachweis';
            $status = $this->badge((string) $record['state'], $record);
            $label = self::DECISIONS[$record['decision'] ?? ''] ?? 'Zeitkontobewegung';
            $rows .= '<li>' . $status . ' ' . $this->e($label) . ' · '
                . $this->e($this->time($record['payroll_minutes'] ?? 0, true)) . ' Lohnstunden'
                . ' <a href="' . $this->e($link) . '">Nachweis ansehen</a></li>';
        }
        $details = '';
        if ($selected !== null) {
            $id = (int) $selected['id'];
            $values = $this->values([
                'Status' => self::STATUSES[$selected['state']] ?? 'Gespeichert',
                'Referenz' => $selected['reference'] ?? 'Nicht verfügbar',
                'Externe Referenz' => $selected['external_reference'] ?? '—',
                'Lohnposition (Stunden)' => $this->time($selected['payroll_minutes'] ?? 0, true),
                'Zeitkontobewegung' => $this->time($selected['journal_minutes'] ?? 0, true),
                'Verbleibender Monatssaldo' => $this->time($selected['month_after_minutes'] ?? null, true),
                'Zeitkontostand danach' => $this->time($selected['cumulative_after_minutes'] ?? null, true),
                'Wirksamkeitsdatum' => $this->date($selected['effective_date'] ?? null),
                'Begründung' => $selected['reason'] ?? '',
            ]);
            $exports = '';
            if (!empty($capabilities['export'])) {
                $url = self::BASE . '/users/' . $userId . '/export?month=' . $month . '&revision_id=' . $id;
                $formats = ['pdf' => 'PDF', 'xlsx' => 'Excel'];
                if (PayrollDocumentExportService::hasPayrollPosition($selected)
                    && ($selected['state'] !== 'prepared' || ($enabled && in_array($id, array_column($revisions, 'id'), true)
                        && $selected['source_hash'] === ($basis['source_hash'] ?? null)))) {
                    $formats['csv'] = 'Lohnposition (CSV)';
                }
                foreach ($formats as $format => $label) {
                    $exports .= '<a class="button button-secondary" href="' . $this->e($url . '&format=' . $format) . '">' . $label . '</a>';
                }
            }
            foreach (['previous_revision_id' => 'Vorherige Revision ansehen', 'origin_revision_id' => 'Ursprünglichen Ausgleich ansehen'] as $key => $label) {
                if ((int) ($selected[$key] ?? 0) > 0) {
                    $url = self::detailUrl($userId, $month) . '&revision_id=' . (int) $selected[$key] . '#lohnnachweis';
                    $exports .= '<a class="button button-secondary" href="' . $this->e($url) . '">' . $label . '</a>';
                }
            }
            if (!empty($selected['closure_id']) && !empty($capabilities['export'])) {
                $exports .= '<a class="button button-secondary" href="/admin/accounting/closures/'
                    . (int) $selected['closure_id'] . '/download?format=pdf">Zeitnachweis öffnen</a>';
            }
            $snapshot = empty($selected['basis']) ? '<p>Historische Lohnbasis nicht verfügbar.</p>'
                : '<details><summary>Gespeicherte Zeitwerte</summary>' . $this->timeValues($selected['basis'])
                    . $this->absences($selected['basis'], true) . '</details>';
            $details = '<div id="lohnnachweis" class="stack"><h3>Gespeicherter Lohnnachweis</h3>' . $values
                . $snapshot . '<div class="toolbar-actions">' . $exports . '</div></div>';
        }

        return '<section class="card stack"><h2>Lohnvorgänge und Nachweise</h2><ul class="list">' . $rows . '</ul>' . $details . '</section>';
    }

    private function action(int $id, string $month, string $operation): string
    {
        return self::BASE . '/users/' . $id . '/' . $operation . '?month=' . $month;
    }

    private function status(array $basis, array $revisions): string
    {
        if ($this->hasBlocker($basis, 'month_open') || $this->hasBlocker($basis, 'future_month')) {
            return 'open';
        }
        $latest = $this->latest(array_filter($revisions, static fn (array $record): bool => empty($record['is_manual'])), ['draft', 'prepared', 'confirmed', 'finalized', 'corrected', 'reversed']);
        $state = $latest['state'] ?? null;
        if ($state === 'reversed') {
            return 'corrected';
        }
        if ($state === 'confirmed' || $state === 'finalized' || $state === 'corrected' || $state === 'prepared') {
            return $state;
        }
        if (!empty($basis['blockers'])) {
            return 'blocked';
        }
        if ($state === 'draft') {
            return $state;
        }

        return ($basis['monthly_balance_minutes'] ?? null) === 0 ? 'ready' : 'review';
    }

    private function hasBlocker(array $basis, string $code): bool
    {
        return in_array($code, array_column((array) ($basis['blockers'] ?? []), 'code'), true);
    }

    private function latest(array $rows, array $states): ?array
    {
        $latest = null;
        foreach ($rows as $row) {
            if (in_array($row['state'] ?? '', $states, true) && (int) ($row['id'] ?? 0) > (int) ($latest['id'] ?? 0)) {
                $latest = $row;
            }
        }

        return $latest;
    }

    private function badge(string $state, ?array $record = null): string
    {
        $class = match ($state) {
            'blocked', 'open' => 'warn',
            'ready', 'confirmed', 'finalized', 'corrected' => 'ok',
            default => '',
        };

        $label = $state === 'prepared' && $record !== null && (int) ($record['payroll_minutes'] ?? 0) === 0
            ? 'Entscheidung vorbereitet' : (self::STATUSES[$state] ?? 'Gespeichert');

        return '<span class="badge ' . $class . '">' . $this->e($label) . '</span>';
    }

    private function messages(array $errors, string $notice): string
    {
        $success = $notice === '' ? '' : '<p class="notice success" role="status" data-payroll-focus tabindex="-1">' . $this->e($notice) . '</p>';
        if ($errors === []) {
            return $success;
        }
        $items = '';
        foreach ($errors as $error) {
            $items .= '<li>' . $this->e($error) . '</li>';
        }

        return $success . '<div class="notice error" role="alert" data-payroll-focus tabindex="-1"><strong>Bitte prüfen</strong><ul class="list">' . $items . '</ul></div>';
    }

    private function decisionInputs(array $choices, string $selected): string
    {
        $inputs = '';
        foreach ($choices as $key => $label) {
            $inputs .= '<label class="checkbox-item"><input type="radio" name="decision" value="' . $this->e($key) . '"'
                . ($key === $selected ? ' checked' : '') . ' required><span>' . $this->e($label) . '</span></label>';
        }

        return $inputs;
    }

    private function amountFields(array $input): string
    {
        return '<label><span>Stunden</span><input type="number" name="hours" min="0" max="1000" step="1" value="'
            . $this->e($input['hours'] ?? '0') . '"></label><label><span>Minuten</span><input type="number" name="minutes" min="0" max="59" step="1" value="'
            . $this->e($input['minutes'] ?? '0') . '"></label>';
    }

    private function approval(string $name, string $label): string
    {
        return '<label class="checkbox-item"><input type="checkbox" name="' . $this->e($name) . '" value="1" required><span>'
            . $this->e($label) . '</span></label>';
    }

    private function values(array $values): string
    {
        $rows = '';
        foreach ($values as $label => $value) {
            $rows .= '<dt>' . $this->e($label) . '</dt><dd>' . $this->e($value) . '</dd>';
        }

        return '<dl class="payroll-values">' . $rows . '</dl>';
    }

    private function hidden(array $values): string
    {
        $inputs = '';
        foreach ($values as $key => $value) {
            $inputs .= '<input type="hidden" name="' . $this->e($key) . '" value="' . $this->e($value) . '">';
        }

        return $inputs;
    }

    private function requestId(array $input): string
    {
        $id = $this->text($input['request_id'] ?? '');

        return $id === '' ? bin2hex(random_bytes(16)) : $id;
    }

    private function monthOpen(string $month): bool
    {
        return $month >= $this->today()->format('Y-m');
    }

    private function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone('Europe/Berlin'));
    }

    private function monthLabel(string $month): string
    {
        return substr($month, 5) . '/' . substr($month, 0, 4);
    }

    private function date(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return '—';
        }

        return substr($value, 8, 2) . '.' . substr($value, 5, 2) . '.' . substr($value, 0, 4);
    }

    private function time(mixed $value, bool $signed = false): string
    {
        if ($value === null || !is_numeric($value)) {
            return 'Nicht verfügbar';
        }
        $minutes = (int) $value;
        $sign = $minutes < 0 ? '−' : ($minutes > 0 && $signed ? '+' : '');

        return $sign . sprintf('%d:%02d h', intdiv(abs($minutes), 60), abs($minutes) % 60);
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function e(mixed $value): string
    {
        return htmlspecialchars($this->text($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
