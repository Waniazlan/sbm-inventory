<?php

namespace App\Services;

use App\Models\Item;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Gives every branch the items the others have, with the same SKUs and no stock. It only adds items: existing ones are
 * never changed, and a product that may already be there under another SKU is reported instead of added twice.
 */
class BranchCatalogueSync
{
    /** Items added per direction and branch in one run, to stay well inside the request time limit. */
    public const LIMIT = 100;

    public const BATCH = 50;

    public function __construct(private BranchItems $branchItems, private TransferPeers $transferPeers) {}

    /** Every item here, including inactive and deleted ones, whose SKUs stay taken. */
    public static function catalogue(): array
    {
        return Item::withTrashed()->with(['category:id,name', 'phoneModels'])->orderBy('id')->get()
            ->map(fn (Item $item) => BranchItems::describe($item) + ['active' => $item->active, 'deleted' => $item->trashed()])->all();
    }

    /** Items another branch sent, each accepted or refused on its own. */
    public function receiveMany(array $items, string $branch, string $by): array
    {
        return array_map(function ($item) use ($branch, $by) {
            $item = is_array($item) ? $item : [];
            $sku = is_string($item['sku'] ?? null) ? $item['sku'] : '';
            try {
                $created = $this->branchItems->receive(Validator::make(['branch' => $branch, 'by' => $by] + $item, BranchItems::RULES)->validate());

                return ['sku' => $sku, 'status' => $created ? 'created' : 'exists', 'message' => null];
            } catch (ValidationException $e) {
                return ['sku' => $sku, 'status' => 'refused', 'message' => $e->getMessage()];
            }
        }, array_values($items));
    }

    /**
     * What a sync would add, or with $apply what it added.
     *
     * @return array<int, array{name: string, reachable: bool, here: array, there: array, check: array, remaining: int, error: ?string}>
     */
    public function run(bool $apply): array
    {
        $peers = $this->transferPeers->all();
        if (! $peers) {
            return [];
        }
        $by = mb_substr((string) auth()->user()?->name, 0, 150) ?: 'Administrator';
        $theirs = $this->catalogues($peers);
        $mine = self::catalogue();
        $result = [];
        foreach ($peers as $host => $peer) {
            $result[$host] = ['name' => $peer['name'], 'reachable' => $theirs[$host] !== null, 'here' => [], 'there' => [], 'check' => [], 'remaining' => 0, 'error' => null];
        }

        // Bring everything here first, so an item from one branch also reaches the others.
        foreach ($theirs as $host => $items) {
            if ($items === null) {
                continue;
            }
            [$add, $result[$host]['check']] = $this->compare($items, $mine, 'this branch');
            if ($apply) {
                $result[$host]['remaining'] += max(0, count($add) - self::LIMIT);
                $add = $this->settle(array_slice($add, 0, self::LIMIT), $this->receiveMany(array_slice($add, 0, self::LIMIT), $host, $by), $result[$host]);
            }
            $result[$host]['here'] = $this->brief($add);
            array_push($mine, ...$add);
        }
        foreach ($theirs as $host => $items) {
            if ($items === null) {
                continue;
            }
            [$add, $check] = $this->compare($mine, $items, $peers[$host]['name']);
            $result[$host]['check'] += $check;
            if ($apply) {
                $result[$host]['remaining'] += max(0, count($add) - self::LIMIT);
                $add = $this->push($peers[$host], array_slice($add, 0, self::LIMIT), $by, $result[$host]);
            }
            $result[$host]['there'] = $this->brief($add);
        }

        return array_values(array_map(fn (array $branch) => ['check' => array_values($branch['check'])] + $branch, $result));
    }

