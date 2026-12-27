<?php

namespace App\Services;

use App\Models\Item;
use App\Models\StockReservation;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Stock of the same items in the other branches' Inventory apps. Items match by SKU, then by barcode.
 * Branches share quantities only, never costs.
 */
class BranchStock
{
    public const MAX_ITEMS = 100;

    /** What this branch tells its peers about the requested SKUs and barcodes. */
    public static function share(array $skus, array $barcodes): array
    {
        $items = Item::query()->where(fn ($query) => $query->whereIn('sku', $skus)->orWhereIn('barcode', $barcodes))
            ->get(['id', 'sku', 'barcode', 'stock', 'unit', 'active']);
        $reserved = StockReservation::active()->whereIn('item_id', $items->pluck('id'))
            ->groupBy('item_id')->selectRaw('item_id, SUM(quantity) AS quantity')->pluck('quantity', 'item_id');

        return $items->map(fn (Item $item) => [
            'sku' => $item->sku, 'barcode' => $item->barcode, 'stock' => $item->stock,
            'available_stock' => $item->stock - (int) ($reserved[$item->id] ?? 0), 'unit' => $item->unit, 'active' => $item->active,
        ])->values()->all();
    }

    /**
     * @param  Collection<int, Item>  $items
     * @return array<int, array{name: string, host: string, reachable: bool, items: object}> one entry per configured branch
     */
    public function forItems(Collection $items): array
    {
        $peers = config('sbm.peers', []);
        $token = config('sbm.peer_token');
        if (! $peers || ! is_string($token) || strlen($token) < 32 || $items->isEmpty()) {
            return [];
        }
        $payload = ['skus' => $items->pluck('sku')->filter()->values()->all(), 'barcodes' => $items->pluck('barcode')->filter()->values()->all()];
        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (int $index) => $pool->as('peer'.$index)->acceptJson()->withToken($token)->connectTimeout(3)->timeout(5)
                ->post($peers[$index]['url'].'/api/v1/peer/stock', $payload),
            array_keys($peers),
        ));
        // The portal's current branch names win over the names in INVENTORY_PEERS.
        $portalNames = app(PortalBranchNames::class)->byHost();
        foreach ($peers as $index => $peer) {
            $peers[$index]['name'] = $portalNames[PortalBranchNames::host($peer['url'])] ?? $peer['name'];
        }

        $branches = [];
        foreach ($peers as $index => $peer) {
            $response = $responses['peer'.$index] ?? null;
            $rows = $response instanceof Response && $response->successful() ? $response->json('data') : null;
            if (! is_array($rows)) {
                Log::warning('Branch stock unavailable', ['branch' => $peer['name'], 'result' => $response instanceof Response ? $response->status() : get_debug_type($response)]);
                $branches[] = ['name' => $peer['name'], 'host' => (string) PortalBranchNames::host($peer['url']), 'reachable' => false, 'items' => (object) []];

                continue;
            }
            $bySku = $byBarcode = [];
            foreach ($rows as $row) {
                if (is_array($row) && is_string($row['sku'] ?? null)) {
                    $bySku[$row['sku']] = $row;
                    if (is_string($row['barcode'] ?? null)) {
                        $byBarcode[$row['barcode']] = $row;
                    }
                }
            }
            $matched = [];
            foreach ($items as $item) {
                $row = $bySku[$item->sku] ?? ($item->barcode !== null ? ($byBarcode[$item->barcode] ?? null) : null);
                if ($row) {
                    $matched[(string) $item->id] = [
                        'stock' => (int) ($row['stock'] ?? 0), 'available_stock' => (int) ($row['available_stock'] ?? 0),
                        'unit' => is_string($row['unit'] ?? null) ? $row['unit'] : $item->unit, 'active' => (bool) ($row['active'] ?? true),
                    ];
                }
            }
            $branches[] = ['name' => $peer['name'], 'host' => (string) PortalBranchNames::host($peer['url']), 'reachable' => true, 'items' => (object) $matched];
        }

        return $branches;
    }
}
