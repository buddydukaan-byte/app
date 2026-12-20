<?php

final class IndiaTime
{
    private static function parseUtc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    public static function format(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return self::parseUtc($value)
            ->setTimezone(new DateTimeZone('Asia/Kolkata'))
            ->format('M j, Y, g:i A') . ' IST';
    }

    public static function timestamp(string $value): int
    {
        return self::parseUtc($value)->getTimestamp();
    }

    public static function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))
            ->format('Y-m-d');
    }
}
