<?php

declare(strict_types=1);

namespace App\Domain\Timesheets;

use App\Domain\WorkTime\WorkTimeLocalTime;
use App\Infrastructure\Database\DatabaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDOException;
use RuntimeException;

final class PendingWorkPunchService
{
    private const FIND_SQL = 'SELECT id, user_id, request_id, source, action, stamp_at, stamp_utc, project_id, terminal_id, created_at
        FROM pending_work_punches WHERE user_id = :user_id AND source = :source AND request_id = :request_id';

    public function __construct(private DatabaseConnection $connection)
    {
    }

    /** Stores Berlin local time as received, separately from any inferred work interval. */
    public function record(
        int $userId,
        string $requestId,
        string $source,
        string $action,
        string $stampAt,
        ?int $projectId = null,
        ?int $terminalId = null
    ): array {
        $identity = $this->identity($userId, $requestId, $source);
        if (!in_array($action, ['check_in', 'check_out', 'undetermined'], true)
            || ($projectId !== null && $projectId <= 0) || ($terminalId !== null && $terminalId <= 0)) {
            throw new InvalidArgumentException('Ungültige Stempelung zur Klärung.');
        }

        try {
            $saved = $this->connection->execute(
                'INSERT INTO pending_work_punches (user_id, request_id, source, action, stamp_at, stamp_utc, project_id, terminal_id, created_at)
                 VALUES (:user_id, :request_id, :source, :action, :stamp_at, :stamp_utc, :project_id, :terminal_id, UTC_TIMESTAMP())',
                $identity + $this->stampFields($stampAt) + ['action' => $action, 'project_id' => $projectId, 'terminal_id' => $terminalId]
            );
            if (!$saved) {
                throw new RuntimeException('Die Stempelung zur Klärung konnte nicht gespeichert werden.');
            }
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                throw $exception;
            }
        }

        // A locking read sees the winning receipt even if the caller opened an earlier transaction snapshot.
        $receipt = $this->connection->fetchOne(self::FIND_SQL . ' FOR UPDATE', $identity);
        if ($receipt === null) {
            throw new RuntimeException('Die gespeicherte Stempelung zur Klärung konnte nicht gelesen werden.');
        }

        return $this->receipt($receipt);
    }

    public function find(int $userId, string $requestId, string $source): ?array
    {
        if (!$this->connection->tableExists('pending_work_punches')) {
            return null;
        }

        $receipt = $this->connection->fetchOne(self::FIND_SQL, $this->identity($userId, $requestId, $source));

        return $receipt === null ? null : $this->receipt($receipt);
    }

    /** Receives the normalized employee and date filters from the bookings view. */
    public function page(array $filters): array
    {
        $perPage = 50;
        $clauses = [];
        $bindings = [];
        if (!empty($filters['user_id'])) {
            $clauses[] = 'p.user_id = :user_id';
            $bindings['user_id'] = (int) $filters['user_id'];
        }
        if (isset($filters['date_from'])) {
            $clauses[] = 'p.stamp_at >= :date_from';
            $bindings['date_from'] = $filters['date_from'] . ' 00:00:00';
        }
        if (isset($filters['date_to'])) {
            $clauses[] = 'p.stamp_at <= :date_to';
            $bindings['date_to'] = $filters['date_to'] . ' 23:59:59';
        }
        $where = $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);
        $total = (int) $this->connection->fetchColumn('SELECT COUNT(*) FROM pending_work_punches p' . $where, $bindings);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, (int) ($filters['page'] ?? 1)));
        $offset = ($page - 1) * $perPage;
        $items = $total === 0 ? [] : $this->connection->fetchAll(
            'SELECT p.id, p.stamp_at, p.stamp_utc, p.source, p.action, u.first_name, u.last_name,
                    pr.project_number, pr.name AS project_name, t.name AS terminal_name
             FROM pending_work_punches p
             JOIN users u ON u.id = p.user_id
             LEFT JOIN projects pr ON pr.id = p.project_id
             LEFT JOIN terminals t ON t.id = p.terminal_id'
                . $where . ' ORDER BY p.stamp_at DESC, p.id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset,
            $bindings
        );

        return ['items' => $items, 'page' => $page, 'per_page' => $perPage, 'total_pages' => $totalPages, 'total' => $total];
    }

    private function stampFields(string $stampAt): array
    {
        $stampAt = trim($stampAt);
        $utc = new DateTimeZone('UTC');
        if (preg_match('/(?:Z|[+-]\d{2}:\d{2})$/D', $stampAt) === 1) {
            $instant = WorkTimeLocalTime::fromInput($stampAt);
            return ['stamp_at' => $instant->format('Y-m-d H:i:s'), 'stamp_utc' => $instant->setTimezone($utc)->format('Y-m-d H:i:s')];
        }

        // Validate the reported wall time without guessing an offset for Berlin's repeated hour.
        if (preg_match('/^[1-9]\d{3}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/D', $stampAt) === 1) {
            $wallTime = str_replace('T', ' ', $stampAt);
            $wallTime .= strlen($wallTime) === 16 ? ':00' : '';
            $calendar = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wallTime, $utc);
            if ($calendar !== false && $calendar->format('Y-m-d H:i:s') === $wallTime) {
                return ['stamp_at' => $wallTime, 'stamp_utc' => null];
            }
        }

        throw new InvalidArgumentException('Ungültiger Zeitpunkt für die Stempelung zur Klärung.');
    }

    private function identity(int $userId, string $requestId, string $source): array
    {
        $requestId = trim($requestId);
        if ($userId <= 0 || !in_array($source, ['app', 'terminal'], true)
            || $requestId === '' || strlen($requestId) > 190 || preg_match('/[\x00-\x1f\x7f]/', $requestId) === 1) {
            throw new InvalidArgumentException('Ungültige Kennung der Stempelung zur Klärung.');
        }

        return ['user_id' => $userId, 'request_id' => $requestId, 'source' => $source];
    }

    private function receipt(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['user_id'] = (int) $row['user_id'];
        $row['project_id'] = isset($row['project_id']) ? (int) $row['project_id'] : null;
        $row['terminal_id'] = isset($row['terminal_id']) ? (int) $row['terminal_id'] : null;

        return $row;
    }
}
