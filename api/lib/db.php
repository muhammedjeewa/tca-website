<?php
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = config('db');
    $host = $c['host'] ?? 'localhost';
    $dsn = $host === 'localhost' && !empty($c['socket'])
        ? "mysql:unix_socket={$c['socket']};dbname={$c['name']};charset=utf8mb4"
        : "mysql:host={$host};port=" . ($c['port'] ?? 3306) . ";dbname={$c['name']};charset=utf8mb4";
    try {
        $pdo = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec("SET time_zone = '+02:00'");
    } catch (PDOException $e) {
        error_log('DB connect failed: ' . $e->getMessage());
        fail('Database unavailable. Please try again shortly.', 503);
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function row(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function rows(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function val(string $sql, array $params = [])
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

function insert(string $table, array $data): int
{
    $cols = array_keys($data);
    $sql = 'INSERT INTO `' . $table . '` (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
    q($sql, array_values($data));
    return (int)db()->lastInsertId();
}

function update(string $table, array $data, string $where, array $params = []): void
{
    $set = implode(',', array_map(fn($c) => "`$c` = ?", array_keys($data)));
    q("UPDATE `$table` SET $set WHERE $where", array_merge(array_values($data), $params));
}

function setting(string $k, $default = null)
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (rows('SELECT k, v FROM settings') as $r) $cache[$r['k']] = $r['v'];
    }
    return $cache[$k] ?? $default;
}

function log_activity(?int $userId, string $action, string $details = ''): void
{
    try {
        insert('activity_log', [
            'user_id' => $userId,
            'action' => mb_substr($action, 0, 60),
            'details' => mb_substr($details, 0, 500),
            'ip' => client_ip(),
            'created_at' => now(),
        ]);
    } catch (Throwable $e) {
        error_log('activity log failed: ' . $e->getMessage());
    }
}

/** Current hit count for a key in the current window (does not increment). */
function rate_hits(string $key, int $windowSeconds): int
{
    $window = (int)(floor(time() / $windowSeconds) * $windowSeconds);
    return (int)val('SELECT hits FROM rate_limits WHERE k = ? AND window_start = ?', [hash('sha256', $key), $window]);
}

/** Fixed-window rate limiter. Returns false when the limit is exceeded. */
function rate_limit(string $key, int $max, int $windowSeconds): bool
{
    $k = hash('sha256', $key);
    $window = (int)(floor(time() / $windowSeconds) * $windowSeconds);
    q('INSERT INTO rate_limits (k, window_start, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1', [$k, $window]);
    $hits = (int)val('SELECT hits FROM rate_limits WHERE k = ? AND window_start = ?', [$k, $window]);
    if (random_int(1, 100) === 1) q('DELETE FROM rate_limits WHERE window_start < ?', [time() - 86400]);
    return $hits <= $max;
}
