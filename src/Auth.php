<?php
declare(strict_types=1);

/** Zugangscodes, Anmeldung per Cookie, Schutz gegen Durchprobieren. */
final class Auth
{
    public const COOKIE = 'mob_session';
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // ohne 0/O, 1/I
    private const MAX_FAILED_LOGINS = 10;
    private const FAILED_WINDOW = 900; // 15 Minuten

    /** Erzeugt einen neuen Code wie "K7QM-2XRT-P9DW-HC4N". */
    public static function generateCode(): string
    {
        $chars = '';
        for ($i = 0; $i < 16; $i++) {
            $chars .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        return implode('-', str_split($chars, 4));
    }

    public static function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    public static function hash(string $code): string
    {
        return password_hash(self::normalize($code), PASSWORD_DEFAULT);
    }

    public static function createCode(string $name, bool $isAdmin, ?string $plain = null): array
    {
        $plain ??= self::generateCode();
        Db::run(
            'INSERT INTO codes (name, code_hash, is_admin, active, created_at) VALUES (?, ?, ?, 1, ?)',
            [clean_text($name, 60), self::hash($plain), $isAdmin ? 1 : 0, time()]
        );
        return ['id' => (int) Db::pdo()->lastInsertId(), 'code' => $plain];
    }

    private static function ipHash(): string
    {
        $salt = Db::setting('salt') ?? 'mobility';
        return hash('sha256', $salt . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
    }

    public static function login(string $input): array
    {
        $ip = self::ipHash();
        $now = time();
        $failed = (int) Db::value(
            'SELECT COUNT(*) FROM login_attempts WHERE ip_hash = ? AND ts > ? AND ok = 0',
            [$ip, $now - self::FAILED_WINDOW]
        );
        if ($failed >= self::MAX_FAILED_LOGINS) {
            throw new UserError('Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.', 429);
        }
        $code = self::normalize($input);
        $match = null;
        if (strlen($code) >= 8 && strlen($code) <= 64) {
            foreach (Db::all('SELECT id, name, code_hash, is_admin FROM codes WHERE active = 1') as $row) {
                if (password_verify($code, $row['code_hash'])) {
                    $match = $row;
                    break;
                }
            }
        }
        Db::run('INSERT INTO login_attempts (ip_hash, ts, ok) VALUES (?, ?, ?)', [$ip, $now, $match ? 1 : 0]);
        if ($match === null) {
            usleep(400000); // bremst Durchprobieren zusätzlich
            throw new UserError('Dieser Zugangscode ist ungültig oder gesperrt.', 401);
        }
        $token = bin2hex(random_bytes(32));
        Db::run(
            'INSERT INTO sessions (token_hash, code_id, created_at, last_seen) VALUES (?, ?, ?, ?)',
            [hash('sha256', $token), $match['id'], $now, $now]
        );
        Db::run('UPDATE codes SET last_used_at = ? WHERE id = ?', [$now, $match['id']]);
        self::setCookie($token, $now + 86400 * (int) cfg('session_days', 180));
        return self::publicUser($match);
    }

    public static function logout(): void
    {
        $token = $_COOKIE[self::COOKIE] ?? '';
        if (is_string($token) && $token !== '') {
            Db::run('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $token)]);
        }
        self::setCookie('', 1);
    }

    /** Liefert den angemeldeten Code oder null. */
    public static function current(): ?array
    {
        static $cached = false;
        if ($cached !== false) {
            return $cached;
        }
        $token = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return $cached = null;
        }
        $row = Db::one(
            'SELECT s.token_hash, s.last_seen, c.id, c.name, c.is_admin
               FROM sessions s JOIN codes c ON c.id = s.code_id
              WHERE s.token_hash = ? AND c.active = 1',
            [hash('sha256', $token)]
        );
        if ($row === null) {
            return $cached = null;
        }
        $now = time();
        if ($now - (int) $row['last_seen'] > 300) {
            Db::run('UPDATE sessions SET last_seen = ? WHERE token_hash = ?', [$now, $row['token_hash']]);
            Db::run('UPDATE codes SET last_used_at = ? WHERE id = ?', [$now, $row['id']]);
        }
        return $cached = self::publicUser($row);
    }

    public static function requireUser(): array
    {
        $user = self::current();
        if ($user === null) {
            throw new UserError('Bitte melde dich mit deinem Zugangscode an.', 401);
        }
        return $user;
    }

    public static function requireAdmin(): array
    {
        $user = self::requireUser();
        if (!$user['isAdmin']) {
            throw new UserError('Dafür brauchst du einen Admin-Code.', 403);
        }
        return $user;
    }

    /** Wirft einen Fehler, wenn der Code in der letzten Minute zu viele Anfragen gestellt hat. */
    public static function enforceRateLimit(array $user, string $op, string $action): void
    {
        $limit = (int) cfg('rate_limit_per_minute', 40);
        $count = (int) Db::value(
            "SELECT COUNT(*) FROM requests WHERE code_id = ? AND ts > ? AND status NOT IN ('limited', 'perror')",
            [$user['id'], time() - 60]
        );
        if ($count >= $limit) {
            RequestLog::add($user['id'], $op, $action, '', 'limited', 0, '');
            throw new UserError('Zu viele Anfragen. Bitte warte einen Moment.', 429);
        }
    }

    private static function publicUser(array $row): array
    {
        return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'isAdmin' => (bool) $row['is_admin']];
    }

    private static function setCookie(string $value, int $expires): void
    {
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }
}
