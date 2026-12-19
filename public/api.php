<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function body(): array
{
    static $body = null;
    if ($body === null) {
        $raw = file_get_contents('php://input', false, null, 0, 65536) ?: '';
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $body = [];
        }
    }
    return $body;
}

function parse_time(mixed $value): ?int
{
    if (!is_string($value) || $value === '') {
        return null;
    }
    $ts = strtotime($value);
    if ($ts === false || $ts < time() - 86400 || $ts > time() + 86400 * 60) {
        throw new UserError('Ungültige Zeitangabe.');
    }
    return $ts;
}

$action = (string) ($_GET['a'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    load_dev_fake();
    if (!Db::isInstalled()) {
        respond(['error' => 'Die App ist noch nicht eingerichtet. Bitte install.php aufrufen.', 'install' => true], 503);
    }

    StopNames::ensureTable();

    // Schreibende Anfragen nur per POST mit eigenem Kopfzeilen-Feld (Schutz vor fremden Formularen)
    $isPost = $method === 'POST';
    if ($isPost && ($_SERVER['HTTP_X_MOBILITY'] ?? '') !== '1') {
        respond(['error' => 'Ungültige Anfrage.'], 400);
    }

    RequestLog::maybeCleanup();

    switch ($action) {
        case 'me':
            respond([
                'user' => Auth::current(),
                'app' => ['name' => cfg('app_name', 'Mobility'), 'version' => MOBILITY_VERSION, 'source' => (string) cfg('source_url', 'https://github.com/Thedarklurch/Mobility')],
                'operators' => Operators::publicList(),
                'wide' => ['id' => 'de', 'modes' => Operators::get('de')['modes']],
                'names' => Auth::current() ? (StopNames::map() ?: new stdClass()) : new stdClass(),
                'map' => [
                    'tiles' => (string) cfg('map_tiles', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
                    'attribution' => (string) cfg('map_attribution', '© OpenStreetMap-Mitwirkende'),
                ],
            ]);

        case 'login':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            $user = Auth::login(clean_text(body()['code'] ?? '', 80));
            respond(['user' => $user]);

        case 'logout':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            Auth::logout();
            respond(['ok' => true]);

        case 'stops':
            $user = Auth::requireUser();
            respond(Transit::searchStops($user, (string) ($_GET['op'] ?? ''), (string) ($_GET['q'] ?? '')));

        case 'departures':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            $user = Auth::requireUser();
            $b = body();
            respond(Transit::departures($user, (string) ($b['op'] ?? ''), $b['stop'] ?? [], parse_time($b['time'] ?? null)));

        case 'journeys':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            $user = Auth::requireUser();
            $b = body();
            respond(Transit::enrichMatching(Transit::journeys(
                $user,
                (string) ($b['op'] ?? ''),
                $b['from'] ?? [],
                $b['to'] ?? [],
                parse_time($b['time'] ?? null),
                (bool) ($b['arriveBy'] ?? false),
                is_array($b['opts'] ?? null) ? $b['opts'] : []
            ), $b['enrich'] ?? null));

        case 'push.key':
            Auth::requireUser();
            respond(['key' => WebPush::publicKey()]);

        case 'push.register':
        case 'push.prefs':
        case 'push.unregister':
        case 'push.sync':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            $user = Auth::requireUser();
            $b = body();
            respond(match ($action) {
                'push.register' => Push::register($user, $b['device'] ?? '', $b['sub'] ?? null, $b['prefs'] ?? null, $b['platform'] ?? null),
                'push.prefs' => Push::setPrefs($user, $b['device'] ?? '', $b['prefs'] ?? null),
                'push.unregister' => Push::unregister($user, $b['device'] ?? ''),
                'push.sync' => Push::sync($user, $b['device'] ?? '', $b['trips'] ?? []),
            });

        case 'share.get':
            // öffentlich: wer den Link hat, darf die Fahrt sehen
            header('X-Robots-Tag: noindex, nofollow');
            respond(Share::view($_GET['id'] ?? ''));

        case 'share.create':
        case 'share.replace':
        case 'share.end':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            $user = Auth::requireUser();
            $b = body();
            respond(match ($action) {
                'share.create' => Share::create($user, $b['trip'] ?? null),
                'share.replace' => Share::replace($user, $b['id'] ?? '', $b['token'] ?? '', $b['trip'] ?? null),
                'share.end' => Share::end($user, $b['id'] ?? '', $b['token'] ?? ''),
            });

        case 'push.mute':
            // aus der Benachrichtigung heraus („Bin nicht im Zug“): die geheime Gerätekennung reicht als Nachweis
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            $b = body();
            respond(Push::mute($b['device'] ?? '', $b['key'] ?? ''));

        case 'admin.dbtest':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            Auth::requireAdmin();
            respond(DbRealtime::check());

        case 'admin.stats':
            Auth::requireAdmin();
            respond(Stats::overview((int) ($_GET['days'] ?? 7)));

        case 'admin.code.create':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            Auth::requireAdmin();
            $name = clean_text(body()['name'] ?? '', 60);
            if ($name === '') {
                throw new UserError('Bitte einen Namen für den Code angeben.');
            }
            $created = Auth::createCode($name, (bool) (body()['isAdmin'] ?? false));
            respond(['id' => $created['id'], 'code' => $created['code'], 'name' => $name]);

        case 'admin.code.update':
        case 'admin.code.delete':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            $me = Auth::requireAdmin();
            $id = (int) (body()['id'] ?? 0);
            $code = Db::one('SELECT id, is_admin, active FROM codes WHERE id = ?', [$id]);
            if ($code === null) {
                throw new UserError('Code nicht gefunden.', 404);
            }
            $deactivating = $action === 'admin.code.delete' || (array_key_exists('active', body()) && !body()['active']);
            if ($deactivating && $code['is_admin']) {
                $otherAdmins = (int) Db::value('SELECT COUNT(*) FROM codes WHERE is_admin = 1 AND active = 1 AND id <> ?', [$id]);
                if ($otherAdmins === 0) {
                    throw new UserError('Das ist der letzte aktive Admin-Code. Leg zuerst einen weiteren an.');
                }
            }
            if ($action === 'admin.code.delete') {
                Db::run('DELETE FROM sessions WHERE code_id = ?', [$id]);
                Db::run('DELETE FROM codes WHERE id = ?', [$id]);
                Db::run('DELETE FROM push_trips WHERE device_id IN (SELECT device_id FROM push_devices WHERE code_id = ?)', [$id]);
                Db::run('DELETE FROM push_devices WHERE code_id = ?', [$id]);
                Db::run('DELETE FROM shares WHERE code_id = ?', [$id]);
                respond(['ok' => true, 'loggedOut' => $id === $me['id']]);
            }
            if (array_key_exists('active', body())) {
                $active = (bool) body()['active'];
                Db::run('UPDATE codes SET active = ? WHERE id = ?', [$active ? 1 : 0, $id]);
                if (!$active) {
                    Db::run('DELETE FROM sessions WHERE code_id = ?', [$id]);
                }
            }
            if (isset(body()['name'])) {
                $name = clean_text(body()['name'], 60);
                if ($name !== '') {
                    Db::run('UPDATE codes SET name = ? WHERE id = ?', [$name, $id]);
                }
            }
            respond(['ok' => true]);

        case 'admin.names.list':
            Auth::requireAdmin();
            respond(['names' => StopNames::all()]);

        case 'admin.names.save':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            Auth::requireAdmin();
            $b = body();
            StopNames::save(
                (string) ($b['op'] ?? ''),
                (string) ($b['original'] ?? ''),
                (string) ($b['display'] ?? ''),
                isset($b['stopId']) ? clean_text($b['stopId'], 160) : null,
                is_numeric($b['lat'] ?? null) ? (float) $b['lat'] : null,
                is_numeric($b['lon'] ?? null) ? (float) $b['lon'] : null
            );
            respond(['ok' => true]);

        case 'admin.names.delete':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            Auth::requireAdmin();
            StopNames::delete((int) (body()['id'] ?? 0));
            respond(['ok' => true]);

        case 'admin.platforms.list':
            Auth::requireAdmin();
            respond(['platforms' => Platforms::all()]);

        case 'admin.platforms.save':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            Auth::requireAdmin();
            $b = body();
            respond(['count' => Platforms::save((string) ($b['op'] ?? ''), (string) ($b['stop'] ?? ''), (string) ($b['text'] ?? ''))]);

        case 'admin.platforms.delete':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            Auth::requireAdmin();
            $b = body();
            Platforms::delete((string) ($b['op'] ?? ''), (string) ($b['stop'] ?? ''));
            respond(['ok' => true]);

        case 'admin.logo.upload':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            Auth::requireAdmin();
            $url = Operators::saveLogo((string) ($_POST['op'] ?? ''), $_FILES['logo'] ?? []);
            respond(['ok' => true, 'logo' => $url]);

        case 'admin.logo.delete':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            Auth::requireAdmin();
            Operators::deleteLogo((string) (body()['op'] ?? ''));
            respond(['ok' => true]);

        case 'admin.cache.clear':
            if (!$isPost) {
                respond(['error' => 'Nur POST.'], 405);
            }
            Auth::requireAdmin();
            respond(['ok' => true, 'removed' => Cache::clear()]);

        default:
            respond(['error' => 'Unbekannte Aktion.'], 404);
    }
} catch (UserError $e) {
    respond(['error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    error_log('Mobility: ' . $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    respond(['error' => 'Interner Fehler. Details stehen im Fehlerprotokoll des Servers.'], 500);
}
