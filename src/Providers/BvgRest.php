<?php
declare(strict_types=1);

/**
 * transport.rest: inoffizielle, freie Schnittstellen (mit Echtzeit), gleicher Aufbau für BVG und VBB.
 *   v6.bvg.transport.rest  → BVG-Auskunft (Berlin)
 *   v6.vbb.transport.rest  → VBB-Auskunft (Berlin und Brandenburg)
 */
final class BvgRest extends Provider
{
    public function __construct(
        private readonly string $base = 'https://v6.bvg.transport.rest',
        private readonly string $pid = 'bvgrest',
        private readonly string $pfx = 'bvg:',
        private readonly string $label = 'BVG',
    ) {
    }

    public function id(): string
    {
        return $this->pid;
    }

    public function prefix(): string
    {
        return $this->pfx;
    }

    public function attribution(): array
    {
        $host = (string) parse_url($this->base, PHP_URL_HOST);
        return [['label' => $host, 'url' => $this->base . '/']];
    }

    public function searchStops(array $op, string $query): array
    {
        $data = Http::getJson($this->base . '/locations', [
            'query' => $query, 'results' => 8, 'stops' => true,
            'addresses' => false, 'poi' => false, 'language' => 'de',
        ]);
        $stops = [];
        foreach ($data as $loc) {
            // BVG liefert "stop", die VBB-Auskunft für größere Bahnhöfe "station"
            if (!is_array($loc) || !in_array($loc['type'] ?? '', ['stop', 'station'], true) || empty($loc['id'])) {
                continue;
            }
            $stops[] = $this->mapStop($loc);
        }
        return $stops;
    }

    public function departures(array $op, array $stop, ?int $time): array
    {
        $id = $this->resolveId($stop);
        $q = ['duration' => 40, 'results' => 30, 'language' => 'de', 'remarks' => true];
        if ($time !== null) {
            $q['when'] = self::iso($time);
        }
        $data = Http::getJson($this->base . '/stops/' . rawurlencode($id) . '/departures', $q);
        $list = $data['departures'] ?? (array_is_list($data) ? $data : []);
        $out = [];
        foreach ($list as $d) {
            $planned = $d['plannedWhen'] ?? null;
            $when = $d['when'] ?? null;
            $cancelled = (bool) ($d['cancelled'] ?? false) || ($when === null && $planned !== null);
            $out[] = [
                'line' => (string) ($d['line']['name'] ?? '?'),
                'mode' => self::mode((string) ($d['line']['product'] ?? '')),
                'color' => null,
                'direction' => (string) ($d['direction'] ?? ''),
                'platform' => $d['platform'] ?? ($d['plannedPlatform'] ?? null),
                'planned' => $planned,
                'when' => $when ?? $planned,
                'delayMin' => isset($d['delay']) && is_numeric($d['delay']) ? (int) round($d['delay'] / 60) : null,
                'cancelled' => $cancelled,
                'realtime' => isset($d['delay']) && $d['delay'] !== null,
                'alerts' => self::mapRemarks($d['remarks'] ?? []),
            ];
        }
        return $out;
    }

