<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Item;
use App\Models\User;
use App\Services\BranchCatalogueSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BranchCatalogueSyncTest extends TestCase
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
        return Item::create($extra + ['name' => $name, 'sku' => $sku, 'barcode' => 'B-'.$sku, 'category_id' => $this->category->id, 'unit' => 'piece', 'cost' => 900, 'price' => 14000, 'warranty_days' => 30]);
    }

    private function row(string $sku, string $name, array $extra = []): array
    {
        return $extra + ['sku' => $sku, 'barcode' => 'B-'.$sku, 'name' => $name, 'unit' => 'piece', 'serial_tracking' => true, 'price' => 5000, 'warranty_days' => 90, 'brand' => null, 'part_number' => null,
            'colour' => null, 'capacity' => null, 'grade' => null, 'category' => 'LCD / Display', 'phone_models' => [], 'active' => true, 'deleted' => false];
    }

    private function signIn(string $role = 'admin'): void
    {
        $this->actingAs(User::create(['name' => 'Staff', 'email' => $role.'@example.test', 'password' => 'test-password', 'role' => $role, 'active' => true]));
    }

    private function fakePeer(array $rows, array $refuse = []): void
    {
        Http::fake([
            self::PEER.'/list' => Http::response(['data' => $rows]),
            self::PEER.'/create-many' => fn (ClientRequest $r) => Http::response(['data' => array_map(fn (array $item) => in_array($item['sku'], $refuse, true)
                ? ['sku' => $item['sku'], 'status' => 'refused', 'message' => 'Refused there.'] : ['sku' => $item['sku'], 'status' => 'created', 'message' => null], $r['items'])]),
        ]);
    }

    private function skus(array $entries): array
    {
        return array_column($entries, 'sku');
    }

    public function test_only_administrators_and_peers_have_access(): void
    {
        $this->getJson('/api/v1/items/sync')->assertUnauthorized();
        $this->postJson('/api/v1/peer/items/list')->assertUnauthorized();
        $this->postJson('/api/v1/peer/items/create-many')->assertUnauthorized();
        $this->signIn('technician');
        $this->getJson('/api/v1/items/sync')->assertForbidden();
        $this->postJson('/api/v1/items/sync')->assertForbidden();
    }

    public function test_preview_changes_nothing_and_sync_adds_missing_items_both_ways(): void
    {
        $both = $this->item('VGS-1', 'In both');
        $this->item('VGKK-1', 'Only here');
        $this->item('VGKK-2', 'Inactive here', ['active' => false]);
        $this->fakePeer([$this->row('VGS-1', 'Renamed there'), $this->row('VGKL-1', 'Only there'), $this->row('VGKL-2', 'Inactive there', ['active' => false])]);
        $this->signIn();

        $preview = $this->getJson('/api/v1/items/sync')->assertOk()->json('branches.0');
        $this->assertSame([['VGKL-1'], ['VGKK-1'], []], [$this->skus($preview['here']), $this->skus($preview['there']), $preview['check']]);
        $this->assertSame(3, Item::count());
        Http::assertSentCount(1);

        $result = $this->postJson('/api/v1/items/sync')->assertOk()->json('branches.0');
        $this->assertSame([['VGKL-1'], ['VGKK-1'], [], 0, null], [$this->skus($result['here']), $this->skus($result['there']), $result['check'], $result['remaining'], $result['error']]);
        $added = Item::where('sku', 'VGKL-1')->sole();
        $this->assertSame(['B-VGKL-1', 5000, 90, true, 0], [$added->barcode, $added->price, $added->warranty_days, $added->serial_tracking, $added->stock]);
        $this->assertSame(['In both', 14000], [$both->fresh()->name, $both->fresh()->price]);
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/create-many') && array_column($r['items'], 'sku') === ['VGKK-1']
            && ! array_intersect(['cost', 'stock', 'notes', 'supplier_id'], array_keys($r['items'][0])));
        $this->assertSame(['VGKK-1'], AuditLog::where('action', 'items.synced_to_branch')->sole()->details['skus']);
    }

    public function test_possible_duplicates_and_deleted_items_are_reported_not_added(): void
    {
        $this->item('VGKK-1', 'LCD  Sam A02');
        $this->item('VGKK-2', 'Local', ['barcode' => 'SHARED']);
        $this->item('VGKK-3', 'Gone')->delete();
        $this->item('VGKK-4', 'Refused');
        $this->fakePeer([$this->row('VGKL-1', 'lcd sam a02'), $this->row('VGKL-2', 'Other', ['barcode' => 'SHARED']), $this->row('VGKK-3', 'Gone')], ['VGKK-4']);
        $this->signIn();

        $preview = $this->getJson('/api/v1/items/sync')->assertOk()->json('branches.0');
        $this->assertSame([[], ['VGKK-4']], [$preview['here'], $this->skus($preview['there'])]);
        $this->assertSame(['VGKL-1', 'VGKL-2', 'VGKK-3'], $this->skus($preview['check']));

        $result = $this->postJson('/api/v1/items/sync')->assertOk()->json('branches.0');
        $this->assertSame([[], []], [$result['here'], $result['there']]);
        $this->assertSame('Refused there.', array_column($result['check'], 'reason', 'sku')['VGKK-4']);
        $this->assertSame(4, Item::withTrashed()->count());
    }

    public function test_an_item_from_one_branch_reaches_the_others_and_unreachable_branches_are_reported(): void
    {
        config(['sbm.peers' => [['name' => 'A', 'url' => 'https://a.example.test'], ['name' => 'B', 'url' => 'https://b.example.test'], ['name' => 'Down', 'url' => 'https://down.example.test']]]);
        Http::fake([
            'https://a.example.test/*/list' => Http::response(['data' => [$this->row('A-1', 'From A')]]),
            'https://b.example.test/*/list' => Http::response(['data' => []]),
            'https://b.example.test/*/create-many' => Http::response('', 500),
            'https://down.example.test/*' => fn () => throw new ConnectionException('Connection refused'),
        ]);
        $this->signIn();

        $preview = $this->getJson('/api/v1/items/sync')->assertOk()->json('branches');
        $this->assertSame([['A-1'], ['A-1'], false], [$this->skus($preview[0]['here']), $this->skus($preview[1]['there']), $preview[2]['reachable']]);
        $result = $this->postJson('/api/v1/items/sync')->assertOk()->json('branches');
        $this->assertSame([['A-1'], []], [$this->skus($result[0]['here']), $result[1]['there']]);
        $this->assertStringContainsString('Sync again', $result[1]['error']);
    }

    public function test_a_large_sync_continues_on_the_next_run(): void
    {
        $this->fakePeer(array_map(fn (int $n) => $this->row('KL-'.$n, 'Part '.$n), range(1, BranchCatalogueSync::LIMIT + 1)));
        $this->signIn();
        $this->assertSame(1, $this->postJson('/api/v1/items/sync')->assertOk()->json('branches.0.remaining'));
        $this->assertSame(0, $this->postJson('/api/v1/items/sync')->assertOk()->json('branches.0.remaining'));
        $this->assertSame(BranchCatalogueSync::LIMIT + 1, Item::count());
    }

    public function test_peers_list_the_catalogue_and_add_items_one_by_one(): void
    {
        $this->item('VGKK-1', 'Here');
        $this->item('VGKK-2', 'Deleted')->delete();
        $headers = ['Authorization' => 'Bearer '.self::TOKEN];
        $rows = $this->withHeaders($headers)->postJson('/api/v1/peer/items/list')->assertOk()->json('data');
        $this->assertSame([['VGKK-1', false], ['VGKK-2', true]], array_map(fn ($row) => [$row['sku'], $row['deleted']], $rows));
        $this->assertArrayNotHasKey('cost', $rows[0]);

        $data = $this->withHeaders($headers)->postJson('/api/v1/peer/items/create-many', ['branch' => 'b', 'by' => 'Admin', 'items' => [
            $this->row('VGKL-1', 'New'), $this->row('VGKK-1', 'Here'), $this->row('VGKL-2', 'Clash', ['barcode' => 'B-VGKK-1']), $this->row('VGKL-3', 'Bad', ['unit' => 'box']),
        ]])->assertOk()->json('data');
        $this->assertSame(['created', 'exists', 'refused', 'refused'], array_column($data, 'status'));
        $this->assertSame(['VGKK-1', 'VGKL-1'], Item::orderBy('sku')->pluck('sku')->all());
    }
}
