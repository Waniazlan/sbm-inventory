<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Services\BranchItems;
use Illuminate\Http\Request;

class BranchItemController
{
    private const RULES = ['search' => 'required|string|min:2|max:255'];

    /** Administrators adding an item: matching items in the other branches. */
    public function index(Request $r, BranchItems $branches)
    {
        return response()->json(['branches' => $branches->search($r->validate(self::RULES)['search'])])->header('Cache-Control', 'no-store');
    }

    /** Administrators: add this item to another branch's catalogue, with the same SKU and no stock. */
    public function send(Request $r, Item $item, BranchItems $branches)
    {
        return $branches->send($item, $r->validate(['host' => 'required|string|max:255'])['host']);
    }

    /** Another branch's Inventory: add its item here. Repeating it changes nothing. */
    public function receive(Request $r, BranchItems $branches)
    {
        $created = $branches->receive($r->validate([
            'sku' => 'required|string|min:2|max:255', 'barcode' => 'present|nullable|string|max:500', 'name' => 'required|string|max:200',
            'category' => 'required|string|max:150', 'unit' => 'required|in:piece,set,pack', 'serial_tracking' => 'required|boolean',
            'price' => 'present|nullable|integer|min:0|max:100000000', 'warranty_days' => 'present|nullable|integer|min:0|max:36500',
            'brand' => 'present|nullable|string|max:100', 'part_number' => 'present|nullable|string|max:100', 'colour' => 'present|nullable|string|max:80',
            'capacity' => 'present|nullable|string|max:80', 'grade' => 'present|nullable|string|max:80',
            'phone_models' => 'present|array|max:100', 'phone_models.*.brand' => 'required|string|max:100', 'phone_models.*.name' => 'required|string|max:150',
            'branch' => 'required|string|max:255', 'by' => 'required|string|max:150',
        ]));

        return response()->json(['created' => $created], $created ? 201 : 200);
    }

    /** Another branch's Inventory: this branch's matching items. */
    public function share(Request $r)
    {
        return response()->json(['data' => BranchItems::share($r->validate(self::RULES)['search'])])->header('Cache-Control', 'no-store');
    }
}
