<?php
declare(strict_types=1);

/** Fragt die Datenquellen eines Verkehrsbetriebs der Reihe nach ab, mit Cache, Ersatzquelle und Protokoll. */
final class Transit
{
    /** @var array<string, Provider> */
    private static array $providers = [];

    public static function provider(string $id): Provider
    {
        return self::$providers[$id] ??= match ($id) {
            'transitous' => new Transitous(),
            'bvgrest' => new BvgRest(),
            'vbbrest' => new BvgRest('https://v6.vbb.transport.rest', 'vbbrest', 'vbb:', 'VBB'),
            'geofox' => new Geofox(),
            default => throw new LogicException("Unbekannte Datenquelle $id"),
        };
    }

    public static function providerLabel(string $id): string
    {
        return match ($id) {
            'transitous' => 'Transitous',
            'bvgrest' => 'v6.bvg.transport.rest',
            'vbbrest' => 'v6.vbb.transport.rest',
            'geofox' => 'Geofox (HVV)',
            DbRealtime::PROVIDER => 'DB OpenBoards (Echtzeit)',
            default => $id,
        };
    }

    public static function searchStops(array $user, string $opId, string $query): array
    {
        $query = clean_text($query, 80);
        if (mb_strlen($query) < 2) {
            return ['stops' => [], 'attribution' => [], 'provider' => null];
        }
        $op = Operators::get($opId);
        $result = StopNames::apply($op['id'], self::run($user, $op, 'stops', $op['providers'], '', 86400,
            fn (Provider $p) => ['stops' => $p->searchStops($op, $query)],
            "stops|{$op['id']}|" . mb_strtolower($query)));
        // Eigene Namen zuerst, damit z. B. "Unkel" die umbenannte Haltestelle findet
        $aliases = StopNames::searchAliases($op['id'], $query);
        if ($aliases) {
            $ids = array_column($aliases, 'id');
            $result['stops'] = array_merge($aliases, array_values(array_filter($result['stops'], fn ($s) => !in_array($s['id'], $ids, true))));
        }
        return $result;
    }

    public static function departures(array $user, string $opId, array $stop, ?int $time): array
    {
        $op = Operators::get($opId);
        $stop = self::cleanStop($stop);
        $ttl = $time === null ? 30 : 120;
        $timeKey = $time === null ? 'now:' . intdiv(time(), 30) : (string) $time;
        $res = StopNames::apply($op['id'], Platforms::departures($op['id'], $stop, self::run($user, $op, 'departures', self::ordered($op, [$stop]), $stop['name'], $ttl,
            fn (Provider $p) => ['departures' => $p->departures($op, $stop, $time)],
            "dep|{$op['id']}|{$stop['id']}|{$stop['lat']},{$stop['lon']}|$timeKey")));
        if (DbRealtime::configured() && !empty($res['departures'])) {
            $before = json_encode($res['departures']);
            $res['departures'] = DbRealtime::enrichDepartures($stop, $res['departures']);
            if (json_encode($res['departures']) !== $before) {
                $res['attribution'][] = DbRealtime::attribution();
            }
        }
        return $res;
    }

    /** Gemerkte Fahrt: die passende Verbindung (gleiche Linien, Soll-Abfahrt ±90 s) mit DB-Echtzeit ergänzen. */
    public static function enrichMatching(array $res, mixed $want): array
    {
        if (!DbRealtime::configured() || !is_array($want) || empty($res['journeys'])) {
            return $res;
        }
        $at = strtotime((string) ($want['plannedDep'] ?? ''));
        $sig = (string) ($want['sig'] ?? '');
        foreach ($res['journeys'] as $i => $j) {
            $pd = strtotime((string) ($j['plannedDep'] ?? $j['dep'] ?? ''));
            if ($at && $pd && abs($pd - $at) <= 90 && PushCron::lineSig($j) === $sig) {
                $e = DbRealtime::enrichJourney($j);
                if (!empty($e['dbRealtime'])) {
                    $res['journeys'][$i] = self::markJourneys([$e])[0];
                    $res['attribution'][] = DbRealtime::attribution();
                }
                break;
            }
        }
        return $res;
    }

