<?php

final class StoreSelectionScorer
{
    private const SUPPORTED_CRITERIA = [
        'product_price',
        'store_delivery_fee',
        'route_cost',
        'store_consolidation',
    ];

    public static function score(array $metrics, array $weights, array $scales): array
    {
        if ($weights === []) {
            throw new InvalidArgumentException('At least one store-selection criterion must be enabled.');
        }

        $weightTotal = 0.0;
        $weightedScore = 0.0;
        $breakdown = [];
        foreach ($weights as $key => $weight) {
            if (!in_array($key, self::SUPPORTED_CRITERIA, true)
                || !is_numeric($weight) || !is_finite((float)$weight)
                || (float)$weight < 0 || !isset($metrics[$key], $scales[$key])
                || !is_numeric($metrics[$key]) || !is_finite((float)$metrics[$key])
                || (float)$metrics[$key] < 0
                || !is_numeric($scales[$key]) || !is_finite((float)$scales[$key])
                || (float)$scales[$key] < 0) {
                throw new InvalidArgumentException('The store-selection score contains an invalid criterion value.');
            }

            $criterionWeight = (float)$weight;
            $scale = (float)$scales[$key];
            $value = (float)$metrics[$key];
            $normalized = $scale > 0 ? min(1.0, $value / $scale) : 0.0;
            $weightedPoints = $normalized * $criterionWeight;
            $weightTotal += $criterionWeight;
            $weightedScore += $weightedPoints;
            $breakdown[$key] = [
                'value' => round($value, 2),
                'weight_percent' => round($criterionWeight, 2),
                'normalized_percent' => round($normalized * 100, 2),
                'weighted_points' => round($weightedPoints, 4),
            ];
        }

        if (abs($weightTotal - 100.0) > 0.001) {
            throw new InvalidArgumentException('Enabled store-selection criterion weights must add up to 100%.');
        }

        return [
            'score' => round($weightedScore, 4),
            'breakdown' => $breakdown,
        ];
    }

    public static function storeDeliveryFee(float $shopSubtotal, float $deliveryFee, float $freeDeliveryAbove): float
    {
        foreach ([
            'shop subtotal' => $shopSubtotal,
            'delivery fee' => $deliveryFee,
            'free-delivery threshold' => $freeDeliveryAbove,
        ] as $label => $value) {
            if (!is_finite($value) || $value < 0) {
                throw new InvalidArgumentException('The store ' . $label . ' must be a finite non-negative amount.');
            }
        }

        return $shopSubtotal >= $freeDeliveryAbove ? 0.0 : round($deliveryFee, 2);
    }
}
