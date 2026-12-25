<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class StoreController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $stores = $request->user()->stores()
            ->where('stores.is_active', true)
            ->orderBy('stores.name')
            ->get(['stores.id', 'stores.name', 'stores.code', 'stores.address', 'stores.phone']);

        return response()->json(['status' => true, 'data' => ['stores' => $stores]]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:40', 'alpha_dash', Rule::unique('stores', 'code')],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);

        $store = Store::query()->create($validated + ['is_active' => true]);
        $store->users()->attach($request->user()->id);

        return response()->json([
            'status' => true,
            'message' => 'Store created successfully.',
            'data' => ['store' => $store],
        ], JsonResponse::HTTP_CREATED);
    }

    public function assignUser(Store $store, int $user): JsonResponse
    {
        $targetUser = User::withoutGlobalScope('store-membership')->findOrFail($user);
        $store->users()->syncWithoutDetaching([$targetUser->id]);

        return response()->json([
            'status' => true,
            'message' => 'User assigned to the store.',
            'data' => null,
        ]);
    }

    public function removeUser(Request $request, Store $store, int $user): JsonResponse
    {
        $targetUser = User::withoutGlobalScope('store-membership')->findOrFail($user);
        $membershipCount = $targetUser->stores()->count();

        if ($membershipCount <= 1) {
            return response()->json([
                'status' => false,
                'message' => 'A user must remain assigned to at least one active store.',
                'data' => null,
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $store->users()->detach($targetUser->id);

        return response()->json(['status' => true, 'message' => 'User removed from the store.', 'data' => null]);
    }
}