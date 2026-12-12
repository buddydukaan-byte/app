<?php

require_once __DIR__ . '/GoogleDriveFileLink.php';

final class ShopBusinessDocuments
{
    public const COMMON_DOCUMENTS = [
        'gst_certificate' => [
            'label' => 'GST Registration Certificate (if applicable)',
            'required' => false,
        ],
        'trade_licence' => [
            'label' => 'Shop / Trade Licence (if applicable)',
            'required' => false,
        ],
        'other_compliance_document' => [
            'label' => 'Other Applicable Licence / Certificate',
            'required' => false,
        ],
    ];

    public const CATEGORY_DOCUMENTS = [
        'grocery' => [
            'fssai_licence' => ['label' => 'FSSAI Registration / Licence', 'required' => true],
            'weighing_scale_verification' => ['label' => 'Weighing Scale Verification (if applicable)', 'required' => false],
        ],
        'supermarket' => [
            'fssai_licence' => ['label' => 'FSSAI Registration / Licence', 'required' => true],
            'weighing_scale_verification' => ['label' => 'Weighing Scale Verification (if applicable)', 'required' => false],
        ],
        'pharmacy' => [
            'retail_drug_licence' => ['label' => 'Retail Drug Licence', 'required' => true],
            'pharmacist_registration' => ['label' => 'Registered Pharmacist Certificate', 'required' => true],
        ],
        'bakery' => [
            'fssai_licence' => ['label' => 'FSSAI Registration / Licence', 'required' => true],
        ],
        'dairy' => [
            'fssai_licence' => ['label' => 'FSSAI Registration / Licence', 'required' => true],
            'weighing_scale_verification' => ['label' => 'Weighing Scale Verification (if applicable)', 'required' => false],
        ],
        'fruits_vegetables' => [
            'fssai_licence' => ['label' => 'FSSAI Registration / Licence', 'required' => true],
            'weighing_scale_verification' => ['label' => 'Weighing Scale Verification (if applicable)', 'required' => false],
        ],
        'electronics' => [],
        'clothing' => [],
        'hardware' => [],
        'stationery' => [],
        'other' => [],
    ];

    public static function documentsForCategory(string $category): array
    {
        return array_merge(
            self::COMMON_DOCUMENTS,
            self::CATEGORY_DOCUMENTS[$category] ?? []
        );
    }

    public static function decode($documents): array
    {
        if (is_string($documents)) {
            $decoded = json_decode($documents, true);
            return is_array($decoded) ? $decoded : [];
        }

        return is_array($documents) ? $documents : [];
    }

    public static function forPublicDisplay(string $category, $storedDocuments): array
    {
        $storedDocuments = self::decode($storedDocuments);
        $publicDocuments = [];
        foreach (self::documentsForCategory($category) as $key => $definition) {
            $storedDocument = $storedDocuments[$key] ?? null;
            if (!is_array($storedDocument) || !is_string($storedDocument['drive_url'] ?? null)) {
                continue;
            }

            try {
                $validatedDocument = self::parseDriveLink($storedDocument['drive_url']);
            } catch (InvalidArgumentException $exception) {
                error_log('Ignoring invalid stored business document link for key: ' . $key);
                continue;
            }

            $publicDocuments[] = [
                'label' => $definition['label'],
                'drive_url' => $validatedDocument['drive_url'],
                'preview_url' => $validatedDocument['preview_url'],
            ];
        }

        return $publicDocuments;
    }

    public static function mergeSubmitted($existing, $submitted): array
    {
        if (!is_array($submitted)) {
            throw new InvalidArgumentException('Business document links must be submitted as a list.');
        }

        $allowedKeys = [];
        foreach (self::COMMON_DOCUMENTS as $key => $_definition) {
            $allowedKeys[$key] = true;
        }
        foreach (self::CATEGORY_DOCUMENTS as $categoryDocuments) {
            foreach ($categoryDocuments as $key => $_definition) {
                $allowedKeys[$key] = true;
            }
        }

        $documents = self::decode($existing);
        foreach ($submitted as $key => $link) {
            if (!is_string($key) || !isset($allowedKeys[$key]) || !is_string($link)) {
                throw new InvalidArgumentException('A business document link is invalid.');
            }

            $link = trim($link);
            if ($link === '') {
                unset($documents[$key]);
                continue;
            }
            $documents[$key] = self::parseDriveLink($link);
        }

        return $documents;
    }

    public static function parseDriveLink(string $link): array
    {
        $driveFile = GoogleDriveFileLink::parse($link);
        $fileId = $driveFile['file_id'];
        $resourceKey = $driveFile['resource_key'];

        return [
            'drive_url' => GoogleDriveFileLink::viewUrl($fileId, $resourceKey),
            'preview_url' => GoogleDriveFileLink::imageProxyUrl($fileId, $resourceKey),
        ];
    }

    public static function encodeForStorage(array $documents): string
    {
        return json_encode((object)$documents, JSON_THROW_ON_ERROR);
    }

    public static function ensureSchema(PDO $pdo): void
    {
        $pdo->exec(
            "ALTER TABLE shops
             ADD COLUMN IF NOT EXISTS business_documents JSONB NOT NULL DEFAULT '{}'::jsonb
             CHECK (jsonb_typeof(business_documents) = 'object')"
        );
    }
}
