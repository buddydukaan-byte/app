<?php

final class StoreSlug
{
    public const MIN_LENGTH = 4;
    public const MAX_LENGTH = 80;

    public static function normalize(string $value): string
    {
        $slug = strtolower(trim($value));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        return trim((string)$slug, '-');
    }

    public static function isValid(string $slug): bool
    {
        return strlen($slug) >= self::MIN_LENGTH
            && strlen($slug) <= self::MAX_LENGTH
            && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) === 1;
    }

    public static function conflictsWithApplicationPath(string $slug): bool
    {
        $applicationRoot = dirname(__DIR__);
        foreach (scandir($applicationRoot) ?: [] as $entry) {
            $entryName = strtolower($entry);
            $entryExtension = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            $entryBaseName = strtolower(pathinfo($entry, PATHINFO_FILENAME));
            if ($entryName === $slug || ($entryExtension === 'php' && $entryBaseName === $slug)) {
                return true;
            }
        }

        $storefrontDirectory = $applicationRoot . DIRECTORY_SEPARATOR . 'dukaan';
        foreach (scandir($storefrontDirectory) ?: [] as $entry) {
            $entryName = strtolower($entry);
            $entryExtension = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            $entryBaseName = strtolower(pathinfo($entry, PATHINFO_FILENAME));
            if ($entryName === $slug || ($entryExtension === 'php' && $entryBaseName === $slug)) {
                return true;
            }
        }

        return false;
    }
}
