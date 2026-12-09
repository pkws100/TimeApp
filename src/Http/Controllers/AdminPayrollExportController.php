<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Auth\AuthService;
use App\Domain\Exports\PayrollDocumentExportService;
use App\Domain\Payroll\PayrollBasisService;
use App\Domain\Payroll\PayrollWorkflowService;
use App\Http\Request;
use App\Http\Response;
use InvalidArgumentException;
use RuntimeException;

final class AdminPayrollExportController
{
    public function __construct(
        private PayrollWorkflowService $workflow,
        private PayrollBasisService $basis,
        private PayrollDocumentExportService $exports,
        private AuthService $auth,
        private bool $enabled,
    ) {
    }

    public function download(Request $request, array $params): Response
    {
        foreach (['payroll.view', 'time_accounts.view', 'reports.accounting.export'] as $permission) {
            if (!$this->auth->hasPermission($permission)) {
                return Response::html('Für diesen Lohnnachweis ist die zuständige Lohnstelle erforderlich.', 403);
            }
        }
        $month = $request->query('month');
        $revisionId = $request->query('revision_id');
        $format = $request->query('format', 'pdf');
        if (!is_string($month) || !preg_match('/\A[0-9]{4}-(0[1-9]|1[0-2])\z/', $month)
            || !is_scalar($revisionId) || !ctype_digit((string) $revisionId) || !is_string($format)) {
            return Response::html('Bitte wählen Sie einen gültigen Lohnnachweis.', 422);
        }

        try {
            $revision = $this->workflow->revision((int) $revisionId, (int) ($params['id'] ?? 0), $month);
            if ($revision === null || (!$this->enabled
                && !in_array($revision['state'], ['confirmed', 'finalized', 'corrected'], true))) {
                return Response::html('Historischer Lohnnachweis nicht verfügbar.', 404);
            }
            if ($format === 'csv' && $revision['state'] === 'prepared' && PayrollDocumentExportService::hasPayrollPosition($revision)) {
                $heads = $this->workflow->revisions($revision['user_id'], $month);
                $current = $this->basis->month($revision['user_id'], $month);
                if (!in_array($revision['id'], array_column($heads, 'id'), true)
                    || !hash_equals($revision['source_hash'], $current['source_hash'])) {
                    return Response::html('Die vorbereitete Position ist veraltet. Prüfen Sie die Werte und bereiten Sie dieselbe Position erneut vor.', 409);
                }
                $carryBlocker = $this->basis->priorWorkEvidenceBlocker($current);
                if ($carryBlocker !== null) {
                    return Response::html(htmlspecialchars($carryBlocker['message'], ENT_QUOTES, 'UTF-8'), 409);
                }
            }
            $export = $this->exports->export($revision, $format);
            return new Response($export['content'], 200, $export['headers']);
        } catch (InvalidArgumentException $exception) {
            return Response::html(htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8'), 422);
        } catch (RuntimeException) {
            return Response::html('Der Lohnnachweis konnte momentan nicht erstellt werden.', 503);
        }
    }
}
