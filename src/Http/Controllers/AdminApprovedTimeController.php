<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Auth\AuthService;
use App\Domain\Auth\CsrfService;
use App\Domain\Exports\ApprovedTimeExportService;
use App\Http\Request;
use App\Http\Response;
use App\Presentation\Admin\AdminView;
use InvalidArgumentException;
use RuntimeException;

final class AdminApprovedTimeController
{
    public function __construct(
        private AdminView $view,
        private ApprovedTimeExportService $export,
        private AuthService $auth,
        private CsrfService $csrf
    ) {
    }

    public function index(Request $request, array $params): Response
    {
        $closureId = $this->id($params['id'] ?? null);
        if ($closureId === null) {
            return $this->notFound();
        }
        $after = $request->query('after', '0') === '0' ? 0 : $this->id($request->query('after'));
        if ($after === null) {
            return $this->notFound();
        }
        try {
            $data = $this->export->closure($closureId, $after);
        } catch (InvalidArgumentException $error) {
            return $this->notFound();
        } catch (RuntimeException $error) {
            return Response::html('<p>Der WaWi-Zeitexport ist gerade nicht verfügbar.</p>', 503);
        }

        $number = $this->e($data['closure']['closure_number']);
        $path = $this->path($closureId);
        $csrf = $this->e($this->csrf->token($this->context($closureId)));
        $notice = $this->notice($request);
        $table = $this->renderRows($closureId, $data['entries']);
        $next = $data['next_after'] === null ? '' : '<a href="' . $path . '?after=' . (int) $data['next_after'] . '">Weitere Buchungen</a>';
        $content = <<<HTML
<header class="page-header">
    <div><h1>WaWi-Zeitfreigabe</h1><p>Festgeschriebener Abschluss {$number}</p></div>
    <a class="button button-secondary" href="/admin/accounting">Zur Abrechnung</a>
</header>
{$notice}
<section class="card stack">
    <h2>Arbeitszeiten freigeben</h2>
    <p>Die WaWi erhält abgeschlossene, projektbezogene Arbeitszeiten aus dem gespeicherten Abschluss.</p>
    <form method="post" action="{$path}" class="stack">
        <input type="hidden" name="csrf_token" value="{$csrf}">
        <label class="checkbox-item"><input type="checkbox" name="confirmed" value="1" required>
            <span>Ich gebe die Arbeitszeiten dieses Abschlusses für die WaWi frei.</span></label>
        <button class="button" type="submit">Für WaWi freigeben</button>
    </form>
</section>
<section class="card stack">
    <h2>Freigegebene Buchungen</h2>
    <p>Korrekturen und Stornos gelten für die WaWi-Übertragung. Der festgeschriebene Abschluss bleibt erhalten.</p>
    {$table}
    {$next}
</section>
HTML;

        return Response::html($this->view->render('WaWi-Zeitfreigabe', $content), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function release(Request $request, array $params): Response
    {
        $closureId = $this->id($params['id'] ?? null);
        if ($closureId === null) {
            return $this->notFound();
        }
        if (!$this->confirmed($request, $this->context($closureId))) {
            return $this->noticeRedirect($closureId, 'confirmation_required');
        }

        try {
            $count = $this->export->releaseClosure($closureId, (int) ($this->auth->currentUser()['id'] ?? 0));
            return $this->noticeRedirect($closureId, $count > 0 ? 'released' : 'no_new_entries');
        } catch (InvalidArgumentException $error) {
            return $this->noticeRedirect($closureId, 'invalid_closure');
        } catch (RuntimeException $error) {
            return $this->noticeRedirect($closureId, 'unavailable');
        }
    }

    public function amend(Request $request, array $params): Response
    {
        $closureId = $this->id($params['id'] ?? null);
        $timesheetId = $this->id($params['timesheet_id'] ?? null);
        if ($closureId === null || $timesheetId === null) {
            return $this->notFound();
        }
        if (!$this->confirmed($request, $this->context($closureId, $timesheetId))) {
            return $this->noticeRedirect($closureId, 'confirmation_required');
        }

        $revision = $this->id($request->input('revision'));
        $operation = $request->input('operation');
        $reason = $request->input('reason');
        $minutes = $operation === 'void' ? 0 : $this->id($request->input('minutes'));
        if ($revision === null || !is_string($operation) || !is_string($reason) || $minutes === null) {
            return $this->noticeRedirect($closureId, 'invalid_revision');
        }
        try {
            $this->export->amend($closureId, $timesheetId, $revision, $operation, $minutes, $reason,
                (int) ($this->auth->currentUser()['id'] ?? 0));
            return $this->noticeRedirect($closureId, 'amended');
        } catch (InvalidArgumentException $error) {
            return $this->noticeRedirect($closureId, 'invalid_revision');
        } catch (RuntimeException $error) {
            return $this->noticeRedirect($closureId, 'unavailable');
        }
    }

    private function renderRows(int $closureId, array $entries): string
    {
        if ($entries === []) {
            return '<p>Für die WaWi sind hier keine Arbeitszeiten freigegeben.</p>';
        }
        $rows = '';
        foreach ($entries as $entry) {
            $timesheet = (int) $entry['timesheet_id'];
            $project = (int) $entry['project_id'];
            $worker = (int) $entry['worker_id'];
            $revision = (int) $entry['revision'];
            $minutes = (int) $entry['minutes'];
            $date = $this->e($entry['work_date']);
            $status = $entry['operation'] === 'void' ? 'Storniert' : 'Freigegeben';
            $path = $this->path($closureId) . '/' . $timesheet;
            $csrf = $this->e($this->csrf->token($this->context($closureId, $timesheet)));
            $rows .= <<<HTML
<tr>
    <th scope="row">{$timesheet}</th><td>{$date}</td><td>{$project}</td><td>{$worker}</td>
    <td>{$minutes}</td><td>{$revision}</td><td>{$status}</td>
    <td><details><summary>Ändern</summary>
        <form method="post" action="{$path}" class="stack">
            <input type="hidden" name="csrf_token" value="{$csrf}">
            <input type="hidden" name="revision" value="{$revision}">
            <label>Vorgang <select name="operation"><option value="upsert">Minuten korrigieren</option><option value="void">Für WaWi stornieren</option></select></label>
            <label>Neue Minuten bei Korrektur <input type="number" name="minutes" min="1" max="1440"></label>
            <label>Begründung <input name="reason" required maxlength="500"></label>
            <label class="checkbox-item"><input type="checkbox" name="confirmed" value="1" required>
                <span>Ich bestätige die Änderung für die WaWi.</span></label>
            <button class="button" type="submit">Änderung freigeben</button>
        </form>
    </details></td>
</tr>
HTML;
        }
        return '<div class="table-scroll"><table><thead><tr><th scope="col">Buchung</th><th scope="col">Tag</th>'
            . '<th scope="col">Projekt-ID</th><th scope="col">Mitarbeiter-ID</th><th scope="col">Minuten</th>'
            . '<th scope="col">Revision</th><th scope="col">Status</th><th scope="col">Aktion</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div>';
    }

    private function notice(Request $request): string
    {
        return match ($request->query('notice')) {
            'released' => '<p class="notice success">Die Arbeitszeiten wurden für die WaWi freigegeben.</p>',
            'amended' => '<p class="notice success">Die neue Revision wurde für die WaWi freigegeben.</p>',
            'no_new_entries' => '<p class="notice">Der Abschluss enthält keine weiteren freigabefähigen Arbeitszeiten.</p>',
            'confirmation_required' => '<p class="notice error">Bitte Seite neu laden und die Aktion bestätigen.</p>',
            'invalid_revision' => '<p class="notice error">Bitte Minuten, Begründung und die aktuelle Revision prüfen.</p>',
            'invalid_closure', 'unavailable' => '<p class="notice error">Die Freigabe ist für diesen Abschluss gerade nicht verfügbar.</p>',
            default => '',
        };
    }

    private function confirmed(Request $request, string $context): bool
    {
        return $request->input('confirmed') === '1' && $this->csrf->isValid($request->csrfToken(), $context);
    }

    private function id(mixed $value): ?int
    {
        if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,9}\z/D', $value) !== 1) {
            return null;
        }
        $number = (int) $value;
        return $number <= 4294967295 ? $number : null;
    }

    private function path(int $closureId): string
    {
        return '/admin/accounting/closures/' . $closureId . '/wawi';
    }

    private function context(int $closureId, ?int $timesheetId = null): string
    {
        return 'wawi-approved-times:' . $closureId . ':' . ($timesheetId ?? 'release');
    }

    private function noticeRedirect(int $closureId, string $notice): Response
    {
        return Response::redirect($this->path($closureId) . '?notice=' . $notice);
    }

    private function notFound(): Response
    {
        return Response::html('<p>Der festgeschriebene Abschluss wurde nicht gefunden.</p>', 404);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