    public static function journeys(array $user, string $opId, array $from, array $to, ?int $time, bool $arriveBy, array $opts = []): array
    {
        $op = Operators::get($opId);
        $from = self::cleanStop($from);
        $to = self::cleanStop($to);
        $timeKey = $time === null ? 'now:' . intdiv(time(), 60) : (string) $time;
        $opts = self::cleanOpts($opts);
        return StopNames::apply($op['id'], Platforms::journeys($op['id'], self::run($user, $op, 'journeys', self::ordered($op, [$from, $to]), $from['name'], 60,
            fn (Provider $p) => ['journeys' => self::markJourneys($p->journeys($op, $from, $to, $time, $arriveBy, $opts))],
            "jrn|{$op['id']}|{$from['id']}|{$to['id']}|$timeKey|" . ($arriveBy ? 'a' : 'd') . '|' . json_encode($opts))));
    }

    /** Verbindungssuche für den Cronjob: ohne Nutzer und ohne Anfragegrenze, teilt sich den Zwischenspeicher mit der App. */
    public static function journeysCron(string $opId, array $from, array $to, int $time, string $action = 'cron'): array
    {
        $op = Operators::get($opId);
        $from = self::cleanStop($from);
        $to = self::cleanStop($to);
        return StopNames::apply($op['id'], Platforms::journeys($op['id'], self::run(['id' => 0], $op, $action, self::ordered($op, [$from, $to]), $from['name'], 60,
            fn (Provider $p) => ['journeys' => self::markJourneys($p->journeys($op, $from, $to, $time, false, []))],
            "jrn|{$op['id']}|{$from['id']}|{$to['id']}|$time|d|[]")));
    }

    /** Prüft die Suchoptionen der App. */
    public static function cleanOpts(mixed $o): array
    {
        $o = is_array($o) ? $o : [];
        $out = [];
        if (isset($o['maxTransfers']) && is_numeric($o['maxTransfers']) && (int) $o['maxTransfers'] >= 0 && (int) $o['maxTransfers'] <= 5) {
            $out['maxTransfers'] = (int) $o['maxTransfers'];
        }
        if (!empty($o['extraTransfer']) && is_numeric($o['extraTransfer'])) {
            $out['extraTransfer'] = max(0, min(15, (int) $o['extraTransfer']));
        }
        if (!empty($o['modes']) && is_array($o['modes'])) {
            $modes = array_values(array_intersect(['rail', 'suburban', 'subway', 'tram', 'bus', 'ferry'], $o['modes']));
            if ($modes && count($modes) < 6) {
                $out['modes'] = $modes;
            }
        }
        if (!empty($o['accessible'])) {
            $out['accessible'] = true;
        }
        return $out;
    }

    /**
     * Ergänzt Umstiege (Fußweg, Wartezeit, knapp/gefährdet) und Markierungen "Schnellste"/"Wenigste Umstiege".
     */
    public static function markJourneys(array $journeys): array
    {
        foreach ($journeys as &$j) {
            $transfers = [];
            $prevRide = null;
            $walk = 0;
            foreach ($j['legs'] as $i => $leg) {
                if ($leg['walk']) {
                    if ($prevRide !== null) {
                        $walk += (int) $leg['durationMin'];
                    }
                    continue;
                }
                if ($prevRide !== null) {
                    $arr = strtotime((string) $j['legs'][$prevRide]['to']['time']);
                    $dep = strtotime((string) $leg['from']['time']);
                    $gap = ($arr && $dep) ? (int) round(($dep - $arr) / 60) : null;
                    $wait = $gap === null ? null : $gap - $walk;
                    $transfers[] = [
                        'afterLeg' => $prevRide,
                        'beforeLeg' => $i,
                        'walkMin' => $walk,
                        'waitMin' => $wait === null ? null : max(0, $wait),
                        'status' => $wait === null ? 'ok' : ($wait < 0 ? 'risk' : ($wait < 2 ? 'tight' : 'ok')),
                    ];
                }
                $prevRide = $i;
                $walk = 0;
            }
            $j['transferInfo'] = $transfers;
            $j['tightest'] = array_reduce($transfers, fn ($c, $t) => $t['status'] === 'risk' || ($t['status'] === 'tight' && $c !== 'risk') ? $t['status'] : $c, 'ok');
        }
        unset($j);
        if (count($journeys) > 1) {
            $durations = array_column($journeys, 'durationMin');
            $minDur = min($durations);
            $minTr = min(array_column($journeys, 'transfers'));
            $fastest = array_search($minDur, $durations, true);
            foreach ($journeys as $k => &$j) {
                $j['tags'] = [];
                if ($k === $fastest && $minDur < max($durations)) {
                    $j['tags'][] = 'Schnellste';
                }
                if ($j['transfers'] === $minTr && count(array_filter($journeys, fn ($x) => $x['transfers'] === $minTr)) < count($journeys)) {
                    $j['tags'][] = 'Wenigste Umstiege';
                }
            }
            unset($j);
        }
        return $journeys;
    }

