<?php
declare(strict_types=1);

/** Transitous (MOTIS 2): deutschlandweit, Grundlage für neu.sw, VVW, VRS und vorerst HVV. */
final class Transitous extends Provider
{
    private const BASE = 'https://api.transitous.org';

    public function id(): string
    {
        return 'transitous';
    }

    public function prefix(): string
    {
        return 'tr:';
    }

    public function attribution(): array
    {
        return [
            ['label' => 'Transitous', 'url' => 'https://transitous.org/'],
            ['label' => 'Quellen', 'url' => 'https://transitous.org/sources/'],
            ['label' => '© OpenStreetMap-Mitwirkende', 'url' => 'https://www.openstreetmap.org/copyright'],
        ];
    }

    public function searchStops(array $op, string $query): array
    {
        $wide = !empty($op['wide']);
        // Transitous gewichtet den Ort kaum. Darum zuerst mit Stadtnamen suchen, dann ohne, und nach Entfernung filtern.
        // Deutschlandweit gibt es weder Stadt noch Umkreis: Der Ort steht dann als "place" unter dem Namen.
        $city = $wide ? '' : ($op['searchCity'] ?? $op['city']);
        $texts = [];
        if (!$wide && $city !== '' && mb_stripos($query, $city) === false) {
            $texts[] = $query . ' ' . $city;
        }
        $texts[] = $query;
        $stops = [];
        foreach ($texts as $text) {
            $q = ['text' => $text, 'type' => 'STOP', 'numResults' => 40, 'language' => 'de'];
            if (!$wide) {
                $q += ['place' => $op['lat'] . ',' . $op['lon'], 'placeBias' => 10];
            }
            $data = Http::getJson(self::BASE . '/api/v1/geocode', $q);
            foreach ($data as $m) {
                if (!is_array($m) || !isset($m['id'], $m['name'], $m['lat'], $m['lon']) || isset($stops[$m['id']])) {
                    continue;
                }
                if (!$wide && self::distanceKm($op['lat'], $op['lon'], (float) $m['lat'], (float) $m['lon']) > $op['radiusKm']) {
                    continue;
                }
                $stops[$m['id']] = [
                    'id' => $this->prefix() . $m['id'],
                    'name' => $wide ? (string) $m['name'] : self::shortName((string) $m['name'], $city),
                    'place' => self::areaName($m['areas'] ?? []),
                    'lat' => (float) $m['lat'],
                    'lon' => (float) $m['lon'],
                ];
            }
            if (count($stops) >= 5) {
                break;
            }
        }
        return array_slice(array_values($stops), 0, 10);
    }

    /** "Neubrandenburg, Bahnhof" → "Bahnhof", da der Betrieb die Stadt schon festlegt. */
    private static function shortName(string $name, string $city): string
    {
        foreach ([$city . ', ', $city . ' '] as $prefix) {
            if (mb_stripos($name, $prefix) === 0 && mb_strlen($name) > mb_strlen($prefix) + 2) {
                return mb_substr($name, mb_strlen($prefix));
            }
        }
        return $name;
    }

    public function departures(array $op, array $stop, ?int $time): array
    {
        $q = ['n' => 30, 'language' => 'de', 'withAlerts' => true];
        if ($this->owns((string) ($stop['id'] ?? ''))) {
            $q['stopId'] = $this->rawId($stop['id']);
        } elseif (self::hasCoords($stop)) {
            $q['center'] = $stop['lat'] . ',' . $stop['lon'];
            $q['radius'] = 150;
        } else {
            throw new ProviderError('Haltestelle für Transitous unbekannt');
        }
        if ($time !== null) {
            $q['time'] = self::iso($time);
        }
        $data = Http::getJson(self::BASE . '/api/v6/stoptimes', $q);
        $out = [];
        foreach ($data['stopTimes'] ?? [] as $st) {
            $place = $st['place'] ?? [];
            $planned = $place['scheduledDeparture'] ?? null;
            $when = $place['departure'] ?? $planned;
            if ($planned === null && $when === null) {
                continue;
            }
            $rt = (bool) ($st['realTime'] ?? false);
            $out[] = [
                'line' => self::lineName($st),
                'mode' => self::mode((string) ($st['mode'] ?? '')),
                'color' => self::color($st['routeColor'] ?? null),
                'direction' => (string) ($st['headsign'] ?? ($st['tripTo']['name'] ?? '')),
                'platform' => $place['track'] ?? ($place['scheduledTrack'] ?? null),
                'planned' => $planned,
                'when' => $when,
                'delayMin' => $rt ? self::delayMin($planned, $when) : null,
                'cancelled' => (bool) (($st['cancelled'] ?? false) || ($st['tripCancelled'] ?? false)),
                'realtime' => $rt,
                'alerts' => self::mapAlerts($place['alerts'] ?? []),
            ];
        }
        return $out;
    }

