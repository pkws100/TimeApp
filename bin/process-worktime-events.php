<?php

declare(strict_types=1);

use App\Config\ConfigRepository;
use App\Config\EnvironmentLoader;
use App\Domain\Push\PushNotificationService;
use App\Domain\Push\PushSettingsService;
use App\Domain\Push\PushSubscriptionService;
use App\Domain\Settings\CompanySettingsService;
use App\Domain\Settings\DatabaseSettingsManager;
use App\Domain\Timesheets\AppTimesheetSyncService;
use App\Domain\Timesheets\PausePolicyService;
use App\Domain\Timesheets\TimesheetCalculator;
use App\Domain\Timesheets\TimesheetPauseService;
use App\Domain\Timesheets\WorkdayStateCalculator;
use App\Domain\WorkTime\WorkTimeCoreReminderService;
use App\Domain\WorkTime\WorkTimeEventService;
use App\Domain\WorkTime\WorkTimePolicyService;
use App\Domain\WorkTime\WorkTimePresenceService;
use App\Domain\WorkTime\WorkTimePreviewService;
use App\Domain\WorkTime\WorkTimePushChannel;
use App\Domain\WorkTime\WorkTimeReconciliationQueue;
use App\Infrastructure\Database\DatabaseConnection;
use App\Infrastructure\Monitoring\ConnectStatusEvidence;

require_once __DIR__ . '/../bootstrap/autoload.php';
(new EnvironmentLoader())->load(base_path('.env'));
$options = getopt('', ['dry-run', 'full-reconcile', 'user-id:', 'batch-size:', 'help']);
if (isset($options['help'])) {
    fwrite(STDOUT, "Usage: php bin/process-worktime-events.php [--dry-run] [--batch-size=100] [--full-reconcile] [--user-id=ID]\nNormal runs process only dirty work in a bounded batch. --full-reconcile explicitly enqueues the relevant complete history. --user-id only scopes that maintenance request. Dry-run performs no writes or sends.\n");
    exit(0);
}
$config = ConfigRepository::load(['app', 'database', 'uploads', 'push']);
date_default_timezone_set('Europe/Berlin');
$settings = new DatabaseSettingsManager($config->get('database.connections.mysql', []), (string) $config->get('database.override_file'));
$connection = new DatabaseConnection($settings->current());
$policies = new WorkTimePolicyService($connection, (bool) env('WORK_TIME_WINDOWS_ENABLED', false));
$pauses = new TimesheetPauseService($connection, new PausePolicyService($connection));
$sync = new AppTimesheetSyncService($connection, new TimesheetCalculator(), new CompanySettingsService($connection, $config->get('uploads', [])), new WorkdayStateCalculator());
$sync->setWorkTimePresenceService(new WorkTimePresenceService($connection, $policies));
$sync->setPauseService($pauses);
$subscriptions = new PushSubscriptionService($connection);
$pushSettings = new PushSettingsService($connection, $config->get('push', []));
$push = new PushNotificationService($connection, $pushSettings, $subscriptions);
$previews = new WorkTimePreviewService($connection, $policies);
$previews->setPauseService($pauses);
$queue = new WorkTimeReconciliationQueue($connection, $previews, $policies);
$service = new WorkTimeEventService(
    $connection,
    $policies,
    $sync,
    new WorkTimePushChannel($subscriptions, $push),
    previews: $previews,
    coreReminders: new WorkTimeCoreReminderService($connection, $policies, $pushSettings),
);
$service->setReconciliationQueue($queue);
$monitoringDir = is_array($options) && array_diff(array_keys($options), ['batch-size']) === []
    ? getenv('TIMEAPP_CONNECT_WORKER_STATUS_DIR')
    : false;
if (is_string($monitoringDir) && $monitoringDir !== '') {
    $databaseState = 'error';
    try {
        $databaseState = (string) $connection->fetchColumn('SELECT 1') === '1' ? 'ok' : 'error';
    } catch (Throwable) {
        // The regular worker still handles its database failure independently.
    }
    ConnectStatusEvidence::write($monitoringDir, 'db', $databaseState, time());
}
$monitoringStatus = 'error';
$exitCode = 1;
try {
    $batchSize = filter_var($options['batch-size'] ?? 100, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    $userId = isset($options['user-id']) ? filter_var($options['user-id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
    if ($batchSize === false || $userId === false || ($userId !== null && !isset($options['full-reconcile']))) {
        throw new InvalidArgumentException('Invalid maintenance user or batch size; --user-id requires --full-reconcile.');
    }
    $dryRun = array_key_exists('dry-run', $options);
    $full = isset($options['full-reconcile']) ? $queue->enqueueFullReconciliation($userId, $dryRun) : null;
    $summary = $service->process($dryRun, null, $batchSize);
    if ($full !== null) { $summary['full_reconciliation_enqueued'] = $full; }
    fwrite(STDOUT, json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
    $exitCode = ($summary['errors'] ?? 0) > 0 || ($summary['failed'] ?? 0) > 0 || ($summary['uncertain'] ?? 0) > 0 ? 1 : 0;
    if ($summary['locked']) {
        // A concurrent run still owns the previous status.
        $monitoringStatus = null;
    } elseif (!$summary['enabled']) {
        $monitoringStatus = 'not_applicable';
    } elseif ($exitCode === 0) {
        $monitoringStatus = 'ok';
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'Work-time worker failed: ' . get_class($exception) . PHP_EOL);
}
if (is_string($monitoringDir) && $monitoringDir !== '' && $monitoringStatus !== null) {
    ConnectStatusEvidence::write($monitoringDir, 'worktime', $monitoringStatus, time());
}
exit($exitCode);
