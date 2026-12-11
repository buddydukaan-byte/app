<?php

require_once __DIR__ . '/../src/Database.php';

$pdo = Database::getConnection();
$expected = [
    'product_catalog' => ['product_category_id', 'product_type_id'],
    'product_types' => ['product_category_id'],
    'products' => ['product_type_id', 'packaging_charge_enabled', 'packaging_charge'],
];
foreach ($expected as $table => $columns) {
    $statement = $pdo->prepare(
        'SELECT column_name FROM information_schema.columns
         WHERE table_schema = current_schema() AND table_name = ?'
    );
    $statement->execute([$table]);
    $actual = $statement->fetchAll(PDO::FETCH_COLUMN);
    foreach ($columns as $column) {
        if (!in_array($column, $actual, true)) {
            throw new RuntimeException($table . '.' . $column . ' is missing.');
        }
    }
}
echo "Product hierarchy schema verified.\n";
