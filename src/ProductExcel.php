<?php

final class ProductExcel
{
    public const HEADERS = [
        'category',
        'product_name',
        'product_type',
        'selling_price',
        'purchase_price',
        'mrp',
        'stock_quantity',
        'unit',
        'description',
        'featured',
        'hsn_code',
        'hsn_description',
        'gst_rate',
    ];

    public static function createTemplate(PDO $pdo, int $categoryId): string
    {
        $categoryStatement = $pdo->prepare(
            'SELECT id, name FROM product_categories WHERE id = ?'
        );
        $categoryStatement->execute([$categoryId]);
        $category = $categoryStatement->fetch(PDO::FETCH_ASSOC);
        if (!$category) {
            throw new InvalidArgumentException('Choose a valid category for the Excel template.');
        }
        $categories = [$category];
        $categoryProducts = [];
        $categoryTypes = [];

        $typeStatement = $pdo->prepare(
            'SELECT id, name FROM product_types
             WHERE product_category_id = ? AND is_active = TRUE
             ORDER BY LOWER(name), id'
        );
        $typeStatement->execute([$categoryId]);
        $categoryTypes[$categoryId] = $typeStatement->fetchAll(PDO::FETCH_ASSOC);

        $productStatement = $pdo->prepare(
            'SELECT name FROM product_catalog
             WHERE product_category_id = ? AND product_type_id = ?
             ORDER BY LOWER(name), id'
        );
        foreach ($categoryTypes[$categoryId] as $type) {
            $productStatement->execute([$categoryId, (int)$type['id']]);
            $categoryProducts[(int)$type['id']] = array_column(
                $productStatement->fetchAll(PDO::FETCH_ASSOC),
                'name'
            );
        }

        $path = tempnam(sys_get_temp_dir(), 'bd-product-template-');
        if ($path === false) {
            throw new RuntimeException('Could not create the Excel template.');
        }
        $xlsxPath = $path . '.xlsx';
        rename($path, $xlsxPath);

        $zip = new ZipArchive();
        if ($zip->open($xlsxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the Excel template archive.');
        }
        $zip->addFromString('[Content_Types].xml', self::contentTypesXml());
        $zip->addFromString('_rels/.rels', self::rootRelationshipsXml());
        $zip->addFromString('docProps/app.xml', self::appPropertiesXml());
        $zip->addFromString('docProps/core.xml', self::corePropertiesXml());
        $zip->addFromString('xl/workbook.xml', self::workbookXml(
            $categories,
            $categoryProducts,
            $categoryTypes
        ));
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelationshipsXml());
        $zip->addFromString('xl/styles.xml', self::stylesXml());
        $zip->addFromString(
            'xl/worksheets/sheet1.xml',
            self::productsWorksheetXml($categories, $categoryProducts, $categoryTypes)
        );
        $zip->addFromString('xl/worksheets/sheet2.xml', self::listsWorksheetXml(
            $categories,
            $categoryProducts,
            $categoryTypes
        ));
        $zip->close();

        return $xlsxPath;
    }

    public static function readRows(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException('Upload a valid .xlsx file.');
        }
        $sharedStringsXml = $zip->getFromName('xl/sharedStrings.xml');
        $worksheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        if ($worksheetXml === false) {
            throw new InvalidArgumentException('The Excel file does not contain the Products sheet.');
        }

        $sharedStrings = [];
        if ($sharedStringsXml !== false) {
            $sharedDocument = self::xmlDocument($sharedStringsXml);
            foreach ($sharedDocument->getElementsByTagName('si') as $item) {
                $sharedStrings[] = self::richText($item);
            }
        }

        $worksheet = self::xmlDocument($worksheetXml);
        $rows = [];
        foreach ($worksheet->getElementsByTagName('row') as $rowNode) {
            $rowNumber = (int)$rowNode->getAttribute('r');
            if ($rowNumber < 1) {
                continue;
            }
            $row = [];
            foreach ($rowNode->getElementsByTagName('c') as $cellNode) {
                $reference = $cellNode->getAttribute('r');
                if (!preg_match('/^([A-Z]+)(\d+)$/', $reference, $matches)) {
                    continue;
                }
                $columnIndex = self::columnIndex($matches[1]);
                $valueNode = $cellNode->getElementsByTagName('v')->item(0);
                $type = $cellNode->getAttribute('t');
                if ($type === 's' && $valueNode !== null) {
                    $value = $sharedStrings[(int)$valueNode->nodeValue] ?? '';
                } elseif ($type === 'inlineStr') {
                    $value = self::richText($cellNode);
                } else {
                    $value = $valueNode === null ? '' : $valueNode->nodeValue;
                }
                $row[$columnIndex] = trim((string)$value);
            }
            if ($rowNumber === 1) {
                $headers = [];
                for ($column = 0; $column < count(self::HEADERS); $column++) {
                    $headers[] = $row[$column] ?? '';
                }
                if ($headers !== self::HEADERS) {
                    throw new InvalidArgumentException(
                        'Use the downloaded Excel template. The worksheet header columns are invalid.'
                    );
                }
                continue;
            }
            if ($row === []) {
                continue;
            }
            $values = [];
            for ($column = 0; $column < count(self::HEADERS); $column++) {
                $values[] = $row[$column] ?? '';
            }
            if (implode('', $values) === '') {
                continue;
            }
            $rows[] = array_combine(self::HEADERS, $values);
            if (count($rows) > 500) {
                throw new InvalidArgumentException('Import no more than 500 products at one time.');
            }
        }
        if ($rows === []) {
            throw new InvalidArgumentException('The Excel file does not contain any products.');
        }
        return $rows;
    }

    private static function xmlDocument(string $xml): DOMDocument
    {
        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new InvalidArgumentException('The Excel file is invalid or damaged.');
        }
        return $document;
    }

    private static function richText(DOMNode $node): string
    {
        $text = '';
        foreach ($node->getElementsByTagName('t') as $textNode) {
            $text .= $textNode->nodeValue;
        }
        return $text;
    }

    private static function columnIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = ($index * 26) + (ord($letter) - 64);
        }
        return $index - 1;
    }

    private static function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
 <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
 <Default Extension="xml" ContentType="application/xml"/>
 <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
 <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
 <Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
 <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
 <Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>
 <Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>
