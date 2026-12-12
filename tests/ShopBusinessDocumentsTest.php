<?php

require_once __DIR__ . '/../src/ShopBusinessDocuments.php';

$document = ShopBusinessDocuments::parseDriveLink(
    'https://drive.google.com/file/d/abc_123/view?resourcekey=key_123'
);
if (
    $document['drive_url'] !== 'https://drive.google.com/file/d/abc_123/view?resourcekey=key_123'
    || strpos($document['preview_url'], 'id=abc_123') === false
    || strpos($document['preview_url'], 'resourcekey=key_123') === false
) {
    throw new RuntimeException('Google Drive document link was not normalized correctly.');
}

$productImage = GoogleDriveFileLink::parse(
    'https://drive.google.com/file/d/image_123/view?resourcekey=key_123',
    'product_image'
);
if (
    GoogleDriveFileLink::thumbnailUrl($productImage['file_id'], $productImage['resource_key'])
        !== 'https://drive.google.com/thumbnail?id=image_123&sz=w1000&resourcekey=key_123'
) {
    throw new RuntimeException('The shared Drive link helper changed product image URLs.');
}

$documents = ShopBusinessDocuments::mergeSubmitted([], [
    'fssai_licence' => 'https://drive.google.com/open?id=fssai_123',
    'gst_certificate' => '',
]);
if (
    !isset($documents['fssai_licence']['drive_url'])
    || isset($documents['gst_certificate'])
) {
    throw new RuntimeException('Business document links were not saved or removed correctly.');
}

if (ShopBusinessDocuments::encodeForStorage([]) !== '{}') {
    throw new RuntimeException('Empty business documents must be stored as a JSON object.');
}

$visibleDocuments = ShopBusinessDocuments::forPublicDisplay('pharmacy', [
    'fssai_licence' => ['drive_url' => 'https://drive.google.com/file/d/old_fssai/view'],
    'retail_drug_licence' => ['drive_url' => 'https://drive.google.com/file/d/drug_licence/view'],
    'gst_certificate' => ['drive_url' => 'https://drive.google.com/file/d/gst_certificate/view'],
]);
if (
    count($visibleDocuments) !== 2
    || $visibleDocuments[0]['label'] !== 'GST Registration Certificate (if applicable)'
    || $visibleDocuments[1]['label'] !== 'Retail Drug Licence'
) {
    throw new RuntimeException('Only the current category and common documents should appear publicly.');
}

foreach ([
    'http://drive.google.com/file/d/abc123/view',
    'https://example.com/file/d/abc123/view',
    'https://drive.google.com/file/d/abc123/view?resourcekey=bad%2Fkey',
] as $invalidLink) {
    $rejected = false;
    try {
        ShopBusinessDocuments::parseDriveLink($invalidLink);
    } catch (InvalidArgumentException $exception) {
        $rejected = true;
    }
    if (!$rejected) {
        throw new RuntimeException('An invalid business document link was accepted.');
    }
}

if (
    empty(ShopBusinessDocuments::CATEGORY_DOCUMENTS['pharmacy']['retail_drug_licence']['required'])
    || empty(ShopBusinessDocuments::CATEGORY_DOCUMENTS['grocery']['fssai_licence']['required'])
    || ShopBusinessDocuments::CATEGORY_DOCUMENTS['electronics'] !== []
) {
    throw new RuntimeException('Category-specific business document requirements are incorrect.');
}

echo "ShopBusinessDocuments test passed.\n";
