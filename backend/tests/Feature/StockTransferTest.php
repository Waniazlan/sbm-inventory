<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Movement;
use App\Models\StockBatch;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockTransferTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'peer-token-0123456789abcdef0123456789abcdef';

    private const PEER = 'inventory2.example.test';

    private User $admin;

    private Item $screen;

    private Item $cable;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://inventory.example.test', 'sbm.peer_token' => self::TOKEN, 'sbm-sso.branch_id' => 1,
            'sbm.peers' => [['name' => 'Kok Lanas', 'url' => 'https://'.self::PEER]]]);
        $this->admin = User::create(['name' => 'Main Admin', 'email' => 'transfer@example.test', 'password' => 'test-password', 'role' => 'admin', 'active' => true]);
        $category = Category::create(['name' => 'Parts']);
        $this->supplier = Supplier::create(['name' => 'Screen Supplier']);
        $this->screen = Item::create(['name' => 'Screen', 'sku' => 'VGS-000010', 'barcode' => 'P-10', 'category_id' => $category->id, 'cost' => 1, 'serial_tracking' => true]);
        $this->cable = Item::create(['name' => 'Cable', 'sku' => 'VGS-000011', 'barcode' => 'P-11', 'category_id' => $category->id, 'cost' => 1]);
        $this->cable->refresh();
        $this->actingAs($this->admin);
    }

    private function receipt(Item $item, int $quantity, int $cost, array $extra = []): void
    {
        $this->postJson('/api/v1/movements', ['request_key' => (string) Str::uuid(), 'kind' => 'receipt', 'item_id' => $item->id, 'quantity' => $quantity,
            'unit_cost' => $cost, 'supplier_id' => $this->supplier->id, 'reference' => 'GRN'] + $extra)->assertOk();
    }

    private function send(array $items, array $extra = [])
    {
        return $this->postJson('/api/v1/transfers', $extra + ['request_key' => (string) Str::uuid(), 'branch' => self::PEER, 'note' => 'For the weekend', 'items' => $items]);
    }

    private function peer(string $path = '', array $body = [], string $branch = self::PEER)
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.self::TOKEN])->postJson('/api/v1/peer/transfers'.$path, $body + ['branch' => $branch]);
    }

    private function incomingRow(array $lines, array $extra = []): array
    {
        return $extra + ['uuid' => (string) Str::uuid(), 'reference' => 'TRF2-000001', 'status' => 'in_transit', 'note' => null, 'sent_by' => 'Kok Lanas Admin', 'sent_at' => now()->toIso8601String(), 'lines' => $lines];
    }

    private function line(Item $item, array $batches, array $extra = []): array
    {
        return $extra + ['position' => 0, 'sku' => $item->sku, 'barcode' => $item->barcode, 'name' => $item->name, 'unit' => 'piece', 'serial_tracking' => $item->serial_tracking,
            'quantity' => array_sum(array_column($batches, 'quantity')), 'batches' => array_map(fn ($b) => $b + ['unit_cost' => 700, 'brand' => null, 'batch' => null, 'supplier' => null, 'serials' => []], $batches)];
    }

    private function fakePeer(array $row, mixed $claim = null): void
    {
        Http::fake([
            'https://'.self::PEER.'/api/v1/peer/transfers' => Http::response(['data' => [$row]]),
            'https://'.self::PEER.'/api/v1/peer/transfers/*/claim' => $claim ?? Http::response(['status' => 'receiving']),
            'https://'.self::PEER.'/api/v1/peer/transfers/*' => Http::response(['status' => 'ok']),
        ]);
    }

    private function accept(array $row, array $items)
    {
        return $this->postJson('/api/v1/transfers/incoming/'.$row['uuid'].'/receive', ['branch' => self::PEER,
            'items' => array_map(fn ($item, $position) => ['position' => $position, 'item_id' => $item->id], $items, array_keys($items))]);
    }

    public function test_sending_deducts_stock_and_records_cost_brand_supplier_and_serials(): void
    {
        $this->receipt($this->screen, 2, 5000, ['serials' => "S-1\nS-2", 'brand' => 'Brand A', 'batch' => 'B1']);
        $this->receipt($this->screen, 1, 6000, ['serials' => 'S-3', 'brand' => 'Brand B']);
        $this->receipt($this->cable, 2, 100);
        $this->receipt($this->cable, 5, 150);
        $response = $this->send([['item_id' => $this->screen->id, 'quantity' => 2, 'serials' => "S-3\nS-1"], ['item_id' => $this->cable->id, 'quantity' => 3]])->assertCreated();
        $id = $response->json('id');
        $response->assertJsonPath('reference', sprintf('TRF1-%06d', $id))->assertJsonPath('status', 'in_transit')->assertJsonPath('branch_name', 'Kok Lanas');
        $this->assertSame([1, 4], [$this->screen->fresh()->stock, $this->cable->fresh()->stock]);
        $this->assertSame([false, true, false], ItemUnit::orderBy('serial_number')->pluck('in_stock')->all());

        $row = $this->peer()->assertOk()->json('data.0');
        $this->assertSame(['quantity' => 1, 'unit_cost' => 5000, 'brand' => 'Brand A', 'batch' => 'B1', 'supplier' => 'Screen Supplier', 'serials' => ['S-1']], array_replace(array_flip(['quantity', 'unit_cost', 'brand', 'batch', 'supplier', 'serials']), $row['lines'][0]['batches'][0]));
        $this->assertSame([5000, 6000], array_column($row['lines'][0]['batches'], 'unit_cost'));
        $this->assertSame([[2, 100], [1, 150]], array_map(fn ($b) => [$b['quantity'], $b['unit_cost']], $row['lines'][1]['batches']));
        $this->artisan('inventory:reconcile')->assertSuccessful();
    }

    public function test_sending_is_idempotent_and_refuses_bad_requests_without_moving_stock(): void
    {
        $this->receipt($this->screen, 2, 5000, ['serials' => "S-1\nS-2"]);
        $this->receipt($this->cable, 2, 100);
        $this->send([['item_id' => $this->cable->id, 'quantity' => 3]])->assertUnprocessable();
        $this->send([['item_id' => $this->screen->id, 'quantity' => 2, 'serials' => 'S-1']])->assertUnprocessable();
        $this->send([['item_id' => $this->screen->id, 'quantity' => 1, 'serials' => 'NOPE']])->assertUnprocessable()->assertSee('VGS-000010');
        $this->send([['item_id' => $this->cable->id, 'quantity' => 1], ['item_id' => $this->cable->id, 'quantity' => 1]])->assertUnprocessable();
        $this->send([['item_id' => $this->cable->id, 'quantity' => 1]], ['branch' => 'elsewhere.example.test'])->assertUnprocessable();
        $this->assertSame([0, 2, 2], [StockTransfer::count(), $this->screen->fresh()->stock, $this->cable->fresh()->stock]);

        $key = ['request_key' => (string) Str::uuid()];
        $first = $this->send([['item_id' => $this->cable->id, 'quantity' => 1]], $key)->assertCreated()->json('id');
        $this->assertSame($first, $this->send([['item_id' => $this->cable->id, 'quantity' => 1]], $key)->assertSuccessful()->json('id'));
        $this->send([['item_id' => $this->cable->id, 'quantity' => 2]], $key)->assertConflict();
        $this->assertSame(1, $this->cable->fresh()->stock);
    }

    public function test_stock_frozen_for_a_supplier_return_cannot_be_sent(): void
    {
        $this->receipt($this->cable, 3, 100);
        $this->postJson('/api/v1/supplier-returns', ['request_key' => (string) Str::uuid(), 'item_id' => $this->cable->id, 'supplier_id' => $this->supplier->id, 'quantity' => 2, 'reason' => 'Faulty'])->assertCreated();
        $this->send([['item_id' => $this->cable->id, 'quantity' => 2]])->assertUnprocessable();
        $this->send([['item_id' => $this->cable->id, 'quantity' => 1]])->assertCreated();
    }

    public function test_cancelling_puts_stock_back_only_while_in_transit(): void
    {
        $this->receipt($this->screen, 2, 5000, ['serials' => "S-1\nS-2"]);
        $sent = $this->send([['item_id' => $this->screen->id, 'quantity' => 1, 'serials' => 'S-1']])->json();
        $this->postJson('/api/v1/transfers/'.$sent['id'].'/cancel')->assertOk()->assertJsonPath('status', 'cancelled');
        $this->postJson('/api/v1/transfers/'.$sent['id'].'/cancel')->assertOk();
        $this->assertSame([2, 2], [$this->screen->fresh()->stock, ItemUnit::where('in_stock', true)->count()]);
        $this->peer('/'.$sent['uuid'].'/claim', ['by' => 'Kok Lanas Admin'])->assertConflict();

        $sent = $this->send([['item_id' => $this->screen->id, 'quantity' => 1, 'serials' => 'S-1']])->json();
        $this->peer('/'.$sent['uuid'].'/claim', ['by' => 'Kok Lanas Admin'])->assertOk()->assertJsonPath('status', 'receiving');
        $this->postJson('/api/v1/transfers/'.$sent['id'].'/cancel')->assertConflict();
        $this->peer('/'.$sent['uuid'].'/claim', ['by' => 'Kok Lanas Admin'])->assertOk();
        $this->peer('/'.$sent['uuid'].'/received', ['by' => 'Kok Lanas Admin'])->assertOk()->assertJsonPath('status', 'received');
        $this->peer('/'.$sent['uuid'].'/reject', ['by' => 'Kok Lanas Admin', 'reason' => 'Too late'])->assertConflict();
        $this->postJson('/api/v1/transfers/'.$sent['id'].'/cancel')->assertConflict();
        $this->assertSame(1, $this->screen->fresh()->stock);
        $this->assertSame([], $this->peer()->json('data'));
        $this->artisan('inventory:reconcile')->assertSuccessful();
    }

    public function test_a_rejection_puts_stock_back_once_and_only_the_destination_can_reject(): void
    {
        $this->receipt($this->cable, 5, 100);
        $sent = $this->send([['item_id' => $this->cable->id, 'quantity' => 4]])->json();
        $this->peer('/'.$sent['uuid'].'/reject', ['by' => 'X', 'reason' => 'Wrong branch'], 'inventory3.example.test')->assertNotFound();
        $this->assertSame([], $this->peer('', [], 'inventory3.example.test')->json('data'));
        $this->peer('/'.$sent['uuid'].'/reject', ['by' => 'Kok Lanas Admin'])->assertUnprocessable();
        $this->peer('/'.$sent['uuid'].'/reject', ['by' => 'Kok Lanas Admin', 'reason' => 'Damaged'])->assertOk();
        $this->peer('/'.$sent['uuid'].'/reject', ['by' => 'Kok Lanas Admin', 'reason' => 'Damaged'])->assertOk();
        $this->assertSame(5, $this->cable->fresh()->stock);
        $this->getJson('/api/v1/transfers?status=rejected')->assertOk()->assertJsonPath('data.0.close_reason', 'Damaged')->assertJsonPath('data.0.closed_by', 'Kok Lanas Admin');
        $this->artisan('inventory:reconcile')->assertSuccessful();
    }

    public function test_receiving_recreates_the_batches_and_confirms_with_the_sender(): void
    {
        $row = $this->incomingRow([
            $this->line($this->screen, [['quantity' => 1, 'unit_cost' => 5000, 'brand' => 'Brand A', 'supplier' => 'screen supplier', 'serials' => ['K-1']], ['quantity' => 1, 'unit_cost' => 6000, 'supplier' => 'Unknown here', 'serials' => ['K-2']]]),
            $this->line($this->cable, [['quantity' => 3]], ['position' => 1]),
        ]);
        $this->fakePeer($row);
        $this->getJson('/api/v1/transfers/incoming')->assertOk()->assertJsonPath('branches.0.reachable', true)
            ->assertJsonPath('transfers.0.lines.0.match.id', $this->screen->id)->assertJsonPath('transfers.0.branch_name', 'Kok Lanas');
        $this->accept($row, [$this->screen, $this->cable])->assertCreated()->assertJsonPath('status', 'received');
        $this->accept($row, [$this->screen, $this->cable])->assertOk();

        $this->assertSame([2, 3], [$this->screen->fresh()->stock, $this->cable->fresh()->stock]);
        $batches = StockBatch::withBrand()->where('stock_batches.item_id', $this->screen->id)->orderBy('stock_batches.id')->get();
        $this->assertSame([[5000, $this->supplier->id, 'Brand A', 'transfer'], [6000, null, null, 'transfer']], $batches->map(fn ($b) => [$b->unit_cost, $b->supplier_id, $b->effective_brand, $b->cost_source])->all());
        $this->assertSame(['K-1', 'K-2'], ItemUnit::where('in_stock', true)->orderBy('id')->pluck('serial_number')->all());
        Http::assertSent(fn ($request) => str_ends_with($request->url(), $row['uuid'].'/received') && $request['branch'] === 'inventory.example.test');
        // Still listed by the sender: confirmed again and hidden here.
        $this->getJson('/api/v1/transfers/incoming')->assertOk()->assertJsonPath('transfers', []);
        $this->artisan('inventory:reconcile')->assertSuccessful();
    }

    public function test_nothing_is_received_when_the_sender_refuses_or_does_not_answer(): void
    {
        $row = $this->incomingRow([$this->line($this->cable, [['quantity' => 3]])]);
        $answer = fn () => Http::response(['message' => 'Transfer TRF2-000001 is already cancelled in the sending branch.'], 409);
        $this->fakePeer($row, function () use (&$answer) {
            return $answer();
        });
        $this->accept($row, [$this->cable])->assertConflict()->assertSee('already cancelled');
        $answer = fn () => throw new ConnectionException('timeout');
        $this->accept($row, [$this->cable])->assertStatus(503);
        $this->assertSame([0, 0, 0, 0], [$this->cable->fresh()->stock, Movement::count(), StockTransfer::count(), StockBatch::count()]);
        $answer = fn () => Http::response(['status' => 'receiving']);
        $this->accept($row, [$this->cable])->assertCreated();
        $this->assertSame(3, $this->cable->fresh()->stock);
    }

    public function test_the_receiver_can_choose_another_item_but_must_choose_one_and_serials_must_be_free(): void
    {
        $this->receipt($this->screen, 1, 5000, ['serials' => 'K-1']);
        $row = $this->incomingRow([$this->line($this->cable, [['quantity' => 2]], ['sku' => 'NEW-1', 'barcode' => null]), $this->line($this->screen, [['quantity' => 1, 'serials' => ['K-1']]], ['position' => 1])]);
        $this->fakePeer($row);
        $this->getJson('/api/v1/transfers/incoming')->assertJsonPath('transfers.0.lines.0.match', null);
        $this->accept($row, [$this->cable])->assertUnprocessable()->assertSee('Screen');
        $this->accept($row, [$this->cable, $this->screen])->assertUnprocessable()->assertSee('K-1');
        $this->assertSame([0, 1], [$this->cable->fresh()->stock, $this->screen->fresh()->stock]);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/claim'));
    }

    public function test_a_unit_sent_away_can_come_back_and_be_sold_from_its_new_batch(): void
    {
        $this->receipt($this->screen, 1, 5000, ['serials' => 'S-1']);
        $sent = $this->send([['item_id' => $this->screen->id, 'quantity' => 1, 'serials' => 'S-1']])->json();
        $this->peer('/'.$sent['uuid'].'/claim', ['by' => 'K']);
        $this->peer('/'.$sent['uuid'].'/received', ['by' => 'K'])->assertOk();
        $this->getJson('/api/v1/items/lookup?barcode=S-1')->assertJsonPath('status', 'Transferred to another branch');
        $row = $this->incomingRow([$this->line($this->screen, [['quantity' => 1, 'unit_cost' => 5000, 'serials' => ['S-1']]])]);
        $this->fakePeer($row);
        $this->accept($row, [$this->screen])->assertCreated();
        $this->assertSame(1, ItemUnit::count());
        $this->artisan('inventory:reconcile')->assertSuccessful();
        $this->postJson('/api/v1/movements', ['request_key' => (string) Str::uuid(), 'kind' => 'manual_out', 'item_id' => $this->screen->id, 'quantity' => 1, 'serials' => 'S-1', 'reason' => 'Sold'])->assertOk();
        $this->artisan('inventory:reconcile')->assertSuccessful();
    }

    public function test_rejecting_records_history_and_blocks_a_later_receipt(): void
    {
        $row = $this->incomingRow([$this->line($this->cable, [['quantity' => 2]])]);
        $this->fakePeer($row);
        $this->postJson('/api/v1/transfers/incoming/'.$row['uuid'].'/reject', ['branch' => self::PEER, 'reason' => 'Not ordered'])->assertCreated()->assertJsonPath('status', 'rejected');
        $this->accept($row, [$this->cable])->assertConflict();
        $this->assertSame([0, 1], [$this->cable->fresh()->stock, StockTransfer::where('direction', 'in')->count()]);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/reject') && $request['reason'] === 'Not ordered');
    }

    public function test_transfer_movements_cannot_be_reversed_and_items_in_transit_are_protected(): void
    {
        $this->receipt($this->cable, 1, 100);
        $sent = $this->send([['item_id' => $this->cable->id, 'quantity' => 1]])->json();
        $this->postJson('/api/v1/movements', ['request_key' => (string) Str::uuid(), 'kind' => 'reversal', 'movement_id' => Movement::where('type', 'transfer_out')->value('id'), 'reason' => 'Undo'])->assertUnprocessable();
        $this->deleteJson('/api/v1/items/'.$this->cable->id)->assertUnprocessable();
        $edit = ['name' => 'Cable', 'category_id' => $this->cable->category_id, 'unit' => 'piece', 'minimum_stock' => 0, 'active' => true, 'phone_model_ids' => [], 'serial_tracking' => true];
        $this->putJson('/api/v1/items/'.$this->cable->id, $edit)->assertUnprocessable();
        $this->postJson('/api/v1/transfers/'.$sent['id'].'/cancel')->assertOk();
        $this->putJson('/api/v1/items/'.$this->cable->id, $edit)->assertOk();
    }

    public function test_an_unreadable_or_unreachable_branch_is_reported(): void
    {
        Http::fake(['https://'.self::PEER.'/*' => fn () => throw new ConnectionException('down')]);
        $this->getJson('/api/v1/transfers/incoming')->assertOk()->assertJsonPath('branches.0.reachable', false)->assertJsonPath('transfers', []);
        $this->getJson('/api/v1/transfers/branches')->assertExactJson([['host' => self::PEER, 'name' => 'Kok Lanas']]);
        $this->postJson('/api/v1/transfers/incoming/'.Str::uuid().'/reject', ['branch' => self::PEER, 'reason' => 'Anything'])->assertStatus(503);
    }

    public function test_only_admins_and_branches_with_the_token_have_access(): void
    {
        $this->postJson('/api/v1/peer/transfers', ['branch' => self::PEER])->assertUnauthorized();
        $this->postJson('/api/v1/peer/transfers/'.Str::uuid().'/claim', ['branch' => self::PEER, 'by' => 'X'])->assertUnauthorized();
        $this->actingAs(User::create(['name' => 'Tech', 'email' => 'tech@example.test', 'password' => 'test-password', 'role' => 'technician', 'active' => true]));
        $this->getJson('/api/v1/transfers')->assertForbidden();
        $this->getJson('/api/v1/transfers/incoming')->assertForbidden();
        $this->send([['item_id' => $this->cable->id, 'quantity' => 1]])->assertForbidden();
    }
}
