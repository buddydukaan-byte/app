<?php

final class ShopOrderPolicy
{
    public const MIN_MINUTES = 1;
    public const MAX_ACCEPTANCE_MINUTES = 120;
    public const MAX_PREPARATION_MINUTES = 480;

    private const DEFAULTS = [
        'acceptance_deadline_minutes' => 5,
        'preparation_deadline_minutes' => 30,
    ];

    public static function get(PDO $pdo): array
    {
        $rows = $pdo->query(
            'SELECT setting_key, setting_value
             FROM shop_order_policy_settings
             ORDER BY setting_key'
        )->fetchAll(PDO::FETCH_KEY_PAIR);

        foreach (self::DEFAULTS as $key => $default) {
            if (!array_key_exists($key, $rows)) {
                throw new RuntimeException('A shop order policy setting is missing: ' . $key);
            }
        }

        return self::validateSettings($rows);
    }

    public static function save(PDO $pdo, array $values): array
    {
        $settings = self::validateSettings($values);
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare(
                'INSERT INTO shop_order_policy_settings (setting_key, setting_value, updated_at)
                 VALUES (?, ?, NOW())
                 ON CONFLICT (setting_key) DO UPDATE
                 SET setting_value = EXCLUDED.setting_value, updated_at = NOW()'
            );
            foreach ($settings as $key => $value) {
                $statement->execute([$key, $value]);
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        return $settings;
    }

    public static function validateSettings(array $values): array
    {
        return [
            'acceptance_deadline_minutes' => self::validateMinutes(
                $values['acceptance_deadline_minutes'] ?? null,
                self::MAX_ACCEPTANCE_MINUTES,
                'Order acceptance deadline'
            ),
            'preparation_deadline_minutes' => self::validateMinutes(
                $values['preparation_deadline_minutes'] ?? null,
                self::MAX_PREPARATION_MINUTES,
                'Order preparation deadline'
            ),
        ];
    }

    private static function validateMinutes($value, int $maximum, string $label): int
    {
        if (!is_numeric($value)) {
            throw new InvalidArgumentException($label . ' must be a whole number of minutes.');
        }

        $minutes = (float)$value;
        if (!is_finite($minutes)
            || floor($minutes) !== $minutes
            || $minutes < self::MIN_MINUTES
            || $minutes > $maximum) {
            throw new InvalidArgumentException(
                $label . ' must be between ' . self::MIN_MINUTES . ' and ' . $maximum . ' minutes.'
            );
        }

        return (int)$minutes;
    }
}
