<?php

namespace App\Http\Controllers;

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

    /** Another branch's Inventory: this branch's matching items. */
    public function share(Request $r)
    {
        return response()->json(['data' => BranchItems::share($r->validate(self::RULES)['search'])])->header('Cache-Control', 'no-store');
    }
}
