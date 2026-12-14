<?php

final class ShopAvailability
{
    public const PRESENCE_TIMEOUT_SECONDS = 45;

    public static function presenceSql(string $shopAlias): string
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $shopAlias) !== 1) {
            throw new InvalidArgumentException('A valid shop table alias is required.');
        }

        return $shopAlias . '.order_inbox_last_seen_at >= NOW() - INTERVAL \''
            . self::PRESENCE_TIMEOUT_SECONDS . ' seconds\'';
    }

    public static function recordHeartbeat(PDO $pdo, int $shopId): bool
    {
        $statement = $pdo->prepare(
            'UPDATE shops
             SET order_inbox_last_seen_at = NOW()
             WHERE id = ? AND is_active IS TRUE AND is_online IS TRUE
             RETURNING id'
        );
        $statement->execute([$shopId]);
        $updated = $statement->fetchColumn();
        $statement->closeCursor();

        return $updated !== false;
    }

    public static function isDatabaseTrue($value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    public static function isAvailable(array $status): bool
    {
        return self::isDatabaseTrue($status['is_active'] ?? false)
            && self::isDatabaseTrue($status['is_online'] ?? false)
            && self::isDatabaseTrue($status['inbox_present'] ?? false);
    }

    public static function statusMessage(array $status): string
    {
        if (!self::isDatabaseTrue($status['is_active'] ?? false)) {
            return 'Please reach out to the support team of BuddyDukaan to bring your store live. Customers can view your products, but cannot add them to cart while the store is inactive.';
        }
        if (!self::isDatabaseTrue($status['is_online'] ?? false)) {
            return 'Your store is closed. Open it from the Store settings in your dashboard before customers can add your products to cart.';
        }
        if (!self::isDatabaseTrue($status['inbox_present'] ?? false)) {
            return 'Keep this Get the Orders page open before customers can add your products to cart.';
        }

        return 'Your store is active and visible to customers while this page remains open.';
    }
}
