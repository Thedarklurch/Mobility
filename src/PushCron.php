<?php
declare(strict_types=1);

/**
 * Läuft jede Minute über cron.php: aktualisiert gemerkte Fahrten sparsam und verschickt Erinnerungen,
 * Störungsmeldungen und Aussteige-Hinweise.
 *
 * Abfragehäufigkeit je Fahrt: ab 2 Stunden vorher alle 15 Minuten, ab 30 Minuten vorher alle 3 Minuten,
 * bis kurz nach der Ankunft. Gleiche Fahrten mehrerer Geräte werden nur einmal abgefragt.
 */
final class PushCron
{
    public const TIME_BUDGET = 20;   // Sekunden je Lauf
    public const MAX_API = 25;       // Abfragen an die Datenquellen je Lauf
    private const WATCH_FROM = 7200; // ab 2 Stunden vor Abfahrt

    /** @return array Zusammenfassung des Laufs (fürs Admin-Panel) */
    public static function run(?int $now = null): array
    {
        $now ??= time();
        $t0 = microtime(true);
        $sum = ['ts' => $now, 'trips' => 0, 'checked' => 0, 'api' => 0, 'pushes' => 0, 'gone' => 0, 'failed' => 0, 'ms' => 0];

        $devices = [];
        // Gesperrte Codes bekommen keine Benachrichtigungen
        foreach (Db::all('SELECT d.* FROM push_devices d JOIN codes c ON c.id = d.code_id WHERE c.active = 1') as $d) {
            $d['p'] = Push::cleanPrefs(json_decode((string) $d['prefs'], true));
            if ($d['p']['enabled']) {
                $devices[$d['device_id']] = $d;
            }
        }
        $rows = array_values(array_filter(
            Db::all('SELECT * FROM push_trips WHERE arr >= ? AND dep <= ? ORDER BY dep', [$now - 600, $now + self::WATCH_FROM + 600]),
            fn ($r) => isset($devices[$r['device_id']])
        ));
        $sum['trips'] = count($rows);

        // 1. Fällige Fahrten aktualisieren (gleiche Fahrt = eine Abfrage)
        $groups = [];
        foreach ($rows as $i => $r) {
            $j = json_decode((string) $r['journey'], true);
            $rows[$i]['j'] = $j;
            $rows[$i]['state'] = json_decode((string) $r['state'], true) ?: [];
            $groups[self::groupKey($r, $j)][] = $i;
        }
        foreach ($groups as $idx) {
            $r = $rows[$idx[0]];
            $checked = min(array_map(fn ($i) => (int) $rows[$i]['checked_at'], $idx));
            if (!self::due((int) $r['dep'], (int) $r['arr'], $checked, $now)) {
                continue;
            }
            if ($sum['api'] >= self::MAX_API || microtime(true) - $t0 > self::TIME_BUDGET) {
                break;
            }
            $sum['checked']++;
            $sum['api']++;
            $fresh = self::refresh($r, $rows[$idx[0]]['j']);
            foreach ($idx as $i) {
                if ($fresh !== null) {
                    $rows[$i]['j'] = $fresh;
                    $rows[$i]['dep'] = (int) strtotime((string) ($fresh['dep'] ?? $fresh['plannedDep']));
                    $rows[$i]['arr'] = (int) strtotime((string) ($fresh['arr'] ?? $fresh['plannedArr']));
                }
                $rows[$i]['checked_at'] = $now;
                $rows[$i]['dirty'] = true;
            }
        }

        // 2. Hinweise je Fahrt
        $out = [];
        foreach ($rows as $i => $r) {
            $dev = $devices[$r['device_id']];
            $msgs = self::messages($r, $dev, $now);
            if ($msgs['state'] !== $r['state']) {
                $rows[$i]['state'] = $msgs['state'];
                $rows[$i]['dirty'] = true;
            }
            foreach ($msgs['send'] as $m) {
                $out[$r['device_id']][] = $m;
            }
        }

        // 3. Verschicken
        foreach ($out as $deviceId => $list) {
            $dev = $devices[$deviceId];
            $sub = ['endpoint' => $dev['endpoint'], 'p256dh' => $dev['p256dh'], 'auth' => $dev['auth']];
            foreach ($list as $m) {
                $ttl = (int) ($m['ttl'] ?? 600);
                $urgency = (string) ($m['urgency'] ?? 'normal');
                unset($m['ttl'], $m['urgency']);
                $status = WebPush::send($sub, $m + ['device' => $deviceId], $ttl, $urgency);
                if ($status === 404 || $status === 410) {
                    // Gerät hat die Benachrichtigungen abbestellt oder die App gelöscht
                    Db::run('DELETE FROM push_trips WHERE device_id = ?', [$deviceId]);
                    Db::run('DELETE FROM push_devices WHERE device_id = ?', [$deviceId]);
                    $sum['gone']++;
                    foreach ($rows as $k => $r) {
                        if ($r['device_id'] === $deviceId) {
                            $rows[$k]['dirty'] = false;
                        }
                    }
                    break;
                }
                $status >= 200 && $status < 300 ? $sum['pushes']++ : $sum['failed']++;
            }
        }

        // 4. Speichern
        foreach ($rows as $r) {
            if (!empty($r['dirty'])) {
                Db::run('UPDATE push_trips SET journey = ?, dep = ?, arr = ?, state = ?, checked_at = ? WHERE id = ?',
                    [json_encode($r['j']), $r['dep'], $r['arr'], json_encode($r['state']), $r['checked_at'], $r['id']]);
            }
        }

        $sum['ms'] = (int) round((microtime(true) - $t0) * 1000);
        self::record($sum);
        return $sum;
    }

