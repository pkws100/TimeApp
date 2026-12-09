<?php

declare(strict_types=1);

namespace App\Domain\Exports;

use App\Support\MpdfFactory;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

final class PayrollDocumentExportService
{
    private const STATES = [
        'draft' => 'Entwurf', 'prepared' => 'Zur Lohnabrechnung vorbereitet',
        'confirmed' => 'Extern bestätigt', 'finalized' => 'Festgeschrieben',
        'corrected' => 'Berichtigt', 'void' => 'Verworfen',
    ];

    private const DECISIONS = [
        'carry' => 'Auf das Zeitkonto übertragen', 'deduction' => 'Abzug in der Lohnabrechnung',
        'payout' => 'Auszahlung genehmigter Stunden', 'waive' => 'Ausgleich bei voller Vergütung',
        'manual_add' => 'Zeitkonto · Stunden hinzugefügt', 'manual_sub' => 'Zeitkonto · Stunden abgezogen',
    ];

    public function __construct(private array $config = [])
    {
    }

    public function export(array $revision, string $format): array
    {
        $basis = $revision['basis'] ?? null;
        if (!is_array($basis) || !isset($basis['month'], $basis['user_id'])) {
            throw new InvalidArgumentException('Historischer Lohnnachweis nicht verfügbar.');
        }
        $reference = (string) ($revision['reference'] ?? $revision['operation_key']);
        $filename = 'lohnvorbereitung-' . $basis['month'] . '-' . (int) $revision['id'];
        $rows = $this->documentRows($revision, $basis, $reference);
        [$content, $type] = match ($format) {
            'pdf' => [$this->pdf($rows, $revision), 'application/pdf'],
            'xlsx' => [$this->xlsx($rows), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'csv' => [$this->csv($revision, $basis, $reference), 'text/csv; charset=utf-8'],
            default => throw new InvalidArgumentException('Dieses Nachweisformat ist nicht verfügbar.'),
        };

        return [
            'content' => $content,
            'headers' => [
                'Content-Type' => $type,
                'Content-Disposition' => 'attachment; filename="' . $filename . '.' . $format . '"',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        ];
    }

    /** @return list<array{string, mixed, string}> */
    private function documentRows(array $revision, array $basis, string $reference): array
    {
        $before = $revision['month_before_minutes'] ?? $basis['monthly_balance_minutes'] ?? null;
        $cumulative = $revision['cumulative_before_minutes'] ?? $basis['cumulative_balance_minutes'] ?? null;
        $planned = in_array($revision['state'], ['draft', 'prepared'], true);
        $rows = [
            ['Personalnummer', (string) ($basis['employee_number'] ?? ''), ''],
            ['Mitarbeiter', (string) ($basis['employee_name'] ?? ''), ''],
            ['Zeitraum', $basis['month'], ''],
            ['Datenstand', $basis['as_of_date'] ?? null, ''],
            ['Referenz', $reference, ''],
            ['Revision', (int) $revision['revision_no'], ''],
            ['Status', self::STATES[$revision['state']] ?? $revision['state'], ''],
            ['Entscheidung', self::DECISIONS[$revision['decision']] ?? $revision['decision'], ''],
            ['Vertragliches Soll', $basis['contract_minutes'] ?? null, 'h'],
            ['Feiertagsreduktion', $basis['holiday_minutes'] ?? null, 'h'],
            ['Reduktion durch Betriebsurlaub', $basis['closure_minutes'] ?? null, 'h'],
            ['Effektives Soll', $basis['effective_minutes'] ?? null, 'h'],
            ['Geleistete Nettoarbeit', $basis['actual_minutes'] ?? null, 'h'],
        ];
        foreach ([
            'paid_sick' => 'Bezahlte Krankheit', 'paid_vacation' => 'Bezahlter Urlaub',
            'paid_other' => 'Sonstige bezahlte Abwesenheit', 'unpaid' => 'Unbezahlte Abwesenheit',
        ] as $key => $label) {
            $absence = $basis['absence_categories'][$key] ?? [];
            $rows[] = [$label, $absence['days'] ?? null, 'Tage'];
            $rows[] = [$label . ' · Zeitgutschrift', $absence['minutes'] ?? null, 'h'];
        }
        if (!empty($basis['work_time']['enabled'])) {
            $rows[] = ['Kernzeit · Anrechnung laut Vorschau', $basis['work_time']['accountable_work_minutes'] ?? null, 'h'];
            $rows[] = ['Kernzeit · freigegebene Außenzeit', $basis['work_time']['outside_approved_minutes'] ?? null, 'h'];
        }
        array_push($rows,
            ['Angerechnete Gesamtzeit für das Zeitkonto', $basis['accounted_minutes'] ?? null, 'h'],
            ['Rohdifferenz', $basis['raw_delta_minutes'] ?? null, 'h'],
            ['Bisherige Journalbewegungen', $basis['journal_minutes'] ?? null, 'h'],
            ['Davon bisherige verknüpfte Lohnausgleiche', $this->previousPayrollMinutes($basis), 'h'],
            ['Vortrag aus dem Vormonat', $basis['prior_balance_minutes'] ?? null, 'h'],
            ['Monatsdifferenz vor Entscheidung', $before, 'h'],
            ['Kumulierter Stand vor Entscheidung', $cumulative, 'h'],
            ['Gewählter Stundenumfang', $revision['amount_minutes'] ?? null, 'h'],
            [$planned ? 'Geplante Zeitkontoänderung' : 'Zeitkontoänderung', $revision['journal_minutes'] ?? null, 'h'],
            ['Verbleibende Monatsdifferenz', $revision['month_after_minutes'] ?? $before, 'h'],
            ['Kumulierter Stand nach Entscheidung', $revision['cumulative_after_minutes'] ?? $cumulative, 'h'],
            [$planned ? 'Geplante Lohn-Zusatz-/Abzugsstunden' : 'Bestätigte Lohn-Zusatz-/Abzugsstunden', $revision['payroll_minutes'] ?? null, 'h'],
            ['Wirksamkeitsdatum', $revision['effective_date'] ?? null, ''],
        );
        if (!empty($revision['closure_id'])) {
            $rows[] = ['Zeitabschluss', (int) $revision['closure_id'], ''];
        }
        foreach ([
            'external_reference' => 'Externe Referenz', 'journal_entry_id' => 'Journalnummer',
            'origin_revision_id' => 'Ursprungsrevision', 'actor_user_id' => 'Dokumentiert durch (Benutzer-ID)',
            'created_at' => 'Dokumentiert am', 'snapshot_hash' => 'Prüfsumme des Nachweises',
            'closure_hash' => 'Prüfsumme des Zeitabschlusses',
        ] as $key => $label) {
            if (isset($revision[$key]) && $revision[$key] !== '') {
                $rows[] = [$label, (string) $revision[$key], ''];
            }
        }
        return $rows;
    }

    private function previousPayrollMinutes(array $basis): ?int
    {
        if (!isset($basis['journal_entries'])) {
            return null;
        }
        $minutes = 0;
        foreach ($basis['journal_entries'] as $entry) {
            if (($entry['source_type'] ?? '') === 'payroll_revision') {
                $minutes += (int) $entry['minutes'];
            }
        }
        return $minutes;
    }

    private function pdf(array $rows, array $revision): string
    {
        $pdf = MpdfFactory::create(['tempDir' => $this->tempDirectory(), 'format' => 'A4']);
        try {
            $pdf->SetTitle('Nachweis Lohnvorbereitung');
            $pdf->SetHTMLFooter('<div style="text-align:right;font-size:9pt">Seite {PAGENO} von {nbpg}</div>');
            $body = '';
            foreach ($rows as [$label, $value, $unit]) {
                $body .= '<tr><th>' . $this->escape($label) . '</th><td>' . $this->escape($this->display($value, $unit)) . '</td></tr>';
            }
            $summary = '';
            if (in_array($revision['state'], ['confirmed', 'finalized'], true) && (int) ($revision['payroll_minutes'] ?? 0) !== 0) {
                $summary = '<p>' . $this->escape($this->display(abs((int) $revision['payroll_minutes']), 'h'))
                    . ' über die externe Lohnabrechnung ausgeglichen. Verbleibende Monatsdifferenz '
                    . $this->escape($this->display($revision['month_after_minutes'] ?? null, 'h')) . '.</p>';
            }
            $pdf->WriteHTML('<style>body{font-family:dejavusans;color:#17283a} table{width:100%;border-collapse:collapse;font-size:10pt} th,td{border-bottom:1px solid #d5dce1;padding:5px;text-align:left} th{width:66%;font-weight:normal;background:#eef3f6}</style>'
                . '<h1>Lohnvorbereitung</h1>' . $summary . '<p>Stundennachweis zur externen Lohnabrechnung.</p><table>' . $body . '</table>');
            return $pdf->Output('', 'S');
        } finally {
            $pdf->cleanup();
        }
    }

    private function xlsx(array $rows): string
    {
        $book = new Spreadsheet();
        $file = tempnam($this->tempDirectory(), 'payroll-');
        if ($file === false) {
            throw new RuntimeException('Die Excel-Datei konnte nicht vorbereitet werden.');
        }
        try {
            $sheet = $book->getActiveSheet();
            $sheet->setTitle('Lohnvorbereitung');
            $sheet->fromArray(['Kennzahl', 'Wert', 'Einheit'], null, 'A1');
            $sheet->getStyle('A1:C1')->getFont()->setBold(true);
            $sheet->getColumnDimension('A')->setWidth(46);
            $sheet->getColumnDimension('B')->setWidth(37);
            $sheet->getColumnDimension('C')->setWidth(13);
            $sheet->freezePane('B2');
            foreach ($rows as $index => [$label, $value, $unit]) {
                $line = $index + 2;
                $sheet->setCellValueExplicit('A' . $line, $label, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('C' . $line, $unit === 'h' ? 'Dezimalstunden' : $unit, DataType::TYPE_STRING);
                if ($value !== null && ($unit === 'h' || $unit === 'Tage' || is_int($value))) {
                    $sheet->setCellValueExplicit('B' . $line, $unit === 'h' ? (int) $value / 60 : (int) $value, DataType::TYPE_NUMERIC);
                    if ($unit === 'h') {
                        $sheet->getStyle('B' . $line)->getNumberFormat()->setFormatCode('0.00');
                    }
                } else {
                    $sheet->setCellValueExplicit('B' . $line, (string) ($value ?? 'Nicht verfügbar'), DataType::TYPE_STRING);
                }
            }
            (new Xlsx($book))->save($file);
            $content = file_get_contents($file);
            if ($content === false) {
                throw new RuntimeException('Die Excel-Datei konnte nicht gelesen werden.');
            }
            return $content;
        } finally {
            $book->disconnectWorksheets();
            unlink($file);
        }
    }

    public static function hasPayrollPosition(array $revision): bool
    {
        return (int) ($revision['payroll_minutes'] ?? 0) !== 0
            && in_array($revision['decision'] ?? null, ['deduction', 'payout'], true)
            && in_array($revision['state'] ?? null, ['prepared', 'confirmed', 'finalized', 'corrected'], true);
    }

    private function csv(array $revision, array $basis, string $reference): string
    {
        if (!self::hasPayrollPosition($revision)) {
            throw new InvalidArgumentException('Für diesen Nachweis gibt es keine exportierbare Lohnposition.');
        }
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Die Lohnposition konnte nicht exportiert werden.');
        }
        try {
            fputcsv($stream, ['Referenz', 'Revision', 'Monat', 'Personalnummer', 'Art', 'Status', 'Stunden (dezimal, vorzeichenbehaftet)', 'Stunden (HH:MM)', 'Wirksamkeitsdatum'], ';', '"', '');
            $minutes = (int) $revision['payroll_minutes'];
            fputcsv($stream, [
                $reference, (int) $revision['revision_no'], $basis['month'],
                $this->csvText((string) ($basis['employee_number'] ?? '')),
                $this->csvText(self::DECISIONS[$revision['decision']]),
                self::STATES[$revision['state']],
                number_format($minutes / 60, 6, ',', ''),
                $this->display($minutes, 'h'),
                $revision['effective_date'],
            ], ';', '"', '');
            rewind($stream);
            return stream_get_contents($stream) ?: '';
        } finally {
            fclose($stream);
        }
    }

    private function tempDirectory(): string
    {
        $directory = (string) ($this->config['temp_path'] ?? sys_get_temp_dir());
        if ((!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) || !is_writable($directory)) {
            throw new RuntimeException('Das geschützte Exportverzeichnis ist nicht verfügbar.');
        }
        return $directory;
    }

    private function display(mixed $value, string $unit): string
    {
        if ($value === null) {
            return 'Nicht verfügbar';
        }
        if ($unit === 'h') {
            $minutes = (int) $value;
            return sprintf('%s%02d:%02d h', $minutes < 0 ? '−' : '', intdiv(abs($minutes), 60), abs($minutes) % 60);
        }
        return trim((string) $value . ' ' . $unit);
    }

    private function csvText(string $value): string
    {
        return preg_match('/\A[\x00-\x20]*[=+@-]/', $value) === 1 ? "'" . $value : $value;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
