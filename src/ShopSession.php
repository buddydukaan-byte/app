<?php

final class ShopSession
{
    private const NAME = 'BUDDYDUKAAN_SHOPSESSID';

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (session_name() !== self::NAME) {
                throw new LogicException('A different session is already active.');
            }
            return;
        }

        session_name(self::NAME);
        if (!session_start()) {
            throw new RuntimeException('Could not start the shopkeeper session.');
        }
    }
}
