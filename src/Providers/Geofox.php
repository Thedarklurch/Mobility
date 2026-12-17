<?php
declare(strict_types=1);

/**
 * HVV Geofox GTI. Wird erst aktiv, wenn in config.php Zugangsdaten stehen.
 * Hinweis: ohne Zugang ungetestet; beim ersten Einsatz gemeinsam prüfen.
 */
final class Geofox extends Provider
{
    private const API_VERSION = 61;

    public static function isConfigured(): bool
    {
        return (string) cfg('geofox.user', '') !== '' && (string) cfg('geofox.password', '') !== '';
    }

    public function id(): string
    {
        return 'geofox';
    }

    public function prefix(): string
    {
        return 'gf:';
    }

    public function attribution(): array
    {
        return [['label' => 'hvv.de', 'url' => 'https://www.hvv.de/'], ['label' => 'Daten: HVV Geofox', 'url' => 'https://www.hvv.de/']];
    }

    public function searchStops(array $op, string $query): array
    {
        $data = $this->call('checkName', [
            'theName' => ['name' => $query, 'type' => 'STATION'],
            'maxList' => 8,
            'coordinateType' => 'EPSG_4326',
        ]);
        $stops = [];
        foreach ($data['results'] ?? [] as $r) {
            if (empty($r['id'])) {
                continue;
            }
            $stops[] = [
                'id' => $this->prefix() . $r['id'],
                'name' => (string) ($r['name'] ?? $r['combinedName'] ?? ''),
                'place' => (string) ($r['city'] ?? 'Hamburg'),
                'lat' => (float) ($r['coordinate']['y'] ?? 0),
                'lon' => (float) ($r['coordinate']['x'] ?? 0),
            ];
        }
        return $stops;
    }

    public function departures(array $op, array $stop, ?int $time): array
    {
        $t = $time ?? time();
        $data = $this->call('departureList', [
            'station' => ['id' => $this->ownId($stop), 'type' => 'STATION'],
            'time' => self::gtiTime($t),
            'maxList' => 30,
            'maxTimeOffset' => 120,
            'useRealtime' => true,
        ]);
        $base = self::parseGtiTime($data['time'] ?? null) ?? $t;
        $out = [];
        foreach ($data['departures'] ?? [] as $d) {
            $planned = $base + 60 * (int) ($d['timeOffset'] ?? 0);
            $hasDelay = isset($d['delay']) && is_numeric($d['delay']);
            $real = $planned + ($hasDelay ? (int) $d['delay'] : 0);
            $out[] = [
                'line' => (string) ($d['line']['name'] ?? '?'),
                'mode' => self::gtiMode($d['line'] ?? []),
                'color' => null,
                'direction' => (string) ($d['line']['direction'] ?? ''),
                'platform' => $d['realtimePlatform'] ?? ($d['platform'] ?? null),
                'planned' => self::iso($planned),
                'when' => self::iso($real),
                'delayMin' => $hasDelay ? (int) round($d['delay'] / 60) : null,
                'cancelled' => (bool) ($d['cancelled'] ?? false),
                'realtime' => $hasDelay,
                'alerts' => self::mapAttributes($d['attributes'] ?? []),
            ];
        }
        return $out;
    }

