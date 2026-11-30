<?php

declare(strict_types=1);

use App\Config\ConfigRepository;
use App\Config\EnvironmentLoader;
use App\Domain\Calendar\CalendarPolicyService;
use App\Domain\Push\PushNotificationService;
use App\Domain\Push\PushReminderService;
use App\Domain\Push\PushSettingsService;
use App\Domain\Push\PushSubscriptionService;
use App\Domain\Settings\DatabaseSettingsManager;
use App\Domain\Users\UserWorkdayPolicy;
use App\Infrastructure\Database\DatabaseConnection;
use App\Infrastructure\Monitoring\ConnectStatusEvidence;

require_once __DIR__ . '/../bootstrap/autoload.php';

(new EnvironmentLoader())->load(base_path('.env'));

$options = getopt('', ['dry-run']);
$dryRun = array_key_exists('dry-run', $options);
$config = ConfigRepository::load(['app', 'database', 'push']);
$databaseSettings = new DatabaseSettingsManager(
    $config->get('database.connections.mysql', []),
    (string) $config->get('database.override_file')
);
$connection = new DatabaseConnection($databaseSettings->current());
$settingsService = new PushSettingsService($connection, $config->get('push', []));
$subscriptionService = new PushSubscriptionService($connection);
$notificationService = new PushNotificationService($connection, $settingsService, $subscriptionService);
$calendarPolicyService = new CalendarPolicyService($connection);
$reminderService = new PushReminderService(
    $connection,
    $settingsService,
    $subscriptionService,
    $notificationService,
    (string) $config->get('app.timezone', 'Europe/Berlin'),
    $calendarPolicyService,
    new UserWorkdayPolicy()
);

$monitoringDir = $options === [] ? getenv('TIMEAPP_CONNECT_WORKER_STATUS_DIR') : false;
$monitoringStatus = 'error';
try {
    $summary = $reminderService->sendDueReminders(null, $dryRun);
    fwrite(STDOUT, json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
    $exitCode = ($summary['errors'] ?? 0) > 0 ? 1 : 0;
    if (!$summary['enabled']) {
        $monitoringStatus = 'not_applicable';
    } elseif ($exitCode === 0 && !$summary['configuration_error']) {
        $monitoringStatus = 'ok';
    }
} finally {
    if (is_string($monitoringDir) && $monitoringDir !== '') {
        ConnectStatusEvidence::write($monitoringDir, 'push-reminders', $monitoringStatus, time());
    }
}
exit($exitCode);
