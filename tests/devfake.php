<?php
// Nur für lokale Vorschau: Antworten der Datenquellen aus tests/fixtures, Zeiten auf "jetzt" verschoben.
Http::$fake = function (string $url) {
    $path = parse_url($url, PHP_URL_PATH);
    $map = [
        '/locations' => 'bvg-locations', '/journeys' => 'bvg-journeys',
        '/api/v1/geocode' => 'tr-geocode', '/api/v6/stoptimes' => 'tr-stoptimes', '/api/v6/plan' => 'tr-plan',
    ];
    $name = $map[$path] ?? (str_ends_with($path, '/departures') ? 'bvg-departures' : null);
    if ($name === null) {
        throw new ProviderError('nicht nachgebaut');
    }
    $raw = file_get_contents(__DIR__ . "/fixtures/$name.json");
    $shift = time() - strtotime('2026-12-16T15:44:00+01:00');
    $raw = preg_replace_callback('/\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d/', fn ($m) => date('c', strtotime($m[0]) + $shift), $raw);
    usleep(250000);
    return $raw;
};