    public function journeys(array $op, array $from, array $to, ?int $time, bool $arriveBy, array $opts = []): array
    {
        $q = ['results' => 5, 'language' => 'de', 'remarks' => true, 'stopovers' => true, 'polylines' => true];
        $q += $this->placeParams('from', $from);
        $q += $this->placeParams('to', $to);
        if ($time !== null) {
            $q[$arriveBy ? 'arrival' : 'departure'] = self::iso($time);
        }
        if (isset($opts['maxTransfers'])) {
            $q['transfers'] = $opts['maxTransfers'];
        }
        if (!empty($opts['extraTransfer'])) {
            $q['transferTime'] = $opts['extraTransfer'];
        }
        if (!empty($opts['accessible'])) {
            $q['accessibility'] = 'complete';
        }
        if (!empty($opts['modes'])) {
            $products = ['suburban' => 'suburban', 'subway' => 'subway', 'tram' => 'tram', 'bus' => 'bus', 'ferry' => 'ferry', 'express' => 'rail', 'regional' => 'rail'];
            foreach ($products as $product => $mode) {
                $q[$product] = in_array($mode, $opts['modes'], true);
            }
        }
        $data = Http::getJson($this->base . '/journeys', $q, [], 20);
        $out = [];
        foreach ($data['journeys'] ?? [] as $j) {
            $legs = [];
            $realtime = false;
            $cancelled = false;
            foreach ($j['legs'] ?? [] as $leg) {
                $walk = !empty($leg['walking']);
                $legCancelled = (bool) ($leg['cancelled'] ?? false);
                $cancelled = $cancelled || $legCancelled;
                $dep = $leg['departure'] ?? null;
                $pDep = $leg['plannedDeparture'] ?? $dep;
                $arr = $leg['arrival'] ?? null;
                $pArr = $leg['plannedArrival'] ?? $arr;
                $delay = isset($leg['departureDelay']) && is_numeric($leg['departureDelay'])
                    ? (int) round($leg['departureDelay'] / 60) : null;
                if ($delay !== null) {
                    $realtime = true;
                }
                $legs[] = [
                    'walk' => $walk,
                    'mode' => $walk ? 'walk' : self::mode((string) ($leg['line']['product'] ?? '')),
                    'line' => $walk ? null : ($leg['line']['name'] ?? '?'),
                    'color' => null,
                    'direction' => $walk ? null : ($leg['direction'] ?? null),
                    'from' => [
                        'id' => ($leg['origin']['type'] ?? '') === 'stop' || ($leg['origin']['type'] ?? '') === 'station' ? $this->prefix() . $leg['origin']['id'] : null,
                        'name' => (string) ($leg['origin']['name'] ?? ''),
                        'time' => $dep ?? $pDep,
                        'planned' => $pDep,
                        'platform' => $leg['departurePlatform'] ?? ($leg['plannedDeparturePlatform'] ?? null),
                    ] + self::placeCoord($leg['origin'] ?? []),
                    'to' => [
                        'id' => ($leg['destination']['type'] ?? '') === 'stop' || ($leg['destination']['type'] ?? '') === 'station' ? $this->prefix() . $leg['destination']['id'] : null,
                        'name' => (string) ($leg['destination']['name'] ?? ''),
                        'time' => $arr ?? $pArr,
                        'planned' => $pArr,
                        'platform' => $leg['arrivalPlatform'] ?? ($leg['plannedArrivalPlatform'] ?? null),
                    ] + self::placeCoord($leg['destination'] ?? []),
                    'path' => $walk ? self::geoPath($leg['polyline'] ?? null) : null,
                    'distance' => isset($leg['distance']) && is_numeric($leg['distance']) ? (int) $leg['distance'] : null,
                    'durationMin' => self::minutesBetween($dep ?? $pDep, $arr ?? $pArr),
                    'delayMin' => $delay,
                    'cancelled' => $legCancelled,
                    'stops' => self::mapStopovers($leg['stopovers'] ?? []),
                    'alerts' => self::mapRemarks($leg['remarks'] ?? []),
                ];
            }
            if (!$legs) {
                continue;
            }
            $first = $legs[0];
            $last = $legs[count($legs) - 1];
            $rides = count(array_filter($legs, fn ($l) => !$l['walk']));
            $out[] = [
                'dep' => $first['from']['time'],
                'arr' => $last['to']['time'],
                'plannedDep' => $first['from']['planned'],
                'plannedArr' => $last['to']['planned'],
                'durationMin' => self::minutesBetween($first['from']['time'], $last['to']['time']),
                'transfers' => max(0, $rides - 1),
                'realtime' => $realtime,
                'cancelled' => $cancelled,
                'alerts' => self::mergeAlerts(...array_column($legs, 'alerts')),
                'legs' => $legs,
            ];
        }
        return $out;
    }

    private function mapStop(array $loc): array
    {
        return [
            'id' => $this->prefix() . $loc['id'],
            'name' => (string) ($loc['name'] ?? ''),
            'place' => self::placeOf((string) ($loc['name'] ?? ''), (float) ($loc['location']['latitude'] ?? 0), (float) ($loc['location']['longitude'] ?? 0)),
            'lat' => (float) ($loc['location']['latitude'] ?? 0),
            'lon' => (float) ($loc['location']['longitude'] ?? 0),
        ];
    }

