<?php
declare(strict_types=1);

/** Kleiner Zwischenspeicher in der Datenbank, damit Datenquellen geschont werden. */
final class Cache
{
    public static function get(string $key): ?array
    {
        $row = Db::one('SELECT v, expires FROM cache WHERE k = ?', [hash('sha256', $key)]);
        if ($row === null || (int) $row['expires'] < time()) {
            return null;
        }
        $data = json_decode((string) $row['v'], true);
        return is_array($data) ? $data : null;
    }

    public static function put(string $key, array $value, int $ttl): void
    {
        $k = hash('sha256', $key);
        $v = json_encode($value, JSON_UNESCAPED_UNICODE);
        Db::run('DELETE FROM cache WHERE k = ?', [$k]);
        Db::run('INSERT INTO cache (k, v, expires) VALUES (?, ?, ?)', [$k, $v, time() + $ttl]);
    }

    public static function purgeExpired(): int
    {
        return Db::run('DELETE FROM cache WHERE expires < ?', [time()])->rowCount();
    }

    public static function clear(): int
    {
        return Db::run('DELETE FROM cache')->rowCount();
    }
}
