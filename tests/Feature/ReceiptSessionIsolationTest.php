<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Receipts\ResolveCategoryAndProductAction;
use App\Actions\Receipts\ResolveSupplierAction;
use App\Actions\Receipts\SaveReceiptAction;
use App\DTOs\ParsedReceiptData;
use App\DTOs\ParsedReceiptItemData;
use App\Enums\InvoiceType;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductAlias;
use App\Models\ProductCategory;
use App\Models\Restaurant;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Receipts\PendingScanStore;
use App\Services\Vision\Contracts\ReceiptVisionProviderInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class ReceiptSessionIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Persist separate browser sessions using the same driver as the application.
        config(['session.driver' => 'database']);
        Storage::fake('local');
        $this->app->instance(ReceiptVisionProviderInterface::class, new class implements ReceiptVisionProviderInterface
        {
            public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData
            {
                $code = str_contains($imageBytes, 'BROWSER_B') ? 'BILL-B' : 'BILL-A';

                return ParsedReceiptData::fromPayload([
                    'raw_text' => $code, 'receipt_code' => $code, 'currency' => 'EUR',
                    'items' => [[
                        'raw_name' => $code, 'normalized_name' => $code,
                        'quantity' => '1', 'unit_price' => '1.00', 'line_total' => '1.00',
                    ]],
                    'tax_total' => '0.00', 'discount_amount' => '0.00', 'total_amount' => '1.00',
                ]);
            }

            public function name(): string
            {
                return 'fake';
            }

            public function model(): string
            {
                return 'session-isolation';
            }
        });
    }

    public function test_two_users_in_the_same_company_keep_separate_scans_and_images(): void
    {
        $company = Company::query()->create(['name' => 'Shared Company']);
        $userA = User::factory()->forCompany($company)->create();
        $userB = User::factory()->forCompany($company)->create();

        $this->assertBrowserIsolation($company, $userA, $userB);
    }

    public function test_same_account_in_two_browser_sessions_keeps_separate_scans(): void
    {
        $company = Company::query()->create(['name' => 'Shared Account']);
        $user = User::factory()->forCompany($company)->create();

        $this->assertBrowserIsolation($company, $user, $user);
    }

    private function browser(User $user, string $sessionId): void
    {
        // Model independent HTTP workers: no cached session or authenticated guard.
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        Auth::forgetGuards();
        $this->actingAs($user);
        $this->withCookie(config('session.cookie'), $sessionId);
    }

    private function assertBrowserIsolation(Company $company, User $userA, User $userB): void
    {
        $restaurant = Restaurant::query()->create([
            'company_id' => $company->id, 'name' => 'Shared Branch', 'address' => 'Berlin',
        ]);
        $sessionA = Str::random(40);
        $sessionB = Str::random(40);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/d3sAAAAASUVORK5CYII=');
        $upload = [
            'company_id' => $company->id, 'restaurant_id' => $restaurant->id, 'type' => 'buy',
        ];

        $this->browser($userA, $sessionA);
        $resA = $this->post('/receipts/scan', $upload + [
            'image' => UploadedFile::fake()->createWithContent('bill.png', $png),
        ]);
        $pendingA = session('pending_scan');
        $resA->assertRedirect(route('receipts.review', ['scan' => $pendingA['scan_id']]));

        $this->browser($userB, $sessionB);
        $resB = $this->post('/receipts/scan', $upload + [
            'image' => UploadedFile::fake()->createWithContent('bill.png', $png.'BROWSER_B'),
        ]);
        $pendingB = session('pending_scan');
        $resB->assertRedirect(route('receipts.review', ['scan' => $pendingB['scan_id']]));

        $this->assertNotSame($pendingA['scan_id'], $pendingB['scan_id']);
        $this->assertNotSame($pendingA['image_path'], $pendingB['image_path']);
        $this->assertSame($userA->id, $pendingA['user_id']);
        $this->assertSame($userB->id, $pendingB['user_id']);

        $this->browser($userA, $sessionA);
        $this->get('/receipts/review')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('scanId', $pendingA['scan_id'])
            ->where('scan.receipt.receiptCode', 'BILL-A')->etc());
        $this->get('/receipts/pending-image?scan='.$pendingB['scan_id'])->assertNotFound();
        $this->delete('/receipts/pending', ['scan_id' => $pendingA['scan_id']])
            ->assertRedirect('/receipts/scan');
        Storage::disk('local')->assertMissing($pendingA['image_path']);
        Storage::disk('local')->assertExists($pendingB['image_path']);

        $this->browser($userB, $sessionB);
        $this->get('/receipts/review')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('scanId', $pendingB['scan_id'])
            ->where('scan.receipt.receiptCode', 'BILL-B')->etc());
        $this->get('/receipts/pending-image?scan='.$pendingB['scan_id'])->assertOk();
    }

    public function test_evicts_oldest_pending_scan_above_limit_and_never_deletes_saved_invoice_image(): void
    {
        $company = Company::query()->create(['name' => 'MultiTab GmbH']);
        $restaurant = Restaurant::query()->create([
            'company_id' => $company->id, 'name' => 'Main Branch', 'address' => 'Berlin',
        ]);
        $user = User::factory()->forCompany($company)->create();
        $sessionId = Str::random(40);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/d3sAAAAASUVORK5CYII=');

        $scans = [];
        for ($i = 1; $i <= PendingScanStore::MAX_PENDING_SCANS + 1; $i++) {
            $this->browser($user, $sessionId);
            $this->post('/receipts/scan', [
                'company_id' => $company->id,
                'restaurant_id' => $restaurant->id,
                'type' => 'buy',
                'image' => UploadedFile::fake()->createWithContent("bill-{$i}.png", $png."SCAN_{$i}"),
            ])->assertRedirect();
            $scans[] = session('pending_scan');
        }

        // Oldest (#1) was evicted and its temp image cleaned up; #2..#6 remain accessible.
        Storage::disk('local')->assertMissing($scans[0]['image_path']);
        $this->browser($user, $sessionId);
        $this->get('/receipts/pending-image?scan='.$scans[0]['scan_id'])->assertNotFound();

        for ($i = 1; $i < count($scans); $i++) {
            Storage::disk('local')->assertExists($scans[$i]['image_path']);
            $this->get('/receipts/pending-image?scan='.$scans[$i]['scan_id'])->assertOk();
        }

        // Confirm scan #2 independently while #3..#6 remain untouched.
        $this->post('/receipts/confirm', [
            'scan_id' => $scans[1]['scan_id'],
            'supplier_name' => 'Marktkauf',
            'currency' => 'EUR',
            'is_taxable' => false,
            'tax_total' => '0.00',
            'discount_amount' => '0.00',
            'total_amount' => '1.00',
            'items' => [[
                'raw_name' => 'Item 2',
                'normalized_name' => 'Item 2',
                'quantity' => '1',
                'unit_price' => '1.00',
                'line_total' => '1.00',
            ]],
        ])->assertRedirect();

        $savedInvoice = Invoice::query()->firstOrFail();
        Storage::disk('local')->assertExists($savedInvoice->image_path);
        // Safe image deletion refuses to delete an image already attached to a saved invoice.
        app(PendingScanStore::class)->safeDeleteImage($savedInvoice->image_path);
        Storage::disk('local')->assertExists($savedInvoice->image_path);

        // Remaining tab #3 still works after confirming #2.
        $this->get('/receipts/review?scan='.$scans[2]['scan_id'])->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('scanId', $scans[2]['scan_id'])
                ->has('pendingScans', PendingScanStore::MAX_PENDING_SCANS - 1)
                ->etc());
    }

    public function test_save_receipt_recovers_from_concurrent_unique_constraint_violations(): void
    {
        $company = Company::query()->create(['name' => 'Concurrent GmbH']);
        $branchA = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Branch A', 'address' => 'Berlin']);
        $branchB = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Branch B', 'address' => 'Munich']);

        // 1. Two users scan different bills sharing brand-new supplier/category/product/alias,
        // then confirm back-to-back across branches without duplicating catalog rows.
        $payload = [
            'raw_text' => 'Race Market Race Raw 5,00',
            'supplier' => ['name' => 'Race Market', 'tax_id' => 'DE777'],
            'items' => [[
                'raw_name' => 'Race Raw',
                'normalized_name' => 'Race Item',
                'category_name' => 'Race Cat',
                'category_slug' => 'race-cat',
                'quantity' => '1',
                'unit' => 'pcs',
                'unit_price' => '5.00',
                'line_total' => '5.00',
            ]],
            'tax_total' => '0.00',
            'discount_amount' => '0.00',
            'total_amount' => '5.00',
        ];
        $invoiceA = app(SaveReceiptAction::class)->execute(
            ['receipt' => ParsedReceiptData::fromPayload($payload), 'image_hash' => hash('sha256', 'race-bill-a')],
            $branchA->id,
            InvoiceType::Buy,
            'receipts/race-a.png',
            false,
            false,
        );
        $invoiceB = app(SaveReceiptAction::class)->execute(
            ['receipt' => ParsedReceiptData::fromPayload($payload), 'image_hash' => hash('sha256', 'race-bill-b')],
            $branchB->id,
            InvoiceType::Buy,
            'receipts/race-b.png',
            false,
            false,
        );

        $this->assertSame($invoiceA->supplier_id, $invoiceB->supplier_id);
        $this->assertSame($invoiceA->items[0]->product_id, $invoiceB->items[0]->product_id);
        $this->assertSame(1, Supplier::query()->where('slug', 'race-market')->count());
        $this->assertSame(1, ProductCategory::query()->where('slug', 'race-cat')->count());
        $this->assertSame(1, Product::query()->where('slug', 'race-item')->count());
        $this->assertSame(1, ProductAlias::query()->where('normalized_key', 'race raw')->count());

        // 2. Real multi-connection SQLite race test: a 2nd connection commits the exact same unique keys
        // right inside the creating hook (after lookup, before INSERT), triggering real UniqueConstraintViolationException
        // and verifying SAVEPOINT recovery + reuse without failing.
        $tmpDb = sys_get_temp_dir().DIRECTORY_SEPARATOR.'receipt_race_'.Str::random(10).'.sqlite';
        touch($tmpDb);
        $originalDefault = config('database.default');
        config([
            'database.connections.sqlite_race_main' => ['driver' => 'sqlite', 'database' => $tmpDb, 'prefix' => '', 'foreign_key_constraints' => true],
            'database.connections.sqlite_race_peer' => ['driver' => 'sqlite', 'database' => $tmpDb, 'prefix' => '', 'foreign_key_constraints' => true],
        ]);
        $active = true;
        $triggered = ['supplier' => false, 'category' => false, 'product' => false, 'alias' => false];

        try {
            DB::setDefaultConnection('sqlite_race_main');
            DB::connection('sqlite_race_main')->statement('PRAGMA journal_mode=WAL');
            DB::connection('sqlite_race_main')->statement('PRAGMA busy_timeout=2000');
            DB::connection('sqlite_race_peer')->statement('PRAGMA busy_timeout=2000');
            $this->artisan('migrate', ['--database' => 'sqlite_race_main', '--force' => true]);

            Supplier::creating(function (Supplier $model) use (&$active, &$triggered): void {
                if ($active && ! $triggered['supplier'] && $model->slug === 'peer-market') {
                    $triggered['supplier'] = true;
                    DB::connection('sqlite_race_peer')->table('suppliers')->insert([
                        'name' => 'Peer Market',
                        'slug' => 'peer-market',
                        'tax_id' => 'DE888',
                        'normalized_tax_id' => 'DE888',
                        'is_auto_created' => true,
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });

            ProductCategory::creating(function (ProductCategory $model) use (&$active, &$triggered): void {
                if ($active && ! $triggered['category'] && $model->slug === 'peer-cat') {
                    $triggered['category'] = true;
                    DB::connection('sqlite_race_peer')->table('product_categories')->insert([
                        'name' => 'Peer Cat',
                        'slug' => 'peer-cat',
                        'scope' => 'buy',
                        'is_auto_created' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });

            Product::creating(function (Product $model) use (&$active, &$triggered): void {
                if ($active && ! $triggered['product'] && $model->slug === 'peer-item') {
                    $triggered['product'] = true;
                    DB::connection('sqlite_race_peer')->table('products')->insert([
                        'category_id' => $model->category_id,
                        'name' => 'Peer Item',
                        'slug' => 'peer-item',
                        'default_unit' => 'pcs',
                        'is_auto_created' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });

            ProductAlias::creating(function (ProductAlias $model) use (&$active, &$triggered): void {
                if ($active && ! $triggered['alias'] && $model->normalized_key === 'peer raw') {
                    $triggered['alias'] = true;
                    DB::connection('sqlite_race_peer')->table('product_aliases')->insert([
                        'product_id' => $model->product_id,
                        'raw_name' => 'Peer Raw',
                        'normalized_key' => 'peer raw',
                        'supplier_name' => 'Peer Market',
                        'supplier_key' => 'peer market',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });

            $resolvedSupplier = app(ResolveSupplierAction::class)->resolve(null, 'Peer Market', 'Berlin', 'DE888', true);
            $resolvedItem = app(ResolveCategoryAndProductAction::class)->resolve(
                new ParsedReceiptItemData('Peer Raw', 'Peer Item', 'Peer Cat', 'peer-cat', '1.000', 'pcs', '5.00', null, null, '5.00'),
                'Peer Market',
                InvoiceType::Buy,
                true,
            );

            $this->assertTrue($triggered['supplier']);
            $this->assertTrue($triggered['category']);
            $this->assertTrue($triggered['product']);
            $this->assertTrue($triggered['alias']);
            $this->assertNotNull($resolvedSupplier->supplierId);
            $this->assertNotNull($resolvedItem->categoryId);
            $this->assertNotNull($resolvedItem->productId);
            $this->assertSame(1, Supplier::query()->where('slug', 'peer-market')->count());
            $this->assertSame(1, ProductCategory::query()->where('slug', 'peer-cat')->count());
            $this->assertSame(1, Product::query()->where('slug', 'peer-item')->count());
            $this->assertSame(1, ProductAlias::query()->where('normalized_key', 'peer raw')->count());
        } finally {
            $active = false;
            DB::purge('sqlite_race_main');
            DB::purge('sqlite_race_peer');
            DB::setDefaultConnection($originalDefault);
            @unlink($tmpDb);
            @unlink($tmpDb.'-wal');
            @unlink($tmpDb.'-shm');
        }
    }
}
