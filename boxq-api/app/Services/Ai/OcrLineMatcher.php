<?php

namespace App\Services\Ai;

class OcrLineMatcher
{
    /**
     * Extract Mindee fields + line items with confidence scores and auto-match to PO lines.
     *
     * @param  array<string, mixed>  $mindeeFields
     * @param  array<int, array<string, mixed>>  $poLines
     * @return array<string, mixed>
     */
    public function extractAndMatch(array $mindeeFields, array $poLines = []): array
    {
        $amount = $mindeeFields['total_amount']['value'] ?? $mindeeFields['total_net']['value'] ?? null;
        $amountConf = (float) ($mindeeFields['total_amount']['confidence'] ?? $mindeeFields['total_net']['confidence'] ?? 0.9);
        $vendorName = $mindeeFields['supplier_name']['value'] ?? $mindeeFields['vendor_name']['value'] ?? null;
        $vendorConf = (float) ($mindeeFields['supplier_name']['confidence'] ?? $mindeeFields['vendor_name']['confidence'] ?? 0.9);
        $taxAmount = $mindeeFields['total_tax']['value'] ?? $mindeeFields['tax_amount']['value'] ?? null;
        $invoiceNumber = $mindeeFields['invoice_number']['value'] ?? null;
        $dueDate = $mindeeFields['due_date']['value'] ?? null;

        $rawItems = $mindeeFields['line_items']['items'] ?? $mindeeFields['line_items'] ?? [];
        $extractedLines = [];

        if (is_array($rawItems)) {
            foreach ($rawItems as $idx => $item) {
                $desc = (string) ($item['description'] ?? $item['fields']['description']['value'] ?? $item['name'] ?? 'Line '.($idx + 1));
                $qty = (float) ($item['quantity'] ?? $item['fields']['quantity']['value'] ?? 1);
                $unitPrice = (float) ($item['unit_price'] ?? $item['fields']['unit_price']['value'] ?? $item['total_amount'] ?? 0);
                $conf = (float) ($item['confidence'] ?? $item['fields']['description']['confidence'] ?? 0.85);

                $match = $this->bestPoLineMatch($desc, $poLines);

                $extractedLines[] = [
                    'description' => $desc,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'confidence' => round($conf, 2),
                    'needs_review' => $conf < 0.80,
                    'matched_po_line_id' => $match['line_id'] ?? null,
                    'matched_po_line_name' => $match['name'] ?? null,
                    'match_score' => $match['score'] ?? 0.0,
                ];
            }
        }

        return [
            'amount' => $amount,
            'vendor_name' => $vendorName,
            'tax_amount' => $taxAmount,
            'invoice_number' => $invoiceNumber,
            'due_date' => $dueDate,
            'confidences' => [
                'amount' => round($amountConf, 2),
                'vendor_name' => round($vendorConf, 2),
            ],
            'low_confidence_fields' => array_values(array_filter([
                $amountConf < 0.80 ? 'amount' : null,
                $vendorConf < 0.80 ? 'vendor_name' : null,
            ])),
            'line_items' => $extractedLines,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $poLines
     * @return array{line_id?: string, name?: string, score: float}
     */
    private function bestPoLineMatch(string $description, array $poLines): array
    {
        if ($poLines === [] || trim($description) === '') {
            return ['score' => 0.0];
        }

        $best = ['score' => 0.0];
        $normDesc = strtolower(trim($description));

        foreach ($poLines as $idx => $poLine) {
            $name = strtolower(trim((string) ($poLine['name'] ?? '')));
            if ($name === '') {
                continue;
            }
            similar_text($normDesc, $name, $pct);
            $score = round($pct / 100, 2);

            if ($score > $best['score'] && $score >= 0.45) {
                $best = [
                    'line_id' => (string) ($poLine['line_id'] ?? ('line_'.$idx)),
                    'name' => (string) $poLine['name'],
                    'score' => $score,
                ];
            }
        }

        return $best;
    }
}
