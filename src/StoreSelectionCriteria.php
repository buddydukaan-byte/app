<?php

final class StoreSelectionCriteria
{
    private const DEFAULT_CRITERIA = [
        'product_price' => [
            'label' => 'Product price',
            'description' => 'Compare the total item price across the whole cart.',
            'sort_order' => 10,
            'weight' => 50.0,
        ],
        'store_delivery_fee' => [
            'label' => 'Store delivery fees',
            'description' => 'Include each selected store’s delivery fee and free-delivery threshold.',
            'sort_order' => 20,
            'weight' => 20.0,
        ],
        'route_cost' => [
            'label' => 'Estimated pickup travel cost',
            'description' => 'Use straight-line store-to-address distance; actual driver routes are not available.',
            'sort_order' => 30,
            'weight' => 30.0,
        ],
        'store_consolidation' => [
            'label' => 'Fewer store pickups',
            'description' => 'Apply an estimated cost for each additional store in the basket.',
            'sort_order' => 40,
            'weight' => 10.0,
        ],
    ];

    private const DEFAULT_SETTINGS = [
        'minimum_unique_products_for_shared_delivery' => 2.0,
        'minimum_subtotal_for_shared_delivery' => 500.0,
        'standard_delivery_fee' => 40.0,
        'estimated_travel_cost_per_km' => 2.5,
        'additional_store_cost' => 20.0,
        'platform_fee' => 0.0,
    ];

    public static function ensureTables(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS store_selection_criteria (
                criterion_key VARCHAR(64) PRIMARY KEY,
                weight NUMERIC(5, 2) NOT NULL CHECK (weight >= 0 AND weight <= 100),
                sort_order SMALLINT NOT NULL,
                updated_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW()
            )
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS store_selection_settings (
                setting_key VARCHAR(80) PRIMARY KEY,
                setting_value NUMERIC(12, 2) NOT NULL CHECK (setting_value >= 0),
                updated_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT NOW()
            )
        ");

        $criterionInsert = $pdo->prepare(
            'INSERT INTO store_selection_criteria (criterion_key, weight, sort_order)
             VALUES (?, ?, ?)
             ON CONFLICT (criterion_key) DO NOTHING'
        );
        foreach (self::DEFAULT_CRITERIA as $key => $definition) {
            if ($key === 'store_consolidation') {
                continue;
            }
            $criterionInsert->execute([$key, $definition['weight'], $definition['sort_order']]);
            $criterionInsert->closeCursor();
        }

        $settingInsert = $pdo->prepare(
            'INSERT INTO store_selection_settings (setting_key, setting_value)
             VALUES (?, ?)
             ON CONFLICT (setting_key) DO NOTHING'
        );
        foreach (self::DEFAULT_SETTINGS as $key => $value) {
            $settingInsert->execute([$key, $value]);
            $settingInsert->closeCursor();
        }
    }

    public static function ensureCartSelectionColumn(PDO $pdo): void
    {
        $pdo->exec(
            'ALTER TABLE cart_items
             ADD COLUMN IF NOT EXISTS selected_offer_product_id BIGINT'
        );
        $pdo->exec(
            'ALTER TABLE cart_items
             ADD COLUMN IF NOT EXISTS customer_selected_shop_id BIGINT
             REFERENCES shops(id) ON DELETE SET NULL'
        );
    }

