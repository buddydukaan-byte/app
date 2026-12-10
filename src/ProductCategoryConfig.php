<?php

final class ProductCategoryConfig
{
    private const CONFIG = [
        'Fashion & Accessories' => [
            ['key' => 'size', 'label' => 'Size', 'type' => 'text', 'required' => true],
            ['key' => 'color', 'label' => 'Color', 'type' => 'text', 'required' => true],
            ['key' => 'material', 'label' => 'Material', 'type' => 'text', 'required' => false],
            ['key' => 'design', 'label' => 'Design', 'type' => 'text', 'required' => false],
        ],
        'Beauty & Cosmetics' => [
            ['key' => 'shade', 'label' => 'Shade / Color', 'type' => 'text', 'required' => true],
            ['key' => 'size', 'label' => 'Size / Volume', 'type' => 'text', 'required' => true],
            ['key' => 'skin_type', 'label' => 'Skin Type', 'type' => 'text', 'required' => false],
        ],
        'Personal Care' => [
            ['key' => 'size', 'label' => 'Size / Volume', 'type' => 'text', 'required' => true],
            ['key' => 'fragrance', 'label' => 'Fragrance', 'type' => 'text', 'required' => false],
            ['key' => 'pack_quantity', 'label' => 'Pack Quantity', 'type' => 'text', 'required' => false],
        ],
        'Home Furnishing & Decor' => [
            ['key' => 'size', 'label' => 'Size', 'type' => 'text', 'required' => true],
            ['key' => 'color', 'label' => 'Color', 'type' => 'text', 'required' => true],
            ['key' => 'material', 'label' => 'Material', 'type' => 'text', 'required' => false],
            ['key' => 'design', 'label' => 'Design', 'type' => 'text', 'required' => false],
        ],
        'Kitchen & Dining' => [
            ['key' => 'size', 'label' => 'Size', 'type' => 'text', 'required' => true],
            ['key' => 'color', 'label' => 'Color', 'type' => 'text', 'required' => false],
            ['key' => 'capacity', 'label' => 'Capacity', 'type' => 'text', 'required' => false],
            ['key' => 'material', 'label' => 'Material', 'type' => 'text', 'required' => false],
        ],
        'Electronics & Electricals' => [
            ['key' => 'model', 'label' => 'Model', 'type' => 'text', 'required' => true],
            ['key' => 'color', 'label' => 'Color', 'type' => 'text', 'required' => false],
            ['key' => 'capacity', 'label' => 'Capacity / Specification', 'type' => 'text', 'required' => false],
            ['key' => 'wattage', 'label' => 'Wattage', 'type' => 'text', 'required' => false],
        ],
        'Baby Care' => [
            ['key' => 'age_group', 'label' => 'Age Group', 'type' => 'text', 'required' => true],
            ['key' => 'size', 'label' => 'Size', 'type' => 'text', 'required' => false],
            ['key' => 'pack_quantity', 'label' => 'Pack Quantity', 'type' => 'text', 'required' => false],
        ],
        'Pharma & Wellness' => [
            ['key' => 'strength', 'label' => 'Strength', 'type' => 'text', 'required' => true],
            ['key' => 'pack_size', 'label' => 'Pack Size', 'type' => 'text', 'required' => true],
            ['key' => 'quantity', 'label' => 'Quantity', 'type' => 'text', 'required' => false],
        ],
        'Dairy & Breakfast' => [
            ['key' => 'pack_size', 'label' => 'Pack Size', 'type' => 'text', 'required' => true],
            ['key' => 'flavor', 'label' => 'Flavor', 'type' => 'text', 'required' => false],
            ['key' => 'fat_content', 'label' => 'Fat Content', 'type' => 'text', 'required' => false],
        ],
        'Tea, Coffee & Drinks' => [
            ['key' => 'flavor', 'label' => 'Flavor', 'type' => 'text', 'required' => false],
            ['key' => 'pack_size', 'label' => 'Pack Size', 'type' => 'text', 'required' => true],
            ['key' => 'quantity', 'label' => 'Quantity', 'type' => 'text', 'required' => false],
        ],
        'Cold Drinks & Juices' => [
            ['key' => 'flavor', 'label' => 'Flavor', 'type' => 'text', 'required' => true],
            ['key' => 'pack_size', 'label' => 'Bottle / Can Size', 'type' => 'text', 'required' => true],
        ],
        'Munchies' => [
            ['key' => 'flavor', 'label' => 'Flavor', 'type' => 'text', 'required' => true],
            ['key' => 'pack_size', 'label' => 'Pack Size', 'type' => 'text', 'required' => true],
        ],
        'Instant & Frozen Food' => [
            ['key' => 'flavor', 'label' => 'Flavor', 'type' => 'text', 'required' => false],
            ['key' => 'pack_size', 'label' => 'Pack Size', 'type' => 'text', 'required' => true],
            ['key' => 'quantity', 'label' => 'Quantity', 'type' => 'text', 'required' => false],
        ],
        'Pet Care' => [
            ['key' => 'size', 'label' => 'Size', 'type' => 'text', 'required' => false],
            ['key' => 'flavor', 'label' => 'Flavor', 'type' => 'text', 'required' => false],
            ['key' => 'pack_quantity', 'label' => 'Pack Quantity', 'type' => 'text', 'required' => false],
            ['key' => 'breed_suitability', 'label' => 'Breed / Pet Suitability', 'type' => 'text', 'required' => false],
        ],
        'Toys & Games' => [
            ['key' => 'age_group', 'label' => 'Age Group', 'type' => 'text', 'required' => true],
            ['key' => 'size', 'label' => 'Size', 'type' => 'text', 'required' => false],
            ['key' => 'color', 'label' => 'Color', 'type' => 'text', 'required' => false],
            ['key' => 'design', 'label' => 'Design', 'type' => 'text', 'required' => false],
        ],
        'Stationery Needs' => [
            ['key' => 'color', 'label' => 'Color', 'type' => 'text', 'required' => false],
            ['key' => 'size', 'label' => 'Size', 'type' => 'text', 'required' => false],
            ['key' => 'quantity', 'label' => 'Quantity', 'type' => 'text', 'required' => false],
            ['key' => 'design', 'label' => 'Design', 'type' => 'text', 'required' => false],
        ],
        'Print Store' => [
            ['key' => 'size', 'label' => 'Size', 'type' => 'text', 'required' => true],
            ['key' => 'paper_type', 'label' => 'Paper Type', 'type' => 'text', 'required' => true],
            ['key' => 'color', 'label' => 'Color', 'type' => 'text', 'required' => false],
            ['key' => 'finish', 'label' => 'Finish', 'type' => 'text', 'required' => false],
        ],
        'Books' => [
            ['key' => 'format', 'label' => 'Format', 'type' => 'text', 'required' => true],
            ['key' => 'edition', 'label' => 'Edition', 'type' => 'text', 'required' => false],
            ['key' => 'language', 'label' => 'Language', 'type' => 'text', 'required' => true],
        ],
        'Magazines' => [
            ['key' => 'edition', 'label' => 'Edition', 'type' => 'text', 'required' => true],
            ['key' => 'language', 'label' => 'Language', 'type' => 'text', 'required' => true],
            ['key' => 'subscription_type', 'label' => 'Subscription Type', 'type' => 'text', 'required' => false],
        ],
        'E-Gift Cards' => [
            ['key' => 'denomination', 'label' => 'Denomination', 'type' => 'text', 'required' => true],
            ['key' => 'design', 'label' => 'Design', 'type' => 'text', 'required' => false],
        ],
        'Rakhi Gifts' => [
            ['key' => 'design', 'label' => 'Design', 'type' => 'text', 'required' => true],
            ['key' => 'size', 'label' => 'Size', 'type' => 'text', 'required' => false],
            ['key' => 'package_contents', 'label' => 'Package Contents', 'type' => 'text', 'required' => false],
        ],
        'Sweet Tooth' => [
            ['key' => 'flavor', 'label' => 'Flavor', 'type' => 'text', 'required' => false],
            ['key' => 'weight', 'label' => 'Weight (kg)', 'type' => 'number', 'required' => true, 'minimum' => 0.01, 'unit' => 'kg'],
            ['key' => 'pack_size', 'label' => 'Pack Size', 'type' => 'text', 'required' => false],
        ],
        'Dry Fruits, Masala & Oil' => [
            ['key' => 'weight', 'label' => 'Weight (kg)', 'type' => 'number', 'required' => true, 'minimum' => 0.01, 'unit' => 'kg'],
            ['key' => 'pack_size', 'label' => 'Pack Size', 'type' => 'text', 'required' => false],
            ['key' => 'grade', 'label' => 'Grade', 'type' => 'text', 'required' => false],
            ['key' => 'flavor', 'label' => 'Flavor', 'type' => 'text', 'required' => false],
        ],
        'Cleaning Essentials' => [
            ['key' => 'size', 'label' => 'Size / Volume', 'type' => 'text', 'required' => true],
            ['key' => 'fragrance', 'label' => 'Fragrance', 'type' => 'text', 'required' => false],
            ['key' => 'pack_quantity', 'label' => 'Pack Quantity', 'type' => 'text', 'required' => false],
        ],
        'Chicken, Meat & Fish' => [
            ['key' => 'cut', 'label' => 'Cut / Type', 'type' => 'text', 'required' => true],
            ['key' => 'weight', 'label' => 'Weight (kg)', 'type' => 'number', 'required' => true, 'minimum' => 0.01, 'unit' => 'kg'],
            ['key' => 'packaging', 'label' => 'Packaging', 'type' => 'text', 'required' => false],
        ],
        'Atta, Rice & Dal' => [
            ['key' => 'weight', 'label' => 'Weight (kg)', 'type' => 'number', 'required' => true, 'minimum' => 0.01, 'unit' => 'kg'],
            ['key' => 'grade', 'label' => 'Grade / Quality', 'type' => 'text', 'required' => false],
            ['key' => 'variety', 'label' => 'Variety', 'type' => 'text', 'required' => true],
        ],
        'Vegetables & Fruits' => [
            ['key' => 'weight', 'label' => 'Weight (kg)', 'type' => 'number', 'required' => true, 'minimum' => 0.01, 'unit' => 'kg'],
            ['key' => 'grade', 'label' => 'Grade / Quality', 'type' => 'text', 'required' => false],
            ['key' => 'pack_size', 'label' => 'Pack Size', 'type' => 'text', 'required' => false],
        ],
    ];

