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
    if ($host === 'v6.bvg.transport.rest' || $host === 'v6.vbb.transport.rest') {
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

echo "Umstellung rsag → vvw\n";
Db::setSetting('schema_version', '2');
RequestLog::add($u['id'], 'rsag', 'stops', 'transitous', 'ok', 10, '');
RequestLog::add($u['id'], 'kvb', 'stops', 'transitous', 'ok', 10, '');
StopNames::ensureTable();
check('alte Statistik auf vvw umgeschrieben', (int) Db::value("SELECT COUNT(*) FROM requests WHERE op = 'rsag'") === 0 && (int) Db::value("SELECT COUNT(*) FROM requests WHERE op = 'vvw'") >= 1);
check('alte Statistik auf vrs umgeschrieben', (int) Db::value("SELECT COUNT(*) FROM requests WHERE op = 'kvb'") === 0);
check('Umstellung läuft nur einmal', Db::setting('schema_version') === '7');
$km = fn ($a, $b, $c, $d) => 6371 * 2 * asin(sqrt(sin(deg2rad($c - $a) / 2) ** 2 + cos(deg2rad($a)) * cos(deg2rad($c)) * sin(deg2rad($d - $b) / 2) ** 2));
$v = Operators::get('vrs');
check('VRS: Leverkusen-Opladen drin', $km($v['lat'], $v['lon'], 51.0700, 7.0050) < $v['radiusKm']);
check('VRS: Köln-Porz drin', $km($v['lat'], $v['lon'], 50.8600, 7.0700) < $v['radiusKm']);
check('VRS: Bonn Hbf draußen', $km($v['lat'], $v['lon'], 50.7320, 7.0970) > $v['radiusKm']);
$calls = []; Cache::clear();
Transit::searchStops($u, 'vvw', 'Bahnhof');
check('Suche nutzt „Rostock“, nicht den ganzen Gebietsnamen', str_contains(urldecode($calls[0] ?? ''), 'text=Bahnhof Rostock&'), urldecode($calls[0] ?? ''));
check('VVW mit 60 km', Operators::get('vvw')['radiusKm'] === 60);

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
check('Geofox aus', (array_values(array_filter($s['providers'], fn ($p) => $p['id'] === 'geofox'))[0]['state'] ?? '') === 'off');
check('VVW in der Liste', in_array('VVW', array_column($s['operators'], 'name'), true));
check('VRS in der Liste', in_array('VRS', array_column($s['operators'], 'name'), true));
check('Stats 1 Tag stündlich', count(Stats::overview(1)['series']) === 24);

echo "Deutschlandweit\n";
check('nicht in der Betriebsliste', !in_array('de', array_column(Operators::publicList(), 'id'), true));
Cache::clear();
$calls = [];
$r = Transit::searchStops($u, 'de', 'Bahnhof');
$q0 = urldecode($calls[0] ?? '');
check('sucht ohne Stadtnamen', str_contains($q0, 'text=Bahnhof&'), $q0);
check('ohne Ortsgewichtung', !str_contains($q0, 'place='), $q0);
check('nur eine Anfrage', count($calls) === 1, (string) count($calls));
check('kein Umkreis-Filter (Fernstadt drin)', in_array('Bahnhof Fernstadt', array_column($r['stops'], 'name'), true));
check('Ort steht dabei', ($r['stops'][0]['place'] ?? '') === 'Neubrandenburg');
$j = Transit::journeys($u, 'de', ['id' => 'bvg:900100003', 'name' => 'Alexanderplatz', 'lat' => 52.5219, 'lon' => 13.4132], $r['stops'][0], null, false);
check('Verbindung mit BVG-Haltestelle über Koordinaten', count($j['journeys']) > 0 && str_contains(urldecode(end($calls)), 'fromPlace=52.5219,13.4132'), urldecode(end($calls)));
check('Statistik zählt Deutschlandweit', (Stats::overview(1)['operators'][array_search('de', array_column(Stats::overview(1)['operators'], 'id'))]['count'] ?? 0) >= 2);

echo "Ausfälle rot\n";
check('„fällt aus“ ist rot', Provider::soundsLikeCancellation('Die S9 fällt zwischen A und B aus'));
check('„Zugausfall“ ist rot', Provider::soundsLikeCancellation('Zugausfall wegen Streik'));
check('Bauarbeiten bleiben gelb', !Provider::soundsLikeCancellation('Verspätungen wegen Bauarbeiten'));
check('„Ausfahrt“ bleibt gelb', !Provider::soundsLikeCancellation('Haltestelle Ausfahrt verlegt'));

echo "Änderungsverlauf\n";
$cl = json_decode((string) file_get_contents(MOBILITY_ROOT . '/public/changelog.json'), true);
check('changelog.json ist gültig', is_array($cl['versions'] ?? null));
check('Eintrag für die aktuelle Version', in_array(MOBILITY_VERSION, array_column($cl['versions'] ?? [], 'version'), true), MOBILITY_VERSION);
check('aktuelle Version steht oben', ($cl['versions'][0]['version'] ?? '') === MOBILITY_VERSION);

echo "Bussteige\n";
Cache::clear();
$r = Transit::searchStops($u, 'neusw', 'Bahnhof');
$bf = $r['stops'][0];
$d = Transit::departures($u, 'neusw', $bf, null);
check('neu.sw: falsche Steignummer ausgeblendet', $d['departures'][0]['platform'] === null, json_encode($d['departures'][0]['platform']));
check('Bussteige gespeichert', Platforms::save('neusw', 'Bahnhof', "A: 1, 9\nB: 5, 6\nC: 4, 8\nD: 2, 22\nE: 10, 11") === 10);
$d = Transit::departures($u, 'neusw', $bf, null);
check('Linie 5 fährt von B', $d['departures'][0]['platform'] === 'B', json_encode($d['departures'][0]['platform']));
check('Linie 2 fährt von D', $d['departures'][1]['platform'] === 'D');
check('gilt auch für umbenannte Haltestelle', Transit::departures($u, 'neusw', ['name' => 'Hauptbahnhof', 'origName' => 'Bahnhof'] + $bf, null)['departures'][0]['platform'] === 'B');
$j = Transit::journeys($u, 'neusw', $bf, ['id' => 'tr:de-DELFI_de:13071:99', 'name' => 'Datzeberg', 'lat' => 53.55, 'lon' => 13.29], null, false);
$bus = array_values(array_filter($j['journeys'][0]['legs'], fn ($l) => !$l['walk']))[0];
check('Verbindung: Einstieg „Bahnhof (Bus)“ an B', $bus['from']['platform'] === 'B', json_encode($bus['from']));
check('Verbindung: Ausstieg ohne Eintrag leer', $bus['to']['platform'] === null);
check('Admin-Liste', (Platforms::all()[0]['text'] ?? '') === "A: 1, 9\nB: 5, 6\nC: 4, 8\nD: 2, 22\nE: 10, 11", Platforms::all()[0]['text'] ?? '');
$bad = false; try { Platforms::save('neusw', 'Bahnhof', "A 1, 9"); } catch (UserError $e) { $bad = true; }
check('falsche Schreibweise abgelehnt', $bad);
Platforms::save('neusw', 'Bahnhof', '');
check('leer = entfernt', Platforms::all() === []);
$d = Transit::departures($u, 'bvg', ['id' => 'bvg:900100003', 'name' => 'S+U Alexanderplatz', 'lat' => 52.5219, 'lon' => 13.4132], null);
check('BVG behält Gleisangaben', count(array_filter(array_column($d['departures'], 'platform'))) > 0);

echo "VBB (Berlin & Brandenburg)\n";
Cache::clear();
$calls = [];
$r = Transit::searchStops($u, 'vbb', 'Alexanderplatz');
check('VBB in der Betriebsliste', in_array('vbb', array_column(Operators::publicList(), 'id'), true));
check('fragt v6.vbb.transport.rest', str_contains($calls[0] ?? '', 'v6.vbb.transport.rest/locations'), $calls[0] ?? '');
check('Haltestelle mit Kürzel vbb:', ($r['stops'][0]['id'] ?? '') === 'vbb:900100003', json_encode($r['stops'][0] ?? null));
$d = Transit::departures($u, 'vbb', $r['stops'][0], null);
check('VBB-Abfahrten über eigene Quelle', count($d['departures']) > 0 && $d['provider'] === 'vbbrest');
check('Cottbus liegt im Gebiet', (function () { $v = Operators::get('vbb'); return 6371 * 2 * asin(sqrt(sin(deg2rad(51.756 - $v['lat']) / 2) ** 2 + cos(deg2rad($v['lat'])) * cos(deg2rad(51.756)) * sin(deg2rad(14.333 - $v['lon']) / 2) ** 2)) < $v['radiusKm']; })());
check('BVG unverändert', Operators::get('bvg')['providers'][0] === 'bvgrest' && Operators::get('bvg')['radiusKm'] === 35);
Cache::clear();
$calls = [];
Transitous_searchCheck:
(new Transitous())->searchStops(Operators::get('vbb'), 'Bahnhof');
check('Ersatzsuche ohne Ortszusatz', str_contains(urldecode($calls[0] ?? ''), 'text=Bahnhof&'), urldecode($calls[0] ?? ''));

echo "Ort bei BVG/VBB-Haltestellen\n";
check('Potsdam, … → Potsdam', BvgRest::placeOf('Potsdam, Pirschheide Bhf', 52.3758, 13.0098) === 'Potsdam');
check('… (Berlin) → Berlin', BvgRest::placeOf('S+U Potsdamer Platz Bhf (Berlin)', 52.5094, 13.3765) === 'Berlin');
check('Berliner Haltestelle ohne Ort → Berlin', BvgRest::placeOf('S+U Alexanderplatz', 52.5215, 13.4113) === 'Berlin');
check('außerhalb Berlins ohne Ort → nichts', BvgRest::placeOf('S Potsdam Hauptbahnhof', 52.3914, 13.0669) === null);

echo "Ort bei Transitous-Haltestellen\n";
$mv = ['name' => 'Mecklenburg-Vorpommern', 'adminLevel' => 4];
check('Gemeinde statt Landkreis', Transitous::areaName([$mv, ['name' => 'Landkreis Rostock', 'adminLevel' => 6, 'default' => true], ['name' => 'Güstrow', 'adminLevel' => 8]]) === 'Güstrow');
check('nur Landkreis → kein Ort', Transitous::areaName([$mv, ['name' => 'Landkreis Rostock', 'adminLevel' => 6, 'default' => true]]) === '');
check('kreisfreie Stadt', Transitous::areaName([$mv, ['name' => 'Rostock', 'adminLevel' => 6]]) === 'Rostock');
check('nie das Bundesland', Transitous::areaName([$mv + ['default' => true]]) === '');
check('„Hansestadt“ weg', Transitous::areaName([['name' => 'Hansestadt Wismar', 'adminLevel' => 8]]) === 'Wismar');

echo "VBB-Suche: Stationen und Ersatz bei leerer Antwort\n";
Cache::clear();
$saveFake = Http::$fake;
Http::$fake = function (string $url, string $method = 'GET', ?string $body = null) use ($saveFake) {
    if (str_contains($url, 'v6.vbb.transport.rest/locations')) {
        return json_encode([['type' => 'station', 'id' => '900003201', 'name' => 'S+U Berlin Hauptbahnhof', 'location' => ['latitude' => 52.5251, 'longitude' => 13.3694]]]);
    }
    return $saveFake($url, $method, $body);
};
$r = Transit::searchStops($u, 'vbb', 'Berlin');
check('VBB „station“ wird angenommen', ($r['stops'][0]['name'] ?? '') === 'S+U Berlin Hauptbahnhof' && $r['stops'][0]['place'] === 'Berlin', json_encode($r['stops']));
Cache::clear();
Http::$fake = function (string $url, string $method = 'GET', ?string $body = null) use ($saveFake) {
    if (str_contains($url, 'v6.vbb.transport.rest/locations')) {
        return '[]';
    }
    return $saveFake($url, $method, $body);
};
$r = Transit::searchStops($u, 'vbb', 'Bahnhof');
check('leere VBB-Antwort → Transitous fragt nach', $r['provider'] === 'transitous' && count($r['stops']) > 0 && $r['note'] === null, json_encode([$r['provider'], count($r['stops']), $r['note']]));
Http::$fake = $saveFake;

echo "Benachrichtigungen: Anmeldung, Abgleich, Cronjob\n";
$ec = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
$det = openssl_pkey_get_details($ec)['ec'];
$p256 = WebPush::b64u("\x04" . str_pad($det['x'], 32, "\0", STR_PAD_LEFT) . str_pad($det['y'], 32, "\0", STR_PAD_LEFT));
$authKey = WebPush::b64u(random_bytes(16));
$dev = 'dev_' . bin2hex(random_bytes(12));
$subOk = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => ['p256dh' => $p256, 'auth' => $authKey]];
try {
    Push::register($u, $dev, ['endpoint' => 'https://evil.example/x'] + $subOk, [], 'android');
    check('fremder Push-Dienst abgelehnt', false);
} catch (UserError) {
    check('fremder Push-Dienst abgelehnt', true);
}
Push::register($u, $dev, $subOk, ['reminder' => 30, 'vibFrom' => 2], 'android');
check('Gerät angemeldet', (int) Db::value('SELECT COUNT(*) FROM push_devices WHERE device_id = ?', [$dev]) === 1);
$T = strtotime('2026-12-18 10:00:00');
$iso = fn ($t) => date('c', $t);
$pt = fn ($name, $t, $pl = null) => ['name' => $name, 'time' => $iso($t), 'planned' => $iso($t), 'platform' => $pl];
$jr = [
    'dep' => $iso($T + 3600), 'arr' => $iso($T + 3600 + 1800), 'plannedDep' => $iso($T + 3600), 'plannedArr' => $iso($T + 5400), 'realtime' => true,
    'legs' => [
        ['line' => 'Bus 5', 'direction' => 'Oststadt', 'mode' => 'bus', 'durationMin' => 10, 'delayMin' => 0, 'from' => $pt('Markt', $T + 3600, 'B'), 'to' => $pt('ZOB', $T + 4200),
         'stops' => [$pt('A', $T + 3700), $pt('B', $T + 3800), $pt('C', $T + 3900), $pt('D', $T + 4000), $pt('E', $T + 4100)]],
        ['walk' => true, 'durationMin' => 2, 'from' => $pt('ZOB', $T + 4200), 'to' => $pt('ZOB', $T + 4320)],
        ['line' => 'RE 5', 'direction' => 'Berlin', 'mode' => 'rail', 'durationMin' => 15, 'delayMin' => 0, 'from' => $pt('ZOB', $T + 4500, '2'), 'to' => $pt('Ziel', $T + 5400), 'stops' => []],
    ],
];
$trip = ['key' => 'neusw|tr:1|tr:2|x|Bus 5+RE 5', 'op' => 'neusw', 'from' => ['id' => 'tr:1', 'name' => 'Markt'], 'to' => ['id' => 'tr:2', 'name' => 'Ziel'], 'j' => $jr];
Push::sync($u, $dev, [$trip, ['key' => 'kaputt', 'op' => 'xx']], $T);
check('Fahrt übernommen, Unsinn verworfen', (int) Db::value('SELECT COUNT(*) FROM push_trips WHERE device_id = ?', [$dev]) === 1);
Db::run('UPDATE push_trips SET state = ? WHERE device_id = ?', [json_encode(PushCron::baseline(Push::compactJourney($jr), $T)), $dev]);
$sent = [];
WebPush::$fake = function ($ep, $h, $body, $msg) use (&$sent) { $sent[] = $msg; return 201; };
$runAt = function (int $t) use (&$sent) { $sent = []; PushCron::run($t); return $sent; };
$saveFake = Http::$fake;
Http::$fake = fn () => throw new ProviderError('offline im Test');
$saveLog = ini_set('error_log', '/dev/null');
check('zu früh: nichts', $runAt($T) === []);
$m = $runAt($T + 1800);
check('Erinnerung 30 min vorher', count($m) === 1 && $m[0]['kind'] === 'reminder' && str_contains($m[0]['body'], 'Bus 5 Richtung Oststadt um 11:00 ab Markt, Steig B'), json_encode($m, JSON_UNESCAPED_UNICODE));
check('Erinnerung nur einmal', $runAt($T + 1860) === []);
$j2 = $jr;
$j2['legs'][0]['delayMin'] = 6;
$j2['legs'][2]['from']['platform'] = '4';
$j2['legs'][0]['to']['time'] = $iso($T + 4600);
Db::run('UPDATE push_trips SET journey = ? WHERE device_id = ?', [json_encode(Push::compactJourney($j2)), $dev]);
$m = $runAt($T + 2000);
check('Störung: Verspätung, Gleiswechsel, Anschluss', count($m) === 1 && $m[0]['kind'] === 'disrupt' && str_contains($m[0]['body'], '+6 min') && str_contains($m[0]['body'], 'Gleis 4') && str_contains($m[0]['body'], 'Umstieg in RE 5 ist gefährdet'), json_encode($m, JSON_UNESCAPED_UNICODE));
check('Störung nicht doppelt', $runAt($T + 2060) === []);
Db::run('UPDATE push_trips SET journey = ? WHERE device_id = ?', [json_encode(Push::compactJourney($jr)), $dev]);
$runAt($T + 3650);
$m = $runAt($T + 3910);
check('Android: leiser Hinweis bei 3 Stationen (Vibration erst ab 2)', count($m) === 1 && $m[0]['title'] === 'Noch 3 Stationen' && $m[0]['silent'] === true && str_contains($m[0]['body'], 'umsteigen in RE 5'), json_encode($m, JSON_UNESCAPED_UNICODE));
$m = $runAt($T + 4010);
check('bei 2 Stationen mit Vibration', count($m) === 1 && $m[0]['title'] === 'Noch 2 Stationen' && $m[0]['silent'] === false);
$m = $runAt($T + 4150);
check('„Nächste Station umsteigen“', ($m[0]['title'] ?? '') === 'Nächste Station umsteigen', json_encode($m, JSON_UNESCAPED_UNICODE));
check('gleicher Stand → keine Wiederholung', $runAt($T + 4160) === []);
$m = $runAt($T + 5350);
check('letzte Fahrt: „Nächste Station aussteigen“', ($m[0]['title'] ?? '') === 'Nächste Station aussteigen', json_encode($m, JSON_UNESCAPED_UNICODE));
Db::run('UPDATE push_trips SET state = ? WHERE device_id = ?', [json_encode(['seen' => [], 'reminded' => true, 'since' => $T]), $dev]);
Push::mute($dev, $trip['key']);
$m = array_filter($runAt($T + 3850), fn ($x) => $x['kind'] === 'alight');
check('„Bin nicht im Zug“ stoppt Hinweise', $m === []);
$st = PushCron::status();
check('Status fürs Admin-Panel', $st['devices'] === 1 && $st['last']['ts'] === $T + 3850 && $st['today']['runs'] > 3, json_encode($st));
check('Cron-Abfragen zählen nicht als Nutzeranfragen', (int) Db::value("SELECT COUNT(*) FROM requests WHERE action = 'cron' AND code_id = 0") > 0);
WebPush::$fake = fn () => 410;
Db::run('UPDATE push_trips SET state = ? WHERE device_id = ?', [json_encode(['seen' => [], 'reminded' => true, 'since' => $T]), $dev]);
$runAt($T + 3850);
check('abgemeldetes Gerät wird gelöscht', (int) Db::value('SELECT COUNT(*) FROM push_devices WHERE device_id = ?', [$dev]) === 0
    && (int) Db::value('SELECT COUNT(*) FROM push_trips WHERE device_id = ?', [$dev]) === 0);
