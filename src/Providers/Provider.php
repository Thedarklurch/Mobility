<?php
declare(strict_types=1);

/**
 * Gemeinsame Grundlage aller Datenquellen.
 *
 * Alle Adapter liefern dasselbe Format:
 *  Haltestelle: {id, name, place, lat, lon}
 *  Abfahrt:     {line, mode, color, direction, platform, planned, when, delayMin, cancelled, realtime}
 *  Verbindung:  {dep, arr, plannedDep, plannedArr, durationMin, transfers, realtime, cancelled, legs[]}
 *  Teilstück:   {walk, mode, line, color, direction, from{name,time,planned,platform}, to{…}, durationMin, delayMin, cancelled}
 *
 * Haltestellen-IDs tragen ein Kürzel der Quelle ("tr:", "bvg:", "gf:"), damit klar ist, wer sie versteht.
 * Kennt eine Quelle eine fremde ID nicht, nutzt sie die Koordinaten der Haltestelle.
 */
abstract class Provider
{
    abstract public function id(): string;

    abstract public function prefix(): string;

    /** Quellenhinweis für die graue Zeile unter den Ergebnissen. */
    abstract public function attribution(): array;

    abstract public function searchStops(array $op, string $query): array;

    abstract public function departures(array $op, array $stop, ?int $time): array;

    /**
     * $opts: maxTransfers (int|null), extraTransfer (Minuten), modes (Liste von rail|suburban|subway|tram|bus|ferry oder null), accessible (bool)
     */
    abstract public function journeys(array $op, array $from, array $to, ?int $time, bool $arriveBy, array $opts = []): array;

    public function owns(string $id): bool
    {
        return str_starts_with($id, $this->prefix());
    }

    protected function rawId(string $id): string
    {
        return substr($id, strlen($this->prefix()));
    }

    /** Vereinheitlicht Verkehrsmittel. */
    protected static function mode(string $raw): string
    {
        $raw = strtolower($raw);
        return match (true) {
            in_array($raw, ['suburban', 's-bahn'], true) => 'suburban',
            in_array($raw, ['subway', 'metro', 'u-bahn', 'u'], true) => 'subway',
            in_array($raw, ['tram', 'strassenbahn', 'straßenbahn', 'metrotram'], true) => 'tram',
            in_array($raw, ['bus', 'coach', 'nachtbus', 'xbus', 'schnellbus', 'metrobus'], true) => 'bus',
            in_array($raw, ['ferry', 'faehre', 'fähre', 'ship'], true) => 'ferry',
            in_array($raw, ['express', 'regional', 'rail', 'train', 'highspeed_rail', 'long_distance', 'night_rail',
                'regional_fast_rail', 'regional_rail', 'bahn', 'r-bahn', 'regionalbahn', 'fernbahn', 'ice'], true) => 'rail',
            in_array($raw, ['walk', 'footpath', 'foot'], true) => 'walk',
            default => 'other',
        };
    }

    protected static function delayMin(?string $planned, ?string $real): ?int
    {
        if (!$planned || !$real) {
            return null;
        }
        $p = strtotime($planned);
        $r = strtotime($real);
        if ($p === false || $r === false) {
            return null;
        }
        return (int) round(($r - $p) / 60);
    }

    protected static function iso(?int $ts): ?string
    {
        return $ts === null ? null : date('c', $ts);
    }