    public static function fields(string $categoryName): array
    {
        return self::CONFIG[$categoryName] ?? [];
    }

    public static function hasVariantFields(string $categoryName): bool
    {
        return self::fields($categoryName) !== [];
    }

    public static function validate(string $categoryName, array $attributes): array
    {
        $cleaned = [];
        foreach (self::fields($categoryName) as $field) {
            $value = trim((string)($attributes[$field['key']] ?? ''));
            if ($field['required'] && $value === '') {
                throw new InvalidArgumentException(
                    'Enter ' . $field['label'] . ' for this product variant.'
                );
            }
            if (strlen($value) > 100) {
                throw new InvalidArgumentException(
                    $field['label'] . ' must be 100 characters or fewer.'
                );
            }
            if (($field['type'] ?? 'text') === 'number') {
                $number = filter_var($value, FILTER_VALIDATE_FLOAT);
                $minimum = (float)($field['minimum'] ?? 0);
                if ($number === false || $number < $minimum) {
                    $unit = isset($field['unit']) ? ' ' . $field['unit'] : '';
                    throw new InvalidArgumentException(
                        $field['label'] . ' must be at least ' . number_format($minimum, 2) . $unit . '.'
                    );
                }
            }
            if ($value !== '') {
                $cleaned[$field['key']] = $value;
            }
        }
        return $cleaned;
    }

    public static function productType(string $categoryName, array $attributes): string
    {
        $parts = [];
        foreach (self::fields($categoryName) as $field) {
            $value = trim((string)($attributes[$field['key']] ?? ''));
            if ($value !== '') {
                $unit = isset($field['unit']) ? ' ' . $field['unit'] : '';
                $parts[] = $field['label'] . ': ' . $value . $unit;
            }
        }
        return implode(' · ', $parts);
    }
}
