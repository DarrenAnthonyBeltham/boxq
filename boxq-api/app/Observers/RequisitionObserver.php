<?php

namespace App\Observers;

use App\Models\AuditLog;
use App\Models\Requisition;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

class RequisitionObserver
{
    private const REDACTED_FIELDS = [
        'approval_token',
        'approval_token_expires_at',
        'vendor_account_number',
        'vendor_bank_code',
    ];

    public function created(Requisition $requisition): void
    {
        $this->log($requisition, 'Created', [
            'new' => Arr::except($requisition->toArray(), self::REDACTED_FIELDS),
        ]);
    }

    public function updated(Requisition $requisition): void
    {
        $changes = Arr::except($requisition->getDirty(), [
            'updated_at',
            ...self::REDACTED_FIELDS,
        ]);

        if ($changes === []) {
            return;
        }

        $original = $requisition->getOriginal();
        $logData = [];

        foreach ($changes as $key => $value) {
            $logData[$key] = [
                'old' => $original[$key] ?? null,
                'new' => $value,
            ];
        }

        $this->log($requisition, 'Updated', $logData);
    }

    public function deleted(Requisition $requisition): void
    {
        $this->log($requisition, 'Deleted', [
            'old' => Arr::except($requisition->toArray(), self::REDACTED_FIELDS),
        ]);
    }

    private function log(Requisition $requisition, string $action, array $changes): void
    {
        $user = Auth::user();

        AuditLog::create([
            'requisition_id' => (string) $requisition->getKey(),
            'user_id' => $user ? (string) $user->getKey() : 'system',
            'user_name' => $user ? $user->name : 'System',
            'action' => $action,
            'changes' => $changes,
            'ip_address' => Request::ip(),
        ]);
    }
}