    public function journeys(array $op, array $from, array $to, ?int $time, bool $arriveBy, array $opts = []): array
    {
        $data = $this->call('getRoute', [
            'start' => ['id' => $this->ownId($from), 'type' => 'STATION'],
            'dest' => ['id' => $this->ownId($to), 'type' => 'STATION'],
            'time' => self::gtiTime($time ?? time()),
            'timeIsDeparture' => !$arriveBy,
            'schedulesBefore' => 0,
            'schedulesAfter' => 4,
            'realtime' => 'REALTIME',
            'intermediateStops' => true,
            'coordinateType' => 'EPSG_4326',
        ], 20);
        $schedules = $data['realtimeSchedules'] ?? ($data['schedules'] ?? []);
        $out = [];
        foreach ($schedules as $s) {
            $legs = [];
            $realtime = false;
            $cancelled = false;
            foreach ($s['scheduleElements'] ?? [] as $el) {
                $type = strtoupper((string) ($el['line']['type']['simpleType'] ?? ''));
                if (in_array($type, ['CHANGE', 'CHANGE_SAME_PLATFORM'], true)) {
                    continue;
                }
                $walk = $type === 'FOOTPATH';
                $pDep = self::parseGtiTime($el['from']['depTime'] ?? null);
                $pArr = self::parseGtiTime($el['to']['arrTime'] ?? null);
                $depDelay = isset($el['from']['depDelay']) && is_numeric($el['from']['depDelay']) ? (int) $el['from']['depDelay'] : null;
                $arrDelay = isset($el['to']['arrDelay']) && is_numeric($el['to']['arrDelay']) ? (int) $el['to']['arrDelay'] : null;
                if ($depDelay !== null || $arrDelay !== null) {
                    $realtime = true;
                }
                $legCancelled = (bool) ($el['cancelled'] ?? false);
                $cancelled = $cancelled || $legCancelled;
                $dep = $pDep === null ? null : $pDep + ($depDelay ?? 0);
                $arr = $pArr === null ? null : $pArr + ($arrDelay ?? 0);
                $legs[] = [
                    'walk' => $walk,
                    'mode' => $walk ? 'walk' : self::gtiMode($el['line'] ?? []),
                    'line' => $walk ? null : (string) ($el['line']['name'] ?? '?'),
                    'color' => null,
                    'direction' => $walk ? null : ($el['line']['direction'] ?? null),
                    'from' => ['name' => (string) ($el['from']['name'] ?? ''), 'time' => self::iso($dep), 'planned' => self::iso($pDep), 'platform' => $el['from']['platform'] ?? null]
                        + self::coord($el['from']['coordinate']['y'] ?? null, $el['from']['coordinate']['x'] ?? null),
                    'to' => ['name' => (string) ($el['to']['name'] ?? ''), 'time' => self::iso($arr), 'planned' => self::iso($pArr), 'platform' => $el['to']['platform'] ?? null]
                        + self::coord($el['to']['coordinate']['y'] ?? null, $el['to']['coordinate']['x'] ?? null),
                    'path' => null,
                    'distance' => null,
                    'durationMin' => ($dep !== null && $arr !== null) ? (int) round(($arr - $dep) / 60) : 0,
                    'delayMin' => $depDelay === null ? null : (int) round($depDelay / 60),
                    'cancelled' => $legCancelled,
                    'stops' => array_map(function ($st) {
                        $p = self::parseGtiTime($st['depTime'] ?? ($st['arrTime'] ?? null));
                        $delay = (int) ($st['depDelay'] ?? ($st['arrDelay'] ?? 0));
                        return self::stopover((string) ($st['name'] ?? ''), self::iso($p === null ? null : $p + $delay), self::iso($p));
                    }, $walk ? [] : ($el['intermediateStops'] ?? [])),
                    'alerts' => self::mapAttributes($el['attributes'] ?? []),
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
                'durationMin' => (int) ($s['time'] ?? round((strtotime((string) $last['to']['time']) - strtotime((string) $first['from']['time'])) / 60)),
                'transfers' => max(0, $rides - 1),
                'realtime' => $realtime,
                'cancelled' => $cancelled,
                'alerts' => self::mergeAlerts(...array_column($legs, 'alerts')),
                'legs' => $legs,
            ];
        }
        return $out;
    }

    private function ownId(array $stop): string
    {
        if (!$this->owns((string) ($stop['id'] ?? ''))) {
            throw new ProviderError('Haltestelle stammt nicht aus Geofox');
        }
        return $this->rawId($stop['id']);
    }

    private function call(string $method, array $payload, int $timeout = 12): array
    {
        if (!self::isConfigured()) {
            throw new ProviderError('Geofox ist nicht eingerichtet');
        }
        $payload = ['version' => self::API_VERSION, 'language' => 'de'] + $payload;
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $signature = base64_encode(hash_hmac('sha1', $body, (string) cfg('geofox.password'), true));
        $data = Http::postJson(rtrim((string) cfg('geofox.base_url'), '/') . '/' . $method, $body, [
            'Content-Type: application/json;charset=UTF-8',
            'geofox-auth-type: HmacSHA1',
            'geofox-auth-user: ' . cfg('geofox.user'),
            'geofox-auth-signature: ' . $signature,
            'X-Platform: web',
        ], $timeout);
        if (($data['returnCode'] ?? 'OK') !== 'OK') {
            throw new ProviderError('Geofox: ' . ($data['errorText'] ?? $data['returnCode']));
        }
        return $data;
    }

    /** Geofox liefert Hinweise und Störungen als "attributes". */
    private static function mapAttributes(array $attrs): array
    {
        $out = [];
        foreach ($attrs as $a) {
            if (!is_array($a) || empty($a['value'])) {
                continue;
            }
            $types = array_map('strtoupper', (array) ($a['types'] ?? []));
            $sev = array_intersect($types, ['REALTIME', 'ANNOUNCEMENT']) ? 'warning' : 'info';
            $out[] = self::alert((string) ($a['title'] ?? ''), (string) $a['value'], $sev);
        }
        return self::mergeAlerts($out);
    }

    private static function gtiTime(int $ts): array
    {
        return ['date' => date('d.m.Y', $ts), 'time' => date('H:i', $ts)];
    }

    private static function parseGtiTime(?array $t): ?int
    {
        if (!$t || empty($t['date']) || empty($t['time'])) {
            return null;
        }
        $dt = DateTime::createFromFormat('d.m.Y H:i', $t['date'] . ' ' . $t['time'], new DateTimeZone('Europe/Berlin'));
        return $dt ? $dt->getTimestamp() : null;
    }

    private static function gtiMode(array $line): string
    {
        $type = strtoupper((string) ($line['type']['simpleType'] ?? ''));
        $name = (string) ($line['name'] ?? '');
        return match (true) {
            $type === 'BUS' => 'bus',
            $type === 'SHIP' => 'ferry',
            $type === 'TRAIN' && preg_match('/^U\d/', $name) === 1 => 'subway',
            $type === 'TRAIN' && preg_match('/^S\d/', $name) === 1 => 'suburban',
            $type === 'TRAIN' => 'rail',
            default => 'other',
        };
    }
}
