<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Exports\ApprovedTimeExportService;
use App\Http\Request;
use App\Http\Response;
use RuntimeException;

final class ApprovedTimeFeedController
{
    public const PATH = '/api/v1/integrations/wawi/approved-times';
    public const PATH_V2 = '/api/v2/integrations/wawi/approved-times';
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(private ?ApprovedTimeExportService $export)
    {
    }

    public function index(Request $request): Response
    {
        if ($this->export === null) {
            return Response::json(['error' => 'not_found'], 404, self::HEADERS);
        }
        if (!$this->secure($request)) {
            return Response::json(['error' => 'https_required'], 403, self::HEADERS);
        }

        $authorization = $request->server('HTTP_AUTHORIZATION',
            $request->server('REDIRECT_HTTP_AUTHORIZATION', $request->header('Authorization')));
        $config = $this->export->configuration;
        if (!is_string($authorization)
            || preg_match('/\ABearer ([0-9a-f]{64})\z/D', $authorization, $parts) !== 1
            || !hash_equals($config->tokenHash, hash('sha256', $parts[1]))) {
            return Response::json(['error' => 'invalid_credential'], 401,
                self::HEADERS + ['WWW-Authenticate' => 'Bearer']);
        }
        if ($request->server('HTTP_X_PKWS_TENANT', $request->header('X-PKWS-Tenant')) !== $config->tenant
            || $request->server('HTTP_X_PKWS_SOURCE', $request->header('X-PKWS-Source')) !== $config->source) {
            return Response::json(['error' => 'scope_mismatch'], 403, self::HEADERS);
        }

        $after = $this->number($request->query('after', '0'), 0, PHP_INT_MAX);
        $limit = $this->number($request->query('limit', '100'), 1, 100);
        if ($after === null || $limit === null || array_diff(array_keys($request->query()), ['after', 'limit'])) {
            return Response::json(['error' => 'invalid_query'], 422, self::HEADERS);
        }

        try {
            return Response::json($this->export->feed($after, $limit, $request->path() === self::PATH_V2), 200, self::HEADERS);
        } catch (RuntimeException $error) {
            return Response::json(['error' => 'service_unavailable'], 503, self::HEADERS);
        }
    }

    private function secure(Request $request): bool
    {
        $https = $request->server('HTTPS');
        if (is_string($https) && in_array(strtolower($https), ['on', '1'], true)) {
            return true;
        }

        $peer = $request->server('REMOTE_ADDR');
        $config = $this->export->configuration;
        return ($config->trustedProxy !== null && $peer === $config->trustedProxy
                && $request->server('HTTP_X_FORWARDED_PROTO') === 'https')
            || ($config->allowLoopbackHttp && in_array($peer, ['127.0.0.1', '::1'], true));
    }

    private function number(mixed $value, int $min, int $max): ?int
    {
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/D', $value) !== 1) {
            return null;
        }
        $value = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        return $value === false ? null : $value;
    }
}
