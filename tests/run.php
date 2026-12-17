<?php
declare(strict_types=1);

/**
 * Offline-Tests: SQLite statt MySQL, nachgebaute Antworten der Datenquellen.
 * Aufruf: php tests/run.php
 */

$tmp = sys_get_temp_dir() . '/mobility-test-' . getmypid();
mkdir($tmp);
$configFile = __DIR__ . '/../config/config.php';
$hadConfig = is_file($configFile);
if ($hadConfig) {
    fwrite(STDERR, "config/config.php existiert – Test abgebrochen, um nichts zu überschreiben.\n");
    exit(1);
}
file_put_contents($configFile, '<?php return ' . var_export([
    'app_name' => 'Mobility', 'base_url' => 'https://mobility.test', 'contact_email' => 'test@mobility.test',
    'db' => ['driver' => 'sqlite', 'sqlite_path' => "$tmp/test.sqlite"],
    'geofox' => ['user' => '', 'password' => '', 'base_url' => 'https://gti.geofox.de/gti/public'],
    'rate_limit_per_minute' => 40, 'session_days' => 180, 'log_retention_days' => 90, 'transitous_daily_budget' => 720,
], true) . ';');
register_shutdown_function(fn () => @unlink($configFile));

require __DIR__ . '/../src/bootstrap.php';

$fails = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? '  ✓ ' : '  ✗ ') . $label . ($ok || $detail === '' ? '' : "  → $detail") . "\n";
    if (!$ok) {
        $fails++;
    }
}
function fixture(string $name): array
{
    return json_decode(file_get_contents(__DIR__ . "/fixtures/$name.json"), true, 512, JSON_THROW_ON_ERROR);
}

$calls = [];
$bvgDown = false;
Http::$fake = function (string $url, string $method, ?string $body) use (&$calls, &$bvgDown) {
    $calls[] = $url;
    $path = parse_url($url, PHP_URL_PATH);
    $host = parse_url($url, PHP_URL_HOST);
    if ($host === 'v6.bvg.transport.rest') {
        if ($bvgDown) {
            throw new ProviderError('HTTP 503');
        }
        return match (true) {
            $path === '/locations' => fixture('bvg-locations'),
            str_ends_with($path, '/departures') => fixture('bvg-departures'),
            $path === '/journeys' => fixture('bvg-journeys'),
            default => throw new ProviderError('unbekannt ' . $path),
        };
    }
    if ($host === 'api.transitous.org') {
        return match ($path) {
            '/api/v1/geocode' => fixture('tr-geocode'),
            '/api/v6/stoptimes' => fixture('tr-stoptimes'),
            '/api/v6/plan' => fixture('tr-plan'),
            default => throw new ProviderError('unbekannt ' . $path),
        };
    }
    throw new ProviderError('Host nicht erwartet: ' . $host);
};

echo "Einrichtung\n";
Db::createSchema();
Db::setSetting('salt', 'x');
$admin = Auth::createCode('Mein Handy', true, 'MeinAdminCode2026');
Db::setSetting('installed_at', (string) time());
check('installiert', Db::isInstalled());

echo "Anmeldung\n";
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
try {
    Auth::login('falsch-falsch');
    check('falscher Code abgelehnt', false);
} catch (UserError $e) {
    check('falscher Code abgelehnt', $e->status === 401);
}
$user = @Auth::login('mein admin code 2026'); // @: setcookie im CLI
check('Code mit Leerzeichen/Kleinbuchstaben funktioniert', $user['isAdmin'] === true);
$friend = Auth::createCode('Max', false);
check('erzeugter Code hat Format XXXX-XXXX-XXXX-XXXX', (bool) preg_match('/^[A-Z2-9]{4}(-[A-Z2-9]{4}){3}$/', $friend['code']));
$u = ['id' => $admin['id'], 'name' => 'Mein Handy', 'isAdmin' => true];

