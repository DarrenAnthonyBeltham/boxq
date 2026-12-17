<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;
use App\Models\Vendor;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

class VendorComplianceService
{
    public function __construct(private readonly VendorComplianceEvaluator $evaluator) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function uploadKycDocument(Vendor $vendor, array $data, ?UploadedFile $file, User $actor): Vendor
    {
        $path = $file ? $file->store('vendor-kyc', config('boxq.attachments.disk')) : null;
        $docs = is_array($vendor->kyc_documents) ? $vendor->kyc_documents : [];

        $docs[] = [
            'id' => (string) Str::uuid(),
            'type' => strtolower((string) $data['type']),
            'document_number' => isset($data['document_number']) ? strip_tags((string) $data['document_number']) : null,
            'file_path' => $path,
            'issued_at' => $data['issued_at'] ?? null,
            'expires_at' => $data['expires_at'] ?? null,
            'status' => ($actor->isAdmin() || $actor->isFinance()) ? 'verified' : 'pending',
            'uploaded_by' => $actor->name,
            'uploaded_at' => now()->toISOString(),
            'verified_by' => ($actor->isAdmin() || $actor->isFinance()) ? $actor->name : null,
            'verified_at' => ($actor->isAdmin() || $actor->isFinance()) ? now()->toISOString() : null,
            'notes' => isset($data['notes']) ? strip_tags((string) $data['notes']) : null,
        ];

        $vendor->kyc_documents = $docs;
        $eval = $this->evaluator->evaluate($docs);
        $vendor->compliance_status = (string) $eval['compliance_status'];
        $vendor->save();

        return $vendor;
    }

    public function reviewKycDocument(Vendor $vendor, string $docId, string $decision, User $actor, ?string $notes = null): Vendor
    {
        if (! in_array($decision, ['verified', 'rejected'], true)) {
            throw new DomainException('Decision must be verified or rejected.');
        }

        $docs = is_array($vendor->kyc_documents) ? $vendor->kyc_documents : [];
        $found = false;

        foreach ($docs as $idx => $doc) {
            if (($doc['id'] ?? null) === $docId) {
                $docs[$idx]['status'] = $decision;
                $docs[$idx]['verified_by'] = $actor->name;
                $docs[$idx]['verified_at'] = now()->toISOString();
                if ($notes !== null) {
                    $docs[$idx]['notes'] = strip_tags($notes);
                }
                $found = true;
                break;
            }
        }

        if (! $found) {
            throw new DomainException('KYC document not found.');
        }

        $vendor->kyc_documents = $docs;
        $eval = $this->evaluator->evaluate($docs);
        $vendor->compliance_status = (string) $eval['compliance_status'];
        $vendor->save();

        return $vendor;
    }

    public function setStatus(Vendor $vendor, string $status, User $actor, ?string $reason = null): Vendor
    {
        if (! in_array($status, Vendor::STATUSES, true)) {
            throw new DomainException("Invalid vendor status '{$status}'.");
        }

        $vendor->status = $status;

        if ($status === Vendor::STATUS_BLOCKED) {
            $vendor->is_active = false;
            $vendor->block_reason = $reason ? strip_tags($reason) : 'Blocked by '.$actor->name;
            $vendor->blocked_by = $actor->name;
            $vendor->blocked_at = now();
        } elseif ($status === Vendor::STATUS_SUSPENDED) {
            $vendor->is_active = false;
        } else {
            $vendor->is_active = true;
            $vendor->block_reason = null;
            if ($status === Vendor::STATUS_PREFERRED && ! $vendor->preferred_since) {
                $vendor->preferred_since = now();
            }
        }

        $vendor->save();

        return $vendor;
    }

    /**
     * Check potential duplicate vendors by email, normalized tax_id, or bank account number.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, array<string, mixed>>
     */
    public function detectDuplicates(array $payload, ?string $excludeVendorId = null): array
    {
        $flags = [];

        if (! empty($payload['email'])) {
            $q = Vendor::query()->where('email', 'regexp', '/^'.preg_quote((string) $payload['email'], '/').'$/i');
            if ($excludeVendorId) {
                $q->where('_id', '!=', $excludeVendorId);
            }
            if ($dup = $q->first()) {
                $flags[] = ['field' => 'email', 'vendor_id' => (string) $dup->getKey(), 'vendor_name' => $dup->name];
            }
        }

        if (! empty($payload['tax_id'])) {
            $norm = Vendor::normalizeTaxId((string) $payload['tax_id']);
            if ($norm !== null) {
                $q = Vendor::query()->where('tax_id_normalized', $norm);
                if ($excludeVendorId) {
                    $q->where('_id', '!=', $excludeVendorId);
                }
                if ($dup = $q->first()) {
                    $flags[] = ['field' => 'tax_id', 'vendor_id' => (string) $dup->getKey(), 'vendor_name' => $dup->name];
                }
            }
        }

        if (! empty($payload['account_number'])) {
            $acct = preg_replace('/\D/', '', (string) $payload['account_number']);
            if ($acct !== '') {
                $q = Vendor::query()->where('bank_accounts.account_number', $acct);
                if ($excludeVendorId) {
                    $q->where('_id', '!=', $excludeVendorId);
                }
                if ($dup = $q->first()) {
                    $flags[] = ['field' => 'bank_account', 'vendor_id' => (string) $dup->getKey(), 'vendor_name' => $dup->name];
                }
            }
        }

        return $flags;
    }

    /**
     * Scan all active vendors for expiring/expired KYC docs and send reminders.
     *
     * @return array<int, array<string, mixed>>
     */
    public function processExpiryReminders(int $warningDays = 30): array
    {
        $alerts = [];
        $admins = User::query()
            ->whereIn('role', [User::ROLE_ADMIN, User::ROLE_FINANCE])
            ->where('is_active', '!=', false)
            ->get();

        foreach (Vendor::query()->where('is_active', '!=', false)->get() as $vendor) {
            $eval = $this->evaluator->evaluate((array) ($vendor->kyc_documents ?? []), null, $warningDays);

            if ($vendor->compliance_status !== $eval['compliance_status']) {
                $vendor->compliance_status = (string) $eval['compliance_status'];
                $vendor->save();
            }

            if ($eval['expired_documents'] !== [] || $eval['expiring_soon_documents'] !== []) {
                $alerts[] = [
                    'vendor_id' => (string) $vendor->getKey(),
                    'vendor_name' => $vendor->name,
                    'compliance_status' => $eval['compliance_status'],
                    'expired' => $eval['expired_documents'],
                    'expiring_soon' => $eval['expiring_soon_documents'],
                ];

                $alertTitle = "Vendor KYC Alert: {$vendor->name}";
                foreach ($admins as $staff) {
                    $alreadyNotified = Notification::query()
                        ->where('user_id', (string) $staff->getKey())
                        ->where('title', $alertTitle)
                        ->where('created_at', '>=', now()->subDays(7))
                        ->exists();
                    if ($alreadyNotified) {
                        continue;
                    }
                    Notification::create([
                        'user_id' => (string) $staff->getKey(),
                        'title' => $alertTitle,
                        'message' => count($eval['expired_documents']).' expired, '.count($eval['expiring_soon_documents']).' expiring within '.$warningDays.' days.',
                        'type' => $eval['expired_documents'] !== [] ? 'danger' : 'warning',
                        'link' => '/vendors/'.$vendor->getKey(),
                        'is_read' => false,
                    ]);
                }
            }
        }

        return $alerts;
    }
}
