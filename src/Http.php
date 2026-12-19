<?php
declare(strict_types=1);

/** Fehler einer Datenquelle (Netz, Zeitüberschreitung, ungültige Antwort). */
class ProviderError extends RuntimeException
{
    /** Kurzer Grund fürs Admin-Panel: timeout, net, limit, http503, bad … */
    public function __construct(string $message, public readonly string $reason = 'bad')
    {
        parent::__construct($message);
    }
}

final class Http
{
    /** Für Tests: ersetzt echte Anfragen durch eine Funktion (url, method, body) => array|string. */
    public static ?Closure $fake = null;

    public static function getJson(string $url, array $query = [], array $headers = [], int $timeout = 12): array
    {
        if ($query) {
            $url .= (str_contains($url, '?') ? '&' : '?') . self::buildQuery($query);
        }
        return self::request('GET', $url, null, $headers, $timeout);
    }

    public static function postJson(string $url, string $body, array $headers = [], int $timeout = 12): array
    {
        return self::request('POST', $url, $body, $headers, $timeout);
    }

    /** Rohe Antwort (z. B. XML) ohne JSON-Auswertung. */
    public static function getRaw(string $url, array $headers = [], int $timeout = 12): string
    {
        if (self::$fake !== null) {
            $result = (self::$fake)($url, 'GET', null);
            return is_array($result) ? json_encode($result) : (string) $result;
        }
        return self::fetch('GET', $url, null, $headers, $timeout, false);
    }

    /** Wie http_build_query, aber Arrays werden als wiederholte Parameter gesendet und true/false als Text. */
    public static function buildQuery(array $query): string
    {
        $parts = [];
        foreach ($query as $k => $v) {
            if ($v === null) {
                continue;
            }
            foreach ((array) $v as $item) {
                if (is_bool($item)) {
                    $item = $item ? 'true' : 'false';
                }
                $parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $item);
            }
        }
        return implode('&', $parts);
    }

    private static function request(string $method, string $url, ?string $body, array $headers, int $timeout): array
    {
        if (self::$fake !== null) {
            $result = (self::$fake)($url, $method, $body);
            return is_array($result) ? $result : self::decode((string) $result, $url);
        }
        return self::decode(self::fetch($method, $url, $body, $headers, $timeout, true), $url);
    }

    private static function fetch(string $method, string $url, ?string $body, array $headers, int $timeout, bool $json): string
    {
        $ch = curl_init($url);
        $h = $json ? array_merge(['Accept: application/json'], $headers) : $headers;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => user_agent(),
            CURLOPT_HTTPHEADER => $h,
            CURLOPT_ENCODING => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        $errno = curl_errno($ch);
        if ($raw === false) {
            throw new ProviderError('Verbindung fehlgeschlagen: ' . $err, $errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'net');
        }
        if ($status === 429) {
            throw new ProviderError('Datenquelle meldet zu viele Anfragen (429)', 'limit');
        }
        if ($status >= 400) {
            throw new ProviderError('Datenquelle antwortet mit HTTP ' . $status, 'http' . $status);
        }
        return (string) $raw;
    }

    private static function decode(string $raw, string $url): array
    {
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ProviderError('Ungültige Antwort der Datenquelle');
        }
        if (!is_array($data)) {
            throw new ProviderError('Unerwartete Antwort der Datenquelle');
        }
        return $data;
    }
}