    public static function get(PDO $pdo): array
    {
        self::ensureTables($pdo);
        $statement = $pdo->query(
            'SELECT criterion_key, weight, sort_order
             FROM store_selection_criteria
             ORDER BY sort_order, criterion_key'
        );
        $criteria = [];
        $weights = [];
        $configuredKeys = [];
        $criterionRows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        foreach ($criterionRows as $row) {
            $key = (string)$row['criterion_key'];
            $definition = self::DEFAULT_CRITERIA[$key] ?? null;
            if ($definition === null) {
                throw new RuntimeException('An unsupported store selection criterion is configured.');
            }
            $weight = (float)$row['weight'];
            $criteria[] = [
                'key' => $key,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'weight' => $weight,
            ];
            $weights[$key] = $weight;
            $configuredKeys[$key] = true;
        }

        $settingsStatement = $pdo->query(
            'SELECT setting_key, setting_value FROM store_selection_settings'
        );
        $settings = [];
        $settingRows = $settingsStatement->fetchAll(PDO::FETCH_ASSOC);
        $settingsStatement->closeCursor();
        foreach ($settingRows as $row) {
            $settings[(string)$row['setting_key']] = (float)$row['setting_value'];
        }
        foreach (self::DEFAULT_SETTINGS as $key => $value) {
            if (!array_key_exists($key, $settings)) {
                throw new RuntimeException('A required store selection setting is missing: ' . $key);
            }
        }
        $settings['minimum_unique_products_for_shared_delivery'] =
            (int)$settings['minimum_unique_products_for_shared_delivery'];

        $availableCriteria = [];
        foreach (self::DEFAULT_CRITERIA as $key => $definition) {
            if (!isset($configuredKeys[$key])) {
                $availableCriteria[$key] = $definition;
            }
        }

        return [
            'criteria' => $criteria,
            'criteria_weights' => $weights,
            'available_criteria' => $availableCriteria,
            'settings' => $settings,
        ];
    }

    public static function save(PDO $pdo, array $weights, array $settings): void
    {
        self::ensureTables($pdo);
        if ($weights === []) {
            throw new InvalidArgumentException('Keep at least one selection criterion enabled.');
        }

        $configuredKeys = $pdo->query(
            'SELECT criterion_key FROM store_selection_criteria'
        )->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff(array_keys($weights), $configuredKeys) !== []
            || array_diff($configuredKeys, array_keys($weights)) !== []) {
            throw new InvalidArgumentException('Reload the page and try again; the configured criteria changed.');
        }

        $normalizedWeights = [];
        $weightTotal = 0;
        foreach ($weights as $key => $weight) {
            if (!isset(self::DEFAULT_CRITERIA[$key])) {
                throw new InvalidArgumentException('An unsupported selection criterion was submitted.');
            }
            $parsedWeight = filter_var($weight, FILTER_VALIDATE_FLOAT);
            if ($parsedWeight === false || !is_finite((float)$parsedWeight)
                || $parsedWeight < 0 || $parsedWeight > 100) {
                throw new InvalidArgumentException('Criterion weights must be between 0 and 100.');
            }
            $normalizedWeights[$key] = round((float)$parsedWeight, 2);
            $weightTotal += (int)round($normalizedWeights[$key] * 100);
        }
        if ($weightTotal !== 10000) {
            throw new InvalidArgumentException('Enabled criterion weights must add up to 100%.');
        }

