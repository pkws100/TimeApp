<?php

declare(strict_types=1);

// This file is also usable in the separate PK-WS Connect image.
return static function (): array {
    $checks = [];
    $appOrigin = getenv('TIMEAPP_CONNECT_APP_ORIGIN');
    if (is_string($appOrigin) && $appOrigin !== '') {
        $checks['app'] = 'unknown';
        // Restrict the probe to the isolated Compose service or the native loopback listener.
        if (preg_match('~\Ahttps?://(?:timeapp-web|127\.0\.0\.1|\[::1\])(?::([1-9][0-9]{0,4}))?\z~', $appOrigin, $parts) === 1
            && (!isset($parts[1]) || (int) $parts[1] <= 65535) && function_exists('curl_init')) {
            $curl = curl_init($appOrigin . '/app/login');
            if ($curl !== false) {
                $body = '';
                $options = [
                    CURLOPT_CONNECTTIMEOUT_MS => 800,
                    CURLOPT_TIMEOUT_MS => 2200,
                    CURLOPT_NOSIGNAL => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROXY => '',
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                        if (strlen($body) + strlen($chunk) > 16384) {
                            return 0;
                        }

                        $body .= $chunk;

                        return strlen($chunk);
                    },
                ];
                if (defined('CURLOPT_PROTOCOLS_STR')) {
                    $options[CURLOPT_PROTOCOLS_STR] = 'HTTP,HTTPS';
                } else {
                    $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
                }
                try {
                    $ok = curl_setopt_array($curl, $options) && curl_exec($curl) === true;
                    $checks['app'] = $ok && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200
                        && str_contains($body, 'data-app-route="/app/login"') && str_contains($body, 'id="appRoot"')
                        ? 'ok' : 'error';
                } finally {
                    curl_close($curl);
                }
            }
        }
    }

    $readEvidence = static function (string $directory, string $check, int $maxAge, int $now): string {
        $statusFile = $directory . '/' . $check . '.json';
        clearstatcache(true, $statusFile);
        if (is_link($directory) || is_link($statusFile) || !is_file($statusFile)) {
            return 'unknown';
        }
        $bytes = @file_get_contents($statusFile, false, null, 0, 257);
        $status = is_string($bytes) && strlen($bytes) <= 256 ? json_decode($bytes, true, 4) : null;
        if (!is_array($status) || count($status) !== 2
            || !is_int($status['observed_at'] ?? null) || $status['observed_at'] <= 0
            || $status['observed_at'] > $now
            || !in_array($status['status'] ?? null, ['ok', 'error', 'not_applicable'], true)) {
            return 'unknown';
        }

        return $now - $status['observed_at'] > $maxAge ? 'warning' : $status['status'];
    };

    $now = time();
    $statusDir = getenv('TIMEAPP_CONNECT_WORKER_STATUS_DIR');
    if (is_string($statusDir) && $statusDir !== '') {
        $checks['db'] = $readEvidence($statusDir, 'db', 180, $now);
        if ($checks['db'] === 'not_applicable') {
            $checks['db'] = 'unknown';
        }
        $checks['time_worker'] = $readEvidence($statusDir, 'worktime', 180, $now);
        // Even when work-time policy is off, the scheduled job confirms its cycle.
        $checks['scheduler'] = $checks['time_worker'] === 'not_applicable' ? 'ok' : $checks['time_worker'];
    }

    $reminders = getenv('TIMEAPP_CONNECT_REMINDER_WORKERS');
    if ($reminders === 'disabled') {
        $checks['reminders'] = 'not_applicable';
    } elseif (is_string($reminders) && $reminders !== '') {
        $checks['reminders'] = 'unknown';
        $workers = explode(',', $reminders);
        if (is_string($statusDir) && $statusDir !== '' && array_diff($workers, ['push', 'personnel']) === []) {
            $states = [];
            foreach (array_unique($workers) as $worker) {
                $state = $readEvidence($statusDir, $worker . '-reminders', $worker === 'push' ? 900 : 172800, $now);
                $states[$state === 'not_applicable' ? 'unknown' : $state] = true;
            }
            foreach (['error', 'warning', 'unknown', 'ok'] as $state) {
                if (isset($states[$state])) {
                    $checks['reminders'] = $state;
                    break;
                }
            }
        }
    }

    return ['checks' => $checks, 'capabilities' => array_keys($checks)];
};
