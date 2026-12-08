<?php

final class OrderDeliveryPolicy
{
    public static function quote(
        array $settings,
        float $subtotal,
        float $routeDistanceKm,
        array $shopGrossProfits,
        array $selectedStoreExtraCosts,
        float $extraStopCost = 0.0
    ): array {
        $minimumSubtotal = (float)$settings['minimum_free_delivery_subtotal'];
        $handlingFee = round((float)$settings['handling_fee'], 2);
        $customerDeliveryFee = $subtotal < $minimumSubtotal
            ? round((float)$settings['customer_delivery_fee_below_minimum'], 2)
            : 0.0;
        $minimumPayout = (float)$settings['minimum_driver_payout'];
        $payoutPerKm = (float)$settings['driver_payout_per_km'];
        $driverPayout = round(max(
            $minimumPayout,
            max(0, $routeDistanceKm) * $payoutPerKm + max(0, $extraStopCost)
        ), 2);
        $customerSharePercent = (float)$settings['selected_store_customer_share_percent'];
        $merchantProfitPercent = (float)$settings['shopkeeper_profit_contribution_percent'];
        $requestedExtraTotal = array_sum(array_map(
            static function ($amount): float {
                return max(0.0, (float)$amount);
            },
            $selectedStoreExtraCosts
        ));
        $extraDistanceKm = $payoutPerKm > 0 ? $requestedExtraTotal / $payoutPerKm : 0.0;
        $baselinePayout = max(
            $minimumPayout,
            max(0.0, $routeDistanceKm - $extraDistanceKm) * $payoutPerKm + max(0, $extraStopCost)
        );
        $selectedExtraBudget = min(
            $requestedExtraTotal,
            max(0.0, $driverPayout - $baselinePayout)
        );
        $selectedExtraScale = $requestedExtraTotal > 0
            ? $selectedExtraBudget / $requestedExtraTotal
            : 0.0;

        $customerSelectedSurcharge = 0.0;
        $shopContributions = [];
        $shopProfits = [];
        $shopBudgets = [];
        foreach ($shopGrossProfits as $shopId => $grossProfit) {
            $shopId = (int)$shopId;
            $grossProfit = max(0.0, (float)$grossProfit);
            $shopProfits[$shopId] = round($grossProfit, 2);
            $shopBudgets[$shopId] = round($grossProfit * $merchantProfitPercent / 100, 2);
            $shopContributions[$shopId] = 0.0;
        }

        foreach ($selectedStoreExtraCosts as $shopId => $extraCost) {
            $shopId = (int)$shopId;
            $extraCost = max(0.0, (float)$extraCost) * $selectedExtraScale;
            $customerShare = round($extraCost * $customerSharePercent / 100, 2);
            $customerSelectedSurcharge += $customerShare;
            if (array_key_exists($shopId, $shopBudgets)) {
                $merchantShare = round($extraCost - $customerShare, 2);
                $contribution = min($merchantShare, $shopBudgets[$shopId]);
                $shopContributions[$shopId] += $contribution;
                $shopBudgets[$shopId] -= $contribution;
            }
        }

        $customerContribution = round(
            $customerDeliveryFee + $handlingFee + $customerSelectedSurcharge,
            2
        );
        if ($customerContribution > $driverPayout) {
            throw new LogicException('Customer delivery charges cannot exceed the estimated driver payout.');
        }
        $targetMerchantContribution = $subtotal >= $minimumSubtotal
            ? max(0.0, $driverPayout - $customerContribution)
            : 0.0;
        $alreadyAllocated = array_sum($shopContributions);
        $remainingTarget = max(0.0, $targetMerchantContribution - $alreadyAllocated);
        $remainingBudget = array_sum($shopBudgets);

        if ($remainingTarget > 0 && $remainingBudget > 0) {
            $shopIds = array_keys($shopBudgets);
            $eligibleShopIds = array_values(array_filter(
                $shopIds,
                static function (int $shopId) use ($shopBudgets): bool {
                    return $shopBudgets[$shopId] > 0;
                }
            ));
            $allocated = 0.0;
            foreach ($eligibleShopIds as $index => $shopId) {
                $budget = $shopBudgets[$shopId];
                $share = $index === count($eligibleShopIds) - 1
                    ? $remainingTarget - $allocated
                    : round($remainingTarget * $budget / $remainingBudget, 2);
                $contribution = min($budget, max(0.0, $share));
                $shopContributions[$shopId] += $contribution;
                $allocated += $contribution;
            }
        }

        foreach ($shopContributions as $shopId => $contribution) {
            $shopContributions[$shopId] = round($contribution, 2);
            if ($shopContributions[$shopId] > $shopProfits[$shopId]) {
                throw new LogicException('A shop delivery contribution exceeds its estimated gross profit.');
            }
        }

        $shopkeeperContribution = round(array_sum($shopContributions), 2);
        $platformContribution = round(max(
            0.0,
            $driverPayout - $customerContribution - $shopkeeperContribution
        ), 2);

        return [
            'customer_delivery_fee' => $customerDeliveryFee,
            'handling_fee' => $handlingFee,
            'customer_selected_store_surcharge' => round($customerSelectedSurcharge, 2),
            'customer_contribution' => $customerContribution,
            'shopkeeper_contribution' => $shopkeeperContribution,
            'shop_contributions' => $shopContributions,
            'platform_contribution' => $platformContribution,
            'driver_payout' => $driverPayout,
            'route_distance_km' => round(max(0.0, $routeDistanceKm), 2),
            'customer' => $customerContribution,
            'shopkeepers' => $shopkeeperContribution,
            'platform' => $platformContribution,
            'total' => round(
                $customerContribution + $shopkeeperContribution + $platformContribution,
                2
            ),
            'funding_total' => round(
                $customerContribution + $shopkeeperContribution + $platformContribution,
                2
            ),
        ];
    }
}