</Types>';
    }

    private static function rootRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
 <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
 <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>
 <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>
</Relationships>';
    }

    private static function appPropertiesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">
 <Application>BuddyDukaan</Application>
</Properties>';
    }

    private static function corePropertiesXml(): string
    {
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
 <dc:title xmlns:dc="http://purl.org/dc/elements/1.1/">BuddyDukaan Product Import Template</dc:title>
 <dc:creator xmlns:dc="http://purl.org/dc/elements/1.1/">BuddyDukaan</dc:creator>
 <dcterms:created xsi:type="dcterms:W3CDTF">' . $timestamp . '</dcterms:created>
</cp:coreProperties>';
    }

    private static function workbookXml(
        array $categories,
        array $categoryProducts,
        array $categoryTypes
    ): string
    {
        $definedNames = [
            'Categories' => "'Lists'!\$A\$2:\$A\$2",
            'TypeOptions' => "'Lists'!\$C\$2:\$C\$" . max(2, count($categoryTypes[$categories[0]['id']] ?? []) + 1),
            'Units' => "'Lists'!\$K\$2:\$K\$7",
            'FeaturedValues' => "'Lists'!\$L\$2:\$L\$3",
        ];
        foreach ($categoryTypes[$categories[0]['id']] ?? [] as $typeIndex => $type) {
            $typeId = (int)$type['id'];
            $productColumn = self::columnName(3 + $typeIndex);
            $productCount = max(1, count($categoryProducts[$typeId] ?? []));
            $definedNames['Category_1_Type_' . $typeId . '_Products'] =
                "'Lists'!$" . $productColumn . '$2:$' . $productColumn . '$' . ($productCount + 1);
        }
        $namesXml = '';
        foreach ($definedNames as $name => $reference) {
            $namesXml .= '<definedName name="' . htmlspecialchars($name, ENT_XML1) . '">' . htmlspecialchars($reference, ENT_XML1) . '</definedName>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
 <sheets>
  <sheet name="Products" sheetId="1" r:id="rId1"/>
  <sheet name="Lists" sheetId="2" r:id="rId2" state="hidden"/>
 </sheets>
 <definedNames>' . $namesXml . '</definedNames>
</workbook>';
    }

    private static function workbookRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
 <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
 <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>
 <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>';
    }

    private static function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
 <fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font></fonts>
 <fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF2563EB"/><bgColor indexed="64"/></patternFill></fill></fills>
 <borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>
 <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
 <cellXfs count="4">
  <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
  <xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment wrapText="1"/></xf>
  <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment wrapText="1"/></xf>
  <xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>
 </cellXfs>
 <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
