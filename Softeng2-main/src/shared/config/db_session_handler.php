<?php
/**
 * Stores PHP sessions in the MySQL database instead of on local disk.
 *
 * Vercel runs PHP as short-lived serverless functions with no shared disk,
 * so the default file-based sessions would "forget" logged-in users between
 * requests. The Vercel entry point (api/index.php) registers this handler
 * before any page calls session_start(). XAMPP does not use it.
 */

require_once __DIR__ . '/db.php';

class McseDbSessionHandler implements SessionHandlerInterface
{
    private ?mysqli $db = null;

    private function db(): mysqli
    {
        if ($this->db === null) {
            $this->db = mcse_db_connect();
            $this->db->query(
                'CREATE TABLE IF NOT EXISTS `php_sessions` (
                    `id` varchar(128) NOT NULL,
                    `data` mediumblob NOT NULL,
                    `updated_at` int unsigned NOT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_php_sessions_updated_at` (`updated_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        }
        return $this->db;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $stmt = $this->db()->prepare('SELECT `data` FROM `php_sessions` WHERE `id` = ? LIMIT 1');
        if (!$stmt) {
            error_log('Session read failed: ' . $this->db()->error);
            return '';
        }
        $stmt->bind_param('s', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? (string) $row['data'] : '';
    }

    public function write(string $id, string $data): bool
    {
        $now = time();
        $stmt = $this->db()->prepare(
            'INSERT INTO `php_sessions` (`id`, `data`, `updated_at`) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE `data` = VALUES(`data`), `updated_at` = VALUES(`updated_at`)'
        );
        if (!$stmt) {
            error_log('Session write failed: ' . $this->db()->error);
            return false;
        }
        $stmt->bind_param('ssi', $id, $data, $now);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    public function destroy(string $id): bool
    {
        $stmt = $this->db()->prepare('DELETE FROM `php_sessions` WHERE `id` = ?');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('s', $id);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    public function gc(int $max_lifetime): int|false
    {
        $cutoff = time() - $max_lifetime;
        $stmt = $this->db()->prepare('DELETE FROM `php_sessions` WHERE `updated_at` < ?');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('i', $cutoff);
        $stmt->execute();
        $deleted = $stmt->affected_rows;
        $stmt->close();
        return $deleted;
    }
}
