<?php

declare(strict_types=1);

use App\Infrastructure\Integrations\WawiApprovedTimesDispatcher;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

if ($argc !== 1) {
    fwrite(STDERR, "Usage: php bin/wawi-approved-times-sync.php\n");
    exit(2);
}

$configuration = getenv('PKWS_WAWI_SYNC_CONFIG_FILE');
if ($configuration === false || $configuration === '') {
    fwrite(STDOUT, "{\"status\":\"not_configured\"}\n");
    exit(0);
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
$root = dirname(__DIR__);
require_once $root . '/src/Infrastructure/Integrations/WawiApprovedTimesDispatcher.php';

try {
    $dispatcher = WawiApprovedTimesDispatcher::fromPrivateFile($configuration, $root);
    $result = $dispatcher->run();
} catch (InvalidArgumentException) {
    $result = ['status' => 'invalid_configuration'];
} catch (Throwable) {
    $result = ['status' => 'sync_error'];
}

fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL);
exit(in_array($result['status'], ['ok', 'page_limit'], true) ? 0 : 1);