</styleSheet>';
    }

    private static function productsWorksheetXml(
        array $categories,
        array $categoryProducts,
        array $categoryTypes
    ): string
    {
        $headerCells = '';
        foreach (self::HEADERS as $index => $header) {
            $headerCells .= self::cellXml($index, 1, $header, 's', 1);
        }
        $exampleRows = '';
        if ($categories !== []) {
            $category = $categories[0];
            $categoryId = (int)$category['id'];
            $types = $categoryTypes[$categoryId] ?? [];
            $firstType = $types[0] ?? null;
            $products = $firstType
                ? ($categoryProducts[(int)$firstType['id']] ?? [])
                : [];
            if ($products !== [] && $firstType !== null) {
                $exampleRows = '<row r="2">'
                    . self::cellXml(0, 2, (string)$category['name'], 's')
                    . self::cellXml(1, 2, (string)$products[0], 's')
                    . self::cellXml(2, 2, (string)$firstType['name'], 's')
                    . self::cellXml(3, 2, '0', 'n')
                    . self::cellXml(4, 2, '0', 'n')
                    . self::cellXml(5, 2, '0', 'n')
                    . self::cellXml(6, 2, '0', 'n')
                    . self::cellXml(7, 2, 'pcs', 's')
                    . self::cellXml(8, 2, 'Replace this example with your product details', 's')
                    . self::cellXml(9, 2, 'false', 's')
                    . self::cellXml(10, 2, '', 's', 3)
                    . self::cellXml(11, 2, '', 's')
                    . self::cellXml(12, 2, '', 'n')
                    . '</row>';
            }
        }
        $validations = [
            'A2:A501' => 'Categories',
            'B2:B501' => 'INDIRECT("Category_"&MATCH($A2,Categories,0)&"_Type_"&MATCH($C2,TypeOptions,0)&"_Products")',
            'C2:C501' => 'TypeOptions',
            'H2:H501' => 'Units',
            'J2:J501' => 'FeaturedValues',
        ];
        $validationXml = '';
        foreach ($validations as $range => $formula) {
            $validationXml .= '<dataValidation type="list" errorStyle="information" allowBlank="0" showErrorMessage="1" showInputMessage="1" sqref="' . $range . '"><formula1>' . htmlspecialchars($formula, ENT_XML1) . '</formula1></dataValidation>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
 <sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>
 <cols>
  <col min="1" max="1" width="22" customWidth="1"/><col min="2" max="2" width="28" customWidth="1"/>
  <col min="3" max="3" width="28" customWidth="1"/><col min="4" max="7" width="17" customWidth="1"/>
  <col min="8" max="8" width="13" customWidth="1"/><col min="9" max="9" width="34" customWidth="1"/>
  <col min="10" max="10" width="13" customWidth="1"/><col min="11" max="11" width="16" customWidth="1" style="3"/>
  <col min="12" max="12" width="34" customWidth="1"/><col min="13" max="13" width="13" customWidth="1"/>
 </cols>
 <sheetData><row r="1" ht="30" customHeight="1">' . $headerCells . '</row>' . $exampleRows . '</sheetData>
 <dataValidations count="' . count($validations) . '">' . $validationXml . '</dataValidations>
 <autoFilter ref="A1:M501"/>
</worksheet>';
    }

    private static function listsWorksheetXml(
        array $categories,
        array $categoryProducts,
        array $categoryTypes
    ): string {
        $cellsByRow = [
            1 => [
                0 => self::cellXml(0, 1, 'Categories', 's', 1),
                2 => self::cellXml(2, 1, 'Product Types', 's', 1),
                10 => self::cellXml(10, 1, 'Units', 's', 1),
                11 => self::cellXml(11, 1, 'Featured', 's', 1),
            ],
        ];
        foreach ($categories as $index => $category) {
            $row = $index + 2;
            $categoryId = (int)$category['id'];
            $cellsByRow[$row][0] = self::cellXml(0, $row, (string)$category['name'], 's');
            foreach ($categoryTypes[$categoryId] ?? [] as $typeIndex => $type) {
                $typeId = (int)$type['id'];
                $typeRow = $typeIndex + 2;
                $cellsByRow[$typeRow][2] = self::cellXml(2, $typeRow, (string)$type['name'], 's');
                $productColumn = 3 + $typeIndex;
                $cellsByRow[1][$productColumn] = self::cellXml(
                    $productColumn,
                    1,
                    'Products: ' . (string)$type['name'],
                    's',
                    1
                );
                foreach ($categoryProducts[$typeId] ?? [] as $productIndex => $product) {
                $productRow = $productIndex + 2;
                $cellsByRow[$productRow][$productColumn] = self::cellXml(
                    $productColumn,
                    $productRow,
                    (string)$product,
                    's'
                );
                }
            }
        }
        $units = ['pcs', 'kg', 'g', 'l', 'ml', 'pack'];
        foreach ($units as $index => $unit) {
            $cellsByRow[$index + 2][10] = self::cellXml(10, $index + 2, $unit, 's');
        }
        foreach (['true', 'false'] as $index => $value) {
            $cellsByRow[$index + 2][11] = self::cellXml(11, $index + 2, $value, 's');
        }
        ksort($cellsByRow);
        $rows = [];
        foreach ($cellsByRow as $row => $cells) {
            ksort($cells);
            $rows[] = '<row r="' . $row . '">' . implode('', $cells) . '</row>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
 <sheetData>' . implode('', $rows) . '</sheetData>
</worksheet>';
    }

    private static function cellXml(int $column, int $row, string $value, string $type, int $style = 0): string
    {
        $reference = self::columnName($column) . $row;
        $styleAttribute = $style > 0 ? ' s="' . $style . '"' : '';
        if ($type === 's') {
            return '<c r="' . $reference . '"' . $styleAttribute . ' t="inlineStr"><is><t xml:space="preserve">'
                . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES)
                . '</t></is></c>';
        }
        return '<c r="' . $reference . '"' . $styleAttribute . '><v>' . htmlspecialchars($value, ENT_XML1) . '</v></c>';
    }

    private static function columnName(int $index): string
    {
        $name = '';
        $index++;
        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)) . $name;
            $index = intdiv($index, 26);
        }
        return $name;
    }
}
