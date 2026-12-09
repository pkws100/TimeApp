<?php

declare(strict_types=1);

use Phinx\Seed\AbstractSeed;

final class InitialReferenceSeeder extends AbstractSeed
{
    /**
     * @return list<array{code: string, label: string, scope: string}>
     */
    public static function permissions(): array
    {
        return [
            ['code' => 'pause_policies.view', 'label' => 'Pausenmodelle ansehen', 'scope' => 'timesheets'],
            ['code' => 'pause_policies.manage', 'label' => 'Pausenmodelle verwalten', 'scope' => 'timesheets'],
            ['code' => 'work_time_policies.view', 'label' => 'Arbeitszeitfenster ansehen', 'scope' => 'timesheets'],
            ['code' => 'work_time_policies.manage', 'label' => 'Arbeitszeitfenster verwalten', 'scope' => 'timesheets'],
            ['code' => 'work_time_deviations.view', 'label' => 'Arbeitszeitabweichungen ansehen', 'scope' => 'timesheets'],
            ['code' => 'work_time_deviations.manage', 'label' => 'Arbeitszeitabweichungen pruefen', 'scope' => 'timesheets'],
            ['code' => 'work_time_notifications.manage', 'label' => 'Arbeitszeitbenachrichtigungen verwalten', 'scope' => 'timesheets'],
            ['code' => 'dashboard.view', 'label' => 'Dashboard ansehen', 'scope' => 'backend'],
            ['code' => 'appointments.view', 'label' => 'Termine ansehen', 'scope' => 'backend'],
            ['code' => 'appointments.manage', 'label' => 'Termine verwalten', 'scope' => 'backend'],
            ['code' => 'appointments.dispatch', 'label' => 'Termine per Push versenden', 'scope' => 'backend'],
            ['code' => 'attendance.view', 'label' => 'Anwesenheit ansehen', 'scope' => 'backend'],
            ['code' => 'users.manage', 'label' => 'Benutzer verwalten', 'scope' => 'backend'],
            ['code' => 'roles.manage', 'label' => 'Rollen verwalten', 'scope' => 'backend'],
            ['code' => 'projects.view', 'label' => 'Projekte ansehen', 'scope' => 'project'],
            ['code' => 'projects.manage', 'label' => 'Projekte verwalten', 'scope' => 'backend'],
            ['code' => 'files.view', 'label' => 'Dateien ansehen', 'scope' => 'project'],
            ['code' => 'files.upload', 'label' => 'Dateien hochladen', 'scope' => 'project'],
            ['code' => 'files.manage', 'label' => 'Dateien verwalten', 'scope' => 'project'],
            ['code' => 'assets.manage', 'label' => 'Fahrzeuge und Geraete verwalten', 'scope' => 'backend'],
            ['code' => 'assets.assign', 'label' => 'Fahrzeuge und Geraete zuweisen', 'scope' => 'backend'],
            ['code' => 'timesheets.create', 'label' => 'Zeiten erfassen', 'scope' => 'timesheets'],
            ['code' => 'timesheets.view', 'label' => 'Buchungen ansehen', 'scope' => 'timesheets'],
            ['code' => 'timesheets.manage', 'label' => 'Zeiten verwalten', 'scope' => 'timesheets'],
            ['code' => 'timesheets.archive', 'label' => 'Buchungen archivieren', 'scope' => 'timesheets'],
            ['code' => 'timesheets.export', 'label' => 'Buchungen exportieren', 'scope' => 'timesheets'],
            ['code' => 'timesheets.view_own', 'label' => 'Eigene Zeiten ansehen', 'scope' => 'timesheets'],
            ['code' => 'reports.export', 'label' => 'Berichte exportieren', 'scope' => 'backend'],
            ['code' => 'reports.accounting.export', 'label' => 'Buchhaltungsexport ausfuehren', 'scope' => 'backend'],
            ['code' => 'accounting.finalize', 'label' => 'Abrechnung festschreiben', 'scope' => 'accounting'],
            ['code' => 'time_accounts.view', 'label' => 'Zeitkonten ansehen', 'scope' => 'timesheets'],
            ['code' => 'time_accounts.manage', 'label' => 'Zeitkonten verwalten', 'scope' => 'timesheets'],
            ['code' => 'payroll.view', 'label' => 'Lohnvorbereitung ansehen', 'scope' => 'accounting'],
            ['code' => 'payroll.prepare', 'label' => 'Lohnpositionen vorbereiten', 'scope' => 'accounting'],
            ['code' => 'payroll.confirm', 'label' => 'Lohnausgleich bestätigen und Nachweise festschreiben', 'scope' => 'accounting'],
            ['code' => 'payroll.correct', 'label' => 'Lohnausgleich berichtigen und Zeitkonto korrigieren', 'scope' => 'accounting'],
            ['code' => 'vacation_requests.view', 'label' => 'Urlaubsantraege ansehen', 'scope' => 'timesheets'],
            ['code' => 'vacation_requests.manage', 'label' => 'Urlaubsantraege verwalten', 'scope' => 'timesheets'],
            ['code' => 'personnel.view', 'label' => 'Personal-Qualifikationen ansehen', 'scope' => 'backend'],
            ['code' => 'personnel.manage', 'label' => 'Personal-Qualifikationen verwalten', 'scope' => 'backend'],
            ['code' => 'personnel_documents.view', 'label' => 'Personal- und Entgeltunterlagen ansehen', 'scope' => 'personnel_compliance'],
            ['code' => 'personnel_documents.manage', 'label' => 'Personal- und Entgeltunterlagen verwalten', 'scope' => 'personnel_compliance'],
            ['code' => 'personnel_documents.export', 'label' => 'Personal- und Entgeltunterlagen exportieren', 'scope' => 'personnel_compliance'],
            ['code' => 'personnel_documents.delegate', 'label' => 'Rechte fuer Personalunterlagen delegieren', 'scope' => 'personnel_compliance'],
            ['code' => 'personnel_compliance.manage', 'label' => 'Regelkatalog fuer Personalunterlagen verwalten', 'scope' => 'personnel_compliance'],
            ['code' => 'settings.manage', 'label' => 'Globale Einstellungen verwalten', 'scope' => 'backend'],
            ['code' => 'settings.database.manage', 'label' => 'Datenbank umstellen', 'scope' => 'backend'],
            ['code' => 'terminals.manage', 'label' => 'Terminals und NFC-Tags verwalten', 'scope' => 'backend'],
            ['code' => 'push.receive', 'label' => 'Push-Benachrichtigungen empfangen', 'scope' => 'app'],
            ['code' => 'push.manage', 'label' => 'Push-Benachrichtigungen verwalten', 'scope' => 'backend'],
        ];
    }

