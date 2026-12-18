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
                'searchCity' => 'Neubrandenburg',
                // Die Steignummern in den Daten gibt es vor Ort nicht (dort A–E): nur eigene Bussteige aus dem Admin-Panel zeigen
                'hideRawPlatforms' => true,
                // Beispiele für Orte, die sicher im Suchkreis liegen (Info-Fenster in der App)
                'places' => ['Burg Stargard', 'Altentreptow', 'Penzlin', 'Neverin', 'Trollenhagen'],
                'modes' => ['bus'],
                'color' => '#007F83', 'ink' => '#FFFFFF', 'dot' => '#5FD3D0',
                'text' => '#007478', 'textDark' => '#5FD3D0', 'soft' => '#DDF2F2', 'softDark' => '#12302F',
                'lat' => 53.5578, 'lon' => 13.2611, 'radiusKm' => 20,
                'providers' => ['transitous'],
            ],
            'bvg' => [
                'id' => 'bvg', 'name' => 'BVG', 'city' => 'Berlin', 'abbr' => 'B',
                'searchCity' => 'Berlin',
                // Beispiele für Orte, die sicher im Suchkreis liegen (Info-Fenster in der App)
                'places' => ['Potsdam', 'Teltow', 'Falkensee', 'Hennigsdorf', 'Oranienburg', 'Bernau', 'Erkner', 'Königs Wusterhausen', 'Ludwigsfelde', 'Flughafen BER'],
                'modes' => ['rail', 'suburban', 'subway', 'tram', 'bus', 'ferry'],
                'color' => '#F0D722', 'ink' => '#1B1F18', 'dot' => '#F0D722',
                'text' => '#7A6A00', 'textDark' => '#F0D722', 'soft' => '#FFF4C7', 'softDark' => '#3A3214',
                'lat' => 52.5200, 'lon' => 13.4050, 'radiusKm' => 35,
                'providers' => ['bvgrest', 'transitous'],
            ],
            // Verkehrsverbund Berlin-Brandenburg: ganz Brandenburg plus Berlin. Die BVG bleibt daneben für Berlin.
            'vbb' => [
                'id' => 'vbb', 'name' => 'VBB', 'city' => 'Berlin & Brandenburg', 'abbr' => 'VBB',
                'searchCity' => '', // kein Ortszusatz bei der Suche: die VBB-Auskunft kennt ohnehin nur ihr Gebiet
                'centerName' => 'Berlin',
                // Beispiele für Orte, die sicher im Suchkreis liegen (Info-Fenster in der App)
                'places' => ['Potsdam', 'Brandenburg an der Havel', 'Cottbus', 'Frankfurt (Oder)', 'Eberswalde', 'Oranienburg', 'Neuruppin', 'Luckenwalde', 'Fürstenwalde', 'Rathenow', 'Templin', 'Lübbenau', 'Schwedt', 'Prenzlau', 'Senftenberg', 'Guben', 'Wittenberge'],
                'modes' => ['rail', 'suburban', 'subway', 'tram', 'bus', 'ferry'],
                // Rot aus dem VBB-Logo (#E10101); Schrift im hellen Design etwas dunkler, damit sie gut lesbar bleibt
                'color' => '#E10101', 'ink' => '#FFFFFF', 'dot' => '#FF8A7E',
                'text' => '#C00000', 'textDark' => '#FF7A6E', 'soft' => '#FDE6E3', 'softDark' => '#3A1A18',
                'lat' => 52.45, 'lon' => 13.30, 'radiusKm' => 130,
                'providers' => ['vbbrest', 'transitous'],
            ],
            'hvv' => [
                'id' => 'hvv', 'name' => 'HVV', 'city' => 'Hamburg', 'abbr' => 'HH',
                'searchCity' => 'Hamburg',
                // Beispiele für Orte, die sicher im Suchkreis liegen (Info-Fenster in der App)
                'places' => ['Norderstedt', 'Pinneberg', 'Elmshorn', 'Ahrensburg', 'Bad Oldesloe', 'Geesthacht', 'Winsen', 'Lüneburg', 'Buchholz', 'Buxtehude', 'Stade', 'Kaltenkirchen'],
                'modes' => ['rail', 'suburban', 'subway', 'bus', 'ferry'],
                'color' => '#E8193C', 'ink' => '#FFFFFF', 'dot' => '#FF8A9A',
                'text' => '#C8102E', 'textDark' => '#FF8A9A', 'soft' => '#FBE4E2', 'softDark' => '#3A1C1F',
                'lat' => 53.5511, 'lon' => 9.9937, 'radiusKm' => 50,
                'providers' => $hvvChain,
            ],
            'vvw' => [
                'id' => 'vvw', 'name' => 'VVW', 'city' => 'Rostock & Umgebung', 'abbr' => 'VVW',
                'searchCity' => 'Rostock',
                // Beispiele für Orte, die sicher im Suchkreis liegen (Info-Fenster in der App)
                'places' => ['Warnemünde', 'Bad Doberan', 'Kühlungsborn', 'Graal-Müritz', 'Ribnitz-Damgarten', 'Tessin', 'Laage', 'Bützow', 'Güstrow', 'Teterow', 'Krakow am See', 'Gnoien', 'Neubukow', 'Wismar', 'Barth'],
                'modes' => ['rail', 'suburban', 'tram', 'bus', 'ferry'],
                // Blau aus dem VVW-Logo (#0089CF); Schrift im hellen Design etwas dunkler, damit sie gut lesbar bleibt
                'color' => '#0089CF', 'ink' => '#FFFFFF', 'dot' => '#8FCDF0',
                'text' => '#006BA6', 'textDark' => '#5CB8EA', 'soft' => '#E2F1FA', 'softDark' => '#14293A',
                'lat' => 54.0887, 'lon' => 12.1405, 'radiusKm' => 60,
                'providers' => ['transitous'],
            ],
            'vrs' => [
                'id' => 'vrs', 'name' => 'VRS', 'city' => 'Köln & Umgebung', 'abbr' => 'VRS',
                'searchCity' => 'Köln',
                // Beispiele für Orte, die sicher im Suchkreis liegen (Info-Fenster in der App)
                'places' => ['Leverkusen', 'Bergisch Gladbach', 'Odenthal', 'Burscheid', 'Leichlingen', 'Langenfeld', 'Solingen', 'Dormagen', 'Pulheim', 'Frechen', 'Hürth', 'Brühl', 'Wesseling', 'Rösrath', 'Troisdorf'],
                'modes' => ['rail', 'suburban', 'tram', 'bus'],
                // Grün aus dem VRS-Logo (#009261); Schrift im hellen Design etwas dunkler, damit sie gut lesbar bleibt
                'color' => '#009261', 'ink' => '#FFFFFF', 'dot' => '#7FD6B2',
                'text' => '#007A4D', 'textDark' => '#4CC795', 'soft' => '#E0F2EA', 'softDark' => '#16302A',
                'lat' => 50.98, 'lon' => 7.00, 'radiusKm' => 25, // Köln + Leverkusen, ohne Bonn
                'providers' => ['transitous'],
            ],
            // Kein eigener Betrieb: Suche und Verbindungen in ganz Deutschland, nur über Transitous
            'de' => [
                'id' => 'de', 'name' => 'Deutschlandweit', 'city' => 'Ganz Deutschland', 'abbr' => 'DE',
                'wide' => true,
                'modes' => ['rail', 'suburban', 'subway', 'tram', 'bus', 'ferry'],
                'color' => '#7BD0DA', 'ink' => '#0E2A2E', 'dot' => '#7BD0DA',
                'text' => '#1A6B76', 'textDark' => '#7BD0DA', 'soft' => '#E1F4F6', 'softDark' => '#173236',
                'lat' => 51.16, 'lon' => 10.45, 'radiusKm' => null,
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
            if (!empty($op['wide'])) {
                continue;
            }
            $pub = array_intersect_key($op, array_flip(['id', 'name', 'city', 'abbr', 'searchCity', 'centerName', 'places', 'radiusKm', 'color', 'ink', 'dot', 'text', 'textDark', 'soft', 'softDark', 'modes']));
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
