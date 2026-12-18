<?php
declare(strict_types=1);

/**
 * Einmalige Einrichtung: prüft den Server, legt die Tabellen an und den ersten Admin-Code.
 * Sobald die App eingerichtet ist, tut diese Seite nichts mehr.
 */

header('Content-Type: text/html; charset=utf-8');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');

/** Übersetzt typische Datenbankfehler in einen verständlichen Hinweis (ohne Passwort). */
function db_error_hint(Throwable $e): string
{
    $msg = $e->getMessage();
    $code = preg_match('/\[(\d{4})\]/', $msg, $m) ? (int) $m[1] : 0;
    $hint = match ($code) {
        1045 => 'Zugriff verweigert: Benutzername oder Passwort stimmen nicht, ODER der Benutzer darf sich von diesem Server aus nicht anmelden (Zugriffssteuerung „Nur lokale Verbindungen“).',
        1130 => 'Der Datenbankserver lässt Verbindungen von diesem Webserver nicht zu. Zugriffssteuerung des Datenbankbenutzers ändern.',
        1044 => 'Der Benutzer hat keine Rechte für diese Datenbank. Prüfen, ob Benutzer und Datenbank zusammengehören.',
        1049 => 'Diese Datenbank gibt es nicht. Datenbanknamen (mit Vorsilbe) prüfen.',
        2002, 2003 => 'Der Datenbankserver ist unter dieser Adresse nicht erreichbar. IP-Adresse bei "host" prüfen (ohne :3306).',
        2005 => 'Unbekannter Servername bei "host". IP-Adresse prüfen.',
        default => 'Bitte Zugangsdaten in config.php prüfen.',
    };
    // Technische Meldung ohne Passwort; nützlich bei der Fehlersuche
    $tech = preg_replace("/using password: (YES|NO)/", '', $msg);
    return $hint . ' — Technisch: ' . mb_substr((string) $tech, 0, 220);
}

$checks = [];
$errors = [];
$done = false;
$installed = false;

$checks[] = ['PHP 8.2 oder neuer', version_compare(PHP_VERSION, '8.2.0', '>='), 'Gefunden: ' . PHP_VERSION];
$checks[] = ['Erweiterung curl', extension_loaded('curl'), ''];
$checks[] = ['Erweiterung pdo_mysql', extension_loaded('pdo_mysql') || extension_loaded('pdo_sqlite'), ''];
$checks[] = ['Erweiterung mbstring', extension_loaded('mbstring'), ''];
$configOk = is_file(__DIR__ . '/../config/config.php');
$checks[] = ['config/config.php vorhanden', $configOk, $configOk ? '' : 'config.example.php kopieren, umbenennen und ausfüllen'];

$dbOk = false;
if (!in_array(false, array_column($checks, 1), true)) {
    try {
        require __DIR__ . '/../src/bootstrap.php';
        Db::pdo();
        $dbOk = true;
        $installed = Db::isInstalled();
    } catch (Throwable $e) {
        $checks[] = ['Datenbank-Verbindung', false, db_error_hint($e)];
    }
    if ($dbOk) {
        $checks[] = ['Datenbank-Verbindung', true, ''];
        $base = (string) cfg('base_url', '');
        $checks[] = ['base_url eingetragen', $base !== '' && !str_contains($base, 'example'), $base];
        $mail = (string) cfg('contact_email', '');
        $checks[] = ['Kontakt-E-Mail eingetragen', filter_var($mail, FILTER_VALIDATE_EMAIL) !== false && !str_contains($mail, 'example'), $mail];
    }
}
$ready = !in_array(false, array_column($checks, 1), true);

session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);
$_SESSION['install_csrf'] ??= bin2hex(random_bytes(16));

