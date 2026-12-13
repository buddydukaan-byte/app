<?php

require_once __DIR__ . '/../src/ShopThemeSettings.php';

foreach (ShopThemeSettings::THEMES as $theme => $label) {
    if (!ShopThemeSettings::isValid($theme)
        || ShopThemeSettings::getOrDefault($theme) !== $theme
        || $label === ''
        || preg_match('/\A#[0-9a-fA-F]{6}\z/', ShopThemeSettings::COLORS[$theme] ?? '') !== 1) {
        throw new RuntimeException("Store theme configuration is invalid: {$theme}");
    }
}

if (ShopThemeSettings::isValid('random')
    || ShopThemeSettings::isValid('')
    || ShopThemeSettings::getOrDefault(null) !== ShopThemeSettings::DEFAULT_THEME
    || ShopThemeSettings::getOrDefault('random') !== ShopThemeSettings::DEFAULT_THEME) {
    throw new RuntimeException('An unsupported store theme was accepted.');
}

echo "ShopThemeSettings test passed.\n";