        $normalizedSettings = self::validateSettings($settings);
        $pdo->beginTransaction();
        try {
            $criterionUpdate = $pdo->prepare(
                'UPDATE store_selection_criteria
                 SET weight = ?, updated_at = NOW()
                 WHERE criterion_key = ?'
            );
            foreach ($normalizedWeights as $key => $weight) {
                $criterionUpdate->execute([$weight, $key]);
            }

            $settingUpdate = $pdo->prepare(
                'UPDATE store_selection_settings
                 SET setting_value = ?, updated_at = NOW()
                 WHERE setting_key = ?'
            );
            foreach ($normalizedSettings as $key => $value) {
                $settingUpdate->execute([$value, $key]);
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function addCriterion(PDO $pdo, string $key): void
    {
        self::ensureTables($pdo);
        if (!isset(self::DEFAULT_CRITERIA[$key])) {
            throw new InvalidArgumentException('Choose a supported criterion.');
        }
        $existing = $pdo->prepare(
            'SELECT 1 FROM store_selection_criteria WHERE criterion_key = ?'
        );
        $existing->execute([$key]);
        if ($existing->fetchColumn()) {
            throw new InvalidArgumentException('That criterion is already enabled.');
        }

        $pdo->beginTransaction();
        try {
            $largestWeight = $pdo->query(
                'SELECT criterion_key, weight
                 FROM store_selection_criteria
                 ORDER BY weight DESC, sort_order, criterion_key
                 LIMIT 1
                 FOR UPDATE'
            )->fetch(PDO::FETCH_ASSOC);
            if (!$largestWeight) {
                throw new RuntimeException('At least one selection criterion must remain enabled.');
            }

            $newWeight = min(
                self::DEFAULT_CRITERIA[$key]['weight'],
                (float)$largestWeight['weight']
            );
            $update = $pdo->prepare(
                'UPDATE store_selection_criteria
                 SET weight = weight - ?, updated_at = NOW()
                 WHERE criterion_key = ?'
            );
            $update->execute([$newWeight, $largestWeight['criterion_key']]);

            $insert = $pdo->prepare(
                'INSERT INTO store_selection_criteria (criterion_key, weight, sort_order)
                 VALUES (?, ?, ?)'
            );
            $insert->execute([$key, $newWeight, self::DEFAULT_CRITERIA[$key]['sort_order']]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public static function removeCriterion(PDO $pdo, string $key): void
    {
        self::ensureTables($pdo);
        $count = (int)$pdo->query('SELECT COUNT(*) FROM store_selection_criteria')->fetchColumn();
        if ($count <= 1) {
            throw new InvalidArgumentException('Keep at least one selection criterion enabled.');
        }
        $pdo->beginTransaction();
        try {
            $find = $pdo->prepare(
                'SELECT weight FROM store_selection_criteria WHERE criterion_key = ? FOR UPDATE'
            );
            $find->execute([$key]);
            $removedWeight = $find->fetchColumn();
            if ($removedWeight === false) {
                throw new InvalidArgumentException('That criterion is no longer enabled.');
            }

            $statement = $pdo->prepare(
                'DELETE FROM store_selection_criteria WHERE criterion_key = ?'
            );
            $statement->execute([$key]);
            $remaining = $pdo->query(
                'SELECT criterion_key
                 FROM store_selection_criteria
                 ORDER BY weight DESC, sort_order, criterion_key
                 LIMIT 1
                 FOR UPDATE'
            )->fetchColumn();
            if ($remaining === false) {
                throw new RuntimeException('At least one selection criterion must remain enabled.');
            }
            $update = $pdo->prepare(
                'UPDATE store_selection_criteria
                 SET weight = weight + ?, updated_at = NOW()
                 WHERE criterion_key = ?'
            );
            $update->execute([(float)$removedWeight, $remaining]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function validateSettings(array $settings): array
    {
        $validated = [];
        foreach (self::DEFAULT_SETTINGS as $key => $defaultValue) {
            $value = $settings[$key] ?? null;
            if (!is_numeric($value)) {
                throw new InvalidArgumentException('Enter a valid non-negative value for ' . str_replace('_', ' ', $key) . '.');
            }
            $number = (float)$value;
            $maximum = $key === 'minimum_subtotal_for_shared_delivery' ? 10000000 : 1000000;
            if (!is_finite($number) || $number < 0 || $number > $maximum) {
                throw new InvalidArgumentException('The value for ' . str_replace('_', ' ', $key) . ' is outside the supported range.');
            }
            $validated[$key] = round($number, 2);
        }

        $minimumProducts = filter_var(
            $validated['minimum_unique_products_for_shared_delivery'],
            FILTER_VALIDATE_INT
        );
        if ($minimumProducts === false || $minimumProducts < 2 || $minimumProducts > 100) {
            throw new InvalidArgumentException('Minimum unique products must be an integer between 2 and 100.');
        }
        $validated['minimum_unique_products_for_shared_delivery'] = $minimumProducts;

        return $validated;
    }
}
