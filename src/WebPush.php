<?php
declare(strict_types=1);

/**
 * Web-Push ohne Zusatzbibliotheken (nur OpenSSL):
 *   - VAPID-Schlüssel (RFC 8292) werden einmal erzeugt und in der Datenbank gespeichert
 *   - Inhalte werden nach RFC 8291 (aes128gcm) für das jeweilige Gerät verschlüsselt
 *   - Versand per HTTPS an den Push-Dienst des Browsers (Google, Mozilla, Apple, Microsoft)
 */
final class WebPush
{
    /** Für Tests: ersetzt den Versand, (endpoint, headers, body) => HTTP-Status. */
    public static ?Closure $fake = null;

    /** Nur diese Push-Dienste werden angesprochen, damit niemand den Server an beliebige Adressen schicken kann. */
    private const HOSTS = [
        '/^fcm\.googleapis\.com$/',
        '/^([a-z0-9-]+\.)*push\.services\.mozilla\.com$/',
        '/^web\.push\.apple\.com$/',
        '/^([a-z0-9-]+\.)*notify\.windows\.com$/',
    ];

    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function unb64u(string $s): string
    {
        $raw = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        if ($raw === false) {
            throw new UserError('Ungültiger Schlüssel.');
        }
        return $raw;
    }

    public static function allowedEndpoint(string $endpoint): bool
    {
        $p = parse_url($endpoint);
        if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['port']) || isset($p['user'])) {
            return false;
        }
        foreach (self::HOSTS as $re) {
            if (preg_match($re, strtolower($p['host']))) {
                return true;
            }
        }
        return false;
    }

    /** Öffentlicher VAPID-Schlüssel (65 Byte, base64url) für den Browser. Erzeugt das Schlüsselpaar beim ersten Aufruf. */
    public static function publicKey(): string
    {
        self::keys();
        return (string) Db::setting('vapid_public');
    }

    /** @return array{0: OpenSSLAsymmetricKey, 1: string} privater Schlüssel, öffentlicher Schlüssel roh */
    private static function keys(): array
    {
        $pem = Db::setting('vapid_private');
        if (!$pem) {
            $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
            if ($key === false || !openssl_pkey_export($key, $pem)) {
                throw new RuntimeException('Konnte keinen Schlüssel für Benachrichtigungen erzeugen.');
            }
            Db::setSetting('vapid_private', $pem);
            Db::setSetting('vapid_public', self::b64u(self::rawPublic($key)));
        }
        $key = openssl_pkey_get_private($pem);
        if ($key === false) {
            throw new RuntimeException('Schlüssel für Benachrichtigungen ist beschädigt.');
        }
        return [$key, self::rawPublic($key)];
    }

    private static function rawPublic(OpenSSLAsymmetricKey $key): string
    {
        $d = openssl_pkey_get_details($key);
        $x = str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
        return "\x04" . $x . $y;
    }

    private static function publicFromRaw(string $raw): OpenSSLAsymmetricKey
    {
        if (strlen($raw) !== 65 || $raw[0] !== "\x04") {
            throw new UserError('Ungültiger Geräteschlüssel.');
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(self::SPKI_PREFIX) . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new UserError('Ungültiger Geräteschlüssel.');
        }
        return $key;
    }

    /** Verschlüsselt den Inhalt für ein Gerät (RFC 8291, Inhaltskodierung aes128gcm). */
    public static function encrypt(string $payload, string $p256dh, string $auth): string
    {
        $uaPublic = self::unb64u($p256dh);
        $authSecret = self::unb64u($auth);
        if (strlen($authSecret) !== 16) {
            throw new UserError('Ungültiger Geräteschlüssel.');
        }
        $local = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $asPublic = self::rawPublic($local);
        $shared = openssl_pkey_derive(self::publicFromRaw($uaPublic), $local, 32);
        if ($shared === false) {
            throw new RuntimeException('Schlüsseltausch fehlgeschlagen.');
        }
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $asPublic, $authSecret);
        $salt = random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $tag = '';
        $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) {
            throw new RuntimeException('Verschlüsselung fehlgeschlagen.');
        }
        return $salt . pack('N', 4096) . chr(65) . $asPublic . $cipher . $tag;
    }

    /** VAPID-Kopfzeile: signiertes Token (ES256) für den Push-Dienst. */
    public static function vapidHeader(string $endpoint, int $now): string
    {
        [$priv, $pub] = self::keys();
        $p = parse_url($endpoint);
        $claims = ['aud' => $p['scheme'] . '://' . $p['host'], 'exp' => $now + 12 * 3600, 'sub' => 'mailto:' . (string) cfg('contact_email', 'admin@localhost')];
        $data = self::b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . self::b64u(json_encode($claims, JSON_UNESCAPED_SLASHES));
        if (!openssl_sign($data, $der, $priv, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Signatur fehlgeschlagen.');
        }
        return 'vapid t=' . $data . '.' . self::b64u(self::derToRaw($der)) . ', k=' . self::b64u($pub);
    }

    /** ECDSA-Signatur von DER (ASN.1) in 64 Byte r||s umwandeln, wie JWT sie verlangt. */
    private static function derToRaw(string $der): string
    {
        $pos = 2;
        if (ord($der[1]) & 0x80) {
            $pos += ord($der[1]) & 0x7f;
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$pos + 1]);
            $int = substr($der, $pos + 2, $len);
            $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }
        return $out;
    }

    /**
     * Schickt eine Nachricht an ein Gerät.
     * @return int HTTP-Status des Push-Dienstes (201 = angenommen, 404/410 = Gerät nicht mehr angemeldet)
     */
    public static function send(array $sub, array $message, int $ttl = 3600, string $urgency = 'normal'): int
    {
        if (!self::allowedEndpoint($sub['endpoint'] ?? '')) {
            return 410;
        }
        $body = self::encrypt(json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $sub['p256dh'], $sub['auth']);
        $headers = [
            'Authorization: ' . self::vapidHeader($sub['endpoint'], time()),
            'Content-Encoding: aes128gcm',
            'Content-Type: application/octet-stream',
            'TTL: ' . $ttl,
            'Urgency: ' . $urgency,
        ];
        if (self::$fake !== null) {
            return (int) (self::$fake)($sub['endpoint'], $headers, $body, $message);
        }
        $ch = curl_init($sub['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => user_agent(),
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return $status ?: 0;
    }
}
