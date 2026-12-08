<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use MongoDB\Operation\FindOneAndUpdate;

class DocumentNumberService
{
    public function next(string $sequence, string $prefix): string
    {
        $year = now()->year;
        $key = $sequence.':'.$year;

        $collection = DB::connection('mongodb')->getMongoDB()->selectCollection('counters');

        $document = $collection->findOneAndUpdate(
            ['_id' => $key],
            ['$inc' => ['value' => 1]],
            [
                'upsert' => true,
                'returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER,
            ]
        );

        if ($document === null) {
            $document = $collection->findOne(['_id' => $key]);
        }

        $value = is_array($document)
            ? (int) ($document['value'] ?? 1)
            : (int) ($document->value ?? 1);

        return sprintf('%s-%d-%04d', $prefix, $year, $value);
    }
}
