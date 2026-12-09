<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Exports\PayrollDocumentExportService;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PHPUnit\Framework\TestCase;

final class PayrollDocumentExportServiceTest extends TestCase
{
    public function testPreparedCsvUsesStableReferenceAndSignedHours(): void
    {
        $export = new PayrollDocumentExportService();
        $first = $export->export($this->revision(), 'csv');
        self::assertSame($first, $export->export($this->revision(), 'csv'));
        self::assertStringContainsString('L-198241;1;2025-03;00072', $first['content']);
        self::assertStringContainsString('-10,000000', $first['content']);
        self::assertStringContainsString('Zur Lohnabrechnung vorbereitet', $first['content']);
        self::assertStringNotContainsString('Diagnose', $first['content']);
        self::assertSame('private, no-store', $first['headers']['Cache-Control']);
    }

    public function testDraftCannotProduceAnExternalPosition(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new PayrollDocumentExportService())->export(array_replace($this->revision(), ['state' => 'draft']), 'csv');
    }

    public function testExcelUsesNumericalHoursAndRetainsTextIdentifier(): void
    {
        $output = (new PayrollDocumentExportService())->export($this->revision(), 'xlsx');
        $file = tempnam(sys_get_temp_dir(), 'payroll-test-');
        self::assertNotFalse($file);
        try {
            file_put_contents($file, $output['content']);
            $book = (new Xlsx())->load($file);
            try {
                $sheet = $book->getActiveSheet();
                self::assertSame('00072', $sheet->getCell('B2')->getValue());
                self::assertSame(DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
                $position = array_search('Geplante Lohn-Zusatz-/Abzugsstunden', array_column($sheet->toArray(), 0), true);
                self::assertNotFalse($position);
                $cell = $sheet->getCell('B' . ($position + 1));
                self::assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
                self::assertEquals(-10, $cell->getValue());
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            unlink($file);
        }
    }

    public function testConfirmedPdfIsAnAttachmentWithoutSharedCaching(): void
    {
        $revision = array_replace($this->revision(), ['state' => 'confirmed', 'journal_entry_id' => 77]);
        $export = (new PayrollDocumentExportService())->export($revision, 'pdf');
        self::assertSame('application/pdf', $export['headers']['Content-Type']);
        self::assertStringStartsWith('%PDF-', $export['content']);
        self::assertSame('private, no-store', $export['headers']['Cache-Control']);
    }

    private function revision(): array
    {
        return [
            'id' => 42, 'reference' => 'L-198241', 'revision_no' => 1,
            'state' => 'prepared', 'decision' => 'deduction',
            'payroll_minutes' => -600, 'journal_minutes' => 600, 'month_before_minutes' => -1080, 'month_after_minutes' => -480,
            'cumulative_before_minutes' => -1080, 'cumulative_after_minutes' => -480, 'effective_date' => '2025-03-31',
            'basis' => [
                'user_id' => 5, 'employee_name' => 'Beispiel Person', 'employee_number' => '00072',
                'month' => '2025-03', 'as_of_date' => '2025-03-31', 'contract_minutes' => 10080,
                'effective_minutes' => 10080, 'actual_minutes' => 9000, 'raw_delta_minutes' => -1080,
            ],
        ];
    }
}
