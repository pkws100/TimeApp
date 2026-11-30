<?php

declare(strict_types=1);

namespace App\Infrastructure\Integrations;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class WawiApprovedTimesDispatcher
{
    private const PAGE_SIZE = 100;
    private const PAGE_LIMIT = 10;
    private const MAX_RESPONSE_BYTES = 262144;
    private const EVENT_KEYS = ['sequence', 'external_id', 'revision', 'operation', 'project_ref', 'worker_ref', 'work_date', 'minutes'];

    private function __construct(private array $config)
    {
    }

    public static function fromPrivateFile(string $path, string $appRoot): self
    {
        if (!preg_match('~\A(?:[A-Za-z]:[/\\\\]|/)~D', $path) || str_contains($path, "\0")) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        $file = realpath($path);
        $root = realpath($appRoot);
        if ($file === false || $root === false || !is_file($file) || !is_readable($file)) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            $checkFile = strtolower($file);
            $checkRoot = strtolower($root);
        } else {
            $mode = fileperms($file);
            if ($mode === false || ($mode & 0077) !== 0) {
                throw new InvalidArgumentException('invalid_configuration');
            }
            $checkFile = $file;
            $checkRoot = $root;
        }
        if (str_starts_with($checkFile, rtrim($checkRoot, '/\\') . DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException('invalid_configuration');
        }

        $raw = @file_get_contents($file, false, null, 0, 16385);
        if (!is_string($raw) || strlen($raw) > 16384) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        try {
            $config = json_decode($raw, true, 6, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        if (!is_array($config)) {
            throw new InvalidArgumentException('invalid_configuration');
        }

        $required = ['tenant', 'source', 'source_base_url', 'receiver_base_url', 'source_token', 'import_token'];
        $optional = ['allow_loopback_source_http', 'ca_file', 'protocol_version'];
        $keys = array_keys($config);
        if (array_diff($required, $keys) || array_diff($keys, [...$required, ...$optional])) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        foreach (['tenant', 'source'] as $key) {
            if (!is_string($config[$key]) || !preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/D', $config[$key])) {
                throw new InvalidArgumentException('invalid_configuration');
            }
        }
        foreach (['source_token', 'import_token'] as $key) {
            if (!is_string($config[$key]) || !preg_match('/\A[a-f0-9]{64}\z/D', $config[$key])) {
                throw new InvalidArgumentException('invalid_configuration');
            }
        }
        if (hash_equals($config['source_token'], $config['import_token'])
            || (array_key_exists('allow_loopback_source_http', $config) && !is_bool($config['allow_loopback_source_http']))) {
            throw new InvalidArgumentException('invalid_configuration');
        }

        $config += ['protocol_version' => 1];
        if (!in_array($config['protocol_version'], [1, 2], true)) {
            throw new InvalidArgumentException('invalid_configuration');
        }

        $config['source_base_url'] = self::baseUrl($config['source_base_url'], ($config['allow_loopback_source_http'] ?? false));
        $config['receiver_base_url'] = self::baseUrl($config['receiver_base_url'], false);
        if (array_key_exists('ca_file', $config)) {
            $caFile = $config['ca_file'];
            if (!is_string($caFile) || !preg_match('~\A(?:[A-Za-z]:[/\\\\]|/)~D', $caFile)
                || str_contains($caFile, "\0") || !(is_file($caFile) && is_readable($caFile))) {
                throw new InvalidArgumentException('invalid_configuration');
            }
            $config['ca_file'] = realpath($caFile);
            if ($config['ca_file'] === false || $config['ca_file'] === $file) {
                throw new InvalidArgumentException('invalid_configuration');
            }
        }
        return new self($config);
    }

    private static function baseUrl(mixed $value, bool $allowLoopbackHttp): string
    {
        if (!is_string($value) || strlen($value) > 1024
            || preg_match('#\A(https?)://([A-Za-z0-9.-]+|\[[A-Fa-f0-9:]+\])(?::([0-9]+))?((?:/[A-Za-z0-9_.~-]+)*)/?\z#D', $value, $parts) !== 1) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        [, $scheme, $host, $port, $path] = $parts;
        if (($port !== '' && ((int) $port < 1 || (int) $port > 65535 || strlen($port) > 5))
            || in_array('.', explode('/', $path), true) || in_array('..', explode('/', $path), true)
            || ($scheme === 'http' && (!$allowLoopbackHttp || !in_array($host, ['127.0.0.1', '[::1]'], true)))) {
            throw new InvalidArgumentException('invalid_configuration');
        }
        return rtrim($value, '/');
    }

    /**
     * Run a bounded synchronization. Only the receiver's committed cursor controls the next read.
     * A supplied requester is an isolated test adapter with the same status/body result as cURL.
     */
    public function run(?callable $requester = null): array
    {
        $requester ??= $this->request(...);
        $scope = ['tenant' => $this->config['tenant'], 'source' => $this->config['source']];
        $progress = ['next_after' => null, 'accepted' => 0, 'duplicates' => 0, 'pages' => 0];
        $endpoint = 'receiver_cursor';

        try {
            $cursor = $this->call($requester, $endpoint);
            $this->assertScope($cursor, $scope);
            $after = $cursor['next_after'];
            $progress['next_after'] = $after;

            for ($page = 0; $page < self::PAGE_LIMIT; ++$page) {
                $endpoint = 'source';
                $source = $this->call($requester, $endpoint, $after);
                $this->assertScope($source, $scope);
                $events = $source['events'] ?? null;
                if (!is_array($events) || !array_is_list($events) || count($events) > self::PAGE_SIZE) {
                    throw new RuntimeException('invalid_response');
                }
                $last = $after;
                foreach ($events as $event) {
                    $this->assertEvent($event, $last);
                    $last = $event['sequence'];
                }
                if ($source['next_after'] !== $last) {
                    throw new RuntimeException('invalid_response');
                }
                if ($events === []) {
                    return ['status' => 'ok'] + $progress;
                }

                $endpoint = 'receiver_import';
                $result = $this->call($requester, $endpoint, 0, $scope + ['events' => $events]);
                $this->assertScope($result, $scope);
                $accepted = $result['accepted'] ?? null;
                $duplicates = $result['duplicates'] ?? null;
                if (!$this->isCount($accepted, count($events)) || !$this->isCount($duplicates, count($events))
                    || $accepted + $duplicates !== count($events) || $result['next_after'] < $last) {
                    throw new RuntimeException('invalid_response');
                }
                $after = $result['next_after'];
                $progress['next_after'] = $after;
                $progress['accepted'] += $accepted;
                $progress['duplicates'] += $duplicates;
                ++$progress['pages'];
            }

            return ['status' => 'page_limit'] + $progress;
        } catch (WawiApprovedTimesDispatchFailure $failure) {
            return $failure->result + ['endpoint' => $endpoint] + $progress;
        } catch (RuntimeException $failure) {
            $status = $failure->getMessage() === 'invalid_response' ? 'invalid_response' : 'transport_error';
            return ['status' => $status, 'endpoint' => $endpoint] + $progress;
        }
    }

    private function call(callable $requester, string $endpoint, int $after = 0, ?array $body = null): array
    {
        $source = $endpoint === 'source';
        $method = $endpoint === 'receiver_import' ? 'POST' : 'GET';
        $base = $this->config[$source ? 'source_base_url' : 'receiver_base_url'];
        $version = 'v' . $this->config['protocol_version'];
        $path = match ($endpoint) {
            'source' => '/api/' . $version . '/integrations/wawi/approved-times?after=' . $after . '&limit=' . self::PAGE_SIZE,
            'receiver_cursor' => '/api/timeapp/' . $version . '/cursor',
            'receiver_import' => '/api/timeapp/' . $version . '/import',
        };
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $this->config[$source ? 'source_token' : 'import_token'],
            'X-PKWS-Tenant: ' . $this->config['tenant'],
            'X-PKWS-Source: ' . $this->config['source'],
        ];
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        $response = $requester($method, $base . $path, $headers, $payload);
        if (!is_array($response) || !isset($response['status'], $response['body'])
            || !is_int($response['status']) || !is_string($response['body'])) {
            throw new RuntimeException('invalid_response');
        }
        $status = $response['status'];
        if ($status < 100 || $status > 599) {
            throw new RuntimeException('transport_error');
        }
        try {
            $decoded = json_decode($response['body'], true, 12, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }

        if ($status < 200 || $status >= 300) {
            $failure = ['status' => $status === 409 ? 'conflict' : 'http_error', 'http_status' => $status];
            if ($status === 409 && $endpoint === 'receiver_import' && is_array($decoded)) {
                if (is_int($decoded['sequence'] ?? null) && $decoded['sequence'] > 0) {
                    $failure['sequence'] = $decoded['sequence'];
                }
                if (in_array($decoded['error'] ?? null, ['mapping_missing', 'mapping_invalid', 'sequence_conflict', 'revision_conflict', 'entry_conflict'], true)) {
                    $failure['reason'] = $decoded['error'];
                }
            }
            throw new WawiApprovedTimesDispatchFailure($failure);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('invalid_response');
        }
        return $decoded;
    }

    private function assertScope(array $response, array $expected): void
    {
        if (($response['tenant'] ?? null) !== $expected['tenant'] || ($response['source'] ?? null) !== $expected['source']
            || !isset($response['next_after']) || !is_int($response['next_after']) || $response['next_after'] < 0) {
            throw new RuntimeException('invalid_response');
        }
    }

    private function assertEvent(mixed $event, int $after): void
    {
        if (!is_array($event)) {
            throw new RuntimeException('invalid_response');
        }
        $keys = self::EVENT_KEYS;
        if ($this->config['protocol_version'] === 2 && array_key_exists('work_evidence', $event)) {
            $keys[] = 'work_evidence';
            $proof = $event['work_evidence'];
            if (($event['operation'] ?? null) !== 'upsert' || ($event['revision'] ?? null) !== 1
                || !is_array($proof) || count($proof) !== 3
                || ($proof['basis'] ?? null) !== 'final_closure_pause_evidence'
                || !$this->isCount($proof['actual_work_minutes'] ?? null, 1440)
                || !array_key_exists('accounted_work_minutes', $proof) || $proof['accounted_work_minutes'] !== null) {
                throw new RuntimeException('invalid_response');
            }
        }
        if (count($event) !== count($keys) || array_diff($keys, array_keys($event))) {
            throw new RuntimeException('invalid_response');
        }
        if (!is_int($event['sequence']) || $event['sequence'] <= $after || !is_int($event['revision']) || $event['revision'] < 1
            || !$this->isRef($event['external_id'], 'timesheet') || !$this->isRef($event['project_ref'], 'project')
            || !$this->isRef($event['worker_ref'], 'user') || !is_string($event['work_date'])
            || !preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D', $event['work_date'], $date)
            || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])
            || !is_int($event['minutes']) || !match ($event['operation']) {
                'upsert' => $event['minutes'] >= 1 && $event['minutes'] <= 1440,
                'void' => $event['minutes'] === 0,
                default => false,
            }) {
            throw new RuntimeException('invalid_response');
        }
    }

