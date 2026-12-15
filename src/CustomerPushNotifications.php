<?php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/ShopPushNotifications.php';

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

final class CustomerPushNotifications
{
    private const STATUS_MESSAGES = [
        'assigned' => [
            'title' => 'Delivery partner assigned',
            'body' => 'A delivery partner has been assigned to your order.',
        ],
        'going_to_shop' => [
            'title' => 'Partner is going to the shop',
            'body' => 'Your delivery partner is heading to a pickup shop.',
        ],
        'arrived_at_shop' => [
            'title' => 'Partner arrived at a shop',
            'body' => 'Your delivery partner has arrived at a pickup shop.',
        ],
        'collecting' => [
            'title' => 'Partner is collecting your order',
            'body' => 'Your delivery partner is collecting the products from the shop.',
        ],
        'picked_up' => [
            'title' => 'Order collected',
            'body' => 'Your order has been collected and is being prepared for delivery.',
        ],
        'in_transit' => [
            'title' => 'On the way to you',
            'body' => 'Your delivery partner is on the way to your address.',
        ],
        'delivered' => [
            'title' => 'Order delivered',
            'body' => 'Your order has been delivered.',
        ],
    ];

    public static function sendTrackingUpdate(PDO $db, string $orderReference, string $status): void
    {
        if (!isset(self::STATUS_MESSAGES[$status]) || !ShopPushNotifications::isConfigured()) {
            return;
        }

        $orderStatement = $db->prepare(
            'SELECT id, customer_id
             FROM customer_orders
             WHERE order_reference = ?'
        );
        $orderStatement->execute([$orderReference]);
        $order = $orderStatement->fetch(PDO::FETCH_ASSOC);
        $orderStatement->closeCursor();
        if (!$order) {
            return;
        }

        $subscriptionStatement = $db->prepare(
            'SELECT endpoint, p256dh, auth
             FROM customer_push_subscriptions
             WHERE customer_id = ?'
        );
        $subscriptionStatement->execute([(int)$order['customer_id']]);
        $subscriptions = $subscriptionStatement->fetchAll(PDO::FETCH_ASSOC);
        $subscriptionStatement->closeCursor();
        if ($subscriptions === []) {
            return;
        }

        $webPush = new WebPush([
            'VAPID' => [
                'subject' => self::environmentValue('VAPID_SUBJECT'),
                'publicKey' => ShopPushNotifications::publicKey(),
                'privateKey' => self::environmentValue('VAPID_PRIVATE_KEY'),
            ],
        ], ['TTL' => 300, 'urgency' => 'high'], 8);

        $message = self::STATUS_MESSAGES[$status];
        $payload = json_encode([
            'title' => $message['title'],
            'body' => $message['body'] . ' Order ' . $orderReference . '.',
            'url' => '/cust/order-confirmation.php?reference=' . rawurlencode($orderReference),
            'order_reference' => $orderReference,
            'tracking_status' => $status,
            'tag' => 'customer-tracking-' . $orderReference . '-' . $status,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        foreach ($subscriptions as $subscriptionRow) {
            $endpoint = (string)$subscriptionRow['endpoint'];
            if (!ShopPushNotifications::supportsEndpoint($endpoint)) {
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

        $deleteExpired = $db->prepare('DELETE FROM customer_push_subscriptions WHERE endpoint = ?');
        foreach ($webPush->flush() as $report) {
            if ($report->isSuccess()) {
                continue;
            }
            if ($report->isSubscriptionExpired()) {
                $deleteExpired->execute([$report->getEndpoint()]);
                continue;
            }
            $response = $report->getResponse();
            $statusCode = $response === null ? 'no HTTP response' : (string)$response->getStatusCode();
            error_log('Customer push delivery failed for ' . self::endpointHost($report->getEndpoint())
                . ' (HTTP ' . $statusCode . ').');
        }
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

    private static function endpointHost(string $endpoint): string
    {
        $host = parse_url($endpoint, PHP_URL_HOST);
        return is_string($host) ? $host : 'unknown endpoint';
    }
}
