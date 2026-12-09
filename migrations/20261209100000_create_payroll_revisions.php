<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreatePayrollRevisions extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('payroll_revisions')) {
            $this->table('payroll_revisions')
                ->addColumn('operation_key', 'string', ['limit' => 32])
                ->addColumn('revision_no', 'integer', ['signed' => false])
                ->addColumn('previous_revision_id', 'integer', ['signed' => false, 'null' => true])
                ->addColumn('origin_revision_id', 'integer', ['signed' => false, 'null' => true])
                ->addColumn('user_id', 'integer', ['signed' => false])
                ->addColumn('cutover_id', 'integer', ['signed' => false, 'null' => true])
                ->addColumn('month', 'string', ['limit' => 7])
                ->addColumn('state', 'string', ['limit' => 16])
                ->addColumn('decision', 'string', ['limit' => 16])
                ->addColumn('amount_minutes', 'integer', ['signed' => false])
                ->addColumn('journal_minutes', 'integer')
                ->addColumn('payroll_minutes', 'integer')
                ->addColumn('journal_entry_type', 'string', ['limit' => 60, 'null' => true])
                ->addColumn('effective_date', 'date', ['null' => true])
                ->addColumn('reason', 'text')
                ->addColumn('external_reference', 'string', ['limit' => 250])
                ->addColumn('eligibility_confirmed', 'boolean', ['default' => false])
                ->addColumn('confirmed', 'boolean', ['default' => false])
                ->addColumn('closure_id', 'integer', ['signed' => false, 'null' => true])
                ->addColumn('closure_hash', 'string', ['limit' => 64, 'null' => true])
                ->addColumn('actor_user_id', 'integer', ['signed' => false])
                ->addColumn('request_id', 'string', ['limit' => 80])
                ->addColumn('request_hash', 'string', ['limit' => 64])
                ->addColumn('source_hash', 'string', ['limit' => 64])
                ->addColumn('snapshot_json', 'json')
                ->addColumn('snapshot_hash', 'string', ['limit' => 64])
                ->addColumn('created_at', 'datetime')
                ->addForeignKey('user_id', 'users', 'id', ['delete' => 'RESTRICT'])
                ->addForeignKey('actor_user_id', 'users', 'id', ['delete' => 'RESTRICT'])
                ->addForeignKey('cutover_id', 'employee_account_cutovers', 'id', ['delete' => 'RESTRICT'])
                ->addForeignKey('closure_id', 'accounting_closures', 'id', ['delete' => 'RESTRICT'])
                ->addForeignKey('previous_revision_id', 'payroll_revisions', 'id', ['delete' => 'RESTRICT'])
                ->addForeignKey('origin_revision_id', 'payroll_revisions', 'id', ['delete' => 'RESTRICT'])
                ->addIndex(['operation_key', 'revision_no'], ['unique' => true, 'name' => 'uniq_payroll_operation_revision'])
                ->addIndex(['actor_user_id', 'request_id'], ['unique' => true, 'name' => 'uniq_payroll_actor_request'])
                ->addIndex(['previous_revision_id'], ['unique' => true, 'name' => 'uniq_payroll_previous_revision'])
                ->addIndex(['user_id', 'month', 'id'], ['name' => 'idx_payroll_user_month'])
                ->addIndex(['month', 'user_id', 'id'], ['name' => 'idx_payroll_month_user'])
                ->create();
        }

        $this->execute("CREATE TRIGGER IF NOT EXISTS payroll_revisions_no_update BEFORE UPDATE ON payroll_revisions
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payroll revisions are immutable'");
        $this->execute("CREATE TRIGGER IF NOT EXISTS payroll_revisions_no_delete BEFORE DELETE ON payroll_revisions
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payroll revisions are immutable'");

        $labels = [
            'payroll.view' => 'Lohnvorbereitung ansehen',
            'payroll.prepare' => 'Lohnvorbereitung bearbeiten',
            'payroll.confirm' => 'Lohnvorbereitung bestätigen',
            'payroll.correct' => 'Bestätigte Lohnvorgänge berichtigen',
        ];
        $pdo = $this->getAdapter()->getConnection();
        foreach ($labels as $permission => $label) {
            $code = $pdo->quote($permission);
            $this->execute('INSERT IGNORE INTO permissions (code, label, scope, created_at) VALUES ('
                . $code . ', ' . $pdo->quote($label) . ', "backend", NOW())');
            $this->execute('INSERT IGNORE INTO role_permissions (role_id, permission_id)
                SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code = ' . $code . '
                WHERE r.slug = "administrator" AND r.is_system_role = 1 AND r.is_deleted = 0');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Lohnrevisionen sind dauerhafte Nachweise. Ein Rücklauf darf dieses Schema nicht automatisch entfernen.');
    }
}