    /**
     * Ort einer Haltestelle aus ihrem Namen:
     *   "Potsdam, Pirschheide Bhf"          → Potsdam
     *   "S+U Potsdamer Platz Bhf (Berlin)"  → Berlin
     *   "S+U Alexanderplatz"                → Berlin, wenn sie im Berliner Stadtgebiet liegt, sonst kein Ort
     */
    public static function placeOf(string $name, float $lat, float $lon): ?string
    {
        if (preg_match('/\(([^()]{2,40})\)\s*$/u', $name, $m)) {
            return trim($m[1]);
        }
        $plain = (string) preg_replace('/^(S\+U|S|U)\s+/u', '', trim($name));
        if (preg_match('/^([^,]{2,40}),\s*\S/u', $plain, $m)) {
            return trim($m[1]);
        }
        // grob das Berliner Stadtgebiet (ohne Potsdam, Teltow und andere Nachbarorte, die ohnehin "Ort, …" heißen)
        if ($lat >= 52.338 && $lat <= 52.676 && $lon >= 13.090 && $lon <= 13.761) {
            return 'Berlin';
        }
        return null;
    }

    /** Findet für eine fremde Haltestelle die nächste BVG-Haltestelle. */
    private function resolveId(array $stop): string
    {
        if ($this->owns((string) ($stop['id'] ?? ''))) {
            return $this->rawId($stop['id']);
        }
        if (!self::hasCoords($stop)) {
            throw new ProviderError("Haltestelle für {$this->label} unbekannt");
        }
        $near = Http::getJson($this->base . '/locations/nearby', [
            'latitude' => $stop['lat'], 'longitude' => $stop['lon'], 'results' => 1, 'distance' => 300,
        ]);
        if (empty($near[0]['id'])) {
            throw new ProviderError("Keine {$this->label}-Haltestelle in der Nähe gefunden");
        }
        return (string) $near[0]['id'];
    }

    private function placeParams(string $key, array $stop): array
    {
        if ($this->owns((string) ($stop['id'] ?? ''))) {
            return [$key => $this->rawId($stop['id'])];
        }
        if (self::hasCoords($stop)) {
            return [
                "$key.latitude" => $stop['lat'],
                "$key.longitude" => $stop['lon'],
                "$key.address" => $stop['name'] ?? 'Ort',
            ];
        }
        throw new ProviderError("Haltestelle für {$this->label} unbekannt");
    }

    /** Koordinaten eines Ortes (Haltestelle: location.latitude, Adresse: latitude). */
    private static function placeCoord(array $p): array
    {
        return self::coord($p['location']['latitude'] ?? ($p['latitude'] ?? null), $p['location']['longitude'] ?? ($p['longitude'] ?? null));
    }

    /** GeoJSON (FeatureCollection aus Punkten oder LineString) → [[lat, lon], …]. */
    private static function geoPath(mixed $poly): ?array
    {
        if (!is_array($poly)) {
            return null;
        }
        $pts = [];
        foreach ($poly['features'] ?? [] as $f) {
            $c = $f['geometry']['coordinates'] ?? null;
            if (($f['geometry']['type'] ?? '') === 'Point' && is_array($c) && count($c) >= 2) {
                $pts[] = [(float) $c[1], (float) $c[0]];
            }
        }
        if (!$pts && ($poly['type'] ?? '') === 'LineString') {
            foreach ($poly['coordinates'] ?? [] as $c) {
                $pts[] = [(float) $c[1], (float) $c[0]];
            }
        }
        return count($pts) >= 2 ? array_slice($pts, 0, 400) : null;
    }

    /** Zwischenhalte ohne Start und Ziel des Abschnitts. */
    private static function mapStopovers(array $stopovers): array
    {
        $inner = array_slice($stopovers, 1, max(0, count($stopovers) - 2));
        $out = [];
        foreach ($inner as $so) {
            $out[] = self::stopover(
                (string) ($so['stop']['name'] ?? ''),
                $so['departure'] ?? ($so['arrival'] ?? null),
                $so['plannedDeparture'] ?? ($so['plannedArrival'] ?? null),
                (bool) ($so['cancelled'] ?? false)
            );
        }
        return $out;
    }

    /** Nur echte Meldungen (warning, status); Hinweise wie "Fahrradmitnahme" bleiben weg. */
    private static function mapRemarks(array $remarks): array
    {
        $out = [];
        foreach ($remarks as $r) {
            if (!is_array($r) || !in_array($r['type'] ?? '', ['warning', 'status'], true)) {
                continue;
            }
            $sev = ($r['type'] === 'warning') ? 'warning' : 'info';
            $out[] = self::alert((string) ($r['summary'] ?? ''), (string) ($r['text'] ?? ''), $sev);
        }
        return self::mergeAlerts($out);
    }

    private static function minutesBetween(?string $a, ?string $b): int
    {
        if (!$a || !$b) {
            return 0;
        }
        return (int) round((strtotime($b) - strtotime($a)) / 60);
    }
}