    /**
     * Gemeinsamer Ablauf: Cache prüfen, Quellen nacheinander versuchen, Ergebnis speichern und protokollieren.
     */
    private static function run(array $user, array $op, string $action, array $chain, string $label, int $ttl, callable $fetch, string $cacheKey): array
    {
        if ($user['id'] !== 0) {
            Auth::enforceRateLimit($user, $op['id'], $action);
        }
        $cached = Cache::get("$cacheKey|{$chain[0]}");
        if ($cached !== null) {
            RequestLog::add($user['id'], $op['id'], $action, (string) ($cached['provider'] ?? ''), 'cached', 0, $label);
            return ['cached' => true] + $cached;
        }
        $errors = [];
        $emptyBefore = false;
        foreach ($chain as $i => $providerId) {
            $provider = self::provider($providerId);
            $start = microtime(true);
            try {
                $result = $fetch($provider);
                $ms = (int) round((microtime(true) - $start) * 1000);
                $result += [
                    'provider' => $providerId,
                    'attribution' => $provider->attribution(),
                    'fallback' => $i > 0,
                    'note' => $i > 0 && !$emptyBefore ? self::providerLabel($chain[0]) . ' ist gerade nicht erreichbar. Daten von ' . self::providerLabel($providerId) . '.' : null,
                ];
                // Leere Ergebnisse nur kurz merken, damit ein Aussetzer nicht einen Tag lang hängen bleibt
                $isEmpty = ($result['stops'] ?? $result['departures'] ?? $result['journeys'] ?? []) === [];
                // Keine Haltestelle gefunden? Dann die nächste Quelle fragen, bevor "Nichts gefunden" kommt
                if ($action === 'stops' && $isEmpty && $i < count($chain) - 1) {
                    RequestLog::add($user['id'], $op['id'], $action, $providerId, 'ok', (int) round((microtime(true) - $start) * 1000), $label);
                    $emptyBefore = true;
                    continue;
                }
                Cache::put("$cacheKey|{$chain[0]}", $result, $isEmpty ? min($ttl, 120) : $ttl);
                RequestLog::add($user['id'], $op['id'], $action, $providerId, 'ok', $ms, $label);
                return $result + ['cached' => false];
            } catch (ProviderError $e) {
                $ms = (int) round((microtime(true) - $start) * 1000);
                $errors[] = self::providerLabel($providerId) . ': ' . $e->getMessage();
                RequestLog::add($user['id'], $op['id'], $action, $providerId, 'perror', $ms, $e->reason);
            }
        }
        RequestLog::add($user['id'], $op['id'], $action, '', 'error', 0, $label);
        error_log('Mobility: alle Quellen fehlgeschlagen: ' . implode(' | ', $errors));
        throw new UserError('Die Datenquellen antworten gerade nicht. Bitte versuch es gleich noch einmal.', 502);
    }

    /** Quellen, die die Haltestellen-IDs kennen, kommen zuerst; die Reihenfolge des Betriebs bleibt sonst erhalten. */
    private static function ordered(array $op, array $stops): array
    {
        $chain = $op['providers'];
        foreach ($chain as $providerId) {
            $p = self::provider($providerId);
            $all = true;
            foreach ($stops as $s) {
                $all = $all && $p->owns($s['id']);
            }
            if ($all) {
                return array_values(array_unique(array_merge([$providerId], $chain)));
            }
        }
        return $chain;
    }

    public static function cleanStop(mixed $stop): array
    {
        if (!is_array($stop)) {
            throw new UserError('Haltestelle fehlt.');
        }
        $id = clean_text($stop['id'] ?? '', 120);
        if ($id === '' || !preg_match('/^(tr|bvg|vbb|gf):\S+$/u', $id)) {
            throw new UserError('Ungültige Haltestelle.');
        }
        $lat = is_numeric($stop['lat'] ?? null) ? (float) $stop['lat'] : 0.0;
        $lon = is_numeric($stop['lon'] ?? null) ? (float) $stop['lon'] : 0.0;
        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            $lat = $lon = 0.0;
        }
        $out = ['id' => $id, 'name' => clean_text($stop['name'] ?? '', 120), 'lat' => $lat, 'lon' => $lon];
        $orig = clean_text($stop['origName'] ?? '', 120);
        if ($orig !== '') {
            $out['origName'] = $orig; // Originalname (vor eigener Umbenennung), z. B. für Bussteige
        }
        return $out;
    }
}
