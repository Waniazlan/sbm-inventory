<?php

namespace App\Http\Controllers;

use App\Models\StockTransfer;
use App\Services\StockTransfers;
use App\Services\TransferPeers;
use Illuminate\Http\Request;

class StockTransferController
{
    public function __construct(private StockTransfers $transfers) {}

    public function index(Request $request)
    {
        $data = $request->validate(['search' => 'nullable|string|max:200', 'direction' => 'nullable|in:in,out', 'status' => 'nullable|in:in_transit,receiving,received,rejected,cancelled']);

        return StockTransfer::with('lines')
            ->when($data['direction'] ?? null, fn ($query, $direction) => $query->where('direction', $direction))
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['search'] ?? null, function ($query, $search) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $query->where(fn ($query) => $query->where('reference', 'ilike', $like)->orWhere('note', 'ilike', $like)
                    ->orWhereHas('lines', fn ($query) => $query->where('name', 'ilike', $like)->orWhere('sku', 'ilike', $like)->orWhereRaw('batches::text ILIKE ?', [$like])));
            })->orderByDesc('id')->paginate(25);
    }

    public function branches(TransferPeers $peers)
    {
        return array_map(fn ($peer) => ['host' => $peer['host'], 'name' => $peer['name']], array_values($peers->all()));
    }

    public function incoming()
    {
        return response()->json($this->transfers->incoming())->header('Cache-Control', 'no-store');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'request_key' => 'required|uuid', 'branch' => 'required|string|max:255', 'note' => 'nullable|string|max:500',
            'items' => 'required|array|min:1|max:100', 'items.*' => 'required|array:item_id,quantity,serials',
            'items.*.item_id' => 'required|integer|distinct|exists:items,id', 'items.*.quantity' => 'required|integer|min:1|max:100000000',
            'items.*.serials' => 'nullable|string|max:130000',
        ], ['items.*.item_id.distinct' => 'List each item once per transfer.']);

        return $this->transfers->send($data, $request->user())->load('lines');
    }

    public function cancel(Request $request, StockTransfer $transfer)
    {
        return $this->transfers->cancel($transfer, $request->user())->load('lines');
    }

    public function receive(Request $request, string $uuid)
    {
        $data = $request->validate(['branch' => 'required|string|max:255', 'items' => 'required|array|min:1|max:100', 'items.*.position' => 'required|integer|distinct', 'items.*.item_id' => 'required|integer|exists:items,id']);

        return $this->transfers->receive($uuid, $data['branch'], array_column($data['items'], 'item_id', 'position'), $request->user())->load('lines');
    }

    public function reject(Request $request, string $uuid)
    {
        $data = $request->validate(['branch' => 'required|string|max:255', 'reason' => 'required|string|min:3|max:500']);

        return $this->transfers->reject($uuid, $data['branch'], $data['reason'], $request->user())->load('lines');
    }

    /** Another branch: transfers sent to it that it has not settled. */
    public function peerPending(Request $request)
    {
        $data = $request->validate(['branch' => 'required|string|max:255', 'uuid' => 'nullable|uuid']);

        return response()->json(['data' => $this->transfers->pendingFor($data['branch'], $data['uuid'] ?? null)])->header('Cache-Control', 'no-store');
    }

    public function peerStep(Request $request, string $uuid, string $step)
    {
        $data = $request->validate(['branch' => 'required|string|max:255', 'by' => 'required|string|max:255', 'reason' => ($step === 'reject' ? 'required' : 'nullable').'|string|max:500']);

        return ['status' => $this->transfers->peerStep($step, $uuid, $data['branch'], $data['by'], $data['reason'] ?? null)->status];
    }
}
