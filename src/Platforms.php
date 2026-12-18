<?php
declare(strict_types=1);

/**
 * Eigene Bussteige je Haltestelle und Linie (z. B. Neubrandenburg: Linie 9 fährt von Bussteig A).
 * Gelten für alle Nutzer, werden im Admin-Panel gepflegt und überschreiben die Angaben der Datenquellen.
 * Betriebe mit 'hideRawPlatforms' zeigen nur eigene Bussteige, weil die Nummern aus den Daten dort nicht stimmen.
 */
final class Platforms
{
    /** @var array<string, array<string, array<string, string>>> op → haltestelle (klein) → linie → bussteig */
    private static ?array $map = null;

    public static function map(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }
        self::$map = [];
        foreach (Db::all('SELECT op, stop_name, line, platform FROM stop_platforms') as $r) {
            self::$map[$r['op']][self::normStop($r['stop_name'])][self::normLine($r['line'])] = $r['platform'];
        }
        return self::$map;
    }

    /** „Bahnhof (Bus)“ und „Bahnhof“ gelten als dieselbe Haltestelle. */
    public static function normStop(?string $name): string
    {
        $n = mb_strtolower(trim((string) $name));
        $n = (string) preg_replace('/\s*\([^)]*\)\s*$/u', '', $n);
        return (string) preg_replace('/\s+/u', ' ', $n);
    }

    /** "Bus 5", "5", "STB 5" → "5"; "N22" bleibt "n22". */
    public static function normLine(?string $line): string
    {
        $l = mb_strtolower(trim((string) $line));
        $l = (string) preg_replace('/^(bus|tram|stb|str|sev|stadtbus)\s+/u', '', $l);
        return (string) preg_replace('/\s+/u', '', $l);
    }

    /** Für das Admin-Panel: je Haltestelle eine Zeile mit allen Bussteigen. */
    public static function all(): array
    {
        $out = [];
        foreach (Db::all('SELECT op, stop_name, line, platform FROM stop_platforms ORDER BY op, stop_name, platform, line') as $r) {
            $k = $r['op'] . '|' . $r['stop_name'];
            $out[$k] ??= ['op' => $r['op'], 'stop' => $r['stop_name'], 'platforms' => []];
            $out[$k]['platforms'][$r['platform']][] = $r['line'];
        }
        foreach ($out as &$s) {
            $s['text'] = implode("\n", array_map(fn ($p, $lines) => $p . ': ' . implode(', ', $lines), array_keys($s['platforms']), $s['platforms']));
        }
        unset($s);
        return array_values($out);
    }

    /**
     * Speichert die Bussteige einer Haltestelle aus einem Text wie
     *   A: 1, 9
     *   B: 5, 6
     * Ein leerer Text löscht die Einträge der Haltestelle.
     */
    public static function save(string $op, string $stop, string $text): int
    {
        Operators::get($op);
        $stop = clean_text($stop, 120);
        if ($stop === '') {
            throw new UserError('Bitte eine Haltestelle wählen.');
        }
        $rows = [];
        $text = mb_substr($text, 0, 2000);
        foreach (preg_split('/\R/u', $text) ?: [] as $n => $lineText) {
            $lineText = trim($lineText);
            if ($lineText === '') {
                continue;
            }
            if (!preg_match('/^([^:]{1,10}):\s*(.+)$/u', $lineText, $m)) {
                throw new UserError('Zeile ' . ($n + 1) . ' verstehe ich nicht. Schreib z. B. „A: 1, 9“.');
            }
            $platform = clean_text($m[1], 10);
            foreach (preg_split('/[,;\s]+/u', $m[2]) ?: [] as $line) {
                $line = clean_text($line, 20);
                if ($line === '' || $platform === '') {
                    continue;
                }
                $rows[self::normLine($line)] = [$line, $platform];
            }
        }
        Db::run('DELETE FROM stop_platforms WHERE op = ? AND stop_name = ?', [$op, $stop]);
        foreach ($rows as [$line, $platform]) {
            Db::run('INSERT INTO stop_platforms (op, stop_name, line, platform, created_at) VALUES (?, ?, ?, ?, ?)', [$op, $stop, $line, $platform, time()]);
        }
        self::$map = null;
        return count($rows);
    }

    public static function delete(string $op, string $stop): void
    {
        Db::run('DELETE FROM stop_platforms WHERE op = ? AND stop_name = ?', [$op, $stop]);
        self::$map = null;
    }

    private static function lookup(string $op, array $names, ?string $line): ?string
    {
        $m = self::map()[$op] ?? [];
        foreach ($names as $n) {
            $p = $m[self::normStop((string) $n)][self::normLine($line)] ?? null;
            if ($p !== null) {
                return $p;
            }
        }
        return null;
    }

    private static function hideRaw(string $op): bool
    {
        $all = Operators::all();
        return !empty($all[$op]['hideRawPlatforms']);
    }

    /** Abfahrten einer Haltestelle: Bussteig je Linie setzen. Läuft vor StopNames::apply, also mit Originalnamen. */
    public static function departures(string $op, array $stop, array $data): array
    {
        $hide = self::hideRaw($op);
        if (!$hide && !isset(self::map()[$op])) {
            return $data;
        }
        $names = array_filter([$stop['origName'] ?? null, $stop['name'] ?? null]);
        foreach ($data['departures'] ?? [] as $i => $d) {
            $p = self::lookup($op, $names, $d['line'] ?? null);
            if ($p !== null || $hide) {
                $data['departures'][$i]['platform'] = $p;
            }
        }
        return $data;
    }

    /** Verbindungen: Bussteig am Ein- und Ausstieg jeder Fahrt. */
    public static function journeys(string $op, array $data): array
    {
        $hide = self::hideRaw($op);
        if (!$hide && !isset(self::map()[$op])) {
            return $data;
        }
        foreach ($data['journeys'] ?? [] as $j => $jr) {
            foreach ($jr['legs'] ?? [] as $l => $leg) {
                foreach (['from', 'to'] as $end) {
                    if (!isset($leg[$end]) || !is_array($leg[$end])) {
                        continue;
                    }
                    $p = empty($leg['walk']) ? self::lookup($op, [$leg[$end]['name'] ?? ''], $leg['line'] ?? null) : null;
                    if ($p !== null || $hide) {
                        $data['journeys'][$j]['legs'][$l][$end]['platform'] = $p;
                    }
                }
            }
        }
        return $data;
    }
}
