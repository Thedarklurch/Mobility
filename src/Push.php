<?php
declare(strict_types=1);

/**
 * Benachrichtigungen: angemeldete Geräte, ihre Einstellungen und die Fahrten, die der Cronjob überwacht.
 * Ein Gerät wird über eine zufällige Kennung erkannt, die nur die App auf diesem Gerät kennt.
 */
final class Push
{
    public const DEFAULT_PREFS = ['enabled' => true, 'reminder' => 30, 'disrupt' => true, 'alight' => true, 'vibFrom' => 3];
    private const REMINDERS = [0, 15, 30, 45, 60, 120];
    private const MAX_TRIPS = 15;

    public static function deviceId(mixed $id): string
    {
        $id = (string) $id;
        if (!preg_match('/^[A-Za-z0-9_-]{22,64}$/', $id)) {
            throw new UserError('Ungültige Gerätekennung.');
        }
        return $id;
    }

    public static function cleanPrefs(mixed $p): array
    {
        $p = is_array($p) ? $p : [];
        $out = self::DEFAULT_PREFS;
        foreach (['enabled', 'disrupt', 'alight'] as $k) {
            if (array_key_exists($k, $p)) {
                $out[$k] = (bool) $p[$k];
            }
        }
        if (isset($p['reminder']) && in_array((int) $p['reminder'], self::REMINDERS, true)) {
            $out['reminder'] = (int) $p['reminder'];
        }
        if (isset($p['vibFrom']) && in_array((int) $p['vibFrom'], [1, 2, 3], true)) {
            $out['vibFrom'] = (int) $p['vibFrom'];
        }
        return $out;
    }

    /** Gerät anmelden oder Einstellungen/Push-Adresse aktualisieren. */
    public static function register(array $user, mixed $device, mixed $sub, mixed $prefs, mixed $platform): array
    {
        $id = self::deviceId($device);
        $sub = is_array($sub) ? $sub : [];
        $endpoint = (string) ($sub['endpoint'] ?? '');
        $p256dh = (string) ($sub['keys']['p256dh'] ?? '');
        $auth = (string) ($sub['keys']['auth'] ?? '');
        if (!WebPush::allowedEndpoint($endpoint) || strlen($endpoint) > 1000) {
            throw new UserError('Dieser Push-Dienst wird nicht unterstützt.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{80,100}$/', $p256dh) || !preg_match('/^[A-Za-z0-9_-]{20,24}$/', $auth)) {
            throw new UserError('Ungültige Push-Anmeldung.');
        }
        $platform = in_array($platform, ['android', 'ios', 'other'], true) ? $platform : 'other';
        $prefs = json_encode(self::cleanPrefs($prefs));
        $now = time();
        if (Db::value('SELECT COUNT(*) FROM push_devices WHERE device_id = ?', [$id])) {
            Db::run('UPDATE push_devices SET code_id = ?, endpoint = ?, p256dh = ?, auth = ?, prefs = ?, platform = ?, last_seen = ? WHERE device_id = ?',
                [$user['id'], $endpoint, $p256dh, $auth, $prefs, $platform, $now, $id]);
        } else {
            Db::run('INSERT INTO push_devices (device_id, code_id, endpoint, p256dh, auth, prefs, platform, created_at, last_seen) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $user['id'], $endpoint, $p256dh, $auth, $prefs, $platform, $now, $now]);
        }
        return ['ok' => true];
    }

    public static function setPrefs(array $user, mixed $device, mixed $prefs): array
    {
        $id = self::deviceId($device);
        Db::run('UPDATE push_devices SET prefs = ?, last_seen = ? WHERE device_id = ? AND code_id = ?',
            [json_encode(self::cleanPrefs($prefs)), time(), $id, $user['id']]);
        return ['ok' => true];
    }

    public static function unregister(array $user, mixed $device): array
    {
        $id = self::deviceId($device);
        Db::run('DELETE FROM push_trips WHERE device_id = ?', [$id]);
        Db::run('DELETE FROM push_devices WHERE device_id = ? AND code_id = ?', [$id, $user['id']]);
        return ['ok' => true];
    }

    /**
     * Gleicht die gemerkten Fahrten eines Geräts ab. Schon verschickte Hinweise (state) bleiben erhalten,
     * damit nach einem Abgleich nichts doppelt kommt.
     */
    public static function sync(array $user, mixed $device, mixed $trips, ?int $now = null): array
    {
        $id = self::deviceId($device);
        if (!Db::value('SELECT COUNT(*) FROM push_devices WHERE device_id = ? AND code_id = ?', [$id, $user['id']])) {
            return ['ok' => false, 'registered' => false];
        }
        $old = [];
        foreach (Db::all('SELECT trip_key, state FROM push_trips WHERE device_id = ?', [$id]) as $r) {
            $old[$r['trip_key']] = $r['state'];
        }
        $now ??= time();
        $rows = [];
        foreach (array_slice(is_array($trips) ? $trips : [], 0, self::MAX_TRIPS) as $t) {
            $trip = self::cleanTrip($t);
            if ($trip === null || $trip['arr'] < $now - 900) {
                continue;
            }
            $rows[$trip['key']] = $trip;
        }
        Db::run('DELETE FROM push_trips WHERE device_id = ?', [$id]);
        foreach ($rows as $k => $t) {
            Db::run('INSERT INTO push_trips (device_id, trip_key, op, from_stop, to_stop, journey, dep, arr, state, checked_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $id, $k, $t['op'], json_encode($t['from']), json_encode($t['to']), json_encode($t['j']), $t['dep'], $t['arr'],
                $old[$k] ?? json_encode(PushCron::baseline($t['j'], $now)), 0, $now,
            ]);
        }
        Db::run('UPDATE push_devices SET last_seen = ? WHERE device_id = ?', [$now, $id]);
        return ['ok' => true, 'registered' => true, 'count' => count($rows)];
    }

