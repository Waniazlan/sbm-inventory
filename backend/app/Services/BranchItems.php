<?php

namespace App\Services;

use App\Models\Item;
use App\Models\StockReservation;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Finds items in the other branches' catalogues, so a product added here can keep the SKU it already has there.
 * Branches share descriptions and quantities only, never costs or suppliers.
 */
class BranchItems
{
    public const LIMIT = 10;

    /** What this branch tells its peers: active items matching every word by SKU, name or barcode; an exact SKU first. */
    public static function share(string $search): array
    {
        $query = Item::query()->with('category:id,name')->where('active', true);
        foreach (array_slice(array_unique(preg_split('/\s+/u', mb_strtolower($search), -1, PREG_SPLIT_NO_EMPTY)), 0, 20) as $word) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $word).'%';
            $query->where(fn ($q) => $q->where('sku', 'ilike', $like)->orWhere('name', 'ilike', $like)->orWhere('barcode', 'ilike', $like));
        }
        $items = $query->orderByRaw('CASE WHEN lower(sku) = ? THEN 0 ELSE 1 END', [mb_strtolower(trim($search))])
            ->orderBy('name')->orderBy('id')->limit(self::LIMIT)->get();
        $reserved = StockReservation::active()->whereIn('item_id', $items->pluck('id'))
            ->groupBy('item_id')->selectRaw('item_id, SUM(quantity) AS quantity')->pluck('quantity', 'item_id');

        return $items->map(fn (Item $item) => [
            'sku' => $item->sku, 'barcode' => $item->barcode, 'name' => $item->name, 'category' => $item->category?->name,
            'unit' => $item->unit, 'available_stock' => $item->stock - (int) ($reserved[$item->id] ?? 0),
        ])->values()->all();
    }

    /**
     * @return array<int, array{name: string, reachable: bool, items: array}> one entry per configured branch;
     *                                                                        `here` is this branch's item with the same SKU
     */
    public function search(string $search): array
    {
        $branches = $this->ask($search);
        $skus = collect($branches)->flatMap(fn (array $branch) => array_column($branch['items'], 'sku'))->unique();
        $here = Item::withTrashed()->whereIn('sku', $skus)->get(['id', 'sku', 'name', 'deleted_at'])->keyBy('sku');

        return array_map(function (array $branch) use ($here) {
            $branch['items'] = array_map(fn (array $row) => $row + [
                'here' => ($item = $here->get($row['sku'])) ? ['name' => $item->name, 'deleted' => $item->trashed()] : null,
            ], $branch['items']);

            return $branch;
        }, $branches);
    }

    /** A new item may only take a SKU that another branch confirms it uses and that is free here. */
    public function confirmSku(string $sku): void
    {
        if ($item = Item::withTrashed()->where('sku', $sku)->first()) {
            $this->refuse($item->trashed() ? $sku.' belongs to a deleted item in this branch and cannot be used again.'
                : $sku.' is already in this branch’s catalogue as '.$item->name.'.');
        }
        $branches = $this->ask($sku);
        foreach ($branches as $branch) {
            if (in_array($sku, array_column($branch['items'], 'sku'), true)) {
                return;
            }
        }
        $this->refuse(in_array(false, array_column($branches, 'reachable'), true)
            ? 'Could not confirm '.$sku.' with the other branch. Try again shortly, or save with a new SKU.'
            : $sku.' was not found in another branch. Search again, or save with a new SKU.');
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['branch_sku' => $message]);
    }

    /** @return array<int, array{name: string, reachable: bool, items: array}> */
    private function ask(string $search): array
    {
        $peers = array_values(app(TransferPeers::class)->all());
        if (! $peers) {
            return [];
        }
        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (array $peer) => $pool->as($peer['host'])->acceptJson()->withToken(config('sbm.peer_token'))->connectTimeout(3)->timeout(5)
                ->post($peer['url'].'/api/v1/peer/items', ['search' => $search]),
            $peers,
        ));

        return array_map(function (array $peer) use ($responses) {
            $response = $responses[$peer['host']] ?? null;
            $rows = $response instanceof Response && $response->successful() ? $response->json('data') : null;
            if (! is_array($rows)) {
                Log::warning('Branch catalogue unavailable', ['branch' => $peer['name'], 'result' => $response instanceof Response ? $response->status() : get_debug_type($response)]);

                return ['name' => $peer['name'], 'reachable' => false, 'items' => []];
            }
            $text = fn (array $row, string $key) => is_string($row[$key] ?? null) ? $row[$key] : null;
            $items = [];
            foreach (array_slice($rows, 0, self::LIMIT) as $row) {
                if (is_array($row) && filled($text($row, 'sku')) && filled($text($row, 'name'))) {
                    $items[] = ['sku' => $row['sku'], 'barcode' => $text($row, 'barcode'), 'name' => $row['name'], 'category' => $text($row, 'category'),
                        'unit' => $text($row, 'unit') ?? 'piece', 'available_stock' => (int) ($row['available_stock'] ?? 0)];
                }
            }

            return ['name' => $peer['name'], 'reachable' => true, 'items' => $items];
        }, $peers);
    }
}
