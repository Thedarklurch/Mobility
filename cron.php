<?php
declare(strict_types=1);

/*
 * Mobility – Cronjob für Benachrichtigungen. Liegt bewusst NICHT im Ordner public,
 * damit ihn niemand über den Browser aufrufen kann.
 *
 * Einrichtung bei Netcup (Plesk → Geplante Aufgaben / WCP → Cronjobs):
 *   Art: PHP-Skript ausführen, Pfad: <Webspace>/mobility/cron.php, PHP 8.5
 *   Ausführen: jede Minute (Cron-Stil: * * * * *)
 *
 * Gibt es keine gemerkten Fahrten mit Benachrichtigungen, ist er nach wenigen Millisekunden fertig.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Nur als Cronjob.');
}

require __DIR__ . '/src/bootstrap.php';

set_time_limit(50);

// Nie zwei Läufe gleichzeitig
$lock = fopen(sys_get_temp_dir() . '/mobility-cron-' . substr(hash('sha256', __DIR__), 0, 8) . '.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

try {
    if (!Db::isInstalled()) {
        exit(0);
    }
    StopNames::ensureTable();
    $sum = PushCron::run();
    if (in_array('-v', $argv ?? [], true)) {
        echo json_encode($sum), "\n";
    }
} catch (Throwable $e) {
    error_log('Mobility-Cron: ' . $e->getMessage());
    exit(1);
} finally {
    flock($lock, LOCK_UN);
}
