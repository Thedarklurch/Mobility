<?php
declare(strict_types=1);

/** Protokoll aller API-Anfragen. Grundlage für Statistiken und Rate-Limit. Enthält keine Fahrtziele. */
final class RequestLog
{
    public static function add(int $codeId, string $op, string $action, string $provider, string $status, int $ms, string $label): void
    {
        Db::run(
            'INSERT INTO requests (code_id, ts, op, action, provider, status, ms, label) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$codeId, time(), $op, $action, $provider, $status, $ms, mb_substr($label, 0, 120)]
        );
    }

    /** Räumt gelegentlich alte Einträge auf (ca. bei jeder 50. Anfrage). */
    public static function maybeCleanup(): void
    {
        if (random_int(1, 50) !== 1) {
            return;
        }
        $days = (int) cfg('log_retention_days', 90);
        Db::run('DELETE FROM requests WHERE ts < ?', [time() - $days * 86400]);
        Db::run('DELETE FROM login_attempts WHERE ts < ?', [time() - 86400]);
        Db::run('DELETE FROM sessions WHERE last_seen < ?', [time() - 86400 * (int) cfg('session_days', 180)]);
        // Geteilte Fahrten einen Tag nach Ablauf ganz löschen
        Db::run('DELETE FROM shares WHERE expires_at < ? OR (ended_at IS NOT NULL AND ended_at < ?)', [time() - 86400, time() - 86400]);
        // Benachrichtigungen: Fahrten 15 Minuten nach Ankunft, Geräte nach 60 Tagen ohne Nutzung
        Db::run('DELETE FROM push_trips WHERE arr < ?', [time() - 900]);
        foreach (Db::all('SELECT device_id FROM push_devices WHERE last_seen < ?', [time() - 86400 * 60]) as $r) {
            Db::run('DELETE FROM push_trips WHERE device_id = ?', [$r['device_id']]);
            Db::run('DELETE FROM push_devices WHERE device_id = ?', [$r['device_id']]);
        }
        Cache::purgeExpired();
    }
}
