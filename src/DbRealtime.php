<?php
declare(strict_types=1);

/**
 * Ergänzt Züge mit Echtzeitdaten der Deutschen Bahn (OpenBoards API im DB API Marketplace):
 * Abfahrts- und Ankunftszeiten, Gleiswechsel und Ausfälle an DB-Bahnhöfen.
 *
 * Nur aktiv, wenn db_client_id und db_api_key in config.php stehen und die Anwendung OpenBoards abonniert hat.
 * Fällt die Schnittstelle aus oder ist das eigene Kontingent erreicht, bleibt alles so, wie es von
 * Transitous, BVG oder VBB kam. Bahnhöfe werden über eine mitgelieferte Liste (src/data/db-stations.json)
 * zugeordnet: zuerst über die Lage, sonst über den Namen.
 */
final class DbRealtime
{
    public const PROVIDER = 'dbopenboards';
    private const BASE = 'https://apis.deutschebahn.com/db-api-marketplace/apis/open-boards/v1';
    private const PER_MINUTE = 100;  // die DB erlaubt im Free-Tarif deutlich mehr; wir bleiben sparsam
    private const RAIL = ['rail', 'suburban'];
    private const TTL = 60;          // eine Tafel gilt eine Minute

    /** Nur für Tests: Schlüssel als vorhanden behandeln. */
    public static ?bool $forceConfigured = null;

    private static ?array $stations = null;

    public static function configured(): bool
    {
        if (self::$forceConfigured !== null) {
            return self::$forceConfigured;
        }
        return trim((string) cfg('db_client_id', '')) !== '' && trim((string) cfg('db_api_key', '')) !== '';
    }

    public static function attribution(): array
    {
        return ['label' => 'Deutsche Bahn (OpenBoards)', 'url' => 'https://developers.deutschebahn.com/'];
    }

    // ---------- Bahnhöfe ----------

    public static function norm(string $name): string
    {
        $n = mb_strtolower($name);
        $n = preg_replace('/\s*\([^)]*\)\s*$/u', '', $n);
        $n = preg_replace('/(,\s*|\s+)(bahnhof|bf\.?)$/u', '', $n);
        $n = str_replace(['ß', 'hbf'], ['ss', 'hauptbahnhof'], $n);
        return preg_replace('/[^\p{L}\p{N}]+/u', '', $n);
    }

    private static function stations(): array
    {
        if (self::$stations === null) {
            $raw = @file_get_contents(__DIR__ . '/data/db-stations.json');
            self::$stations = $raw ? (json_decode($raw, true) ?: []) : [];
        }
        return self::$stations;
    }

    /**
     * EVA-Nummer eines Bahnhofs: der nächste DB-Bahnhof im Umkreis von 800 m (bei gleichem Namen bis 2 km),
     * ohne Lage über den genauen Namen.
     */
    public static function eva(string $name, ?float $lat = null, ?float $lon = null): ?string
    {
        $want = self::norm($name);
        $byName = null;
        $best = null;
        $bestD = INF;
        foreach (self::stations() as [$eva, $sName, $sLat, $sLon]) {
            $same = $want !== '' && self::norm($sName) === $want;
            if ($same && $byName === null) {
                $byName = $eva;
            }
            if ($lat !== null && $lon !== null && ($lat != 0.0 || $lon != 0.0)) {
                $d = self::distance($lat, $lon, (float) $sLat, (float) $sLon);
                if ($d <= ($same ? 2000 : 800) && $d < $bestD) {
                    $best = $eva;
                    $bestD = $d;
                }
            }
        }
        return $best ?? $byName;
    }

    private static function distance(float $a, float $b, float $c, float $d): float
    {
        $r = 6371000;
        $dLat = deg2rad($c - $a);
        $dLon = deg2rad($d - $b);
        $x = sin($dLat / 2) ** 2 + cos(deg2rad($a)) * cos(deg2rad($c)) * sin($dLon / 2) ** 2;
        return 2 * $r * asin(min(1, sqrt($x)));
    }

    /**
     * Verbindungstest fürs Admin-Panel: eine Abfrage der Abfahrten in Neubrandenburg, ohne Zwischenspeicher.
     * @return array{ok:bool, reason?:string, ms?:int, entries?:int}
     */
    public static function check(): array
    {
        if (!self::configured()) {
            return ['ok' => false, 'reason' => 'nokeys'];
        }
        $t0 = microtime(true);
        try {
            $now = time();
            $data = Http::postJson(self::BASE . '/departures', json_encode([
                'stopPlaceOrStation' => ['evaNumbers' => ['8010241']],
                'timeWindow' => ['timeStart' => gmdate('Y-m-d\TH:i:s\Z', $now), 'timeEnd' => gmdate('Y-m-d\TH:i:s\Z', $now + 3600)],
                'maxEntriesPerTransportType' => 5,
                'languages' => ['deu'],
            ]), self::headers(), 8);
            $ms = (int) round((microtime(true) - $t0) * 1000);
            RequestLog::add(0, 'db', 'db', self::PROVIDER, 'ok', $ms, '');
            return ['ok' => true, 'ms' => $ms, 'entries' => count($data['departures'] ?? [])];
        } catch (ProviderError $e) {
            $ms = (int) round((microtime(true) - $t0) * 1000);
            RequestLog::add(0, 'db', 'db', self::PROVIDER, 'perror', $ms, $e->reason);
            return ['ok' => false, 'reason' => $e->reason, 'ms' => $ms];
        }
    }