echo "Neubrandenburg über Transitous\n";
$r = Transit::searchStops($u, 'neusw', 'Bahnhof');
check('Haltestellen gefunden', count($r['stops']) === 2, json_encode($r['stops']));
check('weit entfernte Haltestelle ausgefiltert', !in_array('Bahnhof Fernstadt', array_column($r['stops'], 'name'), true));
check('ID mit Kürzel tr:', str_starts_with($r['stops'][0]['id'], 'tr:'));
check('Quellenhinweis Transitous', $r['attribution'][0]['label'] === 'Transitous');
$stop = $r['stops'][0];
$d = Transit::departures($u, 'neusw', $stop, null);
check('Abfahrten gelesen', count($d['departures']) === 2);
check('Verspätung berechnet (+3)', $d['departures'][0]['delayMin'] === 3, json_encode($d['departures'][0]));
check('Ausfall erkannt', $d['departures'][1]['cancelled'] === true);
check('Meldung an Abfahrt', ($d['departures'][0]['alerts'][0]['title'] ?? '') === 'Umleitung Linie 5');
$d2 = Transit::departures($u, 'neusw', $stop, null);
check('zweiter Abruf aus dem Cache', $d2['cached'] === true);
$j = Transit::journeys($u, 'neusw', $stop, ['id' => 'tr:de-DELFI_de:13071:99', 'name' => 'Datzeberg', 'lat' => 53.55, 'lon' => 13.29], null, false);
check('Verbindungen gelesen', count($j['journeys']) === 1);
check('Fußweg + Bus', $j['journeys'][0]['legs'][0]['walk'] === true && $j['journeys'][0]['legs'][1]['line'] === 'Bus 5');
check('Umstiege und Dauer', $j['journeys'][0]['transfers'] === 0 && $j['journeys'][0]['durationMin'] === 16);
check('Zwischenhalte Transitous', array_column($j['journeys'][0]['legs'][1]['stops'], 'name') === ['Marktplatz', 'Oststadt'] && $j['journeys'][0]['legs'][1]['stops'][0]['delayMin'] === 2);
check('Fußweg-Linie dekodiert', ($j['journeys'][0]['legs'][0]['path'] ?? null) === [[53.5541, 13.2622], [53.5543, 13.2626], [53.5545, 13.263]], json_encode($j['journeys'][0]['legs'][0]['path'] ?? null));
check('Fußweg-Entfernung in Metern', ($j['journeys'][0]['legs'][0]['distance'] ?? null) === 210);
check('Fahrten ohne Linie (spart Daten)', $j['journeys'][0]['legs'][1]['path'] === null);
check('Koordinaten an Haltestellen', $j['journeys'][0]['legs'][0]['from']['lat'] === 53.5541);
check('Meldung an Verbindung', count($j['journeys'][0]['alerts']) === 1);
check('Meldung außerhalb Zeitraum ignoriert', !in_array('Alte Meldung', array_column($j['journeys'][0]['alerts'], 'title'), true));

echo "Suche hängt Stadtnamen an\n";
Cache::clear();
$calls = [];
Transit::searchStops($u, 'neusw', 'Marktplatz');
check('erste Anfrage enthält Stadtnamen', str_contains(urldecode($calls[0] ?? ''), 'text=Marktplatz Neubrandenburg'), $calls[0] ?? '');
check('fragt mehr Ergebnisse ab', str_contains($calls[0] ?? '', 'numResults=40'));
$r = Transit::searchStops($u, 'neusw', 'Neubrandenburg Bahnhof');
check('kein doppelter Stadtname', !str_contains(urldecode(end($calls)), 'Bahnhof Neubrandenburg Neubrandenburg'));

echo "Eigene Haltestellen-Namen\n";
Db::createSchema();
Cache::clear();
$bhf = Transit::searchStops($u, 'neusw', 'Bahnhof')['stops'][0];
StopNames::save('neusw', 'Datzeberg', 'Datzeberg (Wohngebiet)', 'tr:de-DELFI_de:13071:99', 53.555, 13.29);
$r = Transit::searchStops($u, 'neusw', 'Datz');
check('umbenannt in der Suche', in_array('Datzeberg (Wohngebiet)', array_column($r['stops'], 'name'), true));
check('Originalname bleibt erhalten', ($r['stops'][0]['origName'] ?? '') === 'Datzeberg');
check('nur einmal in der Liste', count(array_filter($r['stops'], fn ($s) => $s['id'] === 'tr:de-DELFI_de:13071:99')) === 1);
$r = Transit::searchStops($u, 'neusw', 'Wohngebiet');
check('Suche nach eigenem Namen findet sie', ($r['stops'][0]['name'] ?? '') === 'Datzeberg (Wohngebiet)');
$j = Transit::journeys($u, 'neusw', $bhf, ['id' => 'tr:de-DELFI_de:13071:99', 'name' => 'Datzeberg', 'lat' => 53.555, 'lon' => 13.29], null, false);
check('umbenannt in Verbindungen (Ziel und Richtung)', $j['journeys'][0]['legs'][1]['to']['name'] === 'Datzeberg (Wohngebiet)' && $j['journeys'][0]['legs'][1]['direction'] === 'Datzeberg (Wohngebiet)');
check('andere Betriebe unberührt', StopNames::apply('bvg', ['name' => 'Datzeberg'])['name'] === 'Datzeberg');
StopNames::save('neusw', 'Datzeberg', 'Datzeberg', null, null, null);
check('gleicher Name hebt Umbenennung auf', StopNames::all() === []);

echo "BVG über transport.rest\n";
$r = Transit::searchStops($u, 'bvg', 'Alexanderplatz');
check('BVG-Haltestelle mit Kürzel bvg:', ($r['stops'][0]['id'] ?? '') === 'bvg:900100003');
$alex = $r['stops'][0];
$d = Transit::departures($u, 'bvg', $alex, null);
check('BVG-Abfahrten', count($d['departures']) === 2 && $d['provider'] === 'bvgrest');
check('BVG-Verspätung (+2)', $d['departures'][0]['delayMin'] === 2);
check('BVG-Modus U-Bahn', $d['departures'][0]['mode'] === 'subway');
check('BVG-Ausfall (when = null)', $d['departures'][1]['cancelled'] === true);
check('BVG-Warnung übernommen, Hinweis nicht', count($d['departures'][0]['alerts']) === 1);
$zoo = ['id' => 'bvg:900023201', 'name' => 'S+U Zoologischer Garten', 'lat' => 52.5065, 'lon' => 13.3325];
$j = Transit::journeys($u, 'bvg', $alex, $zoo, null, false);
check('BVG-Verbindung mit Umstieg', ($j['journeys'][0]['transfers'] ?? -1) === 1, json_encode($j['journeys'][0] ?? null));

