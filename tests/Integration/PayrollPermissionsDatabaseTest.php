<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Auth\AuthService;
use App\Domain\Auth\CsrfService;
use App\Domain\Personnel\Compliance\PersonnelDelegationDenied;
use App\Domain\Personnel\Compliance\PersonnelPermissionDelegationService;
use App\Domain\Users\PermissionMatrix;
use Tests\Support\MariaDbTestCase;

final class PayrollPermissionsDatabaseTest extends MariaDbTestCase
{
    public function testWildcardAndGeneralRoleManagementCannotGrantPayrollAccess(): void
    {
        $actor = $this->createUser();
        $db = $this->connection();
        $db->execute('INSERT INTO roles (slug, name, is_system_role) VALUES ("general-manager", "Testverwaltung", 0)');
        $role = $db->lastInsertId();
        $db->execute('INSERT INTO user_roles (user_id, role_id) VALUES (:user, :role)', ['user' => $actor, 'role' => $role]);
        $db->execute('INSERT INTO permissions (code, label, scope) VALUES ("*", "Test Wildcard", "backend")
            ON DUPLICATE KEY UPDATE label = VALUES(label)');
        $wildcard = (int) $db->fetchColumn('SELECT id FROM permissions WHERE code = "*"');
        $db->execute('INSERT INTO role_permissions (role_id, permission_id) VALUES (:role, :permission)', ['role' => $role, 'permission' => $wildcard]);
        $db->execute('INSERT INTO permissions (code, label, scope) VALUES ("payroll.view", "Test Lohn", "accounting")
            ON DUPLICATE KEY UPDATE label = VALUES(label)');
        $payrollView = (int) $db->fetchColumn('SELECT id FROM permissions WHERE code = "payroll.view"');
        $_SESSION['auth']['user_id'] = $actor;
        $auth = new AuthService($db, new PermissionMatrix([], []));
        self::assertTrue($auth->hasPermission('roles.manage'));
        self::assertFalse($auth->hasPermission('payroll.view'));

        $token = (new CsrfService())->token();
        $delegation = new PersonnelPermissionDelegationService($db);
        try {
            $delegation->assertRoleMutation(null, 'new-payroll-role', [$payrollView], $token);
            self::fail('Only the system administrator can delegate payroll permissions.');
        } catch (PersonnelDelegationDenied) {
            self::assertFalse($auth->hasPermission('payroll.view'));
        }

        $db->execute('INSERT INTO role_permissions (role_id, permission_id) VALUES (:role, :permission)', ['role' => $role, 'permission' => $payrollView]);
        self::assertTrue($auth->hasPermission('payroll.view'));
        self::assertFalse($auth->hasPermission('payroll.confirm'));
        $db->execute('DELETE FROM role_permissions WHERE role_id = :role AND permission_id = :permission', ['role' => $role, 'permission' => $payrollView]);
        self::assertFalse($auth->hasPermission('payroll.view'));
    }
}