check('Abfrage-Takt', PushCron::due($T + 7200, $T + 9000, 0, $T) && !PushCron::due($T + 7200, $T + 9000, $T - 600, $T)
    && PushCron::due($T + 1000, $T + 3000, $T - 180, $T) && !PushCron::due($T + 9000, $T + 9900, 0, $T));
Http::$fake = $saveFake;
WebPush::$fake = null;
ini_set('error_log', (string) $saveLog);
Cache::clear();
$r = Transit::journeysCron('neusw', ['id' => 'tr:a', 'name' => 'Markt'], ['id' => 'tr:b', 'name' => 'Ziel'], time());
$cj = Push::compactJourney($r['journeys'][0] ?? null);
check('Cron-Suche liefert verwertbare Verbindungen', $cj !== null && PushCron::lineSig($cj) === PushCron::lineSig($r['journeys'][0]) && is_array(PushCron::issues($cj)), json_encode($cj));

echo "Fehlergründe der Datenquellen\n";
$saveFake = Http::$fake;
Http::$fake = fn () => throw new ProviderError('HTTP 503', 'http503');
Cache::clear();
try { Transit::journeysCron('bvg', ['id' => 'bvg:900100003', 'name' => 'Alex'], ['id' => 'bvg:900003201', 'name' => 'Hbf'], time()); } catch (Throwable) {}
Http::$fake = $saveFake;
$bvgSrc = array_values(array_filter(Stats::overview(1)['providers'], fn ($p) => $p['id'] === 'bvgrest'))[0] ?? null;
check('Fehlergrund gespeichert', ($bvgSrc['lastError']['reason'] ?? '') === 'http503' && ($bvgSrc['reasons']['http503'] ?? 0) >= 1, json_encode($bvgSrc));
check('ein Fehler ist noch kein „mit Aussetzern“', in_array($bvgSrc['state'] ?? '', ['ok', 'down'], true), $bvgSrc['state'] ?? '');