    /** @return array{0: array, 1: array} items of $from to add to $to, and those a person must look at, by SKU pair */
    private function compare(array $from, array $to, string $place): array
    {
        $skus = array_column($to, null, 'sku');
        $known = array_column($from, null, 'sku');
        $barcodes = $names = $add = $check = [];
        foreach ($to as $item) {
            if ($item['barcode'] !== null) {
                $barcodes[$item['barcode']] = $item;
            }
            // Same-named items that both branches list are separate products on purpose.
            if (! $item['deleted'] && ! isset($known[$item['sku']])) {
                $names[$this->name($item)] = $item;
            }
        }
        foreach ($from as $item) {
            if (! $item['active'] || $item['deleted']) {
                continue;
            }
            $flag = function (string $other, string $reason) use (&$check, $item) {
                $pair = [$item['sku'], $other];
                sort($pair);
                $check[implode('|', $pair)] ??= ['sku' => $item['sku'], 'name' => $item['name'], 'reason' => $reason];
            };
            if ($same = $skus[$item['sku']] ?? null) {
                if ($same['deleted']) {
                    $flag($item['sku'], 'Deleted in '.$place.', so it is not added again.');
                }
            } elseif ($same = $names[$this->name($item)] ?? null) {
                $flag($same['sku'], 'The same name is already in '.$place.' as '.$same['sku'].'.');
            } elseif ($item['barcode'] !== null && $same = $barcodes[$item['barcode']] ?? null) {
                $flag($same['sku'], 'Its barcode is already used in '.$place.' by '.$same['sku'].' '.$same['name'].'.');
            } else {
                $add[] = $item;
            }
        }

        return [$add, $check];
    }

    private function name(array $item): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $item['name'])));
    }

    /** Keeps the items that were created; refused ones are reported. */
    private function settle(array $items, array $outcomes, array &$branch): array
    {
        $outcomes = array_column($outcomes, null, 'sku');

        return array_values(array_filter($items, function (array $item) use ($outcomes, &$branch) {
            $outcome = $outcomes[$item['sku']] ?? ['status' => 'refused', 'message' => 'No result was returned.'];
            if ($outcome['status'] === 'refused') {
                $branch['check'][$item['sku']] = ['sku' => $item['sku'], 'name' => $item['name'], 'reason' => (string) $outcome['message']];
            }

            return $outcome['status'] === 'created';
        }));
    }

    private function push(array $peer, array $items, string $by, array &$branch): array
    {
        $added = [];
        foreach (array_chunk($items, self::BATCH) as $batch) {
            try {
                $response = Http::acceptJson()->withToken(config('sbm.peer_token'))->connectTimeout(3)->timeout(20)
                    ->post($peer['url'].'/api/v1/peer/items/create-many', ['items' => $batch, 'branch' => TransferPeers::ownHost(), 'by' => $by]);
            } catch (ConnectionException) {
                $response = null;
            }
            $outcomes = $response?->successful() ? $response->json('data') : null;
            if (! is_array($outcomes)) {
                Log::warning('Branch sync interrupted', ['branch' => $peer['name'], 'status' => $response?->status()]);
                $branch['error'] = 'Could not confirm every item with '.$peer['name'].'. Sync again to finish.';
                break;
            }
            array_push($added, ...$this->settle($batch, $outcomes, $branch));
        }
        if ($added) {
            Audit::record('items.synced_to_branch', $peer['host'], ['branch' => $peer['name'], 'skus' => array_column($added, 'sku')]);
        }

        return $added;
    }

    private function brief(array $items): array
    {
        return array_map(fn (array $item) => ['sku' => $item['sku'], 'name' => $item['name']], $items);
    }

    /** @return array<string, array|null> by host; null when the branch could not be read */
    private function catalogues(array $peers): array
    {
        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (array $peer) => $pool->as($peer['host'])->acceptJson()->withToken(config('sbm.peer_token'))->connectTimeout(3)->timeout(15)
                ->post($peer['url'].'/api/v1/peer/items/list'),
            array_values($peers),
        ));

        return array_map(function (array $peer) use ($responses) {
            $response = $responses[$peer['host']] ?? null;
            $rows = $response instanceof Response && $response->successful() ? $response->json('data') : null;
            $valid = is_array($rows);
            foreach ($valid ? $rows : [] as $row) {
                $valid = $valid && is_array($row) && is_string($row['sku'] ?? null) && is_string($row['name'] ?? null) && is_bool($row['active'] ?? null) && is_bool($row['deleted'] ?? null)
                    && (($row['barcode'] ?? null) === null || is_string($row['barcode']));
            }
            if (! $valid) {
                Log::warning('Branch catalogue unavailable', ['branch' => $peer['name'], 'result' => $response instanceof Response ? $response->status() : get_debug_type($response)]);

                return null;
            }

            return array_map(fn (array $row) => $row + ['barcode' => null], $rows);
        }, $peers);
    }
}
