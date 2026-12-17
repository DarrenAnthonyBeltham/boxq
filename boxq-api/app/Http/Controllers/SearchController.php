<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\Rfq;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $user = $request->user();

        if ($user->isVendor()) {
            return response()->json(['results' => []]);
        }

        if ($q === '' || strlen($q) < 2) {
            return response()->json(['results' => []]);
        }

        $results = [];

        // Requisitions (role-scoped)
        $reqQuery = Requisition::query()->where(function ($b) use ($q) {
            $b->where('requester', 'like', "%{$q}%")
                ->orWhere('department', 'like', "%{$q}%")
                ->orWhere('justification', 'like', "%{$q}%")
                ->orWhere('vendor_account_name', 'like', "%{$q}%");
        });

        if (! $user->isAdmin()) {
            if ($user->isFinance() || $user->isVp()) {
                $reqQuery->where(function ($b) use ($user) {
                    $b->where('status', '!=', Requisition::STATUS_DRAFT)
                        ->orWhere('user_id', (string) $user->getKey());
                });
            } elseif ($user->isManager()) {
                $departments = array_values(array_unique(array_merge([$user->department], $user->delegatedDepartments())));
                $reqQuery->where(function ($b) use ($departments, $user) {
                    $b->where(function ($d) use ($departments) {
                        $d->whereIn('department', $departments)
                            ->where('status', '!=', Requisition::STATUS_DRAFT);
                    })->orWhere('user_id', (string) $user->getKey());
                });
            } else {
                $reqQuery->where('user_id', (string) $user->getKey());
            }
        }

        foreach ($reqQuery->orderBy('created_at', 'desc')->limit(5)->get() as $req) {
            $results[] = [
                'type' => 'Requisition',
                'id' => (string) $req->getKey(),
                'title' => '#'.strtoupper(substr((string) $req->getKey(), -6)).' · '.$req->requester.' ('.$req->department.')',
                'subtitle' => $req->status.' · '.$req->currency.' '.number_format((float) $req->total_price),
                'route' => '/requisition/'.$req->getKey(),
            ];
        }

        // Products (visible to all non-vendors)
        if (! $user->isVendor()) {
            foreach (Product::query()
                ->where(function ($b) use ($q) {
                    $b->where('name', 'like', "%{$q}%")
                        ->orWhere('sku', 'like', "%{$q}%")
                        ->orWhere('category', 'like', "%{$q}%");
                })
                ->limit(5)
                ->get() as $product) {
                $results[] = [
                    'type' => 'Product',
                    'id' => (string) $product->getKey(),
                    'title' => $product->name.' ('.$product->sku.')',
                    'subtitle' => $product->category.' · $'.number_format((float) $product->price, 2),
                    'route' => '/catalog',
                ];
            }
        }

        // Managers, VPs, Finance, Admins can search POs, Vendors, Invoices, RFQs
        if ($user->isAdmin() || $user->isFinance() || $user->isVp() || $user->isManager()) {
            $poQuery = PurchaseOrder::query()
                ->where(function ($b) use ($q) {
                    $b->where('po_number', 'like', "%{$q}%")
                        ->orWhere('vendor_name', 'like', "%{$q}%")
                        ->orWhere('department', 'like', "%{$q}%");
                });

            if ($user->isManager()) {
                $allowedDepts = array_values(array_unique(array_merge([$user->department], $user->delegatedDepartments())));
                $poQuery->whereIn('department', $allowedDepts);
            }

            foreach ($poQuery
                ->orderBy('created_at', 'desc')
                ->limit(5)
                ->get() as $po) {
                $results[] = [
                    'type' => 'Purchase Order',
                    'id' => (string) $po->getKey(),
                    'title' => $po->po_number.' · '.$po->vendor_name,
                    'subtitle' => $po->status.' · '.$po->currency.' '.number_format((float) $po->total_amount, 2),
                    'route' => '/purchase-orders/'.$po->getKey(),
                ];
            }

            foreach (Vendor::query()
                ->where(function ($b) use ($q) {
                    $b->where('name', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%")
                        ->orWhere('tax_id', 'like', "%{$q}%");
                })
                ->limit(5)
                ->get() as $vendor) {
                $results[] = [
                    'type' => 'Vendor',
                    'id' => (string) $vendor->getKey(),
                    'title' => $vendor->name,
                    'subtitle' => ($vendor->status ?: 'approved').' · '.$vendor->email,
                    'route' => '/vendors/'.$vendor->getKey(),
                ];
            }

            $invQuery = Invoice::query()
                ->where(function ($b) use ($q) {
                    $b->where('invoice_number', 'like', "%{$q}%")
                        ->orWhere('vendor_name', 'like', "%{$q}%");
                });

            if ($user->isManager()) {
                $allowedDepts = array_values(array_unique(array_merge([$user->department], $user->delegatedDepartments())));
                $allowedReqIds = Requisition::query()->whereIn('department', $allowedDepts)->pluck('_id')->map(fn ($id) => (string) $id)->all();
                $invQuery->whereIn('requisition_id', $allowedReqIds);
            }

            foreach ($invQuery
                ->limit(5)
                ->get() as $inv) {
                $results[] = [
                    'type' => 'Invoice',
                    'id' => (string) $inv->getKey(),
                    'title' => $inv->invoice_number.' · '.($inv->vendor_name ?: 'Vendor'),
                    'subtitle' => 'Match: '.$inv->match_status,
                    'route' => '/invoices',
                ];
            }

            foreach (Rfq::query()
                ->where(function ($b) use ($q) {
                    $b->where('rfq_number', 'like', "%{$q}%")
                        ->orWhere('title', 'like', "%{$q}%");
                })
                ->limit(5)
                ->get() as $rfq) {
                $results[] = [
                    'type' => 'RFQ',
                    'id' => (string) $rfq->getKey(),
                    'title' => $rfq->rfq_number.' · '.$rfq->title,
                    'subtitle' => strtoupper((string) $rfq->status),
                    'route' => '/rfqs',
                ];
            }
        }

        return response()->json(['results' => $results]);
    }
}
