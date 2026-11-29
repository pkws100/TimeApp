<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class WawiApprovedTimeEvents extends AbstractMigration
{
    public function up(): void
    {
        $this->table('wawi_approved_time_events', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('tenant', 'string', ['limit' => 64, 'collation' => 'utf8mb4_bin'])
            ->addColumn('source', 'string', ['limit' => 64, 'collation' => 'utf8mb4_bin'])
            ->addColumn('closure_id', 'integer', ['signed' => false])
            ->addColumn('timesheet_id', 'integer', ['signed' => false])
            ->addColumn('revision', 'integer', ['signed' => false])
            ->addColumn('operation', 'enum', ['values' => ['upsert', 'void']])
            ->addColumn('project_id', 'integer', ['signed' => false])
            ->addColumn('worker_id', 'integer', ['signed' => false])
            ->addColumn('work_date', 'date')
            ->addColumn('minutes', 'integer', ['signed' => false])
            ->addColumn('actor_user_id', 'integer', ['signed' => false])
            ->addColumn('reason', 'string', ['limit' => 500])
            ->addColumn('created_at', 'datetime')
            ->addIndex(['tenant', 'source', 'timesheet_id', 'revision'], ['unique' => true])
            ->addIndex(['tenant', 'source', 'id'])
            ->addIndex(['tenant', 'source', 'closure_id', 'timesheet_id'])
            ->addForeignKey('closure_id', 'accounting_closures', 'id', ['delete' => 'RESTRICT'])
            ->create();
    }

    public function down(): void
    {
        if ((int) $this->fetchRow('SELECT COUNT(*) AS total FROM wawi_approved_time_events')['total'] !== 0) {
            throw new RuntimeException('WaWi-Freigaben und ihre Revisionshistorie müssen erhalten bleiben.');
        }
        $this->table('wawi_approved_time_events')->drop()->save();
    }
}
