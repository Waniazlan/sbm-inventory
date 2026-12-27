<?php

namespace App\Services;

use App\Http\Controllers\CatalogueController;
use App\Models\Category;
use App\Models\Item;
use App\Models\PhoneModel;
use App\Models\StockReservation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Finds items in the other branches' catalogues, so a product added here can keep the SKU it already has there.
 * An item can also be added to another branch from here. Branches never share costs or suppliers.
 */
class BranchItems
{
    public const LIMIT = 10;

    /** An item as branches send it to each other. */
    public const RULES = [
        'sku' => 'required|string|min:2|max:255', 'barcode' => 'present|nullable|string|max:500', 'name' => 'required|string|max:200',
        'category' => 'required|string|max:150', 'unit' => 'required|in:piece,set,pack', 'serial_tracking' => 'required|boolean',
        'price' => 'present|nullable|integer|min:0|max:100000000', 'warranty_days' => 'present|nullable|integer|min:0|max:36500',
        'brand' => 'present|nullable|string|max:100', 'part_number' => 'present|nullable|string|max:100', 'colour' => 'present|nullable|string|max:80',
        'capacity' => 'present|nullable|string|max:80', 'grade' => 'present|nullable|string|max:80',
        'phone_models' => 'present|array|max:100', 'phone_models.*.brand' => 'required|string|max:100', 'phone_models.*.name' => 'required|string|max:150',
        'branch' => 'required|string|max:255', 'by' => 'required|string|max:150',
    ];

    public static function describe(Item $item): array
    {
        return $item->only(['sku', 'barcode', 'name', 'unit', 'serial_tracking', 'price', 'warranty_days', 'brand', 'part_number', 'colour', 'capacity', 'grade'])
            + ['category' => $item->category?->name, 'phone_models' => $item->phoneModels->map->only(['brand', 'name'])->values()->all()];
    }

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

    /**
     * Adds this item to another branch's catalogue. Asking again after a lost reply is safe.
     *
     * @return array{branch: string, created: bool} created is false when that branch already had the SKU
     */
    public function send(Item $item, string $host): array
    {
        $peer = app(TransferPeers::class)->find($host);
        if (! $item->active) {
            $this->refuse('Activate this item before adding it to another branch.', 'item');
        }
        try {
            $response = Http::acceptJson()->withToken(config('sbm.peer_token'))->connectTimeout(3)->timeout(10)->post($peer['url'].'/api/v1/peer/items/create', [
                ...self::describe($item),
                'branch' => TransferPeers::ownHost(), 'by' => mb_substr((string) auth()->user()?->name, 0, 150) ?: 'Administrator',
            ]);
        } catch (ConnectionException) {
            $response = null;
        }
        if ($response?->status() === 422) {
            $this->refuse($peer['name'].': '.($response->json('message') ?: 'The item was refused.'), 'item');
        }
        if (! $response?->successful() || ! is_bool($response->json('created'))) {
            Log::warning('Item not added to branch', ['branch' => $peer['name'], 'sku' => $item->sku, 'status' => $response?->status()]);
            abort(503, 'Could not confirm with '.$peer['name'].'. Try again shortly.');
        }
        Audit::record('item.sent_to_branch', (string) $item->id, ['sku' => $item->sku, 'branch' => $peer['name'], 'created' => $response->json('created')]);

        return ['branch' => $peer['name'], 'created' => $response->json('created')];
    }

    /** Adds an item another branch sent, without stock. False when this branch already has its SKU. */
    public function receive(array $data): bool
    {
        return DB::transaction(function () use ($data) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['inventory:branch-item:'.$data['sku']]);
            if ($item = Item::withTrashed()->where('sku', $data['sku'])->first()) {
                if ($item->trashed()) {
                    $this->refuse($data['sku'].' belongs to a deleted item in this branch and cannot be used again.', 'sku');
                }

                return false;
            }
            $category = Category::whereRaw('lower(name) = ?', [mb_strtolower($data['category'])])->first();
            if (! $category) {
                $category = Category::create(['name' => $data['category']]);
                Audit::record('categories.created', (string) $category->id, ['name' => $category->name, 'branch' => $data['branch'], 'by' => $data['by']], 'branch');
            }
            $phones = array_filter(array_map(fn (array $phone) => PhoneModel::where('brand', $phone['brand'])->where('name', $phone['name'])->value('id'), $data['phone_models']));
            $item = app(CatalogueController::class)->save(new Request([
                'category_id' => $category->id, 'phone_model_ids' => array_values(array_unique($phones)), 'minimum_stock' => 0, 'active' => true,
            ] + $data), null, $data['sku']);
            Audit::record('item.received_from_branch', (string) $item->id, ['sku' => $item->sku, 'branch' => $data['branch'], 'by' => $data['by']], 'branch');

            return true;
        });
    }

    private function refuse(string $message, string $field = 'branch_sku'): never
    {
        throw ValidationException::withMessages([$field => $message]);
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