    private static function headers(): array
    {
        return [
            'DB-Client-ID: ' . trim((string) cfg('db_client_id', '')),
            'DB-Api-Key: ' . trim((string) cfg('db_api_key', '')),
            'Content-Type: application/json',
        ];
    }

    // ---------- Abfragen ----------

    /**
     * Abfahrten oder Ankünfte eines Bahnhofs in der Stunde um $ts (aus dem Zwischenspeicher, wenn frisch).
     * @return list<array{cat:string,num:string,line:string,pt:int,t:int,pp:?string,cp:?string,cancelled:bool}>
     */
    public static function board(string $eva, string $kind, int $ts): array
    {
        $from = $ts - ($ts % 3600);
        $key = "dbob|$eva|$kind|$from";
        $hit = Cache::get($key);
        if ($hit !== null) {
            return $hit['e'];
        }
        $slot = 'dbob-rl|' . intdiv(time(), 60);
        $used = (int) (Cache::get($slot)['n'] ?? 0);
        if ($used >= self::PER_MINUTE) {
            return [];
        }
        Cache::put($slot, ['n' => $used + 1], 70);
        $t0 = microtime(true);
        try {
            $data = Http::postJson(self::BASE . '/' . ($kind === 'ar' ? 'arrivals' : 'departures'), json_encode([
                'stopPlaceOrStation' => ['evaNumbers' => [$eva]],
                'timeWindow' => ['timeStart' => gmdate('Y-m-d\TH:i:s\Z', $from), 'timeEnd' => gmdate('Y-m-d\TH:i:s\Z', $from + 4200)],
                'maxEntriesPerTransportType' => 50,
                'languages' => ['deu'],
            ]), self::headers(), 8);
            RequestLog::add(0, 'db', 'db', self::PROVIDER, 'ok', (int) round((microtime(true) - $t0) * 1000), '');
        } catch (ProviderError $e) {
            RequestLog::add(0, 'db', 'db', self::PROVIDER, 'perror', (int) round((microtime(true) - $t0) * 1000), $e->reason);
            if ($e->reason === 'http404') {
                Cache::put($key, ['e' => []], 600); // Bahnhof ohne Daten: nicht ständig neu fragen
            }
            return [];
        }
        $out = [];
        foreach (($kind === 'ar' ? ($data['arrivals'] ?? []) : ($data['departures'] ?? [])) as $e) {
            if (!is_array($e)) {
                continue;
            }
            $pt = strtotime((string) ($e['timeSchedule'] ?? ''));
            if (!$pt) {
                continue;
            }
            $t = strtotime((string) ($e['time'] ?? '')) ?: $pt;
            $tr = is_array($e['transport'] ?? null) ? $e['transport'] : [];
            $out[] = [
                'cat' => (string) ($tr['category'] ?? ''),
                'num' => (string) ($tr['journeyNumber'] ?? ''),
                'line' => (string) ($tr['line']['name'] ?? ''),
                'pt' => $pt,
                't' => $t,
                'pp' => isset($e['platformSchedule']['name']) ? (string) $e['platformSchedule']['name'] : null,
                'cp' => isset($e['platform']['name']) ? (string) $e['platform']['name'] : null,
                'cancelled' => !empty($e['cancelled']) || !empty($e['journeyInfo']['journeyCancelled']),
            ];
        }
        Cache::put($key, ['e' => $out], self::TTL);
        return $out;
    }

    /** Passt ein Eintrag der DB zu unserer Linie? */
    public static function lineMatches(string $ours, array $e): bool
    {
        $ours = trim($ours);
        $nums = [];
        if (preg_match('/\((\d{2,6})\)/', $ours, $m)) {
            $nums[] = $m[1];
        }
        if (preg_match('/^([A-Za-zÄÖÜäöü]+)\s*-?\s*(\d+[a-z]?)\b/u', $ours, $m)) {
            $cat = strtoupper($m[1]);
            $num = $m[2];
            if ($e['num'] !== '' && $e['num'] === $num) {
                return true; // z. B. „ICE 931“
            }
            if ($e['cat'] !== '' && strtoupper($e['cat']) === $cat && ($e['line'] === $num || $e['line'] === $cat . $num)) {
                return true; // z. B. „RE5“ ↔ c=RE l=5, „S1“ ↔ c=S l=1
            }
        }
        return $e['num'] !== '' && in_array($e['num'], $nums, true);
    }

