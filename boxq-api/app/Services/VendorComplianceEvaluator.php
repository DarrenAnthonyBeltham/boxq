<?php

namespace App\Services;

use App\Models\Vendor;
use Carbon\Carbon;

class VendorComplianceEvaluator
{
    /**
     * Evaluate KYC document compliance (NPWP, SIUP/NIB, Bank Letter) and expiry state.
     *
     * @param  array<int, array<string, mixed>>  $documents
     * @return array<string, mixed>
     */
    public function evaluate(array $documents, ?Carbon $asOf = null, int $warningDays = 30): array
    {
        $today = ($asOf ? $asOf->copy() : now())->startOfDay();
        $warnCutoff = $today->copy()->addDays(max(1, $warningDays));

        $hasNpwp = false;
        $hasBusinessLicense = false; // siup or nib
        $hasBankLetter = false;

        $expiredDocs = [];
        $expiringSoonDocs = [];
        $rejectedDocs = [];
        $verifiedCount = 0;

        foreach ($documents as $doc) {
            $type = strtolower((string) ($doc['type'] ?? 'other'));
            $status = strtolower((string) ($doc['status'] ?? 'pending'));
            $expiresAt = ! empty($doc['expires_at']) ? Carbon::parse((string) $doc['expires_at'])->startOfDay() : null;

            $isExpired = $expiresAt !== null && $expiresAt->lt($today);
            $isExpiringSoon = $expiresAt !== null && ! $isExpired && $expiresAt->lte($warnCutoff);

            if ($isExpired) {
                $expiredDocs[] = [
                    'id' => $doc['id'] ?? null,
                    'type' => $type,
                    'document_number' => $doc['document_number'] ?? null,
                    'expires_at' => $expiresAt->toDateString(),
                ];
            } elseif ($isExpiringSoon) {
                $expiringSoonDocs[] = [
                    'id' => $doc['id'] ?? null,
                    'type' => $type,
                    'document_number' => $doc['document_number'] ?? null,
                    'expires_at' => $expiresAt->toDateString(),
                    'days_remaining' => (int) $today->diffInDays($expiresAt),
                ];
            }

            if ($status === 'rejected') {
                $rejectedDocs[] = $type;

                continue;
            }

            if ($status === 'verified' && ! $isExpired) {
                $verifiedCount++;
                if ($type === 'npwp') {
                    $hasNpwp = true;
                } elseif (in_array($type, ['siup', 'nib'], true)) {
                    $hasBusinessLicense = true;
                } elseif ($type === 'bank_letter') {
                    $hasBankLetter = true;
                }
            }
        }

        $missing = [];
        if (! $hasNpwp) {
            $missing[] = 'npwp';
        }
        if (! $hasBusinessLicense) {
            $missing[] = 'siup_or_nib';
        }
        if (! $hasBankLetter) {
            $missing[] = 'bank_letter';
        }

        $complianceStatus = match (true) {
            $expiredDocs !== [] || $rejectedDocs !== [] => Vendor::COMPLIANCE_NON_COMPLIANT,
            $missing !== [] => Vendor::COMPLIANCE_INCOMPLETE,
            $expiringSoonDocs !== [] => Vendor::COMPLIANCE_EXPIRING_SOON,
            default => Vendor::COMPLIANCE_COMPLIANT,
        };

        return [
            'compliance_status' => $complianceStatus,
            'missing_required' => $missing,
            'expired_documents' => $expiredDocs,
            'expiring_soon_documents' => $expiringSoonDocs,
            'rejected_documents' => $rejectedDocs,
            'verified_count' => $verifiedCount,
            'required_total' => 3,
        ];
    }
}
