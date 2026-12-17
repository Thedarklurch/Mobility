<?php
declare(strict_types=1);

/** Die Verkehrsbetriebe der App und welche Datenquellen sie nacheinander versuchen. */
final class Operators
{
    public static function all(): array
    {
        $hvvChain = Geofox::isConfigured() ? ['geofox', 'transitous'] : ['transitous'];
        return [
            'neusw' => [
                'id' => 'neusw', 'name' => 'neu.sw', 'city' => 'Neubrandenburg', 'abbr' => 'NB',
                'modes' => ['bus'],
                'color' => '#007F83', 'ink' => '#FFFFFF', 'dot' => '#5FD3D0',
                'text' => '#007478', 'textDark' => '#5FD3D0', 'soft' => '#DDF2F2', 'softDark' => '#12302F',
                'lat' => 53.5578, 'lon' => 13.2611, 'radiusKm' => 20,
                'providers' => ['transitous'],
            ],
            'bvg' => [
                'id' => 'bvg', 'name' => 'BVG', 'city' => 'Berlin', 'abbr' => 'B',
                'modes' => ['rail', 'suburban', 'subway', 'tram', 'bus', 'ferry'],
                'color' => '#F0D722', 'ink' => '#1B1F18', 'dot' => '#F0D722',
                'text' => '#7A6A00', 'textDark' => '#F0D722', 'soft' => '#FFF4C7', 'softDark' => '#3A3214',
                'lat' => 52.5200, 'lon' => 13.4050, 'radiusKm' => 35,
                'providers' => ['bvgrest', 'transitous'],
            ],
            'hvv' => [
                'id' => 'hvv', 'name' => 'HVV', 'city' => 'Hamburg', 'abbr' => 'HH',
                'modes' => ['rail', 'suburban', 'subway', 'bus', 'ferry'],
                'color' => '#E8193C', 'ink' => '#FFFFFF', 'dot' => '#FF8A9A',
                'text' => '#C8102E', 'textDark' => '#FF8A9A', 'soft' => '#FBE4E2', 'softDark' => '#3A1C1F',
                'lat' => 53.5511, 'lon' => 9.9937, 'radiusKm' => 50,
                'providers' => $hvvChain,
            ],
            'rsag' => [
                'id' => 'rsag', 'name' => 'RSAG', 'city' => 'Rostock', 'abbr' => 'HRO',
                'modes' => ['rail', 'suburban', 'tram', 'bus', 'ferry'],
                'color' => '#015092', 'ink' => '#FFFFFF', 'dot' => '#8CC4F2',
                'text' => '#015092', 'textDark' => '#8CC4F2', 'soft' => '#E3ECF8', 'softDark' => '#1C2A3A',
                'lat' => 54.0887, 'lon' => 12.1405, 'radiusKm' => 25,
                'providers' => ['transitous'],
            ],
            'kvb' => [
                'id' => 'kvb', 'name' => 'KVB', 'city' => 'Köln', 'abbr' => 'K',
                'modes' => ['rail', 'suburban', 'tram', 'bus'],
                'color' => '#E2001A', 'ink' => '#FFFFFF', 'dot' => '#FF9090',
                'text' => '#C40018', 'textDark' => '#FF9090', 'soft' => '#FCE3E5', 'softDark' => '#3A1A1C',
                'lat' => 50.9375, 'lon' => 6.9603, 'radiusKm' => 25,
                'providers' => ['transitous'],
            ],
        ];
    }

    public static function get(string $id): array
    {
        $all = self::all();
        if (!isset($all[$id])) {
            throw new UserError('Unbekannter Verkehrsbetrieb.');
        }
        return $all[$id];
    }

    /** Daten für die App, ohne interne Felder. */
    public static function publicList(): array
    {
        $out = [];
        foreach (self::all() as $op) {
            $pub = array_intersect_key($op, array_flip(['id', 'name', 'city', 'abbr', 'color', 'ink', 'dot', 'text', 'textDark', 'soft', 'softDark', 'modes']));
            $pub['logo'] = self::logoUrl($op['id']);
            $out[] = $pub;
        }
        return $out;
    }

    public const LOGO_DIR = MOBILITY_ROOT . '/public/logos';

    /** Pfad des hochgeladenen Logos (relativ zur App) mit Versionsangabe, oder null. */
    public static function logoUrl(string $id): ?string
    {
        foreach (['png', 'webp', 'jpg'] as $ext) {
            $file = self::LOGO_DIR . "/$id.$ext";
            if (is_file($file)) {
                return "logos/$id.$ext?v=" . filemtime($file);
            }
        }
        return null;
    }

    /** Speichert ein hochgeladenes Logo nach Prüfung (nur echte PNG/WebP/JPEG-Bilder, max. 500 KB). */
    public static function saveLogo(string $id, array $file): string
    {
        self::get($id);
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            throw new UserError('Upload fehlgeschlagen.');
        }
        if ($file['size'] > 500 * 1024) {
            throw new UserError('Das Bild ist zu groß (höchstens 500 KB).');
        }
        $info = @getimagesize($file['tmp_name']);
        $ext = match ($info[2] ?? null) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            IMAGETYPE_JPEG => 'jpg',
            default => throw new UserError('Bitte ein PNG-, WebP- oder JPEG-Bild hochladen.'),
        };
        if (!is_dir(self::LOGO_DIR) && !mkdir(self::LOGO_DIR, 0755, true)) {
            throw new UserError('Logo-Ordner konnte nicht angelegt werden.', 500);
        }
        self::deleteLogo($id);
        if (!move_uploaded_file($file['tmp_name'], self::LOGO_DIR . "/$id.$ext")) {
            throw new UserError('Logo konnte nicht gespeichert werden.', 500);
        }
        return (string) self::logoUrl($id);
    }

    public static function deleteLogo(string $id): void
    {
        self::get($id);
        foreach (['png', 'webp', 'jpg'] as $ext) {
            @unlink(self::LOGO_DIR . "/$id.$ext");
        }
    }
}