    public function journeys(array $op, array $from, array $to, ?int $time, bool $arriveBy, array $opts = []): array
    {
        $q = [
            'fromPlace' => $this->placeParam($from),
            'toPlace' => $this->placeParam($to),
            'arriveBy' => $arriveBy,
            'language' => 'de',
            'detailedLegs' => true,
            'numLegAlternatives' => 3,
        ];
        if ($time !== null) {
            $q['time'] = self::iso($time);
        }
        if (isset($opts['maxTransfers'])) {
            $q['maxTransfers'] = $opts['maxTransfers'];
        }
        if (!empty($opts['extraTransfer'])) {
            $q['additionalTransferTime'] = $opts['extraTransfer'];
        }
        if (!empty($opts['accessible'])) {
            $q['pedestrianProfile'] = 'WHEELCHAIR';
        }
        if (!empty($opts['modes'])) {
            $map = [
                'rail' => ['HIGHSPEED_RAIL', 'LONG_DISTANCE', 'NIGHT_RAIL', 'REGIONAL_FAST_RAIL', 'REGIONAL_RAIL'],
                'suburban' => ['SUBURBAN'], 'subway' => ['SUBWAY'], 'tram' => ['TRAM'],
                'bus' => ['BUS', 'COACH'], 'ferry' => ['FERRY'],
            ];
            $q['transitModes'] = array_merge(...array_map(fn ($m) => $map[$m] ?? [], $opts['modes']));
        }
        $data = Http::getJson(self::BASE . '/api/v6/plan', $q, [], 20);
        $out = [];
        foreach ($data['itineraries'] ?? [] as $it) {
            $legs = [];
            $realtime = false;
            $cancelled = false;
            foreach ($it['legs'] ?? [] as $leg) {
                $mode = self::mode((string) ($leg['mode'] ?? ''));
                $walk = $mode === 'walk';
                $rt = (bool) ($leg['realTime'] ?? false);
                $realtime = $realtime || $rt;
                $legCancelled = (bool) ($leg['cancelled'] ?? false);
                $cancelled = $cancelled || $legCancelled;
                $legs[] = [
                    'walk' => $walk,
                    'mode' => $mode,
                    'line' => $walk ? null : self::lineName($leg),
                    'color' => $walk ? null : self::color($leg['routeColor'] ?? null),
                    'direction' => $walk ? null : ($leg['headsign'] ?? null),
                    'from' => [
                        'id' => !empty($leg['from']['stopId']) ? $this->prefix() . $leg['from']['stopId'] : null,
                        'name' => (string) ($leg['from']['name'] ?? ''),
                        'time' => $leg['startTime'] ?? null,
                        'planned' => $leg['scheduledStartTime'] ?? ($leg['startTime'] ?? null),
                        'platform' => $leg['from']['track'] ?? ($leg['from']['scheduledTrack'] ?? null),
                    ] + self::coord($leg['from']['lat'] ?? null, $leg['from']['lon'] ?? null),
                    'to' => [
                        'id' => !empty($leg['to']['stopId']) ? $this->prefix() . $leg['to']['stopId'] : null,
                        'name' => (string) ($leg['to']['name'] ?? ''),
                        'time' => $leg['endTime'] ?? null,
                        'planned' => $leg['scheduledEndTime'] ?? ($leg['endTime'] ?? null),
                        'platform' => $leg['to']['track'] ?? ($leg['to']['scheduledTrack'] ?? null),
                    ] + self::coord($leg['to']['lat'] ?? null, $leg['to']['lon'] ?? null),
                    // Weg nur für Fußwege mitschicken (für die Karte); Fahrten brauchen ihn nicht
                    'path' => $walk && !empty($leg['legGeometry']['points'])
                        ? self::decodePolyline((string) $leg['legGeometry']['points'], (int) ($leg['legGeometry']['precision'] ?? 6))
                        : null,
                    'distance' => isset($leg['distance']) && is_numeric($leg['distance']) ? (int) round($leg['distance']) : null,
                    'durationMin' => (int) round(((int) ($leg['duration'] ?? 0)) / 60),
                    'delayMin' => $rt ? self::delayMin($leg['scheduledStartTime'] ?? null, $leg['startTime'] ?? null) : null,
                    'cancelled' => $legCancelled,
                    'also' => $walk ? [] : self::alternatives($leg['alternatives'] ?? [], $leg['startTime'] ?? null),
                    'stops' => array_map(fn ($st) => self::stopover(
                        (string) ($st['name'] ?? ''),
                        $st['departure'] ?? ($st['arrival'] ?? null),
                        $st['scheduledDeparture'] ?? ($st['scheduledArrival'] ?? null),
                        (bool) ($st['cancelled'] ?? false)
                    ), $walk ? [] : ($leg['intermediateStops'] ?? [])),
                    'alerts' => self::mergeAlerts(
                        self::mapAlerts($leg['alerts'] ?? []),
                        self::mapAlerts($leg['from']['alerts'] ?? []),
                        self::mapAlerts($leg['to']['alerts'] ?? [])
                    ),
                ];
            }
            if (!$legs) {
                continue;
            }
            $first = $legs[0];
            $last = $legs[count($legs) - 1];
            $out[] = [
                'dep' => $it['startTime'] ?? $first['from']['time'],
                'arr' => $it['endTime'] ?? $last['to']['time'],
                'plannedDep' => $first['from']['planned'],
                'plannedArr' => $last['to']['planned'],
                'durationMin' => (int) round(((int) ($it['duration'] ?? 0)) / 60),
                'transfers' => (int) ($it['transfers'] ?? 0),
                'realtime' => $realtime,
                'cancelled' => $cancelled,
                'alerts' => self::mergeAlerts(...array_column($legs, 'alerts')),
                'legs' => $legs,
            ];
        }
        return $out;
    }

