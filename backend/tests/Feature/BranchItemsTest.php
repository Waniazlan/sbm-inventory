<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Item;
use App\Models\PhoneModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BranchItemsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'peer-token-0123456789abcdef0123456789abcdef';

    private const PEER = 'https://inventory2.example.test/api/v1/peer/items';

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = Category::create(['name' => 'LCD / Display']);
        config(['sbm.peer_token' => self::TOKEN, 'sbm.peers' => [['name' => 'Kok Lanas', 'url' => 'https://inventory2.example.test']]]);
    }

    private function item(string $sku, string $name, array $extra = []): Item
    {
        return Item::create($extra + ['name' => $name, 'sku' => $sku, 'category_id' => $this->category->id, 'cost' => 1500]);
    }

    private function signIn(string $role = 'admin'): void
    {
        $this->actingAs(User::create(['name' => 'Staff', 'email' => $role.'@example.test', 'password' => 'test-password', 'role' => $role, 'active' => true]));
    }

    private function peer(string $search, string $token = self::TOKEN)
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/v1/peer/items', ['search' => $search]);
    }

    private function row(array $extra = []): array
    {
        return $extra + ['sku' => 'VGKL-000011', 'barcode' => 'VGKL-P-00000011', 'name' => 'LCD SAM A02', 'category' => 'LCD / Display', 'unit' => 'piece', 'available_stock' => 2];
    }

    private function create(array $extra = [])
    {
        return $this->postJson('/api/v1/items', $extra + ['name' => 'LCD SAM A02', 'category_id' => $this->category->id, 'unit' => 'piece', 'minimum_stock' => 0, 'active' => true, 'phone_model_ids' => []]);
    }

    public function test_peers_need_the_shared_token(): void
    {
        $this->peer('lcd', 'wrong-token-0123456789abcdef0123456789abcd')->assertUnauthorized();
        $this->peer('x')->assertUnprocessable();
    }

    public function test_share_finds_active_items_by_sku_name_or_barcode_without_costs(): void
    {
        $this->item('VGKL-000011', 'LCD SAM A02 (A022F) / A12', ['barcode' => 'VGKL-P-00000011']);
        $this->item('VGKL-000012', 'LCD SAM A06');
        $this->item('VGKL-000013', 'LCD SAM A02 old', ['active' => false]);
        $this->item('VGKL-000014', 'LCD SAM A02 gone')->delete();
        $expected = [$this->row(['name' => 'LCD SAM A02 (A022F) / A12', 'available_stock' => 0])];

        foreach (['VGKL-000011', 'vgkl-000011', 'a02 sam', 'VGKL-P-00000011'] as $search) {
            $this->assertEquals($expected, $this->peer($search)->assertOk()->json('data'), $search);
        }
        $this->assertSame([], $this->peer('%%')->assertOk()->json('data'));
        $this->assertSame([], $this->peer('a\\b')->assertOk()->json('data'));
    }

    public function test_share_lists_the_exact_sku_first_and_limits_the_rest(): void
    {
        foreach (range(1, 12) as $n) {
            $this->item('KL-1'.$n, 'A part '.$n);
        }
        $this->item('KL-1', 'Z part');

        $rows = $this->peer('kl-1')->assertOk()->json('data');
        $this->assertCount(10, $rows);
        $this->assertSame('KL-1', $rows[0]['sku']);
    }

    public function test_administrators_search_and_see_which_skus_are_already_here(): void
    {
        $this->item('VGS-000424', 'Local name');
        Http::fake([self::PEER => Http::response(['data' => [$this->row(), $this->row(['sku' => 'VGS-000424']), ['sku' => null], 'bad']])]);
        $this->signIn();

        $this->getJson('/api/v1/items/branch-search?search=lcd')->assertOk()->assertExactJson(['branches' => [['name' => 'Kok Lanas', 'reachable' => true, 'items' => [
            $this->row() + ['here' => null],
            $this->row(['sku' => 'VGS-000424']) + ['here' => ['name' => 'Local name', 'deleted' => false]],
        ]]]]);
        Http::assertSent(fn (ClientRequest $r) => $r->hasHeader('Authorization', 'Bearer '.self::TOKEN) && $r['search'] === 'lcd');
    }

    public function test_search_is_for_administrators_and_survives_an_unreachable_branch(): void
    {
        $this->getJson('/api/v1/items/branch-search?search=lcd')->assertUnauthorized();
        $this->signIn('technician');
        $this->getJson('/api/v1/items/branch-search?search=lcd')->assertForbidden();
        Http::fake([self::PEER => fn () => throw new ConnectionException('Connection refused')]);
        $this->signIn();
        $this->getJson('/api/v1/items/branch-search?search=lcd')->assertOk()->assertExactJson(['branches' => [['name' => 'Kok Lanas', 'reachable' => false, 'items' => []]]]);
    }

    public function test_a_new_item_takes_the_sku_confirmed_by_the_other_branch(): void
    {
        Http::fake([self::PEER => Http::response(['data' => [$this->row()]])]);
        $this->signIn();

        $this->create(['branch_sku' => 'VGKL-000011', 'barcode' => 'VGKL-P-00000011'])->assertCreated()->assertJsonPath('sku', 'VGKL-000011')->assertJsonPath('barcode', 'VGKL-P-00000011');
        $this->create(['branch_sku' => 'VGKL-000011'])->assertUnprocessable()->assertJsonValidationErrors(['branch_sku' => 'already in this branch']);
        Item::where('sku', 'VGKL-000011')->first()->delete();
        $this->create(['branch_sku' => 'VGKL-000011'])->assertUnprocessable()->assertJsonValidationErrors(['branch_sku' => 'deleted item']);
        $this->assertSame(1, Item::withTrashed()->count());
    }

    public function test_an_unconfirmed_sku_is_refused(): void
    {
        $up = true;
        Http::fake([self::PEER => function () use (&$up) {
            return $up ? Http::response(['data' => [$this->row(['sku' => 'VGKL-0000111'])]]) : Http::response([], 500);
        }]);
        $this->signIn();

        $this->create(['branch_sku' => 'VGKL-000011'])->assertUnprocessable()->assertJsonValidationErrors(['branch_sku' => 'not found']);
        $up = false;
        $this->create(['branch_sku' => 'VGKL-000011'])->assertUnprocessable()->assertJsonValidationErrors(['branch_sku' => 'Could not confirm']);
        $this->assertSame(0, Item::count());
    }

    public function test_items_without_a_branch_sku_and_edits_do_not_ask_other_branches(): void
    {
        Http::fake();
        $this->signIn();
        $id = $this->create()->assertCreated()->json('id');
        $sku = Item::find($id)->sku;
        $this->putJson('/api/v1/items/'.$id, ['branch_sku' => 'VGKL-000011', 'name' => 'Renamed', 'category_id' => $this->category->id, 'unit' => 'piece', 'minimum_stock' => 0, 'active' => true, 'phone_model_ids' => []])
            ->assertOk()->assertJsonPath('sku', $sku);
        Http::assertNothingSent();
    }

    private function sent(array $extra = []): array
    {
        return $extra + ['sku' => 'VGKL-000017', 'barcode' => 'VGKL-P-00000017', 'name' => 'LCD NEW', 'category' => 'lcd / display', 'unit' => 'piece', 'serial_tracking' => true,
            'price' => 14000, 'warranty_days' => 30, 'brand' => null, 'part_number' => null, 'colour' => null, 'capacity' => null, 'grade' => null,
            'phone_models' => [['brand' => 'Samsung', 'name' => 'A02'], ['brand' => 'Unknown', 'name' => 'X']], 'branch' => 'inventory2.example.test', 'by' => 'Kok Lanas Admin'];
    }

    private function receive(array $extra = [], string $token = self::TOKEN)
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/v1/peer/items/create', $this->sent($extra));
    }

    public function test_an_item_from_another_branch_is_added_once_without_stock(): void
    {
        $phone = PhoneModel::create(['brand' => 'Samsung', 'name' => 'A02']);
        $this->receive([], 'wrong-token-0123456789abcdef0123456789abcd')->assertUnauthorized();
        $this->receive()->assertCreated()->assertExactJson(['created' => true]);
        $this->receive(['name' => 'Changed', 'price' => 1])->assertOk()->assertExactJson(['created' => false]);

        $item = Item::with('phoneModels')->sole();
        $this->assertSame(['VGKL-000017', 'VGKL-P-00000017', 'LCD NEW', $this->category->id, 14000, 30, true, 0], [$item->sku, $item->barcode, $item->name, $item->category_id, $item->price, $item->warranty_days, $item->serial_tracking, $item->stock]);
        $this->assertSame([$phone->id], $item->phoneModels->pluck('id')->all());
        $this->assertSame('Kok Lanas Admin', AuditLog::where('action', 'item.received_from_branch')->sole()->details['by']);
    }

    public function test_a_missing_category_is_created_only_when_the_item_is_added(): void
    {
        $this->item('LOCAL-1', 'Other product', ['barcode' => 'TAKEN']);
        $this->receive(['category' => 'HOUSING', 'barcode' => 'TAKEN'])->assertUnprocessable()->assertJsonValidationErrors('barcode');
        $this->assertFalse(Category::where('name', 'HOUSING')->exists());
        $this->receive(['category' => 'HOUSING'])->assertCreated();
        $this->assertSame('HOUSING', Item::where('sku', 'VGKL-000017')->sole()->category->name);

        Item::where('sku', 'VGKL-000017')->sole()->delete();
        $this->receive()->assertUnprocessable()->assertJsonValidationErrors(['sku' => 'deleted item']);
    }

    public function test_administrators_add_an_item_to_another_branch(): void
    {
        $item = $this->item('VGKK-000518', 'LCD NEW', ['price' => 14000, 'warranty_days' => 30, 'serial_tracking' => true]);
        $reply = Http::response(['created' => true], 201);
        Http::fake([self::PEER.'/create' => function () use (&$reply) {
            return $reply;
        }]);
        $url = '/api/v1/items/'.$item->id.'/branches';
        $host = ['host' => 'inventory2.example.test'];
        $this->postJson($url, $host)->assertUnauthorized();
        $this->signIn('technician');
        $this->postJson($url, $host)->assertForbidden();
        Http::assertNothingSent();

        $this->signIn();
        $this->postJson($url, $host)->assertOk()->assertExactJson(['branch' => 'Kok Lanas', 'created' => true]);
        Http::assertSent(fn (ClientRequest $r) => $r->hasHeader('Authorization', 'Bearer '.self::TOKEN) && $r['sku'] === 'VGKK-000518' && $r['category'] === 'LCD / Display'
            && $r['price'] === 14000 && $r['by'] === 'Staff' && ! array_intersect(['cost', 'supplier_id', 'stock', 'notes'], array_keys($r->data())));
        $this->assertSame(1, AuditLog::where('action', 'item.sent_to_branch')->count());

        $reply = Http::response(['message' => 'This barcode is already assigned to another item.'], 422);
        $this->postJson($url, $host)->assertUnprocessable()->assertJsonPath('message', 'Kok Lanas: This barcode is already assigned to another item.');
        $reply = Http::response('', 500);
        $this->postJson($url, $host)->assertStatus(503);
        $this->postJson($url, ['host' => 'evil.example.test'])->assertUnprocessable();
        $item->update(['active' => false]);
        $this->postJson($url, $host)->assertUnprocessable()->assertJsonValidationErrors('item');
    }
}
