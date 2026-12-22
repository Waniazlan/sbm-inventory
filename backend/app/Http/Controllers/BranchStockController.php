<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Services\BranchStock;
use Illuminate\Http\Request;

class BranchStockController
{
    /** Signed-in staff: these items' stock in the other branches. */
    public function index(Request $r, BranchStock $branches)
    {
        $data = $r->validate(['ids' => 'required|array|max:'.BranchStock::MAX_ITEMS, 'ids.*' => 'required|integer']);
        $items = Item::withTrashed()->whereIn('id', $data['ids'])->get(['id', 'sku', 'barcode', 'unit']);

        return response()->json(['branches' => $branches->forItems($items)])->header('Cache-Control', 'no-store');
    }

    /** Another branch's Inventory: this branch's stock for its SKUs and barcodes. */
    public function share(Request $r)
    {
        $data = $r->validate([
            'skus' => 'present|array|max:'.BranchStock::MAX_ITEMS, 'skus.*' => 'required|string|max:255',
            'barcodes' => 'present|array|max:'.BranchStock::MAX_ITEMS, 'barcodes.*' => 'required|string|max:500',
        ]);

        return response()->json(['data' => BranchStock::share($data['skus'], $data['barcodes'])])->header('Cache-Control', 'no-store');
    }
}
