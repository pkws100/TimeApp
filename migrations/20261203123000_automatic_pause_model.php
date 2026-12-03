<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AutomaticPauseModel extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('timesheets') || $this->table('timesheets')->hasColumn('modelled_break_minutes')) {
            return;
        }
        $this->execute('SET SESSION system_versioning_alter_history = KEEP');
        try {
            $this->table('timesheets')->addColumn('modelled_break_minutes', 'integer', ['default' => 0, 'signed' => false])->update();
        } finally {
            $this->execute('SET SESSION system_versioning_alter_history = ERROR');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Modellabzuege sind Teil der Buchungshistorie. Rueckkehr nur ueber eine gesicherte Datenbankwiederherstellung.');
    }
}