check('Zwischenhalte BVG ohne Start/Ziel', array_column($j['journeys'][0]['legs'][0]['stops'], 'name') === ['S Hackescher Markt', 'S+U Friedrichstraße']);

check('Umstieg: 4 min Fußweg, 2 min warten', ($j['journeys'][0]['transferInfo'][0] ?? null) === ['afterLeg' => 0, 'beforeLeg' => 2, 'walkMin' => 4, 'waitMin' => 2, 'status' => 'ok'], json_encode($j['journeys'][0]['transferInfo'] ?? null));
$t = Transit::markJourneys([['durationMin' => 20, 'transfers' => 1, 'legs' => [
    ['walk' => false, 'durationMin' => 10, 'from' => ['time' => '2026-12-16T16:00:00+01:00'], 'to' => ['time' => '2026-12-16T16:10:00+01:00']],
    ['walk' => true, 'durationMin' => 3, 'from' => ['time' => null], 'to' => ['time' => null]],
    ['walk' => false, 'durationMin' => 6, 'from' => ['time' => '2026-12-16T16:12:00+01:00'], 'to' => ['time' => '2026-12-16T16:18:00+01:00']],
]]]);
check('Anschluss gefährdet erkannt (3 min Weg, 2 min Zeit)', $t[0]['tightest'] === 'risk');

echo "Suchoptionen\n";
Cache::clear(); $calls = [];
Transit::journeys($u, 'neusw', $bhf ?? ['id' => 'tr:x', 'name' => 'A', 'lat' => 53.55, 'lon' => 13.26], ['id' => 'tr:de-DELFI_de:13071:99', 'name' => 'Datzeberg', 'lat' => 53.555, 'lon' => 13.29], null, false,
    ['maxTransfers' => 1, 'extraTransfer' => 5, 'modes' => ['bus', 'tram'], 'accessible' => true, 'boese' => 'x']);
$q = urldecode(end($calls));
check('Transitous bekommt Optionen', str_contains($q, 'maxTransfers=1') && str_contains($q, 'additionalTransferTime=5') && str_contains($q, 'transitModes=BUS') && str_contains($q, 'transitModes=TRAM') && str_contains($q, 'pedestrianProfile=WHEELCHAIR'), $q);
check('unbekannte Optionen verworfen', Transit::cleanOpts(['boese' => 1, 'maxTransfers' => 99]) === []);

echo "Ersatzquelle, wenn BVG ausfällt\n";
$bvgDown = true;
Cache::clear();
$d = Transit::departures($u, 'bvg', $alex, strtotime('+1 hour'));
check('Transitous springt ein', $d['provider'] === 'transitous' && $d['fallback'] === true);
check('Hinweistext dazu', str_contains((string) $d['note'], 'nicht erreichbar'));
$lastCall = end($calls);
check('Ersatz nutzt Koordinaten', str_contains($lastCall, 'center=52.52'), $lastCall);

echo "Rate-Limit\n";
$t = ['id' => $friend['id'], 'name' => 'Max', 'isAdmin' => false];
$bvgDown = false;
$hit = false;
for ($i = 0; $i < 45; $i++) {
    try {
        Transit::departures($t, 'bvg', $alex, null);
    } catch (UserError $e) {
        $hit = $e->status === 429;
        break;
    }
}
check('nach 40 Anfragen gesperrt', $hit && $i === 40, "i=$i");

echo "Statistik\n";
$s = Stats::overview(7);
check('Anfragen heute gezählt', $s['kpis']['today'] > 40, (string) $s['kpis']['today']);
check('Code Max hat Sperrtreffer', ($s['codes'][1]['limited'] ?? 0) === 1);
check('Top-Haltestelle', ($s['topStops'][0]['name'] ?? '') === 'S+U Alexanderplatz');
check('Zeitreihe 7 Tage', count($s['series']) === 7);
check('BVG-Quelle als "ok" (nach Ausfall wieder da)', $s['providers'][1]['state'] === 'ok' || $s['providers'][1]['state'] === 'flaky', $s['providers'][1]['state']);
check('Geofox aus', $s['providers'][2]['state'] === 'off');
check('KVB in der Liste', in_array('KVB', array_column($s['operators'], 'name'), true));
check('Stats 1 Tag stündlich', count(Stats::overview(1)['series']) === 24);

echo $fails === 0 ? "\nAlle Tests bestanden.\n" : "\n$fails Test(s) fehlgeschlagen.\n";
exit($fails === 0 ? 0 : 1);
