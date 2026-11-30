<?php

declare(strict_types=1);

namespace App\Infrastructure\Monitoring;

use Throwable;

final class ConnectStatusEvidence
{
    public static function write(string $directory, string $check, string $status, int $now): void
    {
        $temporary = null;
        $stream = null;
        try {
            // Only a separately provisioned directory may hold the evidence.
            if ($directory === '' || str_contains($directory, "\0") || is_link($directory)
                || !in_array($check, ['worktime', 'db', 'push-reminders', 'personnel-reminders'], true)
                || !in_array($status, ['ok', 'error', 'not_applicable'], true) || $now <= 0) {
                return;
            }
            $path = realpath($directory);
            if ($path === false || !str_starts_with($path, '/') || !is_dir($path)
                || $path !== rtrim($directory, '/')) {
                return;
            }
            $tree = dirname(__DIR__, 3);
            if ($path === $tree || str_starts_with($path, $tree . '/')) {
                return;
            }
            $permissions = @fileperms($path);
            if ($permissions === false || ($permissions & 0022) !== 0) {
                return;
            }
            $file = $path . '/' . $check . '.json';
            if (is_link($file)) {
                return;
            }
            $candidate = $path . '/.connect-evidence-' . bin2hex(random_bytes(12));
            $data = json_encode(['observed_at' => $now, 'status' => $status], JSON_THROW_ON_ERROR) . "\n";
            $mask = umask(0027);
            try {
                $stream = @fopen($candidate, 'xb');
            } finally {
                umask($mask);
            }
            if ($stream === false) {
                return;
            }
            $temporary = $candidate;
            if (@fwrite($stream, $data) !== strlen($data) || !@fflush($stream)) {
                return;
            }
            fclose($stream);
            $stream = null;
            if (@rename($temporary, $file)) {
                $temporary = null;
            }
        } catch (Throwable) {
            // Evidence is optional and must never change the operational worker's outcome.
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if ($temporary !== null) {
                @unlink($temporary);
            }
        }
    }
}
