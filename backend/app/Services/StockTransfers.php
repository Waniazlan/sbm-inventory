<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Movement;
use App\Models\StockBatch;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Moves stock between branches, which keep separate databases.
 *
 * The sending branch deducts the stock and holds the transfer open: in_transit until the receiving branch
 * claims it (receiving), then received. Rejecting or cancelling puts the stock back. The receiving branch
 * posts its stock and claims the transfer inside one transaction, so a refused or unanswered claim adds
 * nothing there, and a claimed transfer can no longer be cancelled here. Every step can be repeated.
 */
class StockTransfers
{
    public function __construct(private TransferPeers $peers) {}

    // ---- Sending branch ----

    public function send(array $data, User $user): StockTransfer
    {
        $peer = $this->peers->find($data['branch']);
        $items = array_map(fn ($row) => ['item_id' => (int) $row['item_id'], 'quantity' => (int) $row['quantity'], 'serials' => $row['serials'] ?? null], $data['items']);
        $fingerprint = hash('sha256', json_encode([$user->id, $peer['host'], $data['note'] ?? null, $items]));

        return DB::transaction(function () use ($data, $user, $peer, $items, $fingerprint) {
            $this->lock($data['request_key']);
            $existing = StockTransfer::where('uuid', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->fingerprint !== null && hash_equals($existing->fingerprint, $fingerprint), 409, 'This request key was already used with different transfer details.');

                return $existing;
            }
            $transfer = StockTransfer::create([
                'uuid' => $data['request_key'], 'fingerprint' => $fingerprint, 'direction' => 'out', 'status' => 'in_transit',
                'branch_host' => $peer['host'], 'branch_name' => $peer['name'], 'note' => $data['note'] ?? null,
                'sent_by' => $user->name, 'created_by' => $user->id, 'sent_at' => now(),
            ]);
            $branchId = (int) config('sbm-sso.branch_id');
            $transfer->update(['reference' => sprintf('TRF%s-%06d', $branchId > 0 ? $branchId : '', $transfer->id)]);

            $locked = Item::whereIn('id', array_column($items, 'item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($items as $row) {
                $this->checkSerials($locked->get($row['item_id']), $row);
            }
            $result = app(Ledger::class)->post([
                'request_key' => $transfer->uuid, 'kind' => 'transfer_out', 'reference' => $transfer->reference,
                'reason' => 'Transfer to '.$peer['name'], 'actor_reference' => 'user:'.$user->id, 'items' => $items,
            ], 'inventory', $user->id);
            foreach ($result['movements'] as $position => $movement) {
                $item = $locked->get($movement['item_id']);
                $transfer->lines()->create([
                    'position' => $position, 'item_id' => $item->id, 'stock_movement_id' => $movement['id'], 'sku' => $item->sku,
                    'barcode' => $item->barcode, 'name' => $item->name, 'unit' => $item->unit, 'serial_tracking' => $item->serial_tracking,
                    'quantity' => abs($movement['delta']), 'batches' => $this->batches(Movement::findOrFail($movement['id'])),
                ]);
            }
            Audit::record('stock_transfer.sent', (string) $transfer->id, ['reference' => $transfer->reference, 'branch' => $peer['host']]);

            return $transfer;
        }, 5);
    }

    private function checkSerials(?Item $item, array $row): void
    {
        abort_unless($item, 422, 'Unknown inventory item.');
        if (! $item->serial_tracking) {
            return;
        }
        $serials = UnitSerials::parse($row['serials']);
        $available = ItemUnit::available()->where('item_id', $item->id)->whereIn('serial_number', $serials)->pluck('serial_number')->all();
        if ($missing = array_diff($serials, $available)) {
            throw ValidationException::withMessages(['serials' => $item->sku.': not available in this branch: '.implode(', ', array_slice($missing, 0, 5)).'.']);
        }
        if (count($serials) !== $row['quantity']) {
            throw ValidationException::withMessages(['serials' => $item->sku.': enter one serial number for each of the '.$row['quantity'].' unit(s).']);
        }
    }

