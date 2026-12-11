<?php

final class CartOrderQuote
{
    public static function cartFingerprint(array $cartRows): string
    {
        $snapshot = [];
        foreach ($cartRows as $row) {
            $snapshot[] = [
                'id' => (int)$row['id'],
                'product_id' => (int)$row['product_id'],
                'shop_id' => (int)$row['shop_id'],
                'selected_offer_product_id' => $row['selected_offer_product_id'] === null
                    ? null
                    : (int)$row['selected_offer_product_id'],
                'quantity' => (int)$row['quantity'],
                'customer_selected_shop_id' => $row['customer_selected_shop_id'] === null
                    ? null
                    : (int)$row['customer_selected_shop_id'],
            ];
        }
        usort($snapshot, static function (array $left, array $right): int {
            return $left['id'] <=> $right['id'];
        });

        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    public static function settingsFingerprint(
        array $optimizationSettings,
        array $checkoutSettings,
        array $criterionWeights = []
    ): string
    {
        ksort($optimizationSettings);
        ksort($checkoutSettings);
        ksort($criterionWeights);

        return hash('sha256', json_encode([
            'route_model' => 'all-selected-stores-to-customer-v1',
            'checkout_pricing_model' => 'platform-delivery-without-store-delivery-fees-and-per-unit-packaging-v2',
            'optimization' => $optimizationSettings,
            'checkout' => $checkoutSettings,
            'criterion_weights' => $criterionWeights,
        ], JSON_THROW_ON_ERROR));
    }
}
