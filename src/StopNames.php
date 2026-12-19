<?php
declare(strict_types=1);

/**
 * Eigene Haltestellen-Namen (z. B. "U.-Bräsig-Str." → "Unkel-Bräsig-Str.").
 * Gelten für alle Nutzer, werden im Admin-Panel gepflegt.
 */
final class StopNames
{
    /** @var array<string, array<string, string>> op → original → anzeige */
    private static ?array $map = null;

    /** Datenbank auf den aktuellen Stand bringen (läuft je Stufe nur einmal). */
    public static function ensureTable(): void
    {
        $v = (int) (Db::setting('schema_version') ?? '1');
        if ($v >= 7) {
            return;
        }
        // Stufe 2, 5, 6 und 7: neue Tabellen (stop_names, stop_platforms, push_devices, push_trips, shares); CREATE TABLE IF NOT EXISTS lässt Vorhandenes stehen
        Db::createSchema();
        if ($v < 4) {
            // Stufe 3: Rostock heißt intern "vvw" statt "rsag"
            Db::run("UPDATE requests SET op = 'vvw' WHERE op = 'rsag'");
            Db::run("UPDATE stop_names SET op = 'vvw' WHERE op = 'rsag'");
            // Stufe 4: Köln heißt intern "vrs" statt "kvb"
            Db::run("UPDATE requests SET op = 'vrs' WHERE op = 'kvb'");
            Db::run("UPDATE stop_names SET op = 'vrs' WHERE op = 'kvb'");
        }
        Db::setSetting('schema_version', '7');
    }

    public static function map(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }
        self::$map = [];
        foreach (Db::all('SELECT op, original, display FROM stop_names') as $r) {
            self::$map[$r['op']][$r['original']] = $r['display'];
        }
        return self::$map;
    }

    public static function all(): array
    {
        return array_map(fn ($r) => [
            'id' => (int) $r['id'], 'op' => $r['op'], 'original' => $r['original'], 'display' => $r['display'],
            'stopId' => $r['stop_id'], 'createdAt' => (int) $r['created_at'],
        ], Db::all('SELECT * FROM stop_names ORDER BY op, display'));
    }

    public static function save(string $op, string $original, string $display, ?string $stopId, ?float $lat, ?float $lon): void
    {
        Operators::get($op);
        $original = clean_text($original, 120);
        $display = clean_text($display, 120);
        if ($original === '' || $display === '') {
            throw new UserError('Bitte Original- und neuen Namen angeben.');
        }
        if ($stopId !== null && !preg_match('/^(tr|bvg|gf):\S+$/u', $stopId)) {
            $stopId = null;
        }
        Db::run('DELETE FROM stop_names WHERE op = ? AND original = ?', [$op, $original]);
        if ($display === $original) {
            self::$map = null;
            return; // gleicher Name = Umbenennung aufheben
        }
        Db::run(
            'INSERT INTO stop_names (op, original, display, stop_id, lat, lon, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$op, $original, $display, $stopId, $lat, $lon, time()]
        );
        self::$map = null;
    }

    public static function delete(int $id): void
    {
        Db::run('DELETE FROM stop_names WHERE id = ?', [$id]);
        self::$map = null;
    }

    /**
     * Ersetzt in einem Ergebnis alle Felder "name" und "direction", die umbenannt wurden.
     * Haltestellen bekommen zusätzlich "origName", damit das Admin-Panel den Originalnamen kennt.
     */
    public static function apply(string $op, array $data): array
    {
        $names = self::map()[$op] ?? [];
        if (!$names) {
            return $data;
        }
        $walk = function (array $node) use (&$walk, $names): array {
            foreach ($node as $k => $v) {
                if (is_array($v)) {
                    $node[$k] = $walk($v);
                } elseif (($k === 'name' || $k === 'direction') && is_string($v) && isset($names[$v])) {
                    $node[$k] = $names[$v];
                    if ($k === 'name') {
                        $node['origName'] = $v;
                    }
                }
            }
            return $node;
        };
        return $walk($data);
    }

    /** Haltestellen, deren eigener Name zur Suche passt (z. B. "Unkel"). */
    public static function searchAliases(string $op, string $query): array
    {
        $q = mb_strtolower(trim($query));
        if (mb_strlen($q) < 2) {
            return [];
        }
        $out = [];
        foreach (Db::all('SELECT original, display, stop_id, lat, lon FROM stop_names WHERE op = ? AND stop_id IS NOT NULL', [$op]) as $r) {
            if (!str_contains(mb_strtolower($r['display']), $q)) {
                continue;
            }
            $out[] = [
                'id' => $r['stop_id'], 'name' => $r['display'], 'origName' => $r['original'], 'place' => Operators::get($op)['city'],
                'lat' => $r['lat'] === null ? 0.0 : (float) $r['lat'], 'lon' => $r['lon'] === null ? 0.0 : (float) $r['lon'],
            ];
        }
        return $out;
    }
}
