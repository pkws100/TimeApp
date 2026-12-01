<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Migration\IrreversibleMigrationException;

final class PendingWorkPunches extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('pending_work_punches')) {
            return;
        }

        $this->table('pending_work_punches', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('user_id', 'integer', ['signed' => false])
            ->addColumn('request_id', 'string', ['limit' => 190, 'collation' => 'utf8mb4_bin'])
            ->addColumn('source', 'enum', ['values' => ['app', 'terminal']])
            ->addColumn('action', 'enum', ['values' => ['check_in', 'check_out', 'undetermined']])
            ->addColumn('stamp_at', 'datetime')
            ->addColumn('stamp_utc', 'datetime', ['null' => true])
            ->addColumn('project_id', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('terminal_id', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['user_id', 'source', 'request_id'], ['unique' => true, 'name' => 'uniq_pending_work_punch_request'])
            ->addIndex(['stamp_at', 'id'])
            ->addIndex(['user_id', 'stamp_at', 'id'])
            ->addForeignKey('user_id', 'users', 'id', ['delete' => 'RESTRICT'])
            ->addForeignKey('project_id', 'projects', 'id', ['delete' => 'RESTRICT'])
            ->addForeignKey('terminal_id', 'terminals', 'id', ['delete' => 'RESTRICT'])
            ->create();
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Erfasste Stempelungen zur Klärung müssen erhalten bleiben.');
    }
}
