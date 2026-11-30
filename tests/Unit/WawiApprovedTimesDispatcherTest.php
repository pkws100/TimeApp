<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Infrastructure\Integrations\WawiApprovedTimesDispatcher;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WawiApprovedTimesDispatcherTest extends TestCase
{
    private const SCOPE = ['tenant' => 'synthetic', 'source' => 'phase2a'];
    private const SOURCE_URL = 'http://127.0.0.1:18081/api/v1/integrations/wawi/approved-times';
    private const WA_WI_URL = 'https://dev.example.invalid/import-test/api/timeapp/v1';

    public function testReadsWaWiCursorAndOnlyAdvancesOnConfirmedImport(): void
    {
        $dispatcher = $this->dispatcher();
        $entry = $this->entry(7);
        $correction = $this->entry(11, 2);
        $responses = [
            ['GET', self::WA_WI_URL . '/cursor', null, ['next_after' => 4]],
            ['GET', self::SOURCE_URL . '?after=4&limit=100', null, ['events' => [$entry], 'next_after' => 7]],
            ['POST', self::WA_WI_URL . '/import', [$entry], ['accepted' => 0, 'duplicates' => 1, 'next_after' => 10]],
            ['GET', self::SOURCE_URL . '?after=10&limit=100', null, ['events' => [$correction], 'next_after' => 11]],
            ['POST', self::WA_WI_URL . '/import', [$correction], ['accepted' => 1, 'duplicates' => 0, 'next_after' => 11]],
            ['GET', self::SOURCE_URL . '?after=11&limit=100', null, ['events' => [], 'next_after' => 11]],
        ];
        $result = $dispatcher->run(function (string $method, string $url, array $headers, ?string $payload) use (&$responses): array {
            [$expectedMethod, $expectedUrl, $events, $response] = array_shift($responses);
            self::assertSame($expectedMethod, $method);
            self::assertSame($expectedUrl, $url);
            self::assertContains('X-PKWS-Tenant: synthetic', $headers);
            self::assertContains('X-PKWS-Source: phase2a', $headers);
            $testToken = str_repeat(str_starts_with($url, self::SOURCE_URL) ? 'a' : 'b', 64);
            self::assertContains('Authorization: Bearer ' . $testToken, $headers);
            if ($events !== null) {
                self::assertSame(self::SCOPE + ['events' => $events], json_decode($payload, true, 8, JSON_THROW_ON_ERROR));
            } else {
                self::assertNull($payload);
            }
            return $this->response(self::SCOPE + $response);
        });

        self::assertSame(['status' => 'ok', 'next_after' => 11, 'accepted' => 1, 'duplicates' => 1, 'pages' => 2], $result);
        self::assertSame([], $responses);
    }

    public function testConflictAndRedirectNeverReadAnotherPageAndNeverExposePeerText(): void
    {
        $dispatcher = $this->dispatcher();
        $calls = 0;
        $result = $dispatcher->run(function () use (&$calls): array {
            return match (++$calls) {
                1 => $this->response(self::SCOPE + ['next_after' => 0]),
                2 => $this->response(self::SCOPE + ['events' => [$this->entry(1)], 'next_after' => 1]),
                3 => $this->response(['error' => 'mapping_missing', 'sequence' => 1, 'warning' => 'private test data'], 409),
                default => self::fail('No request may follow a conflict.'),
            };
        });

        self::assertSame([
            'status' => 'conflict', 'http_status' => 409, 'sequence' => 1, 'reason' => 'mapping_missing',
            'endpoint' => 'receiver_import', 'next_after' => 0, 'accepted' => 0, 'duplicates' => 0, 'pages' => 0,
        ], $result);
        self::assertSame(3, $calls);

        $calls = 0;
        $redirect = $dispatcher->run(function () use (&$calls): array {
            ++$calls;
            return $this->response(['error' => 'private URL text'], 307);
        });
        self::assertSame(1, $calls);
        self::assertSame('http_error', $redirect['status']);
        self::assertSame(307, $redirect['http_status']);
    }

    public function testRejectsSourceScopeAndUnknownEventFieldsBeforePosting(): void
    {
        $dispatcher = $this->dispatcher();
        foreach ([
            ['tenant' => 'other'] + self::SCOPE + ['next_after' => 0, 'events' => []],
            self::SCOPE + ['next_after' => 1, 'events' => [$this->entry(1) + ['employee_name' => 'synthetic redaction probe']]],
            self::SCOPE + ['next_after' => 9, 'events' => [$this->entry(1)]],
            self::SCOPE + ['next_after' => 0, 'events' => [$this->entry(0)]],
        ] as $reply) {
            $calls = 0;
            $result = $dispatcher->run(function () use (&$calls, $reply): array {
                return match (++$calls) {
                    1 => $this->response(self::SCOPE + ['next_after' => 0]),
                    2 => $this->response($reply),
                    default => self::fail('Failed source validation must not send to WaWi.'),
                };
            });
            self::assertSame('invalid_response', $result['status']);
            self::assertSame('source', $result['endpoint']);
            self::assertSame(2, $calls);
        }
    }

    #[DataProvider('invalidConfigurations')]
    public function testRejectsInsecureConfiguration(array $override): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->dispatcher($override);
    }

    public static function invalidConfigurations(): array
    {
        return [
            'target TLS cannot be waived' => [['receiver_base_url' => 'http://127.0.0.1:443']],
            'public source needs TLS' => [['source_base_url' => 'http://example.invalid']],
            'exact source loopback' => [['source_base_url' => 'http://127.0.0.2']],
            'no implicit loopback waiver' => [['allow_loopback_source_http' => false]],
            'no target query credentials' => [['receiver_base_url' => 'https://example.invalid/?token=bad']],
            'no path traversal' => [['source_base_url' => 'https://example.invalid/../internal']],
            'separate service tokens' => [['source_token' => str_repeat('b', 64)]],
        ];
    }

    public function testV2DispatchesProofAndKeepsReceiverCursor(): void
    {
        $dispatcher = $this->dispatcher(['protocol_version' => 2]);
        $proof = ['basis' => 'final_closure_pause_evidence', 'actual_work_minutes' => 60, 'accounted_work_minutes' => null];
        $event = $this->entry(6) + ['work_evidence' => $proof];
        $calls = 0;
        $result = $dispatcher->run(function (string $method, string $url, array $headers, ?string $payload) use (&$calls, $event): array {
            self::assertStringContainsString('/v2/', $url);
            return match (++$calls) {
                1 => $this->response(self::SCOPE + ['next_after' => 5]),
                2 => $this->response(self::SCOPE + ['next_after' => 6, 'events' => [$event]]),
                3 => (function () use ($method, $payload, $event): array {
                    self::assertSame('POST', $method);
                    self::assertSame([$event], json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['events']);
                    return $this->response(self::SCOPE + ['next_after' => 6, 'accepted' => 1, 'duplicates' => 0]);
                })(),
                4 => $this->response(self::SCOPE + ['next_after' => 6, 'events' => []]),
                default => self::fail('Unexpected request after committed cursor.'),
            };
        });
        self::assertSame(['status' => 'ok', 'next_after' => 6, 'accepted' => 1, 'duplicates' => 0, 'pages' => 1], $result);
    }

    public function testBoundsPagesPerRun(): void
    {
        $dispatcher = $this->dispatcher();
        $last = 0;
        $result = $dispatcher->run(function (string $method, string $url) use (&$last): array {
            if (str_ends_with($url, '/cursor')) {
                return $this->response(self::SCOPE + ['next_after' => 0]);
            }
            if ($method === 'POST') {
                ++$last;
                return $this->response(self::SCOPE + ['accepted' => 1, 'duplicates' => 0, 'next_after' => $last]);
            }
            return $this->response(self::SCOPE + ['events' => [$this->entry($last + 1)], 'next_after' => $last + 1]);
        });
        self::assertSame(['status' => 'page_limit', 'next_after' => 10, 'accepted' => 10, 'duplicates' => 0, 'pages' => 10], $result);
    }

    private function dispatcher(array $override = []): WawiApprovedTimesDispatcher
    {
        $config = $override + self::SCOPE + [
            'source_base_url' => 'http://127.0.0.1:18081',
            'receiver_base_url' => 'https://dev.example.invalid/import-test/',
            'source_token' => str_repeat('a', 64),
            'import_token' => str_repeat('b', 64),
            'allow_loopback_source_http' => true,
        ];
        $path = tempnam(sys_get_temp_dir(), 'timeapp-wawi-sync-');
        self::assertIsString($path);
        try {
            file_put_contents($path, json_encode($config, JSON_THROW_ON_ERROR));
            return WawiApprovedTimesDispatcher::fromPrivateFile($path, dirname(__DIR__, 2));
        } finally {
            unlink($path);
        }
    }

    private function entry(int $sequence, int $revision = 1): array
    {
        return [
            'sequence' => $sequence, 'external_id' => 'timesheet:5', 'revision' => $revision, 'operation' => 'upsert',
            'project_ref' => 'project:9', 'worker_ref' => 'user:2', 'work_date' => '2026-11-28', 'minutes' => 45,
        ];
    }

    private function response(array $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => json_encode($body, JSON_THROW_ON_ERROR)];
    }
}
