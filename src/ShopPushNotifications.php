<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

final class ShopPushNotifications
{
    private const PUSH_HOSTS = [
        'fcm.googleapis.com',
        'updates.push.services.mozilla.com',
        'push.services.mozilla.com',
        'web.push.apple.com',
    ];

    public static function publicKey(): string
    {
        return self::environmentValue('VAPID_PUBLIC_KEY');
    }

    public static function isConfigured(): bool
    {
        return self::configurationStatus()['configured'];
    }

    public static function configurationStatus(): array
    {
        $publicKey = self::publicKey();
        $privateKey = self::environmentValue('VAPID_PRIVATE_KEY');
        $subject = self::environmentValue('VAPID_SUBJECT');
        $issues = [];

        if (preg_match('/\A[A-Za-z0-9_-]{87}\z/', $publicKey) !== 1) {
            $issues[] = $publicKey === ''
                ? 'VAPID_PUBLIC_KEY is not available to PHP.'
                : 'VAPID_PUBLIC_KEY must be 87 URL-safe characters (current length: ' . strlen($publicKey) . ').';
        }
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $privateKey) !== 1) {
            $issues[] = $privateKey === ''
                ? 'VAPID_PRIVATE_KEY is not available to PHP.'
                : 'VAPID_PRIVATE_KEY must be 43 URL-safe characters (current length: ' . strlen($privateKey) . ').';
        }
        if (preg_match('/\A(?:mailto:[^\s]+|https:\/\/[^\s]+)\z/i', $subject) !== 1) {
            $issues[] = $subject === ''
                ? 'VAPID_SUBJECT is not available to PHP.'
                : 'VAPID_SUBJECT must start with mailto: or https:// and contain no spaces.';
        }

        return [
            'configured' => $issues === [],
            'issues' => $issues,
        ];
    }

    private static function environmentValue(string $name): string
    {
        foreach ([$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)] as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    public static function supportsEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (!is_array($parts)
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || !isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }

        $host = strtolower(rtrim((string)$parts['host'], '.'));
        if (in_array($host, self::PUSH_HOSTS, true)) {
            return true;
        }

        return str_ends_with($host, '.notify.windows.com');
    }

    public static function sendOrderNotifications(PDO $db, string $orderReference): void
    {
        if (!self::isConfigured()) {
            return;
        }

        $shopStatement = $db->prepare(
            'SELECT DISTINCT shop_id, shop_name
             FROM customer_order_shop_allocations
             WHERE order_id = (
                 SELECT id FROM customer_orders WHERE order_reference = ?
             )'
        );
        $shopStatement->execute([$orderReference]);
        $shops = $shopStatement->fetchAll(PDO::FETCH_ASSOC);
        if ($shops === []) {
            return;
        }

        $subscriptionsByShop = $db->prepare(
            'SELECT endpoint, p256dh, auth
             FROM shop_push_subscriptions
             WHERE shop_id = ?'
        );
        $webPush = null;
        $webPushAuth = [
            'VAPID' => [
                'subject' => self::environmentValue('VAPID_SUBJECT'),
                'publicKey' => self::publicKey(),
                'privateKey' => self::environmentValue('VAPID_PRIVATE_KEY'),
            ],
        ];

        foreach ($shops as $shop) {
            $shopId = (int)$shop['shop_id'];
            $subscriptionsByShop->execute([$shopId]);
            $subscriptions = $subscriptionsByShop->fetchAll(PDO::FETCH_ASSOC);
            if ($subscriptions === []) {
                continue;
            }
            if ($webPush === null) {
                $webPush = new WebPush($webPushAuth, ['TTL' => 300, 'urgency' => 'high'], 8);
            }

            $payload = json_encode([
                'title' => 'New customer order',
                'body' => 'Order ' . $orderReference . ' is waiting for acceptance at ' . (string)$shop['shop_name'] . '.',
                'url' => '/dukaan/get_orders.php?shop_id=' . $shopId,
                'shop_id' => $shopId,
                'tag' => 'shop-order-' . $orderReference . '-' . $shopId,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            foreach ($subscriptions as $subscriptionRow) {
                $endpoint = (string)$subscriptionRow['endpoint'];
                if (!self::supportsEndpoint($endpoint)) {
                    error_log('Ignoring a shop push subscription with an unsupported endpoint for shop ' . $shopId . '.');
                    continue;
                }

                $webPush->queueNotification(
                    Subscription::create([
                        'endpoint' => $endpoint,
                        'keys' => [
                            'p256dh' => (string)$subscriptionRow['p256dh'],
                            'auth' => (string)$subscriptionRow['auth'],
                        ],
                        'contentEncoding' => 'aes128gcm',
                    ]),
                    $payload
                );
            }
        }

        if ($webPush === null) {
            return;
        }

        $deleteExpired = $db->prepare('DELETE FROM shop_push_subscriptions WHERE endpoint = ?');
        foreach ($webPush->flush() as $report) {
            if ($report->isSuccess()) {
                continue;
            }
            if ($report->isSubscriptionExpired()) {
                $deleteExpired->execute([$report->getEndpoint()]);
                continue;
            }

            $response = $report->getResponse();
            $status = $response === null ? 'no HTTP response' : (string)$response->getStatusCode();
            error_log('Shop push delivery failed for ' . self::endpointHost($report->getEndpoint()) . ' (HTTP ' . $status . ').');
        }
    }

    private static function endpointHost(string $endpoint): string
    {
        $host = parse_url($endpoint, PHP_URL_HOST);
        return is_string($host) ? $host : 'unknown endpoint';
    }
}
