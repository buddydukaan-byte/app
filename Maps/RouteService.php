<?php

require_once __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

final class RouteService
{
    public static function compute(array $request): array
    {
        $apiKey = trim((string)($_ENV['GOOGLE_MAPS_API_KEY'] ?? ''));
        if ($apiKey === '') {
            throw new RuntimeException('Google Routes API is not configured.');
        }

        $origin = self::location($request['origin'] ?? null, 'origin');
        $destination = self::location($request['destination'] ?? null, 'destination');
        $intermediates = $request['intermediates'] ?? [];
        if (!is_array($intermediates) || count($intermediates) > 10) {
            throw new InvalidArgumentException('The route has an invalid pickup-stop list.');
        }

        $body = [
            'origin' => $origin,
            'destination' => $destination,
            'travelMode' => 'DRIVE',
            'routingPreference' => 'TRAFFIC_AWARE',
            'departureTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 60),
            'computeAlternativeRoutes' => false,
            'languageCode' => 'en',
            'units' => 'METRIC',
        ];
        if ($intermediates !== []) {
            $body['intermediates'] = array_map(
                static fn(array $point): array => self::location($point, 'pickup stop'),
                $intermediates
            );
        }

        try {
            $client = new Client(['connect_timeout' => 3, 'timeout' => 12]);
            $response = $client->post(
                'https://routes.googleapis.com/directions/v2:computeRoutes',
                [
                    'headers' => [
                        'X-Goog-Api-Key' => $apiKey,
                        'X-Goog-FieldMask' => 'routes.duration,routes.staticDuration,routes.distanceMeters,routes.polyline.encodedPolyline',
                        'Content-Type' => 'application/json',
                    ],
                    'json' => $body,
                    'http_errors' => false,
                ]
            );
            $status = $response->getStatusCode();
            $payload = json_decode((string)$response->getBody(), true);
            if ($status < 200 || $status >= 300) {
                $providerStatus = is_array($payload)
                    ? (string)($payload['error']['status'] ?? 'unknown')
                    : 'unknown';
                error_log('Google Routes API failed with HTTP ' . $status . ' (' . $providerStatus . ').');
                throw new RuntimeException('Google route calculation is temporarily unavailable.');
            }
            if (!is_array($payload)) {
                throw new RuntimeException('Google Routes API returned an invalid response.');
            }
        } catch (GuzzleException $exception) {
            error_log('Google Routes API request failed: ' . get_class($exception));
            throw new RuntimeException('Google route calculation is temporarily unavailable.');
        }

        $route = $payload['routes'][0] ?? null;
        if (!is_array($route)) {
            throw new RuntimeException('Google Routes API did not return a route.');
        }

        return [
            'duration' => (string)($route['duration'] ?? ''),
            'staticDuration' => (string)($route['staticDuration'] ?? ''),
            'distanceMeters' => (float)($route['distanceMeters'] ?? 0),
            'polyline' => [
                'encodedPolyline' => (string)(
                    $route['polyline']['encodedPolyline'] ?? ''
                ),
            ],
        ];
    }

    private static function location($value, string $label): array
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException('A valid ' . $label . ' is required.');
        }
        $location = $value['location'] ?? null;
        $latLng = is_array($location) ? ($location['latLng'] ?? null) : null;
        if (!is_array($latLng)
            || !is_numeric($latLng['latitude'] ?? null)
            || !is_numeric($latLng['longitude'] ?? null)) {
            throw new InvalidArgumentException('A valid ' . $label . ' is required.');
        }

        $latitude = (float)$latLng['latitude'];
        $longitude = (float)$latLng['longitude'];
        if (!is_finite($latitude) || $latitude < -90 || $latitude > 90
            || !is_finite($longitude) || $longitude < -180 || $longitude > 180) {
            throw new InvalidArgumentException('A valid ' . $label . ' is required.');
        }

        return [
            'location' => [
                'latLng' => [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                ],
            ],
        ];
    }
}