    private static function groupKey(array $r, array $j): string
    {
        $from = json_decode((string) $r['from_stop'], true);
        $to = json_decode((string) $r['to_stop'], true);
        return implode('|', [$r['op'], $from['id'] ?? '', $to['id'] ?? '', $j['plannedDep'] ?? $j['dep'] ?? '', self::lineSig($j)]);
    }

    public static function lineSig(array $j): string
    {
        return implode('+', array_map(fn ($l) => $l['line'] ?? '', array_filter($j['legs'] ?? [], fn ($l) => empty($l['walk']))));
    }

    /** Ist eine neue Abfrage fällig? */
    public static function due(int $dep, int $arr, int $checked, int $now): bool
    {
        if ($dep - $now > self::WATCH_FROM || $now > $arr + 120) {
            return false;
        }
        $every = $dep - $now > 1800 ? 900 : 180;
        return $now - $checked >= $every - 20;
    }

    /** Fahrt neu suchen und die passende Verbindung heraussuchen (gleiche Linien, Soll-Abfahrt ±90 Sekunden). */
    public static function refresh(array $r, array $j, string $action = 'cron'): ?array
    {
        $want = strtotime((string) ($j['plannedDep'] ?? $j['dep']));
        try {
            $res = Transit::journeysCron($r['op'], json_decode((string) $r['from_stop'], true), json_decode((string) $r['to_stop'], true), $want - 60, $action);
        } catch (Throwable $e) {
            return null;
        }
        $sig = self::lineSig($j);
        foreach ($res['journeys'] ?? [] as $cand) {
            $pd = strtotime((string) ($cand['plannedDep'] ?? $cand['dep'] ?? ''));
            if ($pd && abs($pd - $want) <= 90 && self::lineSig($cand) === $sig) {
                return Push::compactJourney(DbRealtime::enrichJourney($cand));
            }
        }
        return null;
    }

