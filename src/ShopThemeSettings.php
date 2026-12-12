<?php

final class ShopThemeSettings
{
    public const THEMES = [
        'ocean' => 'Ocean',
        'sunset' => 'Sunset',
        'forest' => 'Forest',
        'violet' => 'Violet',
        'rose' => 'Rose',
        'amber' => 'Honey',
        'cyan' => 'Cyan',
        'indigo' => 'Indigo',
    ];

    public const COLORS = [
        'ocean' => '#0284c7',
        'sunset' => '#ea580c',
        'forest' => '#16a34a',
        'violet' => '#7c3aed',
        'rose' => '#e11d48',
        'amber' => '#d97706',
        'cyan' => '#0891b2',
        'indigo' => '#4f46e5',
    ];

    public static function isValid(string $theme): bool
    {
        return isset(self::THEMES[$theme]);
    }

    public static function ensureSchema(PDO $pdo): void
    {
        $allowedThemes = "'" . implode("','", array_keys(self::THEMES)) . "'";
        $pdo->exec(
            "ALTER TABLE shops
             ADD COLUMN IF NOT EXISTS store_theme VARCHAR(20)
             CHECK (store_theme IS NULL OR store_theme IN ({$allowedThemes}))"
        );
    }
}