    /** „Bin nicht im Zug“ aus der Benachrichtigung: keine Aussteige-Hinweise mehr für diese Fahrt. */
    public static function mute(mixed $device, mixed $key): array
    {
        $id = self::deviceId($device);
        $key = clean_text((string) $key, 400);
        foreach (Db::all('SELECT id, state FROM push_trips WHERE device_id = ? AND trip_key = ?', [$id, $key]) as $r) {
            $state = json_decode((string) $r['state'], true) ?: [];
            $state['muted'] = true;
            Db::run('UPDATE push_trips SET state = ? WHERE id = ?', [json_encode($state), $r['id']]);
        }
        return ['ok' => true];
    }

    /** Nur das, was der Cronjob braucht; alles andere fällt weg. */
    private static function cleanTrip(mixed $t): ?array
    {
        if (!is_array($t) || !is_array($t['j'] ?? null) || !is_array($t['j']['legs'] ?? null)) {
            return null;
        }
        try {
            $op = Operators::get((string) ($t['op'] ?? ''));
            $from = Transit::cleanStop($t['from'] ?? null);
            $to = Transit::cleanStop($t['to'] ?? null);
        } catch (UserError) {
            return null;
        }
        $j = self::compactJourney($t['j']);
        if ($j === null) {
            return null;
        }
        $dep = strtotime((string) ($j['dep'] ?? $j['plannedDep'] ?? ''));
        $arr = strtotime((string) ($j['arr'] ?? $j['plannedArr'] ?? ''));
        if (!$dep || !$arr) {
            return null;
        }
        return [
            'key' => clean_text((string) ($t['key'] ?? ''), 400),
            'op' => $op['id'], 'from' => $from, 'to' => $to, 'dep' => $dep, 'arr' => $arr,
            'j' => $j,
        ];
    }

    /** Verbindung auf das Nötigste kürzen (Zeiten, Linien, Halte, Ausfälle). */
    public static function compactJourney(mixed $j): ?array
    {
        if (!is_array($j) || !is_array($j['legs'] ?? null)) {
            return null;
        }
        $time = fn ($v) => is_string($v) && strtotime($v) ? date('c', strtotime($v)) : null;
        $point = fn ($p) => is_array($p) ? [
            'name' => clean_text($p['name'] ?? '', 120), 'time' => $time($p['time'] ?? null), 'planned' => $time($p['planned'] ?? null),
            'platform' => isset($p['platform']) ? clean_text((string) $p['platform'], 12) : null,
            'cancelled' => !empty($p['cancelled']),
        ] : null;
        $legs = [];
        foreach (array_slice($j['legs'], 0, 12) as $l) {
            if (!is_array($l)) {
                continue;
            }
            $legs[] = [
                'walk' => !empty($l['walk']),
                'durationMin' => (int) ($l['durationMin'] ?? 0),
                'mode' => clean_text((string) ($l['mode'] ?? ''), 20),
                'line' => clean_text((string) ($l['line'] ?? ''), 30),
                'direction' => clean_text((string) ($l['direction'] ?? ''), 80),
                'cancelled' => !empty($l['cancelled']),
                'delayMin' => isset($l['delayMin']) ? (int) $l['delayMin'] : null,
                'from' => $point($l['from'] ?? null),
                'to' => $point($l['to'] ?? null),
                'stops' => array_values(array_filter(array_map($point, array_slice(is_array($l['stops'] ?? null) ? $l['stops'] : [], 0, 80)))),
            ];
        }
        if (!$legs) {
            return null;
        }
        return [
            'dep' => $time($j['dep'] ?? null), 'arr' => $time($j['arr'] ?? null),
            'plannedDep' => $time($j['plannedDep'] ?? null), 'plannedArr' => $time($j['plannedArr'] ?? null),
            'realtime' => !empty($j['realtime']), 'cancelled' => !empty($j['cancelled']), 'legs' => $legs,
            'transfers' => (int) ($j['transfers'] ?? 0), 'durationMin' => (int) ($j['durationMin'] ?? 0),
        ];
    }
}
