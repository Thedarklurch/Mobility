<?php
declare(strict_types=1);

const MOBILITY_VERSION = '1.8';
const MOBILITY_ROOT = __DIR__ . '/..';

date_default_timezone_set('Europe/Berlin');
mb_internal_encoding('UTF-8');

require __DIR__ . '/Db.php';
require __DIR__ . '/Http.php';
require __DIR__ . '/Cache.php';
require __DIR__ . '/Auth.php';
require __DIR__ . '/RequestLog.php';
require __DIR__ . '/Operators.php';
require __DIR__ . '/Providers/Provider.php';
require __DIR__ . '/Providers/Transitous.php';
require __DIR__ . '/Providers/BvgRest.php';
require __DIR__ . '/Providers/Geofox.php';
require __DIR__ . '/StopNames.php';
require __DIR__ . '/Platforms.php';
require __DIR__ . '/WebPush.php';
require __DIR__ . '/Push.php';
require __DIR__ . '/PushCron.php';
require __DIR__ . '/Share.php';
require __DIR__ . '/DbRealtime.php';
require __DIR__ . '/Transit.php';
require __DIR__ . '/Stats.php';

/** Fehler, deren Meldung dem Nutzer gezeigt werden darf. */
class UserError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}

function config_path(): string
{
    return MOBILITY_ROOT . '/config/config.php';
}

function cfg(?string $key = null, mixed $default = null): mixed
{
    static $config = null;
    if ($config === null) {
        if (!is_file(config_path())) {
            throw new UserError('config.php fehlt. Bitte config.example.php kopieren und ausfüllen.', 500);
        }
        $config = require config_path();
    }
    if ($key === null) {
        return $config;
    }
    $value = $config;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

/** Nur für die lokale Vorschau ohne Internet (config: 'dev_fake' => true). */
function load_dev_fake(): void
{
    if (cfg('dev_fake', false) === true && is_file(MOBILITY_ROOT . '/tests/devfake.php')) {
        require_once MOBILITY_ROOT . '/tests/devfake.php';
    }
}

function user_agent(): string
{
    $url = (string) cfg('base_url', '');
    $mail = (string) cfg('contact_email', '');
    $src = (string) cfg('source_url', 'https://github.com/Thedarklurch/Mobility');
    return sprintf('%s/%s (%s; %s; %s)', cfg('app_name', 'Mobility'), MOBILITY_VERSION, $url, $src, $mail);
}

/** Kürzt und säubert Text aus Nutzereingaben. */
function clean_text(mixed $value, int $max = 120): string
{
    $s = is_string($value) ? $value : '';
    $s = preg_replace('/[\x00-\x1F\x7F]/u', '', $s) ?? '';
    return mb_substr(trim($s), 0, $max);
}