    private function placeParam(array $stop): string
    {
        if ($this->owns((string) ($stop['id'] ?? ''))) {
            return $this->rawId($stop['id']);
        }
        if (self::hasCoords($stop)) {
            return $stop['lat'] . ',' . $stop['lon'];
        }
        throw new ProviderError('Haltestelle für Transitous unbekannt');
    }

    private static function lineName(array $x): string
    {
        foreach (['displayName', 'routeShortName', 'tripShortName', 'routeLongName'] as $k) {
            if (!empty($x[$k])) {
                return (string) $x[$k];
            }
        }
        return '?';
    }

    private static function color(?string $c): ?string
    {
        return ($c !== null && preg_match('/^#?[0-9a-fA-F]{6}$/', $c)) ? '#' . ltrim($c, '#') : null;
    }

    /** Ausweichfahrten für einen Abschnitt: [{time, line}] (nur spätere als die eigene). */
    private static function alternatives(array $alts, ?string $ownStart): array
    {
        $out = [];
        $own = $ownStart ? strtotime($ownStart) : 0;
        foreach ($alts as $alt) {
            foreach ((array) $alt as $l) {
                if (self::mode((string) ($l['mode'] ?? '')) === 'walk' || empty($l['startTime'])) {
                    continue;
                }
                if (strtotime($l['startTime']) > $own && empty($l['cancelled'])) {
                    $out[] = ['time' => $l['startTime'], 'line' => self::lineName($l)];
                }
                break; // nur das erste Fahrzeug der Ausweichfahrt
            }
        }
        usort($out, fn ($a, $b) => strcmp($a['time'], $b['time']));
        return array_slice($out, 0, 3);
    }

    private static function mapAlerts(array $alerts): array
    {
        $out = [];
        $now = time();
        foreach ($alerts as $a) {
            if (!is_array($a) || !self::alertActive($a['communicationPeriod'] ?? [], $now)) {
                continue;
            }
            $sev = match ($a['severityLevel'] ?? '') {
                'SEVERE' => 'severe',
                'WARNING' => 'warning',
                default => match ($a['effect'] ?? '') {
                    'NO_SERVICE' => 'severe',
                    'SIGNIFICANT_DELAYS', 'DETOUR', 'STOP_MOVED', 'REDUCED_SERVICE' => 'warning',
                    default => 'info',
                },
            };
            $out[] = self::alert((string) ($a['headerText'] ?? ''), (string) ($a['descriptionText'] ?? ''), $sev, $a['url'] ?? null);
        }
        return self::mergeAlerts($out);
    }

    private static function alertActive(array $periods, int $now): bool
    {
        if (!$periods) {
            return true;
        }
        foreach ($periods as $p) {
            $start = isset($p['start']) ? strtotime((string) $p['start']) : false;
            $end = isset($p['end']) ? strtotime((string) $p['end']) : false;
            if (($start === false || $start <= $now) && ($end === false || $end >= $now)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ort einer Haltestelle aus den Verwaltungsgebieten von Transitous.
     * Bevorzugt die Gemeinde (Ebene 8), sonst eine kreisfreie Stadt (Ebene 6). Nie das Bundesland
     * und nie einen Landkreis: "Landkreis Rostock" würde bei Güstrow fälschlich "Rostock" ergeben.
     */
    public static function areaName(array $areas): string
    {
        $byLevel = [];
        foreach ($areas as $a) {
            if (!is_array($a) || empty($a['name']) || !isset($a['adminLevel'])) {
                continue;
            }
            $byLevel[(int) $a['adminLevel']] ??= (string) $a['name'];
        }
        $name = $byLevel[8] ?? null;
        if ($name === null && isset($byLevel[6]) && !preg_match('/^(Landkreis|Kreis|Rhein-|Region)\b/u', $byLevel[6]) && !preg_match('/kreis$/u', $byLevel[6])) {
            $name = $byLevel[6]; // kreisfreie Stadt, z. B. Rostock oder Köln
        }
        if ($name === null) {
            // ältere Antworten ohne Ebenen: das als Standard markierte Gebiet, wenn es kein Kreis und kein Land ist
            foreach ($areas as $a) {
                if (!empty($a['default']) && !isset($a['adminLevel']) && !preg_match('/kreis|^Region\b/iu', (string) ($a['name'] ?? ''))) {
                    $name = (string) $a['name'];
                }
            }
        }
        return $name === null ? '' : (string) preg_replace('/^(Hansestadt|Universitäts- und Hansestadt|Stadt)\s+/u', '', $name);
    }
}
