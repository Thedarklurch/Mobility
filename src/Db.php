<?php
declare(strict_types=1);

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $db = cfg('db');
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        if (($db['driver'] ?? 'mysql') === 'sqlite') {
            $path = $db['sqlite_path'];
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0770, true);
            }
            self::$pdo = new PDO('sqlite:' . $path, null, null, $options);
            self::$pdo->exec('PRAGMA journal_mode=WAL');
        } else {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $db['host'],
                (int) ($db['port'] ?? 3306),
                $db['name']
            );
            self::$pdo = new PDO($dsn, $db['user'], $db['password'], $options);
        }
        return self::$pdo;
    }

    public static function isSqlite(): bool
    {
        return (cfg('db.driver', 'mysql')) === 'sqlite';
    }

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function setting(string $key): ?string
    {
        try {
            $v = self::value('SELECT v FROM settings WHERE k = ?', [$key]);
        } catch (PDOException) {
            return null;
        }
        return $v === null ? null : (string) $v;
    }

    public static function setSetting(string $key, string $value): void
    {
        self::run('DELETE FROM settings WHERE k = ?', [$key]);
        self::run('INSERT INTO settings (k, v) VALUES (?, ?)', [$key, $value]);
    }

    public static function isInstalled(): bool
    {
        return self::setting('installed_at') !== null;
    }

    /** Legt alle Tabellen an (idempotent). */
    public static function createSchema(): void
    {
        $sqlite = self::isSqlite();
        $pk = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $big = $sqlite ? 'TEXT' : 'MEDIUMTEXT';
        $tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $tables = [
            "CREATE TABLE IF NOT EXISTS settings (
                k VARCHAR(40) NOT NULL PRIMARY KEY,
                v TEXT NOT NULL
            )$tail",
            "CREATE TABLE IF NOT EXISTS codes (
                id $pk,
                name VARCHAR(60) NOT NULL,
                code_hash VARCHAR(255) NOT NULL,
                is_admin SMALLINT NOT NULL DEFAULT 0,
                active SMALLINT NOT NULL DEFAULT 1,
                created_at INT NOT NULL,
                last_used_at INT NULL
            )$tail",
            "CREATE TABLE IF NOT EXISTS sessions (
                token_hash CHAR(64) NOT NULL PRIMARY KEY,
                code_id INT NOT NULL,
                created_at INT NOT NULL,
                last_seen INT NOT NULL
            )$tail",
            "CREATE TABLE IF NOT EXISTS requests (
                id $pk,
                code_id INT NOT NULL,
                ts INT NOT NULL,
                op VARCHAR(16) NOT NULL,
                action VARCHAR(16) NOT NULL,
                provider VARCHAR(24) NOT NULL DEFAULT '',
                status VARCHAR(12) NOT NULL,
                ms INT NOT NULL DEFAULT 0,
                label VARCHAR(120) NOT NULL DEFAULT ''
            )$tail",
            "CREATE TABLE IF NOT EXISTS cache (
                k CHAR(64) NOT NULL PRIMARY KEY,
                v $big NOT NULL,
                expires INT NOT NULL
            )$tail",
            "CREATE TABLE IF NOT EXISTS stop_names (
                id $pk,
                op VARCHAR(16) NOT NULL,
                original VARCHAR(120) NOT NULL,
                display VARCHAR(120) NOT NULL,
                stop_id VARCHAR(160) NULL,
                lat DOUBLE NULL,
                lon DOUBLE NULL,
                created_at INT NOT NULL
            )$tail",
            "CREATE TABLE IF NOT EXISTS stop_platforms (
                id $pk,
                op VARCHAR(16) NOT NULL,
                stop_name VARCHAR(120) NOT NULL,
                line VARCHAR(20) NOT NULL,
                platform VARCHAR(10) NOT NULL,
                created_at INT NOT NULL
            )$tail",
            "CREATE TABLE IF NOT EXISTS push_devices (
                id $pk,
                device_id VARCHAR(64) NOT NULL,
                code_id INT NOT NULL,
                endpoint VARCHAR(1000) NOT NULL,
                p256dh VARCHAR(120) NOT NULL,
                auth VARCHAR(40) NOT NULL,
                prefs TEXT NOT NULL,
                platform VARCHAR(10) NOT NULL DEFAULT 'other',
                created_at INT NOT NULL,
                last_seen INT NOT NULL
            )$tail",
            "CREATE TABLE IF NOT EXISTS push_trips (
                id $pk,
                device_id VARCHAR(64) NOT NULL,
                trip_key VARCHAR(400) NOT NULL,
                op VARCHAR(16) NOT NULL,
                from_stop TEXT NOT NULL,
                to_stop TEXT NOT NULL,
                journey $big NOT NULL,
                dep INT NOT NULL,
                arr INT NOT NULL,
                state TEXT NOT NULL,
                checked_at INT NOT NULL DEFAULT 0,
                updated_at INT NOT NULL
            )$tail",
            "CREATE TABLE IF NOT EXISTS shares (
                id VARCHAR(40) NOT NULL PRIMARY KEY,
                token_hash CHAR(64) NOT NULL,
                code_id INT NOT NULL,
                name VARCHAR(60) NOT NULL,
                op VARCHAR(16) NOT NULL,
                trip_key VARCHAR(400) NOT NULL,
                from_stop TEXT NOT NULL,
                to_stop TEXT NOT NULL,
                journey $big NOT NULL,
                dep INT NOT NULL,
                arr INT NOT NULL,
                expires_at INT NOT NULL,
                ended_at INT NULL,
                refreshed_at INT NOT NULL DEFAULT 0,
                created_at INT NOT NULL,
                updated_at INT NOT NULL
            )$tail",
            "CREATE TABLE IF NOT EXISTS login_attempts (
                id $pk,
                ip_hash CHAR(64) NOT NULL,
                ts INT NOT NULL,
                ok SMALLINT NOT NULL DEFAULT 0
            )$tail",
        ];
        foreach ($tables as $sql) {
            self::pdo()->exec($sql);
        }
        $indexes = [
            ['requests', 'idx_requests_ts', 'ts'],
            ['requests', 'idx_requests_code_ts', 'code_id, ts'],
            ['cache', 'idx_cache_expires', 'expires'],
            ['login_attempts', 'idx_login_ip_ts', 'ip_hash, ts'],
            ['sessions', 'idx_sessions_code', 'code_id'],
            ['stop_names', 'idx_stop_names_op', 'op'],
            ['stop_platforms', 'idx_stop_platforms_op', 'op, stop_name'],
            ['push_devices', 'idx_push_devices_dev', 'device_id'],
            ['push_trips', 'idx_push_trips_dev', 'device_id'],
            ['push_trips', 'idx_push_trips_dep', 'dep, arr'],
            ['shares', 'idx_shares_code', 'code_id'],
        ];
        foreach ($indexes as [$table, $name, $cols]) {
            try {
                if ($sqlite) {
                    self::pdo()->exec("CREATE INDEX IF NOT EXISTS $name ON $table ($cols)");
                } else {
                    self::pdo()->exec("CREATE INDEX $name ON $table ($cols)");
                }
            } catch (PDOException) {
                // Index existiert schon
            }
        }
    }
}
