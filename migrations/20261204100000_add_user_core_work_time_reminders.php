<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddUserCoreWorkTimeReminders extends AbstractMigration
{
    private const COLUMNS = ['core_start_reminder_minutes', 'core_end_reminder_minutes'];

    public function up(): void
    {
        $users = $this->table('users');
        $missingColumns = array_filter(self::COLUMNS, static fn (string $column): bool => !$users->hasColumn($column));
        if ($missingColumns === []) {
            return;
        }

        foreach ($missingColumns as $column) {
            $users->addColumn($column, 'smallinteger', ['signed' => false, 'null' => true, 'default' => null]);
        }
        $users->update();
    }

    public function down(): void
    {
        throw new RuntimeException('Gespeicherte Kernarbeitszeit-Erinnerungen dürfen nicht durch eine Rückmigration entfernt werden.');
    }
}