    /**
     * @return list<array{slug: string, name: string, description: string, is_system_role: int}>
     */
    public static function roles(): array
    {
        return [
            ['slug' => 'administrator', 'name' => 'Administrator', 'description' => 'Vollzugriff auf das System', 'is_system_role' => 1],
            ['slug' => 'geschaeftsfuehrung', 'name' => 'Geschaeftsfuehrung', 'description' => 'Steuert Unternehmen und Auswertungen', 'is_system_role' => 1],
            ['slug' => 'bauleiter', 'name' => 'Bauleiter', 'description' => 'Leitet Projekte und Teams', 'is_system_role' => 1],
            ['slug' => 'kolonnenfuehrer', 'name' => 'Kolonnenfuehrer', 'description' => 'Fuehrt Kolonnen und Tagessteuerung', 'is_system_role' => 1],
            ['slug' => 'mitarbeiter', 'name' => 'Mitarbeiter', 'description' => 'Normale Zeiterfassung', 'is_system_role' => 1],
            ['slug' => 'disposition', 'name' => 'Disposition', 'description' => 'Plant Projekte, Ressourcen und Einsaetze', 'is_system_role' => 1],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function rolePermissions(): array
    {
        $allPermissions = array_map(static fn (array $permission): string => $permission['code'], self::permissions());

        return [
            'administrator' => $allPermissions,
            'geschaeftsfuehrung' => [
                'dashboard.view',
                'appointments.view',
                'appointments.manage',
                'appointments.dispatch',
                'attendance.view',
                'users.manage',
                'roles.manage',
                'projects.manage',
                'files.manage',
                'assets.manage',
                'timesheets.view',
                'timesheets.manage',
                'timesheets.archive',
                'timesheets.export',
                'reports.export',
                'reports.accounting.export',
                'accounting.finalize',
                'time_accounts.view',
                'time_accounts.manage',
                'vacation_requests.view',
                'vacation_requests.manage',
                'personnel.view',
                'personnel.manage',
                'settings.manage',
                'settings.database.manage',
                'terminals.manage',
                'push.manage',
                'push.receive',
            ],
            'bauleiter' => [
                'dashboard.view',
                'appointments.view',
                'appointments.manage',
                'appointments.dispatch',
                'attendance.view',
                'projects.manage',
                'files.upload',
                'files.view',
                'assets.assign',
                'timesheets.view',
                'timesheets.manage',
                'timesheets.export',
                'reports.export',
                'personnel.view',
                'push.receive',
            ],
            'kolonnenfuehrer' => [
                'dashboard.view',
                'attendance.view',
                'projects.view',
                'files.upload',
                'files.view',
                'assets.assign',
                'timesheets.view',
                'timesheets.manage',
                'push.receive',
            ],
            'mitarbeiter' => [
                'projects.view',
                'files.view',
                'timesheets.create',
                'timesheets.view_own',
                'push.receive',
            ],
            'disposition' => [
                'dashboard.view',
                'appointments.view',
                'appointments.manage',
                'appointments.dispatch',
                'attendance.view',
                'projects.manage',
                'assets.manage',
                'timesheets.view',
                'timesheets.export',
                'reports.export',
                'personnel.view',
                'push.receive',
            ],
        ];
    }

    public function run(): void
    {
        foreach (self::permissions() as $permission) {
            $this->execute(sprintf(
                "INSERT INTO permissions (code, label, scope, created_at)
                 VALUES ('%s', '%s', '%s', NOW())
                 ON DUPLICATE KEY UPDATE label = VALUES(label), scope = VALUES(scope)",
                addslashes($permission['code']),
                addslashes($permission['label']),
                addslashes($permission['scope'])
            ));
        }

        foreach (self::roles() as $role) {
            $this->execute(sprintf(
                "INSERT INTO roles (slug, name, description, is_system_role, created_at, updated_at)
                 VALUES ('%s', '%s', '%s', %d, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE
                    name = VALUES(name),
                    description = VALUES(description),
                    is_system_role = VALUES(is_system_role),
                    updated_at = NOW()",
                addslashes($role['slug']),
                addslashes($role['name']),
                addslashes($role['description']),
                $role['is_system_role']
            ));
        }

        foreach (self::rolePermissions() as $roleSlug => $permissionCodes) {
            foreach ($permissionCodes as $permissionCode) {
                $this->execute(sprintf(
                    "INSERT IGNORE INTO role_permissions (role_id, permission_id)
                     SELECT roles.id, permissions.id
                     FROM roles
                     INNER JOIN permissions ON permissions.code = '%s'
                     WHERE roles.slug = '%s'",
                    addslashes($permissionCode),
                    addslashes($roleSlug)
                ));
            }
        }
    }
}