    /** Was gerade auffällig ist: Schlüssel => Text. Neue Schlüssel lösen eine Störungsmeldung aus. */
    public static function issues(array $j): array
    {
        $out = [];
        $rides = array_filter($j['legs'] ?? [], fn ($l) => empty($l['walk']));
        $firstRide = array_key_first($rides);
        foreach ($rides as $i => $l) {
            $line = $l['line'] !== '' ? $l['line'] : 'Die Fahrt';
            if (!empty($l['cancelled'])) {
                $out["cancel:$i"] = "$line fällt aus.";
                continue;
            }
            if (!empty($l['from']['cancelled'])) {
                $out["skipfrom:$i"] = "$line hält nicht an {$l['from']['name']}.";
            }
            if (!empty($l['to']['cancelled'])) {
                $out["skipto:$i"] = "$line hält nicht an {$l['to']['name']}.";
            }
            $d = (int) ($l['delayMin'] ?? 0);
            if ($d >= 5) {
                $out["delay:$i:" . intdiv($d, 5)] = ($i === $firstRide ? "$line fährt +$d min später ab." : "$line hat +$d min Verspätung.");
            }
            $pl = $l['from']['platform'] ?? null;
            if ($pl !== null && $pl !== '') {
                $out["plat:$i:$pl"] = "$line fährt heute von " . self::platformWord($l) . " $pl.";
            }
        }
        if (!empty($j['cancelled']) && !$out) {
            $out['cancel:all'] = 'Die Fahrt fällt aus.';
        }
        if (count($rides) > 1) {
            $legs = $j['legs'];
            foreach ((Transit::markJourneys([$j + ['durationMin' => 0, 'transfers' => 0]])[0]['transferInfo'] ?? []) as $t) {
                if ($t['status'] === 'risk') {
                    $next = $legs[$t['beforeLeg']]['line'] ?: 'den Anschluss';
                    $out["risk:{$t['beforeLeg']}"] = "Umstieg in $next ist gefährdet.";
                }
            }
        }
        return $out;
    }

    /** Bahnsteige nur beobachten, wenn sie sich ändern – der erste bekannte Wert ist der Ausgangspunkt. */
    private static function platformWord(array $l): string
    {
        return in_array($l['mode'] ?? '', ['rail', 'suburban', 'subway'], true) ? 'Gleis' : 'Steig';
    }

    /** Ausgangsstand beim Merken: was da schon bekannt war, wird nicht noch einmal gemeldet. */
    public static function baseline(array $j, int $now): array
    {
        return ['since' => $now, 'seen' => array_keys(self::issues($j))];
    }