if ($ready && !$installed && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $name = trim((string) ($_POST['name'] ?? ''));
    $code = (string) ($_POST['code'] ?? '');
    $code2 = (string) ($_POST['code2'] ?? '');
    if (!hash_equals($_SESSION['install_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $errors[] = 'Formular abgelaufen. Bitte Seite neu laden.';
    }
    if ($name === '') {
        $errors[] = 'Bitte deinen Namen angeben, z. B. deinen Vornamen oder Nicknamen.';
    }
    if (strlen(Auth::normalize($code)) < 12) {
        $errors[] = 'Der Admin-Code braucht mindestens 12 Buchstaben oder Ziffern.';
    }
    if (Auth::normalize($code) !== Auth::normalize($code2)) {
        $errors[] = 'Die beiden Eingaben stimmen nicht überein.';
    }
    if (!$errors) {
        Db::createSchema();
        Db::setSetting('salt', bin2hex(random_bytes(16)));
        Auth::createCode($name, true, $code);
        Db::setSetting('installed_at', (string) time());
        $done = true;
        $installed = true;
    }
}

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Mobility einrichten</title>
<style>
body{margin:0;background:#F3F4F0;color:#1B1F18;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
main{max-width:560px;margin:0 auto;padding:32px 20px}
h1{font-size:28px;margin:0 0 4px}
.card{background:#fff;border-radius:20px;padding:20px;margin:20px 0}
ul{list-style:none;padding:0;margin:0}
li{display:flex;gap:10px;padding:6px 0;border-bottom:1px solid #ECEEE9}
li:last-child{border:0}
.ok{color:#1E5E25;font-weight:700}.bad{color:#B3261E;font-weight:700}
small{color:#5D6658;display:block}
label{display:block;font-weight:600;margin:14px 0 6px}
input{width:100%;box-sizing:border-box;height:48px;border:1px solid #C9D1C2;border-radius:12px;padding:0 14px;font-size:16px}
button,.btn{display:inline-block;margin-top:18px;height:50px;padding:0 24px;border:0;border-radius:999px;background:#7BD0DA;color:#0E2A2E;font-size:16px;font-weight:700;text-decoration:none;line-height:50px}
.err{background:#FBE4E2;color:#8C1D18;border-radius:12px;padding:10px 14px;margin:8px 0}
</style>
</head>
<body>
<main>
<h1>Mobility einrichten</h1>
<p>Diese Seite prüft den Server und legt deinen ersten Admin-Code an.</p>

<?php if ($installed): ?>
  <div class="card">
    <?php if ($done): ?>
      <h2>Fertig eingerichtet</h2>
      <p>Die Tabellen sind angelegt und dein Admin-Code ist gespeichert. Diese Seite ist ab jetzt gesperrt.</p>
      <p>Melde dich in der App mit deinem Admin-Code an. Weitere Codes für Freunde legst du im Admin-Bereich an.</p>
    <?php else: ?>
      <h2>Bereits eingerichtet</h2>
      <p>Die App ist schon eingerichtet. Diese Seite ändert nichts mehr.</p>
    <?php endif; ?>
    <a class="btn" href="./">Zur App</a>
  </div>
<?php else: ?>
  <div class="card">
    <h2 style="margin-top:0">Server-Prüfung</h2>
    <ul>
      <?php foreach ($checks as [$label, $ok, $hint]): ?>
        <li><span class="<?= $ok ? 'ok' : 'bad' ?>"><?= $ok ? '✓' : '✗' ?></span>
          <span><?= e($label) ?><?php if ($hint !== ''): ?><small><?= e($hint) ?></small><?php endif; ?></span></li>
      <?php endforeach; ?>
    </ul>
  </div>

  <?php if ($ready): ?>
  <form class="card" method="post" autocomplete="off">
    <h2 style="margin-top:0">Admin-Code festlegen</h2>
    <p>Mit diesem Code meldest du dich an und kommst ins Admin-Panel. Mindestens 12 Buchstaben oder Ziffern; Groß- und Kleinschreibung, Leer- und Sonderzeichen werden ignoriert. Notier ihn dir gut, er wird nur verschlüsselt gespeichert.</p>
    <?php foreach ($errors as $err): ?><div class="err"><?= e($err) ?></div><?php endforeach; ?>
    <input type="hidden" name="csrf" value="<?= e($_SESSION['install_csrf']) ?>">
    <label for="name">Dein Name</label>
    <input id="name" name="name" maxlength="60" placeholder="z. B. Vorname oder Nickname" value="<?= e((string) ($_POST['name'] ?? '')) ?>" required>
    <label for="code">Admin-Code</label>
    <input id="code" name="code" type="password" minlength="12" required>
    <label for="code2">Admin-Code wiederholen</label>
    <input id="code2" name="code2" type="password" minlength="12" required>
    <button type="submit">Einrichten</button>
  </form>
  <?php else: ?>
  <div class="card"><p>Bitte behebe die rot markierten Punkte und lade die Seite neu.</p></div>
  <?php endif; ?>
<?php endif; ?>
</main>
</body>
</html>
