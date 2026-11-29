<?php

declare(strict_types=1);

namespace App\Domain\Exports;

final class ApprovedTimeExportConfiguration
{
    private function __construct(
        public readonly string $tenant,
        public readonly string $source,
        public readonly string $database,
        public readonly string $tokenHash,
        public readonly ?string $trustedProxy,
        public readonly bool $allowLoopbackHttp
    ) {
    }

    public static function load(string $file, string ...$webRoots): ?self
    {
        if ($file === '' || preg_match('~\A(?:[A-Za-z]:[\\\\/]|/)~', $file) !== 1 || str_contains($file, "\0")) {
            return null;
        }
        $canonical = realpath($file);
        if ($canonical === false || !is_file($canonical)) {
            return null;
        }
        foreach ($webRoots as $webRoot) {
            $root = $webRoot === '' ? false : realpath($webRoot);
            if ($root !== false) {
                $path = str_replace('\\', '/', $canonical);
                $prefix = rtrim(str_replace('\\', '/', $root), '/') . '/';
                if ((DIRECTORY_SEPARATOR === '\\' && str_starts_with(strtolower($path), strtolower($prefix)))
                    || str_starts_with($path, $prefix)) {
                    return null;
                }
            }
        }

        $raw = @file_get_contents($canonical, false, null, 0, 4097);
        if (!is_string($raw) || strlen($raw) > 4096) {
            return null;
        }
        $config = json_decode($raw, true, 4);
        if (!is_array($config)
            || array_diff(array_keys($config), ['tenant', 'source', 'database', 'token_sha256', 'trusted_proxy', 'allow_loopback_http'])
            || !self::matches($config['tenant'] ?? null, '/\A[a-z0-9][a-z0-9_-]{0,63}\z/D')
            || !self::matches($config['source'] ?? null, '/\A[a-z0-9][a-z0-9_-]{0,63}\z/D')
            || !self::matches($config['database'] ?? null, '/\A[A-Za-z0-9_-]{1,64}\z/D')
            || !self::matches($config['token_sha256'] ?? null, '/\A[0-9a-f]{64}\z/D')
            || (array_key_exists('trusted_proxy', $config)
                && (!is_string($config['trusted_proxy']) || !filter_var($config['trusted_proxy'], FILTER_VALIDATE_IP)))
            || (array_key_exists('allow_loopback_http', $config) && !is_bool($config['allow_loopback_http']))) {
            return null;
        }

        return new self($config['tenant'], $config['source'], $config['database'], $config['token_sha256'],
            $config['trusted_proxy'] ?? null, $config['allow_loopback_http'] ?? false);
    }

    private static function matches(mixed $value, string $pattern): bool
    {
        return is_string($value) && preg_match($pattern, $value) === 1;
    }
}