    /** Ermittelt die fälligen Benachrichtigungen einer Fahrt und den neuen Stand. */
    public static function messages(array $r, array $dev, int $now): array
    {
        $p = $dev['p'];
        $j = $r['j'];
        $state = $r['state'] ?: self::baseline($j, $now);
        $send = [];
        $from = json_decode((string) $r['from_stop'], true);
        $to = json_decode((string) $r['to_stop'], true);
        $key = (string) $r['trip_key'];
        $tag = 'trip-' . substr(hash('sha256', $key), 0, 12);
        $base = ['key' => $key, 'url' => './?trip=' . rawurlencode($key)];
        $dep = (int) $r['dep'];
        $arr = (int) $r['arr'];
        $rides = array_filter($j['legs'], fn ($l) => empty($l['walk']));
        $first = $rides ? $rides[array_key_first($rides)] : null;
        $ios = $dev['platform'] !== 'android';

        // Erinnerung vor der Abfahrt
        if (empty($state['reminded']) && $p['reminder'] > 0 && $first) {
            $at = $dep - $p['reminder'] * 60;
            if ($now >= $at) {
                $state['reminded'] = true;
                if (($state['since'] ?? 0) <= $at && $now < $dep - 60 && empty($j['cancelled'])) {
                    $mins = (int) ceil(($dep - $now) / 60);
                    $pl = $first['from']['platform'] ?? null;
                    $delay = (int) ($first['delayMin'] ?? 0);
                    $send[] = $base + [
                        'kind' => 'reminder', 'tag' => "$tag-r", 'ttl' => max(60, $dep - $now),
                        'title' => "In $mins min geht's los",
                        'body' => trim(($first['line'] ?: 'Abfahrt') . ($first['direction'] !== '' ? " Richtung {$first['direction']}" : '')
                            . ' um ' . date('H:i', $dep) . " ab {$first['from']['name']}"
                            . ($pl ? ', ' . self::platformWord($first) . " $pl" : '')
                            . ($delay > 0 ? " (+$delay min)" : '') . '.'),
                    ];
                }
            }
        }

        // Störungen: nur Neues melden, bis zur Ankunft
        $issues = self::issues($j);
        $seen = $state['seen'] ?? [];
        $new = array_diff_key($issues, array_flip($seen));
        // Ein Gleis, das vorher gar nicht bekannt war, ist keine Änderung
        foreach (array_keys($new) as $k) {
            if (str_starts_with($k, 'plat:')) {
                $prefix = implode(':', array_slice(explode(':', $k), 0, 2)) . ':';
                if (!array_filter($seen, fn ($s) => str_starts_with($s, $prefix))) {
                    unset($new[$k]);
                    $seen[] = $k;
                    $state['seen'] = $seen;
                }
            }
        }
        if ($new) {
            $state['seen'] = array_values(array_unique(array_merge($seen, array_keys($new))));
            if ($p['disrupt'] && $now < $arr) {
                $send[] = $base + [
                    'kind' => 'disrupt', 'tag' => "$tag-d", 'urgency' => 'high', 'ttl' => max(60, $arr - $now),
                    'title' => "Änderung: {$from['name']} → {$to['name']}",
                    'body' => implode(' ', array_values($new)),
                ];
            }
        }

        // Aussteige- und Umsteige-Hinweise während der Fahrt
        if ($p['alight'] && empty($state['muted'])) {
            $rideIdx = array_keys($rides);
            foreach ($rideIdx as $n => $i) {
                $l = $j['legs'][$i];
                $ls = strtotime((string) ($l['from']['time'] ?? ''));
                $le = strtotime((string) ($l['to']['time'] ?? ''));
                if (!$ls || !$le || $now < $ls || $now > $le || !empty($l['cancelled'])) {
                    continue;
                }
                $left = 1 + count(array_filter($l['stops'] ?? [], fn ($s) => empty($s['cancelled']) && ($t = strtotime((string) ($s['time'] ?? ''))) && $t > $now));
                $max = $ios ? 3 : 5;
                $mark = "$i:$left";
                if ($left > $max || ($state['alight'] ?? '') === $mark) {
                    break;
                }
                $state['alight'] = $mark;
                $last = $n === count($rideIdx) - 1;
                $next = $last ? null : $j['legs'][$rideIdx[$n + 1]];
                $what = $last ? 'aussteigen' : 'umsteigen';
                $then = $last ? 'Dort aussteigen.' : 'Dort umsteigen' . ($next && $next['line'] !== '' ? " in {$next['line']}" : '') . '.';
                $send[] = $base + [
                    'kind' => 'alight', 'tag' => "$tag-a", 'urgency' => 'high', 'ttl' => 120,
                    'title' => $left === 1 ? "Nächste Station $what" : "Noch $left Stationen",
                    'body' => $left === 1 ? "{$l['to']['name']}. " . ($last ? 'Gute Weiterreise!' : $then) : "bis {$l['to']['name']}. $then",
                    'silent' => !$ios && $left > $p['vibFrom'],
                    'vibrate' => $left === 1 ? [300, 120, 300, 120, 300] : [200, 100, 200],
                    'actions' => [['action' => 'mute', 'title' => 'Bin nicht im Zug']],
                ];
                break;
            }
        }

        return ['state' => $state, 'send' => $send];
    }

    private static function record(array $sum): void
    {
        Db::setSetting('cron_last', json_encode($sum));
        $day = json_decode((string) Db::setting('cron_day'), true) ?: [];
        if (($day['date'] ?? '') !== date('Y-m-d', $sum['ts'])) {
            $day = ['date' => date('Y-m-d', $sum['ts']), 'runs' => 0, 'pushes' => 0, 'api' => 0, 'maxMs' => 0];
        }
        $day['runs']++;
        $day['pushes'] += $sum['pushes'];
        $day['api'] += $sum['api'];
        $day['maxMs'] = max($day['maxMs'], $sum['ms']);
        Db::setSetting('cron_day', json_encode($day));
    }

    /** Für das Admin-Panel. */
    public static function status(): array
    {
        return [
            'last' => json_decode((string) Db::setting('cron_last'), true),
            'today' => json_decode((string) Db::setting('cron_day'), true),
            'devices' => (int) Db::value('SELECT COUNT(*) FROM push_devices'),
            'trips' => (int) Db::value('SELECT COUNT(*) FROM push_trips'),
        ];
    }
}
