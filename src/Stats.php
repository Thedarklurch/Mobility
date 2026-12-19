<?php
declare(strict_types=1);

/** Zahlen für das Admin-Panel. Alles wird aus der Tabelle "requests" berechnet. */
final class Stats
{
    private const USER_STATUSES = "('ok', 'cached', 'error', 'limited')";

    public static function overview(int $days): array
    {
        $days = in_array($days, [1, 7, 30], true) ? $days : 7;
        $now = time();
        $todayStart = strtotime('today', $now);
        $rangeStart = $days === 1 ? $todayStart : strtotime('-' . ($days - 1) . ' days', $todayStart);

        $rows = Db::all(
            'SELECT code_id, ts, op, action, provider, status, ms, label FROM requests WHERE ts >= ? ORDER BY ts',
            [min($rangeStart, $todayStart - 86400)]
        );

        $inRange = [];
        $today = 0;
        $yesterday = 0;
        foreach ($rows as $r) {
            $ts = (int) $r['ts'];
            $isUser = !in_array($r['action'], ['cron', 'share', 'db'], true) && in_array($r['status'], ['ok', 'cached', 'error', 'limited'], true);
            if ($isUser && $ts >= $todayStart) {
                $today++;
            } elseif ($isUser && $ts >= $todayStart - 86400) {
                $yesterday++;
            }
            if ($ts >= $rangeStart) {
                $inRange[] = $r;
            }
        }
        $user = array_values(array_filter($inRange, fn ($r) => !in_array($r['action'], ['cron', 'share', 'db'], true) && in_array($r['status'], ['ok', 'cached', 'error', 'limited'], true)));

        // Zeitverlauf: bei "Heute" stündlich, sonst täglich
        $series = [];
        if ($days === 1) {
            for ($h = 0; $h < 24; $h++) {
                $series[$h] = ['label' => sprintf('%02d', $h), 'value' => 0];
            }
            foreach ($user as $r) {
                $series[(int) date('G', (int) $r['ts'])]['value']++;
            }
        } else {
            for ($d = 0; $d < $days; $d++) {
                $dayTs = strtotime("+$d days", $rangeStart);
                $series[date('Y-m-d', $dayTs)] = ['label' => date('d.', $dayTs), 'value' => 0];
            }
            foreach ($user as $r) {
                $k = date('Y-m-d', (int) $r['ts']);
                if (isset($series[$k])) {
                    $series[$k]['value']++;
                }
            }
        }

        // Stoßzeiten: Durchschnitt je Stunde über den Zeitraum
        $hours = array_fill(0, 24, 0);
        foreach ($user as $r) {
            $hours[(int) date('G', (int) $r['ts'])]++;
        }
        $hours = array_map(fn ($v) => round($v / $days, 1), $hours);

        // Nach Verkehrsbetrieb
        $byOp = [];
        foreach (Operators::all() as $id => $op) {
            $byOp[$id] = ['id' => $id, 'name' => $op['name'], 'color' => $op['color'], 'count' => 0];
        }
        foreach ($user as $r) {
            if (isset($byOp[$r['op']])) {
                $byOp[$r['op']]['count']++;
            }
        }

        // Top-Haltestellen
        $stops = [];
        foreach ($user as $r) {
            if ($r['label'] === '' || !in_array($r['action'], ['departures', 'journeys'], true)) {
                continue;
            }
            $k = $r['op'] . '|' . $r['label'];
            $stops[$k] ??= ['name' => $r['label'], 'op' => $byOp[$r['op']]['name'] ?? $r['op'], 'count' => 0];
            $stops[$k]['count']++;
        }
        usort($stops, fn ($a, $b) => $b['count'] <=> $a['count']);

        // Cache und Antwortzeit
        $ok = array_filter($user, fn ($r) => $r['status'] === 'ok');
        $cached = count(array_filter($user, fn ($r) => $r['status'] === 'cached'));
        $hitRate = (count($ok) + $cached) > 0 ? round(100 * $cached / (count($ok) + $cached)) : null;
        $avgMs = count($ok) > 0 ? (int) round(array_sum(array_column($ok, 'ms')) / count($ok)) : null;

        // Codes
        $codeStats = [];
        foreach ($user as $r) {
            $id = (int) $r['code_id'];
            $codeStats[$id] ??= ['requests' => 0, 'limited' => 0];
            $codeStats[$id]['requests']++;
            if ($r['status'] === 'limited') {
                $codeStats[$id]['limited']++;
            }
        }
        $codes = [];
        foreach (Db::all('SELECT id, name, is_admin, active, created_at, last_used_at FROM codes ORDER BY created_at') as $c) {
            $id = (int) $c['id'];
            $codes[] = [
                'id' => $id,
                'name' => $c['name'],
                'isAdmin' => (bool) $c['is_admin'],
                'active' => (bool) $c['active'],
                'createdAt' => (int) $c['created_at'],
                'lastUsedAt' => $c['last_used_at'] === null ? null : (int) $c['last_used_at'],
                'requests' => $codeStats[$id]['requests'] ?? 0,
                'limited' => $codeStats[$id]['limited'] ?? 0,
            ];
        }
        $avgPerCode = count($codes) > 0 ? array_sum(array_column($codes, 'requests')) / max(1, count(array_filter($codes, fn ($c) => $c['requests'] > 0))) : 0;
        foreach ($codes as &$c) {
            $c['unusual'] = $c['requests'] > 50 && $c['requests'] > 3 * $avgPerCode;
        }
        unset($c);

        // Datenquellen (letzte 24 Stunden)
        $since = $now - 86400;
        $providers = [];
        foreach (['transitous', 'bvgrest', 'vbbrest', 'geofox', DbRealtime::PROVIDER] as $pid) {
            $pRows = array_filter($rows, fn ($r) => $r['provider'] === $pid && (int) $r['ts'] >= $since && in_array($r['status'], ['ok', 'perror'], true));
            $good = array_filter($pRows, fn ($r) => $r['status'] === 'ok');
            $bad = count($pRows) - count($good);
            $lastOk = $good ? max(array_map(fn ($r) => (int) $r['ts'], $good)) : null;
            $lastBad = $bad ? max(array_map(fn ($r) => (int) $r['ts'], array_filter($pRows, fn ($r) => $r['status'] === 'perror'))) : null;
            $state = match (true) {
                $pid === 'geofox' && !Geofox::isConfigured() => 'off',
                $pid === DbRealtime::PROVIDER && !DbRealtime::configured() => 'off',
                count($pRows) === 0 => 'idle',
                $lastBad !== null && ($lastOk === null || $lastBad > $lastOk) => 'down',
                $bad >= 3 => 'flaky',
                default => 'ok',
            };
            $badRows = array_values(array_filter($pRows, fn ($r) => $r['status'] === 'perror'));
            $reasons = [];
            foreach ($badRows as $r) {
                $k = $r['label'] !== '' ? $r['label'] : 'unknown';
                $reasons[$k] = ($reasons[$k] ?? 0) + 1;
            }
            arsort($reasons);
            $lastErr = $badRows ? end($badRows) : null;
            $providers[] = [
                'lastError' => $lastErr ? ['reason' => $lastErr['label'] !== '' ? $lastErr['label'] : 'unknown', 'ts' => (int) $lastErr['ts']] : null,
                'reasons' => $reasons,
                'id' => $pid,
                'name' => Transit::providerLabel($pid),
                'used' => self::providerUse($pid),
                'state' => $state,
                'ok' => count($good),
                'errors' => $bad,
                'avgMs' => $good ? (int) round(array_sum(array_column($good, 'ms')) / count($good)) : null,
                'lastOk' => $lastOk,
            ];
        }

        $transitousToday = count(array_filter($rows, fn ($r) => (int) $r['ts'] >= $todayStart
            && $r['provider'] === 'transitous' && in_array($r['action'], ['journeys', 'cron', 'share'], true) && $r['status'] === 'ok'));
        $limitedToday = count(array_filter($rows, fn ($r) => (int) $r['ts'] >= $todayStart && $r['status'] === 'limited'));
        $errors24 = count(array_filter($rows, fn ($r) => (int) $r['ts'] >= $since && $r['status'] === 'error'));

        return [
            'days' => $days,
            'kpis' => [
                'today' => $today,
                'yesterday' => $yesterday,
                'rangeTotal' => count($user),
                'activeCodes' => count(array_filter($codes, fn ($c) => $c['active'])),
                'totalCodes' => count($codes),
                'cacheHitRate' => $hitRate,
                'avgMs' => $avgMs,
                'errors24h' => $errors24,
            ],
            'series' => array_values($series),
            'hours' => $hours,
            'operators' => array_values($byOp),
            'topStops' => array_slice($stops, 0, 5),
            'codes' => $codes,
            'providers' => $providers,
            'transitous' => ['today' => $transitousToday, 'budget' => (int) cfg('transitous_daily_budget', 720)],
            'limitedToday' => $limitedToday,
            'push' => PushCron::status() + [
                'apiToday' => count(array_filter($rows, fn ($r) => (int) $r['ts'] >= $todayStart && $r['action'] === 'cron' && $r['status'] === 'ok')),
                'now' => $now,
                'shares' => Share::activeCount(),
            ],
            'version' => MOBILITY_VERSION,
        ];
    }

    private static function providerUse(string $pid): string
    {
        $uses = [];
        foreach (Operators::all() as $op) {
            $pos = array_search($pid, $op['providers'], true);
            if ($pos === 0) {
                $uses[] = $op['name'];
            } elseif ($pos !== false) {
                $uses[] = $op['name'] . ' (Ersatz)';
            }
        }
        if ($pid === 'geofox' && !Geofox::isConfigured()) {
            return 'HVV, sobald Zugangsdaten eingetragen sind';
        }
        if ($pid === DbRealtime::PROVIDER) {
            return DbRealtime::configured() ? 'Züge an DB-Bahnhöfen (Ergänzung)' : 'Züge an DB-Bahnhöfen, sobald der Schlüssel eingetragen ist';
        }
        return $uses ? implode(', ', $uses) : 'nicht genutzt';
    }
}
