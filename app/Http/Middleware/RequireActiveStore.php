<?php

namespace App\Http\Middleware;

use App\Models\Store;
use App\Support\StoreContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireActiveStore
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $stores = $user->stores()->where('stores.is_active', true)->get();
        $requestedId = $request->header('X-Store-Id');

        if ($requestedId === null && $stores->count() === 1) {
            $store = $stores->first();
        } elseif ($requestedId === null) {
            return response()->json([
                'status' => false,
                'message' => 'Select an active store to continue.',
                'data' => null,
            ], Response::HTTP_BAD_REQUEST);
        } else {
            $requestedStoreId = filter_var($requestedId, FILTER_VALIDATE_INT);
            $store = $requestedStoreId === false ? null : $stores->firstWhere('id', $requestedStoreId);
        }

        if (! $store instanceof Store) {
            return response()->json([
                'status' => false,
                'message' => 'You do not have access to the selected store.',
                'data' => null,
            ], Response::HTTP_FORBIDDEN);
        }

        app(StoreContext::class)->set($store);

        return $next($request);
    }
}