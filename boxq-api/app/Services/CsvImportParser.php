<?php

namespace App\Services;

class CsvImportParser
{
    /**
     * Parse raw CSV content into validated vendor rows and row-level errors.
     *
     * @return array{valid: array<int, array<string, mixed>>, errors: array<int, array{row: int, message: string}>}
     */
    public function parseVendors(string $csvContent): array
    {
        $rows = $this->readAssocRows($csvContent);
        $valid = [];
        $errors = [];

        foreach ($rows as $idx => $row) {
            $lineNo = $idx + 2;
            $name = trim((string) ($row['name'] ?? ''));
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            $taxId = trim((string) ($row['tax_id'] ?? ''));
            $terms = trim((string) ($row['payment_terms'] ?? 'Net 30')) ?: 'Net 30';
            $address = trim((string) ($row['address'] ?? 'N/A')) ?: 'N/A';

            if ($name === '' || $email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL) || $taxId === '') {
                $errors[] = [
                    'row' => $lineNo,
                    'message' => 'Missing or invalid required column (name, valid email, tax_id).',
                ];

                continue;
            }

            $valid[] = [
                'name' => strip_tags($name),
                'email' => $email,
                'tax_id' => strip_tags($taxId),
                'payment_terms' => strip_tags($terms),
                'address' => strip_tags($address),
                'is_active' => true,
            ];
        }

        return ['valid' => $valid, 'errors' => $errors];
    }

    /**
     * Parse raw CSV content into validated product rows and row-level errors.
     *
     * @return array{valid: array<int, array<string, mixed>>, errors: array<int, array{row: int, message: string}>}
     */
    public function parseProducts(string $csvContent): array
    {
        $rows = $this->readAssocRows($csvContent);
        $valid = [];
        $errors = [];

        foreach ($rows as $idx => $row) {
            $lineNo = $idx + 2;
            $name = trim((string) ($row['name'] ?? ''));
            $sku = strtoupper(trim((string) ($row['sku'] ?? '')));
            $category = trim((string) ($row['category'] ?? 'General')) ?: 'General';
            $price = isset($row['price']) && is_numeric($row['price']) ? (float) $row['price'] : -1.0;
            $description = trim((string) ($row['description'] ?? ''));

            if ($name === '' || $sku === '' || $price < 0) {
                $errors[] = [
                    'row' => $lineNo,
                    'message' => 'Missing or invalid required column (name, sku, non-negative price).',
                ];

                continue;
            }

            $valid[] = [
                'name' => strip_tags($name),
                'sku' => strip_tags($sku),
                'category' => strip_tags($category),
                'price' => round($price, 2),
                'description' => strip_tags($description),
                'is_active' => true,
            ];
        }

        return ['valid' => $valid, 'errors' => $errors];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function readAssocRows(string $csvContent): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', trim($csvContent)) ?? '';
        if ($content === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];
        if (count($lines) < 2) {
            return [];
        }

        $headers = array_map(fn ($h) => strtolower(trim((string) $h)), str_getcsv(array_shift($lines)));
        $assoc = [];

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $values = str_getcsv($line);
            $row = [];
            foreach ($headers as $i => $h) {
                $row[$h] = isset($values[$i]) ? trim((string) $values[$i]) : '';
            }
            $assoc[] = $row;
        }

        return $assoc;
    }
}
