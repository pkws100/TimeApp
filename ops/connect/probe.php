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

    $statusDir = getenv('TIMEAPP_CONNECT_WORKER_STATUS_DIR');
    if (is_string($statusDir) && $statusDir !== '') {
        $checks['time_worker'] = 'unknown';
        $statusFile = $statusDir . '/worktime.json';
        clearstatcache(true, $statusFile);
        if (!is_link($statusFile) && is_file($statusFile)) {
            $bytes = @file_get_contents($statusFile, false, null, 0, 257);
            if (is_string($bytes) && strlen($bytes) <= 256) {
                $status = json_decode($bytes, true, 4);
                $now = time();
                if (is_array($status) && count($status) === 2
                    && is_int($status['observed_at'] ?? null) && $status['observed_at'] > 0
                    && $status['observed_at'] <= $now
                    && in_array($status['status'] ?? null, ['ok', 'error', 'not_applicable'], true)) {
                    $checks['time_worker'] = $now - $status['observed_at'] > 180 ? 'warning' : $status['status'];
                }
            }
        }
    }

    return ['checks' => $checks, 'capabilities' => array_keys($checks)];
};