    private function isRef(mixed $value, string $prefix): bool
    {
        return is_string($value) && preg_match('/\A' . $prefix . ':([1-9][0-9]{0,9})\z/D', $value, $parts)
            && (int) $parts[1] <= 4294967295;
    }

    private function isCount(mixed $value, int $max): bool
    {
        return is_int($value) && $value >= 0 && $value <= $max;
    }

    private function request(string $method, string $url, array $headers, ?string $payload): array
    {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('transport_error');
        }
        $body = '';
        $protocol = str_starts_with($url, 'https://') ? 'https' : 'http';
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[constant('CURLOPT_PROTOCOLS_STR')] = $protocol;
        } else {
            $options[CURLOPT_PROTOCOLS] = $protocol === 'https' ? CURLPROTO_HTTPS : CURLPROTO_HTTP;
        }
        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = $payload;
        }
        if (isset($this->config['ca_file'])) {
            $options[CURLOPT_CAINFO] = $this->config['ca_file'];
        }

        try {
            if (!curl_setopt_array($curl, $options) || curl_exec($curl) === false) {
                throw new RuntimeException('transport_error');
            }
            return ['status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => $body];
        } finally {
            curl_close($curl);
        }
    }
}

/** Safe machine output for an unexpected HTTP status. Response text is never retained. */
final class WawiApprovedTimesDispatchFailure extends RuntimeException
{
    public function __construct(public readonly array $result)
    {
        parent::__construct('http_error');
    }
}