    /** What the receiving branch needs to recreate the same stock: cost, brand, supplier and serials per batch. */
    private function batches(Movement $movement): array
    {
        $units = ItemUnit::whereIn('id', DB::table('movement_units')->where('movement_id', $movement->id)->select('item_unit_id'))->orderBy('id')->get()->groupBy('stock_batch_id');

        return $movement->costAllocations()->orderBy('id')->get()->map(function ($allocation) use ($units) {
            $batch = StockBatch::withBrand()->with('supplier:id,name')->findOrFail($allocation->stock_batch_id);

            return [
                'quantity' => -$allocation->quantity, 'unit_cost' => $allocation->unit_cost, 'brand' => $batch->effective_brand,
                'batch' => $batch->batch, 'supplier' => $batch->supplier?->name,
                'serials' => ($units[$batch->id] ?? collect())->pluck('serial_number')->values()->all(),
            ];
        })->all();
    }

    public function cancel(StockTransfer $transfer, User $user): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $user) {
            $transfer = StockTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            abort_unless($transfer->direction === 'out', 422, 'Only the sending branch can cancel a transfer.');
            if ($transfer->status === 'cancelled') {
                return $transfer;
            }
            abort_if($transfer->status === 'receiving', 409, $transfer->branch_name.' is receiving this transfer, so it can no longer be cancelled.');
            abort_unless($transfer->status === 'in_transit', 409, 'This transfer is already '.$transfer->status.'.');

            return $this->putBack($transfer, 'cancelled', $user->name, null, $user->id);
        }, 5);
    }

    private function putBack(StockTransfer $transfer, string $status, string $by, ?string $reason, ?int $actor): StockTransfer
    {
        $lines = $transfer->lines()->get();
        Item::withTrashed()->whereIn('id', $lines->pluck('item_id'))->orderBy('id')->lockForUpdate()->get();
        foreach ($lines as $line) {
            app(Ledger::class)->post([
                'request_key' => (string) Str::uuid(), 'kind' => 'reversal', 'movement_id' => $line->stock_movement_id,
                'reason' => 'Transfer '.$transfer->reference.' '.$status.'; stock put back',
                'actor_reference' => $actor ? 'user:'.$actor : mb_substr($transfer->branch_name.': '.$by, 0, 250),
            ], 'inventory', $actor);
        }
        $transfer->update(['status' => $status, 'closed_by' => $by, 'close_reason' => $reason, 'closed_at' => now()]);
        Audit::record('stock_transfer.'.$status, (string) $transfer->id, ['reference' => $transfer->reference, 'by' => $by, 'reason' => $reason]);

        return $transfer;
    }

    // ---- Sending branch, asked by the receiving branch ----

    public function pendingFor(string $host, ?string $uuid = null): array
    {
        return StockTransfer::with('lines')->where('direction', 'out')->where('branch_host', $host)->whereIn('status', StockTransfer::OPEN)
            ->when($uuid, fn ($query) => $query->where('uuid', $uuid))->orderBy('id')->limit(100)->get()
            ->map(fn (StockTransfer $transfer) => $transfer->only(['uuid', 'reference', 'status', 'note', 'sent_by']) + [
                'sent_at' => $transfer->sent_at->toIso8601String(),
                'lines' => $transfer->lines->map(fn ($line) => $line->only(['position', 'sku', 'barcode', 'name', 'unit', 'serial_tracking', 'quantity', 'batches']))->all(),
            ])->all();
    }

    /** $step is claim, received or reject. Repeating a step that already happened succeeds. */
    public function peerStep(string $step, string $uuid, string $host, string $by, ?string $reason): StockTransfer
    {
        return DB::transaction(function () use ($step, $uuid, $host, $by, $reason) {
            $transfer = StockTransfer::where('uuid', $uuid)->where('direction', 'out')->where('branch_host', $host)->lockForUpdate()->first();
            abort_unless($transfer, 404, 'Unknown transfer.');
            $refuse = fn () => abort(409, 'Transfer '.$transfer->reference.' is already '.str_replace('_', ' ', $transfer->status).' in the sending branch.');
            if ($step === 'reject') {
                if ($transfer->status === 'rejected') {
                    return $transfer;
                }
                in_array($transfer->status, StockTransfer::OPEN, true) || $refuse();

                return $this->putBack($transfer, 'rejected', $by, $reason, null);
            }
            in_array($transfer->status, ['in_transit', 'receiving', 'received'], true) || $refuse();
            if ($step === 'claim' && $transfer->status === 'in_transit') {
                $transfer->update(['status' => 'receiving', 'closed_by' => $by]);
            }
            if ($step === 'received' && $transfer->status !== 'received') {
                $transfer->update(['status' => 'received', 'closed_by' => $by, 'closed_at' => now()]);
                Audit::record('stock_transfer.received', (string) $transfer->id, ['reference' => $transfer->reference, 'by' => $by]);
            }

            return $transfer;
        }, 5);
    }

    // ---- Receiving branch ----

    /** @return array{branches: array, transfers: array} */
    public function incoming(): array
    {
        $peers = $this->peers->all();
        $branches = $transfers = [];
        foreach ($this->peers->pending() as $host => $rows) {
            $branches[] = ['host' => $host, 'name' => $peers[$host]['name'], 'reachable' => $rows !== null];
            foreach ($rows ?? [] as $row) {
                $row = $this->checked($row);
                $local = StockTransfer::where('uuid', $row['uuid'])->where('direction', 'in')->first();
                if ($local) {
                    // Received here, but the sending branch missed the confirmation: tell it again.
                    $this->acknowledge($peers[$host], $local);

                    continue;
                }
                foreach ($row['lines'] as &$line) {
                    $line['match'] = $this->match($line)?->only(['id', 'sku', 'name', 'active']);
                }
                unset($line);
                $transfers[] = $row + ['branch' => $host, 'branch_name' => $peers[$host]['name']];
            }
        }

        return ['branches' => $branches, 'transfers' => $transfers];
    }

    private function match(array $line): ?Item
    {
        return Item::where('sku', $line['sku'])->first() ?? ($line['barcode'] !== null ? Item::where('barcode', $line['barcode'])->first() : null);
    }

    /** @param array<int, int> $itemIds this branch's item for each line position */
    public function receive(string $uuid, string $host, array $itemIds, User $user): StockTransfer
    {
        $peer = $this->peers->find($host);
        $transfer = $this->settled($uuid, 'received');
        if (! $transfer) {
            $row = $this->fetch($peer, $uuid);
            $transfer = DB::transaction(function () use ($uuid, $peer, $row, $itemIds, $user) {
                $this->lock($uuid);
                if ($existing = $this->settled($uuid, 'received')) {
                    return $existing;
                }
                $transfer = $this->record($row, $peer, 'received', $user);
                $items = $positions = [];
                foreach ($row['lines'] as $line) {
                    $itemId = $itemIds[$line['position']] ?? null;
                    if (! $itemId) {
                        throw ValidationException::withMessages(['items' => 'Choose this branch’s item for '.$line['name'].'.']);
                    }
                    foreach ($line['batches'] as $batch) {
                        $items[] = [
                            'item_id' => $itemId, 'quantity' => $batch['quantity'], 'unit_cost' => $batch['unit_cost'], 'brand' => $batch['brand'],
                            'batch' => $batch['batch'], 'supplier_id' => $batch['supplier'] === null ? null : Supplier::whereRaw('LOWER(name) = LOWER(?)', [$batch['supplier']])->value('id'),
                            'serials' => $batch['serials'] ? implode("\n", $batch['serials']) : null,
                        ];
                        $positions[] = $line['position'];
                    }
                }
                $result = app(Ledger::class)->post([
                    'request_key' => $uuid, 'kind' => 'transfer_in', 'reference' => $row['reference'], 'reason' => 'Transfer from '.$peer['name'],
                    'actor_reference' => 'user:'.$user->id, 'items' => $items,
                ], 'inventory', $user->id);
                foreach ($row['lines'] as $line) {
                    $first = array_search($line['position'], $positions, true);
                    $transfer->lines()->create(['item_id' => $itemIds[$line['position']], 'stock_movement_id' => $result['movements'][$first]['id']] + $line);
                }
                Audit::record('stock_transfer.received', (string) $transfer->id, ['reference' => $transfer->reference, 'branch' => $peer['host']]);
                // Last, so that a refusal or no answer rolls back the stock posted above.
                $this->peers->ask($peer, '/'.$uuid.'/claim', ['by' => $user->name]);

                return $transfer;
            });
        }
        $this->acknowledge($peer, $transfer);

        return $transfer;
    }

    public function reject(string $uuid, string $host, string $reason, User $user): StockTransfer
    {
        $peer = $this->peers->find($host);
        if ($existing = $this->settled($uuid, 'rejected')) {
            return $existing;
        }
        $row = $this->fetch($peer, $uuid);

        return DB::transaction(function () use ($uuid, $peer, $row, $reason, $user) {
            // The same lock as receive(): nobody here can accept the stock while it is being sent back.
            $this->lock($uuid);
            if ($existing = $this->settled($uuid, 'rejected')) {
                return $existing;
            }
            $transfer = $this->record($row, $peer, 'rejected', $user, $reason);
            foreach ($row['lines'] as $line) {
                $transfer->lines()->create($line);
            }
            Audit::record('stock_transfer.rejected', (string) $transfer->id, ['reference' => $transfer->reference, 'reason' => $reason]);
            $this->peers->ask($peer, '/'.$uuid.'/reject', ['by' => $user->name, 'reason' => $reason]);

            return $transfer;
        });
    }

    private function settled(string $uuid, string $status): ?StockTransfer
    {
        $transfer = StockTransfer::where('uuid', $uuid)->first();
        abort_if($transfer && ($transfer->direction !== 'in' || $transfer->status !== $status), 409, 'This transfer is already '.$transfer?->status.' in this branch.');

        return $transfer;
    }

    private function record(array $row, array $peer, string $status, User $user, ?string $reason = null): StockTransfer
    {
        return StockTransfer::create([
            'uuid' => $row['uuid'], 'direction' => 'in', 'status' => $status, 'reference' => $row['reference'], 'branch_host' => $peer['host'],
            'branch_name' => $peer['name'], 'note' => $row['note'], 'close_reason' => $reason, 'sent_by' => $row['sent_by'],
            'closed_by' => $user->name, 'created_by' => $user->id, 'sent_at' => $row['sent_at'], 'closed_at' => now(),
        ]);
    }

    private function acknowledge(array $peer, StockTransfer $transfer): void
    {
        if ($transfer->status !== 'received') {
            return;
        }
        try {
            $this->peers->ask($peer, '/'.$transfer->uuid.'/received', ['by' => $transfer->closed_by]);
        } catch (HttpException) {
            // Already logged. The sending branch shows "receiving" until the next incoming() repeats this.
        }
    }

    private function fetch(array $peer, string $uuid): array
    {
        $row = $this->peers->ask($peer, '', ['uuid' => $uuid])->json('data.0');
        abort_unless($row, 409, 'This transfer is no longer waiting in the sending branch. Refresh the list.');

        return $this->checked($row);
    }

    private function checked(mixed $row): array
    {
        $validator = Validator::make(['row' => $row], [
            'row' => 'required|array', 'row.uuid' => 'required|uuid', 'row.reference' => 'required|string|max:60', 'row.status' => 'required|string',
            'row.note' => 'present|nullable|string|max:500', 'row.sent_by' => 'present|nullable|string|max:255', 'row.sent_at' => 'required|date',
            'row.lines' => 'required|array|min:1|max:100', 'row.lines.*.position' => 'required|integer|distinct', 'row.lines.*.sku' => 'required|string|max:255',
            'row.lines.*.barcode' => 'present|nullable|string|max:500', 'row.lines.*.name' => 'required|string|max:255', 'row.lines.*.unit' => 'required|string|max:50',
            'row.lines.*.serial_tracking' => 'required|boolean', 'row.lines.*.quantity' => 'required|integer|min:1', 'row.lines.*.batches' => 'required|array|min:1',
            'row.lines.*.batches.*.quantity' => 'required|integer|min:1', 'row.lines.*.batches.*.unit_cost' => 'required|integer|min:0',
            'row.lines.*.batches.*.brand' => 'present|nullable|string|max:100', 'row.lines.*.batches.*.batch' => 'present|nullable|string|max:255',
            'row.lines.*.batches.*.supplier' => 'present|nullable|string|max:255', 'row.lines.*.batches.*.serials' => 'present|array', 'row.lines.*.batches.*.serials.*' => 'string|max:120',
        ]);
        $valid = $validator->passes() ? $validator->validated()['row'] : null;
        foreach ($valid['lines'] ?? [] as $line) {
            $valid = array_sum(array_column($line['batches'], 'quantity')) === $line['quantity'] ? $valid : null;
        }
        abort_unless($valid, 502, 'The sending branch returned transfer details this branch cannot read.');

        return $valid;
    }

    private function lock(string $uuid): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['stock-transfer:'.$uuid]);
    }
}
