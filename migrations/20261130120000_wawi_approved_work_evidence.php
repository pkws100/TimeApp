<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class WawiApprovedWorkEvidence extends AbstractMigration
{
    public function up(): void
    {
        foreach (['accounting_closure_items', 'wawi_approved_time_events'] as $name) {
            $table = $this->table($name);
            if (!$table->hasColumn('approved_work_minutes')) {
                $table->addColumn('approved_work_minutes', 'integer', ['null' => true, 'signed' => false])->update();
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Der Abgleich benötigt den bestehenden Nachweis früherer Zeitfreigaben.');
    }
}
