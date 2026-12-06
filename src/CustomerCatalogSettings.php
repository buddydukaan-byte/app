<?php

final class CustomerCatalogSettings
{
    public const MIN_STORE_RADIUS_KM = 0.1;
    public const MAX_STORE_RADIUS_KM = 100.0;

    public static function getStoreRadiusKm(PDO $pdo): float
    {
        $statement = $pdo->prepare(
            'SELECT setting_value
             FROM customer_catalog_settings
             WHERE setting_key = ?'
        );
        $statement->execute(['store_radius_km']);
        $value = $statement->fetchColumn();
        if ($value === false) {
            throw new RuntimeException('The customer store radius setting is not installed.');
        }

        $radius = (float)$value;
        if (!is_finite($radius)
            || $radius < self::MIN_STORE_RADIUS_KM
            || $radius > self::MAX_STORE_RADIUS_KM) {
            throw new RuntimeException('The customer store radius setting is invalid.');
        }

        return $radius;
    }

    public static function saveStoreRadiusKm(PDO $pdo, $value): float
    {
        $radius = self::validateRadius($value);
        $statement = $pdo->prepare(
            "INSERT INTO customer_catalog_settings (setting_key, setting_value)
             VALUES ('store_radius_km', ?)
             ON CONFLICT (setting_key) DO UPDATE
             SET setting_value = EXCLUDED.setting_value, updated_at = NOW()"
        );
        $statement->execute([$radius]);

        return $radius;
    }

    public static function getCitySettings(PDO $pdo): array
    {
        return $pdo->query(
            'SELECT id, city_name, state_name, country_name, latitude, longitude, store_radius_km
             FROM customer_catalog_city_settings
             ORDER BY LOWER(city_name), LOWER(state_name), LOWER(country_name)'
        )->fetchAll();
    }

    public static function getCityRadiusKm(
        PDO $pdo,
        ?string $cityName,
        ?string $stateName,
        ?string $countryName
    ): ?float {
        if ($cityName === null || $stateName === null || $countryName === null
            || trim($cityName) === '' || trim($stateName) === '' || trim($countryName) === '') {
            return null;
        }

        $statement = $pdo->prepare(
            'SELECT store_radius_km
             FROM customer_catalog_city_settings
             WHERE LOWER(BTRIM(city_name)) = LOWER(BTRIM(?))
               AND LOWER(BTRIM(state_name)) = LOWER(BTRIM(?))
               AND LOWER(BTRIM(country_name)) = LOWER(BTRIM(?))
             LIMIT 1'
        );
        $statement->execute([$cityName, $stateName, $countryName]);
        $value = $statement->fetchColumn();
        if ($value === false) {
            return null;
        }

        $radius = (float)$value;
        if (!is_finite($radius)
            || $radius < self::MIN_STORE_RADIUS_KM
            || $radius > self::MAX_STORE_RADIUS_KM) {
            throw new RuntimeException('The city customer store radius setting is invalid.');
        }

        return $radius;
    }

    public static function saveCityRadiusKm(
        PDO $pdo,
        $cityName,
        $stateName,
        $countryName,
        $latitude,
        $longitude,
        $radiusValue
    ): array {
        $cityName = self::validateLocationName($cityName);
        $stateName = self::validateLocationName($stateName);
        $countryName = self::validateLocationName($countryName);
        $latitude = self::validateCoordinate($latitude, -90, 90);
        $longitude = self::validateCoordinate($longitude, -180, 180);
        $radius = self::validateRadius($radiusValue);

        $insert = $pdo->prepare(
            'INSERT INTO customer_catalog_city_settings (
                city_name, state_name, country_name, latitude, longitude, store_radius_km
             ) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT DO NOTHING
             RETURNING id'
        );
        $insert->execute([$cityName, $stateName, $countryName, $latitude, $longitude, $radius]);
        $id = $insert->fetchColumn();

        if ($id === false) {
            $update = $pdo->prepare(
                'UPDATE customer_catalog_city_settings
                 SET city_name = ?, state_name = ?, country_name = ?,
                     latitude = ?, longitude = ?, store_radius_km = ?, updated_at = NOW()
                 WHERE LOWER(BTRIM(city_name)) = LOWER(BTRIM(?))
                   AND LOWER(BTRIM(state_name)) = LOWER(BTRIM(?))
                   AND LOWER(BTRIM(country_name)) = LOWER(BTRIM(?))
                 RETURNING id'
            );
            $update->execute([
                $cityName,
                $stateName,
                $countryName,
                $latitude,
                $longitude,
                $radius,
                $cityName,
                $stateName,
                $countryName,
            ]);
            $id = $update->fetchColumn();
        }

        if ($id === false) {
            throw new RuntimeException('The city radius could not be saved.');
        }

        return [
            'id' => (int)$id,
            'city_name' => $cityName,
            'state_name' => $stateName,
            'country_name' => $countryName,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'store_radius_km' => $radius,
        ];
    }

    private static function validateRadius($value): float
    {
        if (!is_numeric($value)) {
            throw new InvalidArgumentException('Enter a valid delivery radius.');
        }

        $radius = (float)$value;
        if (!is_finite($radius)
            || $radius < self::MIN_STORE_RADIUS_KM
            || $radius > self::MAX_STORE_RADIUS_KM) {
            throw new InvalidArgumentException(
                'Delivery radius must be between '
                . self::MIN_STORE_RADIUS_KM
                . ' and '
                . self::MAX_STORE_RADIUS_KM
                . ' km.'
            );
        }

        return round($radius, 2);
    }

    private static function validateLocationName($value): string
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '' || preg_match('/^.{1,100}$/u', $value) !== 1) {
            throw new InvalidArgumentException('Select a valid city, state, and country from Google Maps.');
        }

        return $value;
    }

    private static function validateCoordinate($value, float $minimum, float $maximum): float
    {
        if (!is_numeric($value)) {
            throw new InvalidArgumentException('Select a valid city from Google Maps.');
        }

        $coordinate = (float)$value;
        if (!is_finite($coordinate) || $coordinate < $minimum || $coordinate > $maximum) {
            throw new InvalidArgumentException('Select a valid city from Google Maps.');
        }

        return $coordinate;
    }
}
