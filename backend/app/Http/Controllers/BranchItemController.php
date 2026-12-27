<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Services\BranchCatalogueSync;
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
        $created = $branches->receive($r->validate(BranchItems::RULES));

        return response()->json(['created' => $created], $created ? 201 : 200);
    }

    /** Administrators: what a sync of every branch would add. */
    public function preview(BranchCatalogueSync $sync)
    {
        return response()->json(['branches' => $sync->run(false)])->header('Cache-Control', 'no-store');
    }

    /** Administrators: add the items missing in this branch and in every other branch. */
    public function sync(BranchCatalogueSync $sync)
    {
        return ['branches' => $sync->run(true)];
    }

    /** Another branch's Inventory: this branch's whole catalogue, without costs or stock. */
    public function list()
    {
        return response()->json(['data' => BranchCatalogueSync::catalogue()])->header('Cache-Control', 'no-store');
    }

    /** Another branch's Inventory: add several of its items here. */
    public function receiveMany(Request $r, BranchCatalogueSync $sync)
    {
        $data = $r->validate(['items' => 'required|array|max:'.BranchCatalogueSync::BATCH, 'branch' => 'required|string|max:255', 'by' => 'required|string|max:150']);

        return ['data' => $sync->receiveMany($r->input('items'), $data['branch'], $data['by'])];
    }

    /** Another branch's Inventory: this branch's matching items. */
    public function share(Request $r)
    {
        return response()->json(['data' => BranchItems::share($r->validate(self::RULES)['search'])])->header('Cache-Control', 'no-store');
    }
}
