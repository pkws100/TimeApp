<?php

declare(strict_types=1);

return [
    'name' => (string) env('APP_NAME', 'Baustellen Zeiterfassung'),
    'env' => (string) env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    'url' => (string) env('APP_URL', 'http://localhost'),
    'timezone' => (string) env('APP_TIMEZONE', 'Europe/Berlin'),
    'appointments_calendar_share_project' => env('APPOINTMENTS_CALENDAR_SHARE_PROJECT', false) === true,
    'locale' => (string) env('APP_LOCALE', 'de'),
    'fallback_locale' => (string) env('APP_FALLBACK_LOCALE', 'de'),
    'storage_root' => storage_path(),
    'settings_encryption_key' => (string) env('SETTINGS_ENCRYPTION_KEY', (string) env('APP_SECRET', '')),
    'work_time_windows_enabled' => (bool) env('WORK_TIME_WINDOWS_ENABLED', false),
    'payroll_preparation_enabled' => (bool) env('PAYROLL_PREPARATION_ENABLED', false),
];
