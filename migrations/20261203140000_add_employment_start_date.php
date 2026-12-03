<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddEmploymentStartDate extends AbstractMigration
{
    public function up(): void
    {
        $table=$this->table('users');
        if (!$table->hasColumn('employment_start_date')) {
            $table->addColumn('employment_start_date','date',['null'=>true,'default'=>null,'after'=>'employment_status'])->update();
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Employment start dates are business history and cannot be dropped automatically.');
    }
}
