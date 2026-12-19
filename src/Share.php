<?php
declare(strict_types=1);

/**
 * Geteilte Fahrten: ein Link /fahrt/<betrieb>-<16 Zufallszeichen>, über den andere eine Fahrt ohne
 * Zugangscode mitverfolgen können. Der Link enthält keine Haltestellen oder Zeiten, nur die Zufallskennung.
 * Er läuft 15 Minuten nach der Ankunft ab (auch wenn die Fahrt ausfällt) oder wenn ihn der Absender beendet.
 */
final class Share
{
    public const AFTER = 900;          // Ablauf nach der Ankunft
    private const REFRESH_EVERY = 60;   // höchstens einmal pro Minute neu abfragen
    private const VIEW_LIMIT = 40;      // Aufrufe pro Minute und Gerät
    private const MAX_ACTIVE = 5;       // gleichzeitig aktive Links pro Zugangscode
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    public static function validId(mixed $id): string
    {
        $id = (string) $id;
        if (!preg_match('/^[a-z]{2,8}-[A-Za-z0-9]{16}$/', $id)) {
            throw new UserError('Diesen Link gibt es nicht.', 404);
        }
        return $id;
    }

    private static function random(int $n): string
    {
        $out = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < $n; $i++) {
            $out .= self::ALPHABET[random_int(0, $max)];
        }
        return $out;
    }

    private static function trip(mixed $t): array
    {
        $trip = Push::cleanTrip($t);
        if ($trip === null) {
            throw new UserError('Diese Fahrt lässt sich nicht teilen.');
        }
        if ($trip['arr'] + self::AFTER < time()) {
            throw new UserError('Diese Fahrt ist schon vorbei.');
        }
        return $trip;
    }

    /** Neuen Link anlegen. Gibt die Kennung und den geheimen Schlüssel zum Ändern und Beenden zurück. */
    public static function create(array $user, mixed $t): array
    {
        $trip = self::trip($t);
        $now = time();
        $active = (int) Db::value('SELECT COUNT(*) FROM shares WHERE code_id = ? AND ended_at IS NULL AND expires_at > ?', [$user['id'], $now]);
        if ($active >= self::MAX_ACTIVE) {
            throw new UserError('Du teilst schon ' . self::MAX_ACTIVE . ' Fahrten. Beende erst eine davon.', 429);
        }
        $id = $trip['op'] . '-' . self::random(16);
        $token = bin2hex(random_bytes(24));
        Db::run('INSERT INTO shares (id, token_hash, code_id, name, op, trip_key, from_stop, to_stop, journey, dep, arr, expires_at, ended_at, refreshed_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?)', [
            $id, hash('sha256', $token), $user['id'], mb_substr((string) $user['name'], 0, 60), $trip['op'], $trip['key'],
            json_encode($trip['from']), json_encode($trip['to']), json_encode($trip['j']),
            $trip['dep'], $trip['arr'], max($trip['arr'], self::plannedArr($trip['j'])) + self::AFTER, $now, $now, $now,
        ]);
        return ['id' => $id, 'token' => $token, 'path' => 'fahrt/' . $id, 'expiresAt' => max($trip['arr'], self::plannedArr($trip['j'])) + self::AFTER];
    }

    private static function owned(array $user, mixed $id, mixed $token): array
    {
        $id = self::validId($id);
        $row = Db::one('SELECT * FROM shares WHERE id = ?', [$id]);
        if (!$row || (int) $row['code_id'] !== $user['id'] || !hash_equals((string) $row['token_hash'], hash('sha256', (string) $token))) {
            throw new UserError('Diese geteilte Fahrt gehört nicht zu diesem Gerät.', 403);
        }
        return $row;
    }

    /** Andere Fahrt unter demselben Link zeigen (z. B. nach einer Alternative). */
    public static function replace(array $user, mixed $id, mixed $token, mixed $t): array
    {
        $row = self::owned($user, $id, $token);
        $trip = self::trip($t);
        $now = time();
        $exp = max($trip['arr'], self::plannedArr($trip['j'])) + self::AFTER;
        Db::run('UPDATE shares SET op = ?, trip_key = ?, from_stop = ?, to_stop = ?, journey = ?, dep = ?, arr = ?, expires_at = ?, ended_at = NULL, refreshed_at = ?, updated_at = ? WHERE id = ?', [
            $trip['op'], $trip['key'], json_encode($trip['from']), json_encode($trip['to']), json_encode($trip['j']),
            $trip['dep'], $trip['arr'], $exp, $now, $now, $row['id'],
        ]);
        return ['id' => $row['id'], 'path' => 'fahrt/' . $row['id'], 'expiresAt' => $exp];
    }

    public static function end(array $user, mixed $id, mixed $token): array
    {
        $row = self::owned($user, $id, $token);
        Db::run('UPDATE shares SET ended_at = ? WHERE id = ?', [time(), $row['id']]);
        return ['ok' => true];
    }

    /** Öffentliche Ansicht. Frischt die Fahrt höchstens einmal pro Minute auf. */
    public static function view(mixed $id, ?int $now = null): array
    {
        $now ??= time();
        $id = self::validId($id);
        $rl = 'share-rl|' . substr(Auth::ipHash(), 0, 16) . '|' . intdiv($now, 60);
        $count = (int) ((Cache::get($rl)['n'] ?? 0)) + 1;
        Cache::put($rl, ['n' => $count], 70);
        if ($count > self::VIEW_LIMIT) {
            throw new UserError('Zu viele Aufrufe. Bitte warte kurz.', 429);
        }
        $row = Db::one('SELECT * FROM shares WHERE id = ?', [$id]);
        if (!$row) {
            throw new UserError('Diesen Link gibt es nicht (mehr).', 404);
        }
        $first = strtok((string) $row['name'], ' ') ?: 'Jemand';
        if ($row['ended_at'] !== null || (int) $row['expires_at'] < $now) {
            return ['ended' => true, 'name' => $first, 'theme' => self::theme($row['op'])];
        }
        $j = json_decode((string) $row['journey'], true);
        $dep = (int) $row['dep'];
        $arr = (int) $row['arr'];
        // Nur in der heißen Phase nachfragen: ab 3 Stunden vorher bis kurz nach der Ankunft
        if ($now - (int) $row['refreshed_at'] >= self::REFRESH_EVERY && $dep - $now < 3 * 3600 && $now < $arr + 120) {
            Db::run('UPDATE shares SET refreshed_at = ? WHERE id = ? AND refreshed_at = ?', [$now, $id, $row['refreshed_at']]);
            if (Db::value('SELECT refreshed_at FROM shares WHERE id = ?', [$id]) == $now) {
                $fresh = PushCron::refresh(['op' => $row['op'], 'from_stop' => $row['from_stop'], 'to_stop' => $row['to_stop']], $j, 'share');
                if ($fresh !== null) {
                    $j = $fresh;
                    $dep = (int) strtotime((string) ($j['dep'] ?? $j['plannedDep']));
                    $arr = (int) strtotime((string) ($j['arr'] ?? $j['plannedArr']));
                    $exp = max($arr, self::plannedArr($j)) + self::AFTER;
                    Db::run('UPDATE shares SET journey = ?, dep = ?, arr = ?, expires_at = ?, updated_at = ? WHERE id = ?', [json_encode($j), $dep, $arr, $exp, $now, $id]);
                    $row['updated_at'] = $now;
                    $row['expires_at'] = $exp;
                }
            }
        }
        return [
            'ended' => false,
            'name' => $first,
            'from' => json_decode((string) $row['from_stop'], true)['name'] ?? '',
            'to' => json_decode((string) $row['to_stop'], true)['name'] ?? '',
            'j' => $j,
            'updatedAt' => (int) $row['updated_at'],
            'expiresAt' => (int) $row['expires_at'],
            'theme' => self::theme($row['op']),
        ];
    }

    private static function plannedArr(array $j): int
    {
        return (int) strtotime((string) ($j['plannedArr'] ?? $j['arr'] ?? ''));
    }

    private static function theme(string $op): array
    {
        try {
            $o = Operators::get($op);
        } catch (Throwable) {
            $o = Operators::get('de');
        }
        return array_intersect_key($o, array_flip(['name', 'color', 'ink', 'text', 'textDark', 'soft', 'softDark']));
    }

    public static function activeCount(): int
    {
        return (int) Db::value('SELECT COUNT(*) FROM shares WHERE ended_at IS NULL AND expires_at > ?', [time()]);
    }
}
