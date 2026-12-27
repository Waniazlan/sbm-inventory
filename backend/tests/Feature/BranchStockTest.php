<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Item;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Ledger;
use App\Services\PortalBranchNames;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class BranchStockTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'peer-token-0123456789abcdef0123456789abcdef';

    private Item $screen;

    private Item $battery;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $category = Category::create(['name' => 'Parts']);
        $this->supplier = Supplier::create(['name' => 'Peer supplier']);
        $this->screen = Item::create(['name' => 'Screen', 'sku' => 'VGS-000010', 'barcode' => 'VGS-P-00000010', 'category_id' => $category->id, 'cost' => 1500, 'price' => 3000]);
        $this->battery = Item::create(['name' => 'Battery', 'sku' => 'VGS-000011', 'barcode' => 'MANUFACTURER-11', 'category_id' => $category->id, 'cost' => 800, 'price' => 2000]);
        config(['sbm.peer_token' => self::TOKEN, 'sbm.peers' => [['name' => 'Kok Lanas', 'url' => 'https://inventory2.example.test']]]);
    }

    private function receive(Item $item, int $quantity): void
    {
        $user = User::firstOrCreate(['email' => 'stock@example.test'], ['name' => 'Stock Admin', 'password' => 'test-password', 'role' => 'admin', 'active' => true]);
        app(Ledger::class)->post([
            'request_key' => (string) Str::uuid(), 'kind' => 'receipt', 'reference' => (string) Str::uuid(), 'reason' => 'Branch stock test',
            'supplier_id' => $this->supplier->id, 'unit_cost' => 1000, 'items' => [['item_id' => $item->id, 'quantity' => $quantity]],
        ], 'inventory', $user->id);
    }

    private function share(array $body, ?string $token = self::TOKEN)
    {
        return $this->withHeaders($token === null ? [] : ['Authorization' => 'Bearer '.$token])->postJson('/api/v1/peer/stock', $body);
    }

    public function test_peers_need_the_shared_token(): void
    {
        $body = ['skus' => ['VGS-000010'], 'barcodes' => []];
        $this->share($body, null)->assertUnauthorized();
        $this->share($body, 'wrong-token-0123456789abcdef0123456789abcd')->assertUnauthorized();
        $this->withHeaders(['Authorization' => 'Bearer '.str_repeat('s', 40)])->postJson('/api/v1/peer/stock', $body)->assertUnauthorized();
        config(['sbm.peer_token' => null]);
        $this->share($body)->assertUnauthorized();
    }

    public function test_peer_share_returns_quantities_by_sku_or_barcode_without_costs(): void
    {
        $this->receive($this->screen, 4);
        $this->receive($this->battery, 2);
        $other = Item::create(['name' => 'Unrequested', 'sku' => 'VGS-000012', 'category_id' => $this->screen->category_id]);
        $this->receive($other, 9);

        $rows = $this->share(['skus' => ['VGS-000010', 'NOT-HERE'], 'barcodes' => ['MANUFACTURER-11']])->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([
            ['sku' => 'VGS-000010', 'barcode' => 'VGS-P-00000010', 'stock' => 4, 'available_stock' => 4, 'unit' => 'piece', 'active' => true],
            ['sku' => 'VGS-000011', 'barcode' => 'MANUFACTURER-11', 'stock' => 2, 'available_stock' => 2, 'unit' => 'piece', 'active' => true],
        ], $rows);
    }

    public function test_peer_share_subtracts_supplier_return_reservations_and_hides_deleted_items(): void
    {
        $this->receive($this->screen, 3);
        $this->actingAs(User::where('email', 'stock@example.test')->first());
        $this->postJson('/api/v1/supplier-returns', [
            'request_key' => (string) Str::uuid(), 'item_id' => $this->screen->id, 'supplier_id' => $this->supplier->id,
            'quantity' => 1, 'status' => 'process', 'reason' => 'Defective supplied part',
        ])->assertCreated();
        $this->battery->delete();

        $rows = $this->share(['skus' => ['VGS-000010', 'VGS-000011'], 'barcodes' => []])->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame([3, 2], [$rows[0]['stock'], $rows[0]['available_stock']]);
    }

    public function test_peer_share_validates_the_request_size(): void
    {
        $this->share(['skus' => array_map(fn ($n) => 'SKU-'.$n, range(1, 101)), 'barcodes' => []])->assertUnprocessable();
        $this->share(['barcodes' => []])->assertUnprocessable();
    }

    public function test_staff_see_matching_stock_from_each_branch(): void
    {
        Http::fake(['https://inventory2.example.test/api/v1/peer/stock' => Http::response(['data' => [
            ['sku' => 'VGS-000010', 'barcode' => 'VGS-P-00000010', 'stock' => 5, 'available_stock' => 4, 'unit' => 'piece', 'active' => true],
            ['sku' => 'VGK-000001', 'barcode' => 'MANUFACTURER-11', 'stock' => 1, 'available_stock' => 1, 'unit' => 'set', 'active' => false],
        ]])]);
        $this->actingAs(User::create(['name' => 'Technician', 'email' => 'tech@example.test', 'password' => 'test-password', 'role' => 'technician', 'active' => true]));
        $missing = Item::create(['name' => 'Only here', 'sku' => 'VGS-000099', 'category_id' => $this->screen->category_id]);

        $this->getJson('/api/v1/branch-stock?'.http_build_query(['ids' => [$this->screen->id, $this->battery->id, $missing->id]]))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['branches' => [['name' => 'Kok Lanas', 'host' => 'inventory2.example.test', 'reachable' => true, 'items' => [
                (string) $this->screen->id => ['stock' => 5, 'available_stock' => 4, 'unit' => 'piece', 'active' => true],
                (string) $this->battery->id => ['stock' => 1, 'available_stock' => 1, 'unit' => 'set', 'active' => false],
            ]]]]);
        Http::assertSent(fn (ClientRequest $request) => $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)
            && $request['skus'] === ['VGS-000010', 'VGS-000011', 'VGS-000099'] && $request['barcodes'] === ['VGS-P-00000010', 'MANUFACTURER-11']);
    }

    public function test_an_unreachable_or_failing_branch_is_reported_without_breaking_the_page(): void
    {
        config(['sbm.peers' => [['name' => 'Down', 'url' => 'https://down.example.test'], ['name' => 'Broken', 'url' => 'https://broken.example.test']]]);
        Http::fake([
            'https://down.example.test/*' => fn () => throw new ConnectionException('Connection refused'),
            'https://broken.example.test/*' => Http::response(['message' => 'Invalid integration credentials.'], 401),
        ]);
        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'test-password', 'role' => 'admin', 'active' => true]));

        $this->getJson('/api/v1/branch-stock?'.http_build_query(['ids' => [$this->screen->id]]))->assertOk()
            ->assertJsonPath('branches.0.name', 'Down')->assertJsonPath('branches.0.reachable', false)
            ->assertJsonPath('branches.1.name', 'Broken')->assertJsonPath('branches.1.reachable', false);
    }

    public function test_without_configured_branches_nothing_is_requested(): void
    {
        Http::fake();
        config(['sbm.peers' => []]);
        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'test-password', 'role' => 'admin', 'active' => true]));

        $this->getJson('/api/v1/branch-stock?'.http_build_query(['ids' => [$this->screen->id]]))->assertOk()->assertExactJson(['branches' => []]);
        Http::assertNothingSent();
    }

    public function test_branch_stock_requires_sign_in_and_valid_ids(): void
    {
        $this->getJson('/api/v1/branch-stock?ids[]=1')->assertUnauthorized();
        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'test-password', 'role' => 'admin', 'active' => true]));
        $this->getJson('/api/v1/branch-stock')->assertUnprocessable();
        $this->getJson('/api/v1/branch-stock?'.http_build_query(['ids' => range(1, 101)]))->assertUnprocessable();
    }

    private function signedInTechnician(): void
    {
        $this->actingAs(User::create(['name' => 'Technician', 'email' => 'names@example.test', 'password' => 'test-password', 'role' => 'technician', 'active' => true]));
        config(['sbm-sso.issuer' => 'https://portal.example.test', 'sbm-sso.client_id' => 'client-id', 'sbm-sso.client_secret' => 'client-secret']);
    }

    private function branchNames(): array
    {
        return array_column($this->getJson('/api/v1/branch-stock?'.http_build_query(['ids' => [$this->screen->id]]))->assertOk()->json('branches'), 'name');
    }

    public function test_branches_are_labelled_with_the_portal_name_and_renames_follow(): void
    {
        $portalName = 'Kok Lanas Branch';
        Http::fake([
            'https://inventory2.example.test/*' => Http::response(['data' => []]),
            'https://portal.example.test/api/sso/branches' => function () use (&$portalName) {
                return Http::response(['data' => [
                    ['id' => 1, 'name' => 'Kubang Kerian', 'applications' => [['slug' => 'inventory', 'url' => 'https://inventory.example.test']]],
                    ['id' => 2, 'name' => $portalName, 'applications' => [['slug' => 'inventory', 'url' => 'https://INVENTORY2.example.test/'], ['slug' => 'sales', 'url' => 'https://sales2.example.test']]],
                ]]);
            },
        ]);
        $this->signedInTechnician();

        $this->assertSame(['Kok Lanas Branch'], $this->branchNames());
        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://portal.example.test/api/sso/branches'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('client-id:client-secret')));

        // Cached: a rename shows once the cached names expire, without asking the portal on every page.
        $portalName = 'Kok Lanas (renamed)';
        $this->assertSame(['Kok Lanas Branch'], $this->branchNames());
        $this->travel(PortalBranchNames::FRESH_SECONDS + 1)->seconds();
        $this->assertSame(['Kok Lanas (renamed)'], $this->branchNames());
        Http::assertSentCount(5);
    }

    public function test_the_configured_name_is_used_when_the_portal_does_not_know_the_branch_or_is_down(): void
    {
        $portalUp = true;
        Http::fake([
            'https://inventory2.example.test/*' => Http::response(['data' => []]),
            'https://portal.example.test/*' => function () use (&$portalUp) {
                return $portalUp
                    ? Http::response(['data' => [['id' => 2, 'name' => 'From portal', 'applications' => [['slug' => 'inventory', 'url' => 'https://inventory2.example.test']]]]])
                    : throw new ConnectionException('Connection refused');
            },
        ]);
        $this->signedInTechnician();

        // Never reached: the INVENTORY_PEERS name.
        $portalUp = false;
        $this->assertSame(['Kok Lanas'], $this->branchNames());

        // Reached once, then down again: the last names it gave are kept.
        $this->travel(61)->seconds();
        $portalUp = true;
        $this->assertSame(['From portal'], $this->branchNames());
        $portalUp = false;
        $this->travel(PortalBranchNames::FRESH_SECONDS + 1)->seconds();
        $this->assertSame(['From portal'], $this->branchNames());

        // A portal that does not list this address leaves the configured name.
        config(['sbm.peers' => [['name' => 'Elsewhere', 'url' => 'https://inventory3.example.test']]]);
        Http::fake(['https://inventory3.example.test/*' => Http::response(['data' => []])]);
        $this->assertSame(['Elsewhere'], $this->branchNames());
    }

    public function test_peer_list_is_read_from_the_environment(): void
    {
        $parse = function (string $value): array {
            putenv('INVENTORY_PEERS='.$value);
            $_ENV['INVENTORY_PEERS'] = $_SERVER['INVENTORY_PEERS'] = $value;
            try {
                return (require base_path('config/sbm.php'))['peers'];
            } finally {
                putenv('INVENTORY_PEERS');
                unset($_ENV['INVENTORY_PEERS'], $_SERVER['INVENTORY_PEERS']);
            }
        };

        $this->assertSame([['name' => 'Kok Lanas', 'url' => 'https://inventory2.vgadget.my'], ['name' => 'Main Branch', 'url' => 'https://inventory.vgadget.my']],
            $parse(' Kok Lanas = https://inventory2.vgadget.my/ ; Main Branch=https://inventory.vgadget.my;'));
        $this->assertSame([], $parse('No URL=;=https://x.example;Bad=javascript:alert(1)'));
    }
}