echo "Geteilte Fahrten\n";
$T2 = time();
$iso2 = fn ($t) => date('c', $t);
$pt2 = fn ($name, $t) => ['name' => $name, 'time' => $iso2($t), 'planned' => $iso2($t), 'platform' => null];
$shareTrip = ['key' => 'neusw|tr:1|tr:2|y|Bus 5', 'op' => 'neusw', 'from' => ['id' => 'tr:1', 'name' => 'Markt'], 'to' => ['id' => 'tr:2', 'name' => 'Ziel'],
    'j' => ['dep' => $iso2($T2 + 600), 'arr' => $iso2($T2 + 1800), 'plannedDep' => $iso2($T2 + 600), 'plannedArr' => $iso2($T2 + 1800),
        'legs' => [['line' => 'Bus 5', 'direction' => 'Ost', 'mode' => 'bus', 'from' => $pt2('Markt', $T2 + 600), 'to' => $pt2('Ziel', $T2 + 1800), 'stops' => []]]]];
$sh = Share::create($u, $shareTrip);
check('Link hat Betrieb und 16 Zufallszeichen, keine Haltestellen', (bool) preg_match('#^fahrt/neusw-[A-Za-z0-9]{16}$#', $sh['path']) && !str_contains($sh['path'], 'tr:'), $sh['path']);
check('Schlüssel nur als Hash gespeichert', Db::value('SELECT token_hash FROM shares WHERE id = ?', [$sh['id']]) === hash('sha256', $sh['token']));
$saveFake = Http::$fake;
Http::$fake = fn () => throw new ProviderError('offline', 'net');
$v = Share::view($sh['id']);
$codeName = Db::value('SELECT name FROM codes WHERE id = ?', [$u['id']]);
check('Ansicht ohne Anmeldung zeigt Name und Fahrt', $v['ended'] === false && $v['name'] === (strtok((string) $codeName, ' ') ?: 'Jemand') && $v['from'] === 'Markt' && $v['j']['legs'][0]['line'] === 'Bus 5', json_encode($v));
check('Ablauf 15 min nach Ankunft', $v['expiresAt'] === $T2 + 1800 + 900);
check('Ansicht verrät keine Haltestellen-IDs', !str_contains(json_encode($v), 'tr:1'));
try { Share::view('neusw-AAAAAAAAAAAAAAAA'); check('unbekannter Link → 404', false); } catch (UserError $e) { check('unbekannter Link → 404', $e->status === 404); }
try { Share::view('../../etc'); check('kaputte Kennung abgelehnt', false); } catch (UserError $e) { check('kaputte Kennung abgelehnt', $e->status === 404); }
$other = $u; $other['id'] = $u['id'] + 999;
try { Share::end($other, $sh['id'], $sh['token']); check('fremder Code darf nicht beenden', false); } catch (UserError $e) { check('fremder Code darf nicht beenden', $e->status === 403); }
try { Share::end($u, $sh['id'], 'falsch'); check('falscher Schlüssel abgelehnt', false); } catch (UserError $e) { check('falscher Schlüssel abgelehnt', $e->status === 403); }
$t3 = $shareTrip; $t3['key'] = 'neu'; $t3['j']['legs'][0]['line'] = 'Bus 6'; $t3['j']['arr'] = $t3['j']['plannedArr'] = $iso2($T2 + 2400);
$r = Share::replace($u, $sh['id'], $sh['token'], $t3);
$v = Share::view($sh['id']);
check('Ersetzen behält den Link', $r['id'] === $sh['id'] && $v['j']['legs'][0]['line'] === 'Bus 6' && $v['expiresAt'] === $T2 + 2400 + 900);
check('nach Ablauf: beendet', Share::view($sh['id'], $T2 + 2400 + 901)['ended'] === true);
Share::end($u, $sh['id'], $sh['token']);
check('manuell beendet', Share::view($sh['id'])['ended'] === true);
$old = $shareTrip; $old['j']['arr'] = $old['j']['plannedArr'] = $iso2($T2 - 3600);
try { Share::create($u, $old); check('vergangene Fahrt nicht teilbar', false); } catch (UserError) { check('vergangene Fahrt nicht teilbar', true); }
Cache::clear();
$blocked = false;
for ($i = 0; $i < 45; $i++) { try { Share::view($sh['id']); } catch (UserError $e) { $blocked = $e->status === 429; break; } }
check('Aufrufe pro Minute begrenzt', $blocked);
Cache::clear();
Http::$fake = $saveFake;

