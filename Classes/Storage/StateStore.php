<?php
declare(strict_types=1);

namespace Webconsulting\Poppy\Storage;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use TYPO3\CMS\Core\Database\ConnectionPool;
use Webconsulting\Poppy\Protocol\ProtocolError;

/** Protocol state is deliberately outside TCA, frontend users and TYPO3's flushable caches. */
class StateStore
{
    private const TABLE = 'tx_poppy_state';

    public function __construct(private readonly ConnectionPool $pool) {}

    public function get(string $key): ?array
    {
        $row = $this->pool->getConnectionForTable(self::TABLE)->select(
            ['data', 'expires'], self::TABLE, ['id' => hash('sha256', $key)],
        )->fetchAssociative();
        return $row && (int)$row['expires'] > time() ? json_decode($row['data'], true, 32, JSON_THROW_ON_ERROR) : null;
    }

    public function put(string $key, array $data, int $expires): void
    {
        $this->pool->getConnectionForTable(self::TABLE)->insert(self::TABLE, [
            'id' => hash('sha256', $key), 'data' => json_encode($data, JSON_THROW_ON_ERROR), 'expires' => $expires,
        ]);
    }

    /** The unique database key makes replay rejection atomic across PHP workers. */
    public function claim(string $key, int $expires, string $error): void
    {
        try {
            $this->put('replay:' . $key, [], $expires);
        } catch (UniqueConstraintViolationException) {
            throw new ProtocolError($error);
        }
    }

    public function rateLimit(string $key, int $limit = 60): void
    {
        $id = hash('sha256', 'rate:' . $key . ':' . intdiv(time(), 60));
        $connection = $this->pool->getConnectionForTable(self::TABLE);
        try {
            $connection->insert(self::TABLE, ['id' => $id, 'data' => '[]', 'expires' => time() + 120, 'hits' => 0]);
        } catch (UniqueConstraintViolationException) {
            // An existing bucket is shared by all workers.
        }
        if ($connection->executeStatement(
            'UPDATE tx_poppy_state SET hits = hits + 1 WHERE id = ? AND hits < ?', [$id, $limit],
        ) !== 1) {
            throw new ProtocolError('rate_limited', 429);
        }
    }

    public function prune(): void
    {
        $this->pool->getConnectionForTable(self::TABLE)->executeStatement(
            'DELETE FROM tx_poppy_state WHERE expires < ?', [time()],
        );
    }
}
