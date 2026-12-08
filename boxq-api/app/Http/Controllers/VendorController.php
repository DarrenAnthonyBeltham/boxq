<?php

namespace App\Http\Controllers;

use App\Http\Requests\Vendor\StoreVendorRequest;
use App\Http\Requests\Vendor\UpdateVendorRequest;
use App\Http\Resources\VendorResource;
use App\Models\Vendor;
use Illuminate\Http\Request;

class VendorController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Vendor::class);

        $query = Vendor::query()->orderBy('name');

        if (! $request->boolean('include_inactive')) {
            $query->where('is_active', '!=', false);
        }

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('tax_id', 'like', "%{$search}%");
            });
        }

        return VendorResource::collection($query->get())->resolve();
    }

    public function store(StoreVendorRequest $request)
    {
        $vendor = Vendor::create([
            ...$request->validated(),
            'is_active' => $request->validated('is_active') ?? true,
        ]);

        return response()->json(new VendorResource($vendor), 201);
    }

    public function show(Vendor $vendor): VendorResource
    {
        $this->authorize('view', $vendor);

        return new VendorResource($vendor);
    }

    public function update(UpdateVendorRequest $request, Vendor $vendor): VendorResource
    {
        $vendor->fill($request->validated());
        $vendor->save();

        return new VendorResource($vendor);
    }

    public function destroy(Vendor $vendor)
    {
        $this->authorize('delete', $vendor);

        $vendor->is_active = false;
        $vendor->save();

        return response()->json(null, 204);
    }
}
