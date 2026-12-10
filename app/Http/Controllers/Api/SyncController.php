<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\MobileSaleRequest;
use App\Http\Resources\ProductResource;
use App\Services\InventoryService;
use App\Services\MobileSyncService;
use App\Services\ReportService;
use App\Support\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SyncController extends Controller
{
    public function health(): JsonResponse
    {
        try {
            DB::select('SELECT 1');
        } catch (\Throwable $error) {
            return response()->json(['status' => 'unavailable'], 503);
        }

        return response()->json(['status' => 'ok', 'protocol' => 1, 'server_id' => config('mobile.store_id')]);
    }

    public function products(MobileSyncService $sync): AnonymousResourceCollection
    {
        return ProductResource::collection($sync->catalogPage());
    }

    public function pull(Request $request, MobileSyncService $sync): JsonResponse
    {
        $data = $request->validate(['known_uuids' => 'present|array|max:10000', 'known_uuids.*' => 'required|uuid|distinct',
            'receipt_cursor' => 'required|integer|min:0', 'catalog_cursor' => 'nullable|string|size:64',
            'pricing_version' => 'sometimes|required|integer|in:2']);

        return response()->json($sync->pull($request->user(), $request->attributes->get('mobile_device'),
            $data['known_uuids'], (int) $data['receipt_cursor'], $data['catalog_cursor'] ?? null,
            (int) ($data['pricing_version'] ?? 0) === 2));
    }

    public function sale(MobileSaleRequest $request, MobileSyncService $sync): JsonResponse
    {
        $result = $sync->submit($request->validated(), $request->user(), $request->attributes->get('mobile_device'));

        return response()->json(['server_id' => config('mobile.store_id'), 'status' => 'confirmed', 'receipt' => $result], $result['duplicate'] ? 200 : 201);
    }

    public function sales(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        $query = Store::table('transactions')->where('type', 'sale')->whereBetween('date', [$data['from'], $data['to']]);
        if ($request->user()->mobile_role !== 'owner') {
            $query->where('user_id', $request->user()->id);
        }

        return response()->json($query->orderByDesc('id')->paginate(100));
    }

    public function report(Request $request, ReportService $reports): JsonResponse
    {
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);

        return response()->json(['from' => $data['from'], 'to' => $data['to'], 'summary' => $reports->summary($data['from'], $data['to']),
            'expenses' => Store::table('expenses')->whereBetween('date', [$data['from'], $data['to']])->orderBy('id')->get()]);
    }

    public function purchase(Request $request, InventoryService $inventory): JsonResponse
    {
        abort_unless($request->user()->mobile_role === 'owner', 403);
        $data = $request->validate(['request_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'party' => 'nullable|string|max:100', 'payment' => 'required|in:cash,qris,transfer', 'note' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1|max:100', 'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('owner_id', Store::ownerId())],
            'items.*.quantity' => 'required|numeric|gt:0|max:9999999',
            'items.*.price' => 'nullable|required_without:items.*.acquisition_cost|prohibits:items.*.acquisition_cost|integer|min:1|max:100000000',
            'items.*.acquisition_cost' => 'nullable|required_without:items.*.price|integer|min:1|max:1000000000000000',
            'total' => 'prohibited']);

        return response()->json(['transaction_id' => $inventory->transact($data + ['type' => 'purchase'], $request->user()->id)]);
    }

    public function waste(Request $request, InventoryService $inventory): JsonResponse
    {
        abort_unless($request->user()->mobile_role === 'owner', 403);
        $data = $request->validate(['product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('owner_id', Store::ownerId())], 'quantity' => 'required|numeric|gt:0|max:9999999',
            'date' => 'required|date_format:Y-m-d|before_or_equal:today', 'note' => 'required|string|max:500']);
        $inventory->waste($data, $request->user()->id);

        return response()->json(['message' => 'Buah rusak dicatat.']);
    }
}
