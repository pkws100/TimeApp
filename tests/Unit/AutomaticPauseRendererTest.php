<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Presentation\Admin\AdminPausePolicyRenderer;
use PHPUnit\Framework\TestCase;

final class AutomaticPauseRendererTest extends TestCase
{
    public function testAutomaticModeIsExplicitAndKeepsExistingCaptureModes(): void
    {
        $html = $this->render(true);

        self::assertStringContainsString('<option value="stamped">Start und Ende stempeln</option>', $html);
        self::assertStringContainsString('<option value="manual">Bestätigte manuelle Erfassung</option>', $html);
        self::assertSame(2, substr_count($html, '<option value="automatic">Automatischer Abzug nach Pausenmodell</option>'));
        self::assertStringContainsString('einmal je Arbeitstag', $html);
        self::assertStringContainsString('nicht doppelt abgezogen', $html);
        self::assertStringContainsString('bei zu wenig Innenzeit bleibt die Fensteraufteilung ungeklärt', $html);
        self::assertStringContainsString('Es werden keine Pausen-Uhrzeiten erzeugt', $html);
        self::assertStringContainsString('nicht rückwirkend geändert', $html);
        self::assertStringNotContainsString('<option value="automatic" selected', $html, 'Existing forms must not silently opt into the new mode.');
    }

    public function testReadOnlyViewIdentifiesTheModelWithoutOfferingMutationControls(): void
    {
        $html = $this->render(false);

        self::assertStringContainsString('Automatischer Abzug nach Pausenmodell (Innenzeit)', $html);
        self::assertStringContainsString('Mehr als 6 Std. 45 Min.', $html);
        self::assertStringNotContainsString('name="capture_mode"', $html);
        self::assertStringNotContainsString('name="override_capture_mode"', $html);
        self::assertStringNotContainsString('data-pause-model-mutation', $html);
        self::assertStringContainsString('data-pause-model-preview', $html, 'Read-only users can still inspect an example.');
    }

    public function testTemplateNamesAreEscapedForTheAutomaticMode(): void
    {
        $html = $this->render(false, '<script>unsafe()</script>');

        self::assertStringContainsString('&lt;script&gt;unsafe()&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>unsafe()</script>', $html);
    }

    private function render(bool $manage, string $name = 'Produktion Modellpause'): string
    {
        $templates = [[
            'id' => 1, 'name' => $name, 'is_active' => 1,
            'versions' => [[
                'id' => 1, 'revision' => 1, 'created_at' => '2026-12-03 12:00:00',
                'policy' => [
                    'capture_mode' => 'automatic',
                    'minimum_over_six_minutes' => 45,
                    'minimum_over_nine_minutes' => 45,
                    'additional_minutes' => 0,
                    'planned_windows' => [],
                ],
            ]],
        ]];

        return (new AdminPausePolicyRenderer())->render(
            $templates, [], [], [],
            [['id' => 2, 'first_name' => 'Test', 'last_name' => 'Person']],
            0, $manage, 'test-csrf-token', false, ''
        );
    }
}