echo "DB-Echtzeit (OpenBoards)\n";
check('Linie RE5 (3509) ↔ RE/5', DbRealtime::lineMatches('RE5 (3509)', ['cat' => 'RE', 'num' => '3509', 'line' => '5']));
check('Linie RE 5 ↔ RE/RE5', DbRealtime::lineMatches('RE 5', ['cat' => 'RE', 'num' => '3511', 'line' => 'RE5']));
check('Linie ICE 931 ↔ Zugnummer', DbRealtime::lineMatches('ICE 931', ['cat' => 'ICE', 'num' => '931', 'line' => '']));
check('Linie S1 ↔ S/1', DbRealtime::lineMatches('S1', ['cat' => 'S', 'num' => '31119', 'line' => '1']));
check('RE5 ≠ RE51', !DbRealtime::lineMatches('RE5', ['cat' => 'RE', 'num' => '79000', 'line' => '51']));
check('Namen: „Neubrandenburg, Bahnhof“ = „Neubrandenburg“', DbRealtime::norm('Neubrandenburg, Bahnhof') === DbRealtime::norm('Neubrandenburg'));
check('Namen: Hbf = Hauptbahnhof', DbRealtime::norm('Berlin Hbf') === DbRealtime::norm('Berlin Hauptbahnhof'));
check('Bahnhof über die Lage (Neubrandenburg)', DbRealtime::eva('Neubrandenburg, Bahnhof (Bus)', 53.5615, 13.2610) === '8010241');
check('Bahnhof über den Namen', DbRealtime::eva('Rostock Hbf') === '8010304');
check('Bushaltestelle weit weg: kein Bahnhof', DbRealtime::eva('Datzeberg', 53.575, 13.30) === null);
DbRealtime::$forceConfigured = true;
Cache::clear();
$dbCalls = [];
$saveFake = Http::$fake;
Http::$fake = function ($url, $method, $body) use (&$dbCalls) {
    $dbCalls[] = [$url, $body];
    $q = json_decode((string) $body, true);
    $eva = $q['stopPlaceOrStation']['evaNumbers'][0] ?? '';
    if ($method === 'POST' && str_ends_with($url, '/departures') && $eva === '8010241') {
        return ['departures' => [
            ['evaNumber' => '8010241', 'journeyId' => 'j1', 'timeSchedule' => '2026-12-19T10:30:00+01:00', 'time' => '2026-12-19T10:36:00+01:00', 'timeType' => 'PREVIEW',
             'platform' => ['name' => '4'], 'platformSchedule' => ['name' => '3'], 'transport' => ['type' => 'REGIONAL_TRAIN', 'category' => 'RE', 'journeyNumber' => 3509, 'line' => ['name' => '5']]],
            ['evaNumber' => '8010241', 'journeyId' => 'j2', 'timeSchedule' => '2026-12-19T10:30:00+01:00', 'time' => '2026-12-19T10:30:00+01:00', 'timeType' => 'SCHEDULE',
             'platform' => ['name' => '1'], 'transport' => ['type' => 'REGIONAL_TRAIN', 'category' => 'RB', 'journeyNumber' => 1234, 'line' => ['name' => '12']]],
        ], 'meta' => ['consideredStopPlaces' => ['8010241']]];
    }
    if ($method === 'POST' && str_ends_with($url, '/arrivals') && $eva === '8011160') {
        return ['arrivals' => [
            ['evaNumber' => '8011160', 'journeyId' => 'j1', 'timeSchedule' => '2026-12-19T12:15:00+01:00', 'time' => '2026-12-19T12:21:00+01:00', 'timeType' => 'PREVIEW',
             'cancelled' => true, 'transport' => ['type' => 'REGIONAL_TRAIN', 'category' => 'RE', 'journeyNumber' => 3509, 'line' => ['name' => '5']]],
        ]];
    }
    throw new ProviderError('HTTP 404', 'http404');
};
$base = strtotime('2026-12-19 10:30:00');
$jdb = ['dep' => date('c', $base), 'arr' => date('c', $base + 6300), 'plannedDep' => date('c', $base), 'plannedArr' => date('c', $base + 6300),
    'legs' => [
        ['mode' => 'rail', 'line' => 'RE5 (3509)', 'from' => ['name' => 'Neubrandenburg', 'time' => date('c', $base), 'planned' => date('c', $base), 'platform' => '3', 'lat' => 53.5617, 'lon' => 13.2613],
         'to' => ['name' => 'Berlin Hbf', 'time' => date('c', $base + 6300), 'planned' => date('c', $base + 6300), 'platform' => null, 'lat' => 52.5251, 'lon' => 13.3694], 'stops' => []],
    ]];