    /** Entfernung in km (Haversine). */
    protected static function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    /** Einheitliche Meldung: {title, text, severity (info|warning|severe), url}. */
    protected static function alert(string $title, string $text, string $severity = 'info', ?string $url = null): ?array
    {
        $title = trim(strip_tags(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $text = trim(strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($title === '' && $text === '') {
            return null;
        }
        if ($title === '') {
            $title = mb_strimwidth($text, 0, 80, '…');
        }
        if ($text === $title) {
            $text = '';
        }
        $url = ($url !== null && preg_match('#^https://#', $url)) ? $url : null;
        if ($severity !== 'severe' && self::soundsLikeCancellation($title . ' ' . $text)) {
            $severity = 'severe'; // Ausfälle immer rot anzeigen, auch wenn die Quelle sie nur als Hinweis führt
        }
        return [
            'title' => mb_substr($title, 0, 200),
            'text' => mb_substr($text, 0, 1500),
            'severity' => in_array($severity, ['info', 'warning', 'severe'], true) ? $severity : 'info',
            'url' => $url,
        ];
    }

    /** Erkennt Meldungen über Ausfälle ("fällt aus", "entfällt", "Zugausfall", "kein Busverkehr" …). */
    public static function soundsLikeCancellation(string $s): bool
    {
        return (bool) preg_match('/f(ä|ae)ll(t|en)\b[^.!?]{0,60}?\baus\b|\bentf(ä|ae)ll(t|en)\b|ausf(a|ä|ae)ll|\bausgefallen\b|\bkein(en)?\s+(zug|bus|bahn|s-bahn|u-bahn|tram|straßenbahn|fähr)[a-zß-]*verkehr|\beingestellt\b/iu', $s);
    }

    /** Fügt Meldungen ohne Doppelte zusammen. */
    protected static function mergeAlerts(array ...$lists): array
    {
        $out = [];
        foreach ($lists as $list) {
            foreach ($list as $a) {
                if ($a !== null) {
                    $out[md5($a['title'] . '|' . $a['text'])] = $a;
                }
            }
        }
        return array_values($out);
    }

    /** Zwischenhalt: {name, time, planned, delayMin, cancelled}. */
    protected static function stopover(string $name, ?string $real, ?string $planned, bool $cancelled = false): array
    {
        return [
            'name' => $name,
            'time' => $real ?? $planned,
            'planned' => $planned ?? $real,
            'delayMin' => ($real && $planned) ? self::delayMin($planned, $real) : null,
            'cancelled' => $cancelled,
        ];
    }

    /** Dekodiert eine Google-Polyline (MOTIS: precision 6 oder 7) zu [[lat, lon], …], höchstens $max Punkte. */
    public static function decodePolyline(string $enc, int $precision = 6, int $max = 400): array
    {
        $points = [];
        $index = $lat = $lon = 0;
        $len = strlen($enc);
        $factor = 10 ** $precision;
        while ($index < $len) {
            foreach (['lat', 'lon'] as $k) {
                $result = $shift = 0;
                do {
                    if ($index >= $len) {
                        return $points;
                    }
                    $b = ord($enc[$index++]) - 63;
                    $result |= ($b & 0x1f) << $shift;
                    $shift += 5;
                } while ($b >= 0x20);
                $delta = ($result & 1) ? ~($result >> 1) : ($result >> 1);
                if ($k === 'lat') {
                    $lat += $delta;
                } else {
                    $lon += $delta;
                }
            }
            $points[] = [round($lat / $factor, 6), round($lon / $factor, 6)];
        }
        if (count($points) > $max) {
            $step = (int) ceil(count($points) / $max);
            $last = end($points);
            $points = array_values(array_filter($points, fn ($k) => $k % $step === 0, ARRAY_FILTER_USE_KEY));
            $points[] = $last;
        }
        return $points;
    }

    protected static function coord(mixed $lat, mixed $lon): array
    {
        return (is_numeric($lat) && is_numeric($lon)) ? ['lat' => (float) $lat, 'lon' => (float) $lon] : ['lat' => null, 'lon' => null];
    }

    protected static function hasCoords(array $stop): bool
    {
        return isset($stop['lat'], $stop['lon']) && is_numeric($stop['lat']) && is_numeric($stop['lon'])
            && ((float) $stop['lat'] !== 0.0 || (float) $stop['lon'] !== 0.0);
    }

    protected static function sortStopsByRelevance(array $stops, string $query): array
    {
        $q = mb_strtolower($query);
        usort($stops, function ($a, $b) use ($q) {
            $sa = str_starts_with(mb_strtolower($a['name']), $q) ? 0 : 1;
            $sb = str_starts_with(mb_strtolower($b['name']), $q) ? 0 : 1;
            return $sa <=> $sb;
        });
        return $stops;
    }
}
