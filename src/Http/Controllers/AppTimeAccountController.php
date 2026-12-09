<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Auth\AuthService;
use App\Domain\TimeAccounts\TimeAccountService;
use App\Http\Request;
use App\Http\Response;
use DateTimeImmutable;
use DateTimeZone;

final class AppTimeAccountController
{
    public function __construct(
        private TimeAccountService $timeAccountService,
        private AuthService $authService
    ) {
    }

    public function summary(Request $request): Response
    {
        $user = $this->authService->currentUser();

        if ($user === null) {
            return Response::json(['ok' => false, 'message' => 'Bitte erneut anmelden.'], 401);
        }

        $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Berlin'));
        $year = (int) $request->query('year', (int) $today->format('Y'));
        $month = (int) $request->query('month', (int) $today->format('m'));
        $year = $year >= 2000 && $year <= 2100 ? $year : (int) $today->format('Y');
        $month = $month >= 1 && $month <= 12 ? $month : (int) $today->format('m');

        return Response::json([
            'ok' => true,
            'data' => $this->timeAccountService->employeeMonthlyAccount(
                (int) $user['id'],
                $year,
                $month,
                $today->format('Y-m-d')
            ),
        ]);
    }

    public function entries(Request $request): Response
    {
        $user = $this->authService->currentUser();

        if ($user === null) {
            return Response::json(['ok' => false, 'message' => 'Bitte erneut anmelden.'], 401);
        }

        $year = (int) $request->query('year', (int) date('Y'));
        $limit = max(1, min(100, (int) $request->query('limit', 50)));
        $page = max(1, (int) $request->query('page', 1));
        $entries = $this->timeAccountService->journalEntries((int) $user['id'], $year, $limit, $page);
        foreach ($entries['time_entries'] as &$entry) {
            if (($entry['source_type'] ?? '') !== 'payroll_revision') {
                continue;
            }
            $entry['entry_label'] = match ($entry['entry_type']) {
                'payroll_deduction', 'payroll_payout' => 'Über die Lohnabrechnung ausgeglichen',
                'payroll_waiver' => 'Bei voller Vergütung ausgeglichen',
                default => 'Lohnausgleich berichtigt',
            };
            foreach (['description', 'source_id', 'created_by_user_id', 'approved_by_user_id', 'creator_first_name', 'creator_last_name', 'payroll_month'] as $privateKey) {
                unset($entry[$privateKey]);
            }
        }
        unset($entry);

        return Response::json([
            'ok' => true,
            'data' => $entries,
        ]);
    }
}