$e = DbRealtime::enrichJourney($jdb, $base - 1200);
check('Abfahrt: +6 min und Gleis 4 von der DB', $e['legs'][0]['from']['platform'] === '4' && $e['legs'][0]['delayMin'] === 6 && !empty($e['dbRealtime']), json_encode($e['legs'][0]));
check('Ankunft am Ziel fällt aus (Halt entfällt)', !empty($e['legs'][0]['to']['cancelled']));
check('Nachbarzug zur selben Minute nicht verwechselt', ($e['legs'][0]['from']['time'] ?? '') === date('c', $base + 360));
$req = json_decode((string) $dbCalls[0][1], true);
check('Anfrage im OpenBoards-Format', str_contains($dbCalls[0][0], '/open-boards/v1/') && ($req['stopPlaceOrStation']['evaNumbers'][0] ?? '') === '8010241' && isset($req['timeWindow']['timeStart'], $req['timeWindow']['timeEnd']), json_encode($dbCalls[0]));
$calls = count($dbCalls);
DbRealtime::enrichJourney($jdb, $base - 1200);
check('zweiter Abruf kommt aus dem Zwischenspeicher', count($dbCalls) === $calls, (string) (count($dbCalls) - $calls));
$deps = [['line' => 'RE5 (3509)', 'mode' => 'rail', 'planned' => date('c', $base), 'when' => date('c', $base), 'platform' => '3', 'delayMin' => 0, 'cancelled' => false],
         ['line' => 'Bus 5', 'mode' => 'bus', 'planned' => date('c', $base), 'when' => date('c', $base), 'platform' => null, 'delayMin' => 0, 'cancelled' => false]];
$d2 = DbRealtime::enrichDepartures(['name' => 'Neubrandenburg, Bahnhof', 'lat' => 53.5617, 'lon' => 13.2613], $deps);
check('Abfahrtstafel: Zug ergänzt, Bus unverändert', $d2[0]['platform'] === '4' && $d2[0]['delayMin'] === 6 && $d2[1] === $deps[1], json_encode($d2));
Cache::clear();
Http::$fake = fn () => throw new ProviderError('HTTP 403', 'http403');
check('Kein Abo / DB nicht erreichbar → Fahrt bleibt unverändert', DbRealtime::enrichJourney($jdb, $base - 1200) === $jdb);
DbRealtime::$forceConfigured = false;
check('ohne Schlüssel: nichts wird abgefragt', DbRealtime::enrichJourney($jdb) === $jdb);
DbRealtime::$forceConfigured = null;
Http::$fake = $saveFake;
Cache::clear();

echo $fails === 0 ? "\nAlle Tests bestanden.\n" : "\n$fails Test(s) fehlgeschlagen.\n";
exit($fails === 0 ? 0 : 1);