    /** Sucht den passenden Halt: gleiche Plan-Zeit, passende Linie (oder als einziger Zug zu dieser Minute). */
    private static function find(array $board, int $planned, string $line): ?array
    {
        $atTime = array_values(array_filter($board, fn ($e) => abs($e['pt'] - $planned) < 60));
        foreach ($atTime as $e) {
            if (self::lineMatches($line, $e)) {
                return $e;
            }
        }
        return count($atTime) === 1 && $line === '' ? $atTime[0] : null;
    }

    /** Überträgt die DB-Daten auf einen Haltepunkt (from/to eines Abschnitts). Gibt true zurück, wenn etwas kam. */
    private static function apply(array &$point, ?array $e): bool
    {
        if ($e === null) {
            return false;
        }
        $point['time'] = date('c', $e['t']);
        if ($e['cp'] !== null && $e['cp'] !== '') {
            $point['platform'] = $e['cp'];
        } elseif (empty($point['platform']) && $e['pp']) {
            $point['platform'] = $e['pp'];
        }
        if ($e['cancelled']) {
            $point['cancelled'] = true;
        }
        return true;
    }

    /** Ergänzt die Zugabschnitte einer Verbindung. */
    public static function enrichJourney(array $j, ?int $now = null): array
    {
        $now ??= time();
        if (!self::configured() || empty($j['legs'])) {
            return $j;
        }
        $hit = false;
        foreach ($j['legs'] as &$l) {
            if (!empty($l['walk']) || !in_array($l['mode'] ?? '', self::RAIL, true)) {
                continue;
            }
            $legHit = false;
            foreach (['from' => 'dp', 'to' => 'ar'] as $side => $kind) {
                $p = $l[$side] ?? null;
                $planned = $p ? strtotime((string) ($p['planned'] ?? $p['time'] ?? '')) : false;
                if (!$planned || $planned < $now - 3 * 3600 || $planned > $now + 12 * 3600) {
                    continue;
                }
                $eva = self::eva((string) ($p['name'] ?? ''), isset($p['lat']) ? (float) $p['lat'] : null, isset($p['lon']) ? (float) $p['lon'] : null);
                if ($eva === null) {
                    continue;
                }
                if (self::apply($l[$side], self::find(self::board($eva, $kind, $planned), $planned, (string) ($l['line'] ?? '')))) {
                    $hit = $legHit = true;
                }
            }
            if ($legHit && isset($l['from']['time'], $l['from']['planned'])) {
                $l['delayMin'] = (int) round((strtotime($l['from']['time']) - strtotime($l['from']['planned'])) / 60);
            }
        }
        unset($l);
        if ($hit) {
            $rides = array_values(array_filter($j['legs'], fn ($l) => empty($l['walk'])));
            if ($rides) {
                $j['dep'] = $j['legs'][0]['from']['time'] ?? $j['dep'];
                $j['arr'] = $j['legs'][count($j['legs']) - 1]['to']['time'] ?? $j['arr'];
            }
            $j['realtime'] = true;
            $j['dbRealtime'] = true;
        }
        return $j;
    }

    /** Ergänzt Züge auf einer Abfahrtstafel. */
    public static function enrichDepartures(array $stop, array $deps): array
    {
        if (!self::configured() || !array_filter($deps, fn ($d) => in_array($d['mode'] ?? '', self::RAIL, true))) {
            return $deps;
        }
        $eva = self::eva((string) ($stop['origName'] ?? $stop['name'] ?? ''), isset($stop['lat']) ? (float) $stop['lat'] : null, isset($stop['lon']) ? (float) $stop['lon'] : null);
        if ($eva === null) {
            return $deps;
        }
        $boards = [];
        foreach ($deps as &$d) {
            if (!in_array($d['mode'] ?? '', self::RAIL, true)) {
                continue;
            }
            $planned = strtotime((string) ($d['planned'] ?? $d['when'] ?? ''));
            if (!$planned) {
                continue;
            }
            $hour = date('ymdH', $planned);
            $boards[$hour] ??= self::board($eva, 'dp', $planned);
            $e = self::find($boards[$hour], $planned, (string) ($d['line'] ?? ''));
            if ($e === null) {
                continue;
            }
            $p = ['time' => $d['when'] ?? null, 'platform' => $d['platform'] ?? null];
            self::apply($p, $e);
            $d['when'] = $p['time'];
            $d['platform'] = $p['platform'];
            if (!empty($p['cancelled'])) {
                $d['cancelled'] = true;
            }
            $d['delayMin'] = $d['when'] ? (int) round((strtotime($d['when']) - $planned) / 60) : $d['delayMin'];
            $d['realtime'] = true;
        }
        unset($d);
        return $deps;
    }
}
