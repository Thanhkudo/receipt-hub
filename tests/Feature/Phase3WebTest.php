<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTOs\ParsedReceiptData;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Restaurant;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Vision\Contracts\ReceiptVisionProviderInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class Phase3WebTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->superadmin()->create());
    }

    public function test_all_main_pages_render(): void
    {
        foreach (['/', '/reports', '/receipts/scan', '/invoices', '/companies', '/restaurants', '/suppliers', '/categories', '/products'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->get('/receipts/review')->assertRedirect('/receipts/scan');
    }

    public function test_dashboard_recent_invoices_match_confirmed_totals(): void
    {
        $company = Company::query()->create(['name' => 'Demo GmbH']);
        $restaurant = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Berlin', 'address' => 'Berlin']);
        foreach (['draft', 'confirmed'] as $status) {
            Invoice::query()->create([
                'restaurant_id' => $restaurant->id, 'type' => 'buy', 'status' => $status,
                'is_taxable' => false, 'currency' => 'EUR', 'total_amount' => '10.00',
                'tax_total' => '0.00', 'discount_amount' => '0.00',
                'image_path' => "receipts/{$status}.png", 'image_hash' => hash('sha256', $status),
            ]);
        }
        Invoice::query()->create([
            'restaurant_id' => $restaurant->id, 'type' => 'buy', 'status' => 'confirmed',
            'is_taxable' => false, 'currency' => 'VND', 'total_amount' => '250.00',
            'tax_total' => '0.00', 'discount_amount' => '0.00',
            'image_path' => 'receipts/vnd.png', 'image_hash' => hash('sha256', 'vnd'),
        ]);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('selectedCurrency', 'VND')
            ->where('overview.invoice_count', 1)
            ->where('overview.buy_total', '250.00')
            ->has('currencySummaries', 2)
            ->where('currencySummaries.0.currency', 'VND')
            ->where('currencySummaries.1.currency', 'EUR')
            ->has('recent', 1)
            ->where('recent.0.status', 'confirmed')
            ->where('recent.0.currency', 'VND')
            ->etc());
        $this->get('/?currency=EUR')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('selectedCurrency', 'EUR')
            ->where('overview.invoice_count', 1)
            ->where('overview.buy_total', '10.00')
            ->has('recent', 1)
            ->where('recent.0.currency', 'EUR')
            ->etc());
        $this->get('/reports')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Reports')
            ->where('selectedCurrency', 'VND')
            ->where('overview.buy_total', '250.00')
            ->has('currencySummaries', 2)
            ->where('currencySummaries.0.invoice_count', 1)
            ->where('currencySummaries.1.invoice_count', 1)
            ->etc());
    }

    public function test_review_refreshes_a_warning_saved_before_the_copy_change(): void
    {
        $company = Company::query()->create(['name' => 'Demo GmbH']);
        $restaurant = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Berlin', 'address' => 'Berlin']);
        $receipt = ParsedReceiptData::fromPayload([
            'raw_text' => 'Paprika 10,00 SUMME 9,00',
            'items' => [[
                'raw_name' => 'Paprika', 'normalized_name' => 'Paprika',
                'quantity' => '1', 'unit_price' => '10.00', 'line_total' => '10.00',
            ]],
            'tax_total' => '0.00', 'discount_amount' => '0.00', 'total_amount' => '9.00',
        ]);

        $this->withSession(['pending_scan' => [
            'scan_id' => 'test-scan', 'scan' => [
                'receipt' => $receipt,
                'math_audit' => ['has_warning' => true, 'note' => 'Tổng dòng hàng trừ giảm giá không khớp tổng hóa đơn.'],
            ],
            'image_path' => 'receipts/unused.png', 'restaurant_id' => $restaurant->id, 'type' => 'buy',
        ]])->get('/receipts/review')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receipts/Review')
                ->where('scan.math_audit.note', 'Tổng thanh toán không khớp tổng hóa đơn.')
                ->etc());
    }

    public function test_catalog_and_organization_forms_create_update_and_validate(): void
    {
        $this->post('/companies', ['name' => 'Acme', 'code' => 'AC', 'is_active' => true])->assertRedirect();
        $company = Company::query()->firstOrFail();
        $this->patch('/companies/'.$company->id, ['name' => 'Acme Updated', 'code' => 'AC', 'is_active' => true])->assertRedirect();
        $this->post('/restaurants', ['company_id' => $company->id, 'name' => 'Berlin', 'code' => 'BER', 'address' => 'Berlin', 'is_active' => true])->assertRedirect();
        $restaurant = Restaurant::query()->firstOrFail();
        $this->delete('/companies/'.$company->id)->assertSessionHasErrors('company');
        $this->post('/categories', ['name' => 'Rau củ', 'slug' => 'rau-cu', 'scope' => 'buy'])->assertRedirect();
        $category = ProductCategory::query()->firstOrFail();
        $this->post('/products', ['category_id' => $category->id, 'name' => 'Paprika', 'slug' => 'paprika'])->assertRedirect();
        $product = Product::query()->firstOrFail();
        $this->post('/products/'.$product->id.'/aliases', ['raw_name' => 'G&G Paprika M', 'supplier_name' => 'Marktkauf'])->assertRedirect();
        $this->assertDatabaseHas('product_aliases', ['product_id' => $product->id, 'normalized_key' => 'g&g paprika m']);
        $this->delete('/categories/'.$category->id)->assertSessionHasErrors('category');
        $this->delete('/restaurants/'.$restaurant->id)->assertRedirect();
    }

    public function test_scan_review_confirm_preserves_raw_text_and_selected_product(): void
    {
        Storage::fake('local');
        $company = Company::query()->create(['name' => 'Demo GmbH']);
        $restaurant = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Berlin', 'address' => 'Berlin']);
        $category = ProductCategory::query()->create(['name' => 'Rau củ', 'slug' => 'rau-cu', 'scope' => 'buy']);
        $product = Product::query()->create(['category_id' => $category->id, 'name' => 'Paprika', 'slug' => 'paprika']);
        $this->app->instance(ReceiptVisionProviderInterface::class, new Phase3FakeVisionProvider);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/d3sAAAAASUVORK5CYII=');
        $upload = UploadedFile::fake()->createWithContent('bill.png', $png);
        $this->post('/receipts/scan', ['company_id' => $company->id, 'restaurant_id' => $restaurant->id, 'type' => 'buy', 'language' => 'de', 'image' => $upload])
            ->assertRedirect(route('receipts.review', ['scan' => session('pending_scan.scan_id')]));
        $this->get('/receipts/review')->assertOk();
        $this->get('/receipts/pending-image?scan='.session('pending_scan.scan_id'))->assertOk();
        $this->assertDatabaseCount('invoices', 0);
        $this->post('/receipts/confirm', [
            'scan_id' => session('pending_scan.scan_id'),
            'supplier_name' => 'Marktkauf', 'supplier_address' => 'Berlin', 'supplier_tax_id' => 'DE123',
            'receipt_code' => 'BON-100', 'issued_at' => '2026-12-07T10:00', 'currency' => 'EUR',
            'is_taxable' => true, 'subtotal_net' => '4.47', 'tax_total' => '0.31',
            'discount_amount' => '0', 'total_amount' => '4.78', 'payment_method' => 'card',
            'items' => [[
                'raw_name' => 'G&G Paprika M', 'normalized_name' => 'Different AI guess',
                'category_name' => 'Rau củ', 'category_id' => $category->id, 'product_id' => $product->id,
                'quantity' => '2', 'unit' => 'pcs', 'unit_price' => '2.39', 'tax_code' => 'A',
                'tax_rate' => '7.00', 'line_total' => '4.78',
            ]],
        ])->assertRedirect('/invoices/1');
        $invoice = Invoice::query()->with('items')->firstOrFail();
        $this->assertSame($product->id, $invoice->items[0]->product_id);
        $this->assertSame("MARKTKAUF\nG&G Paprika M 2,39 x 2 = 4,78 A", $invoice->json_params['raw_text']);
        $this->assertSame('Paprika', Product::query()->firstOrFail()->name);
        Storage::disk('local')->assertExists($invoice->image_path);
        $this->get('/invoices/'.$invoice->id)->assertOk();
        $this->get('/invoices/'.$invoice->id.'/image')->assertOk();
        $this->get('/reports')->assertOk();
        $this->get('/receipts/review')->assertRedirect('/receipts/scan');
    }

    public function test_multiple_uploads_coexist_per_tab_and_discarded_or_invalid_uploads_stay_isolated(): void
    {
        Storage::fake('local');
        $company = Company::query()->create(['name' => 'Demo GmbH']);
        $restaurant = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Berlin', 'address' => 'Berlin']);
        $this->app->instance(ReceiptVisionProviderInterface::class, new Phase3FakeVisionProvider);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/d3sAAAAASUVORK5CYII=');

        $res1 = $this->post('/receipts/scan', [
            'company_id' => $company->id, 'restaurant_id' => $restaurant->id, 'type' => 'buy',
            'image' => UploadedFile::fake()->createWithContent('first.png', $png),
        ]);
        $first = session('pending_scan');
        $res1->assertRedirect(route('receipts.review', ['scan' => $first['scan_id']]));
        $this->assertSame('BON-100', $first['scan']['receipt']->receiptCode);
        $this->get('/receipts/pending-image?scan='.$first['scan_id'])->assertOk();

        $res2 = $this->post('/receipts/scan', [
            'company_id' => $company->id, 'restaurant_id' => $restaurant->id, 'type' => 'buy',
            'image' => UploadedFile::fake()->createWithContent('second.png', $png.'SECOND_UPLOAD'),
        ]);
        $second = session('pending_scan');
        $res2->assertRedirect(route('receipts.review', ['scan' => $second['scan_id']]));
        $this->assertNotSame($first['scan_id'], $second['scan_id']);
        $this->assertSame('BON-SECOND', $second['scan']['receipt']->receiptCode);

        // Both tabs stay accessible concurrently by their own scan_id.
        Storage::disk('local')->assertExists($first['image_path']);
        Storage::disk('local')->assertExists($second['image_path']);
        $this->get('/receipts/pending-image?scan='.$first['scan_id'])->assertOk();
        $this->get('/receipts/pending-image?scan='.$second['scan_id'])->assertOk();
        $this->get('/receipts/review?scan='.$first['scan_id'])->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('scanId', $first['scan_id'])
                ->where('scan.receipt.receiptCode', 'BON-100')
                ->has('pendingScans', 2)
                ->etc());

        // Discarding the first tab removes only its image and keeps the second tab intact.
        $this->delete('/receipts/pending', ['scan_id' => $first['scan_id']])->assertRedirect('/receipts/scan');
        Storage::disk('local')->assertMissing($first['image_path']);
        Storage::disk('local')->assertExists($second['image_path']);
        $this->get('/receipts/pending-image?scan='.$first['scan_id'])->assertNotFound();
        $this->get('/receipts/pending-image?scan='.$second['scan_id'])->assertOk();

        // Stale confirm/discard for already-removed scan_id is rejected without touching the remaining tab.
        $this->delete('/receipts/pending', ['scan_id' => $first['scan_id']])->assertSessionHasErrors('scan_id');
        $this->post('/receipts/confirm', [
            'scan_id' => $first['scan_id'], 'currency' => 'EUR', 'is_taxable' => true,
            'tax_total' => '0.31', 'discount_amount' => '0', 'total_amount' => '4.78',
            'items' => [[
                'raw_name' => 'G&G Paprika M', 'normalized_name' => 'Paprika',
                'quantity' => '2', 'unit_price' => '2.39', 'line_total' => '4.78',
            ]],
        ])->assertSessionHasErrors('scan_id');
        $this->assertDatabaseCount('invoices', 0);
        Storage::disk('local')->assertExists($second['image_path']);
        $this->assertSame($second['scan_id'], session('pending_scan.scan_id'));

        // An invalid upload in another tab must NOT wipe out an existing valid pending review.
        $this->post('/receipts/scan', [
            'company_id' => 999999, 'restaurant_id' => $restaurant->id, 'type' => 'buy',
            'image' => UploadedFile::fake()->createWithContent('invalid.png', $png),
        ])->assertSessionHasErrors('company_id');
        Storage::disk('local')->assertExists($second['image_path']);
        $this->get('/receipts/review?scan='.$second['scan_id'])->assertOk();
    }

    public function test_confirm_with_cash_given_and_change_forces_cash_payment_method(): void
    {
        Storage::fake('local');
        $company = Company::query()->create(['name' => 'Demo GmbH']);
        $restaurant = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Berlin', 'address' => 'Berlin']);
        $this->app->instance(ReceiptVisionProviderInterface::class, new Phase3FakeVisionProvider);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/d3sAAAAASUVORK5CYII=');
        $upload = UploadedFile::fake()->createWithContent('cash-bill.png', $png);
        $this->post('/receipts/scan', ['company_id' => $company->id, 'restaurant_id' => $restaurant->id, 'type' => 'buy', 'language' => 'de', 'image' => $upload])
            ->assertRedirect(route('receipts.review', ['scan' => session('pending_scan.scan_id')]));

        $this->post('/receipts/confirm', [
            'scan_id' => session('pending_scan.scan_id'),
            'supplier_name' => 'Marktkauf', 'supplier_address' => 'Berlin', 'supplier_tax_id' => 'DE123',
            'receipt_code' => 'BON-CASH-1', 'issued_at' => '2026-12-07T10:00', 'currency' => 'EUR',
            'is_taxable' => true, 'subtotal_net' => '4.47', 'tax_total' => '0.31',
            'discount_amount' => '0', 'total_amount' => '4.78',
            'payment_method' => 'card', 'cash_given' => '10.00', 'change_amount' => '-5.22',
            'items' => [[
                'raw_name' => 'G&G Paprika M', 'normalized_name' => 'Paprika',
                'category_name' => 'Rau củ', 'quantity' => '2', 'unit' => 'pcs',
                'unit_price' => '2.39', 'tax_code' => 'A', 'tax_rate' => '7.00', 'line_total' => '4.78',
            ]],
        ])->assertRedirect('/invoices/1');

        $invoice = Invoice::query()->firstOrFail();
        $this->assertSame('cash', $invoice->payment_method);
        $this->assertSame('cash', $invoice->json_params['payment_details']['method']);
        $this->assertSame('10.00', $invoice->json_params['payment_details']['cash_given']);
        $this->assertSame('-5.22', $invoice->json_params['payment_details']['change_amount']);
    }

    public function test_confirm_separates_printed_total_from_amount_paid_after_voucher(): void
    {
        $company = Company::query()->create(['name' => 'Demo GmbH']);
        $restaurant = Restaurant::query()->create([
            'company_id' => $company->id, 'name' => 'Berlin', 'address' => 'Berlin',
        ]);
        $receipt = ParsedReceiptData::fromPayload([
            'raw_text' => 'SUMME 71,14 Discount-Ticket 5,00 Bar 70,00 Rueckgeld -3,86',
            'supplier' => ['name' => 'Marktkauf'],
            'items' => [[
                'raw_name' => 'Groceries', 'normalized_name' => 'Groceries',
                'quantity' => '1', 'unit_price' => '71.14', 'line_total' => '71.14',
            ]],
            'tax_total' => '0.00', 'discount_amount' => '5.00', 'total_amount' => '71.14',
            'payment_details' => [
                'method' => 'cash', 'cash_given' => '70.00', 'change_amount' => '-3.86',
                'discount_ticket_amount' => '5.00',
            ],
        ]);

        $this->withSession(['pending_scan' => [
            'scan_id' => 'voucher-scan',
            'scan' => ['receipt' => $receipt, 'image_hash' => hash('sha256', 'voucher-bill')],
            'image_path' => 'receipts/voucher.png', 'restaurant_id' => $restaurant->id, 'type' => 'buy',
        ]])->post('/receipts/confirm', [
            'scan_id' => 'voucher-scan', 'supplier_name' => 'Marktkauf',
            'currency' => 'EUR', 'is_taxable' => false, 'tax_total' => '0.00',
            'discount_amount' => '5.00', 'discount_position' => 'after_total',
            'total_amount' => '71.14', 'payment_method' => 'cash',
            'cash_given' => '70.00', 'change_amount' => '-3.86',
            'items' => [[
                'raw_name' => 'Groceries', 'normalized_name' => 'Groceries',
                'quantity' => '1', 'unit_price' => '71.14', 'line_total' => '71.14',
            ]],
        ])->assertRedirect('/invoices/1');

        $invoice = Invoice::query()->firstOrFail();
        $this->assertSame('71.14', $invoice->total_amount);
        $this->assertSame('66.14', $invoice->payable_amount);
        $this->assertSame('after_total', $invoice->json_params['payment_details']['discount_position']);
        $this->get('/reports')->assertInertia(fn (Assert $page) => $page
            ->component('Reports')
            ->where('overview.buy_total', '66.14')
            ->etc());
    }

    public function test_negative_pfand_items_date_to_filter_without_date_from_and_wall_clock_issued_at(): void
    {
        Storage::fake('local');
        $company = Company::query()->create(['name' => 'Demo GmbH']);
        $restaurant = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Berlin', 'address' => 'Berlin']);
        $this->app->instance(ReceiptVisionProviderInterface::class, new Phase3FakeVisionProvider);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/d3sAAAAASUVORK5CYII=');
        $upload = UploadedFile::fake()->createWithContent('pfand-bill.png', $png);
        $this->post('/receipts/scan', ['company_id' => $company->id, 'restaurant_id' => $restaurant->id, 'type' => 'buy', 'language' => 'de', 'image' => $upload])
            ->assertRedirect(route('receipts.review', ['scan' => session('pending_scan.scan_id')]));

        $this->post('/receipts/confirm', [
            'scan_id' => session('pending_scan.scan_id'),
            'supplier_name' => 'Marktkauf', 'supplier_address' => 'Berlin', 'supplier_tax_id' => 'DE123',
            'receipt_code' => 'BON-PFAND-1', 'pos_terminal' => '001', 'cashier_code' => '036', 'bon_number' => '8060',
            'issued_at' => '2026-12-03T14:46', 'currency' => 'VND',
            'is_taxable' => true, 'subtotal_net' => '3.07', 'tax_total' => '0.21',
            'discount_amount' => '0', 'total_amount' => '3.28', 'payment_method' => 'cash',
            'items' => [
                ['raw_name' => 'G&G Paprika M', 'normalized_name' => 'Paprika', 'category_name' => 'Rau củ', 'quantity' => '2', 'unit' => 'pcs', 'unit_price' => '2.39', 'tax_code' => 'A', 'tax_rate' => '7.00', 'line_total' => '4.78'],
                ['raw_name' => 'Leergut Pfand', 'normalized_name' => 'Trả vỏ chai', 'category_name' => 'Đặt cọc', 'quantity' => '1', 'unit' => 'pcs', 'unit_price' => '-1.50', 'tax_code' => 'B', 'tax_rate' => '19.00', 'line_total' => '-1.50'],
            ],
        ])->assertRedirect('/invoices/1');

        $this->get('/?date_to=2026-12-31')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('recent.0.currency', 'VND')
                ->where('recent.0.issued_at', '2026-12-03 14:46:00')
                ->etc());

        $this->get('/reports?date_to=2026-12-31')->assertOk();
        $this->get('/invoices?date_to=2026-12-31')->assertOk();
        $this->get('/invoices/1')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('invoice.issued_at', '2026-12-03 14:46:00')
                ->where('invoice.json_params.tse_info.pos_terminal', '001')
                ->where('invoice.json_params.tse_info.cashier_code', '036')
                ->where('invoice.json_params.tse_info.bon_number', '8060')
                ->etc());
    }

    public function test_supplier_crud_and_delete_protection(): void
    {
        $this->post('/suppliers', [
            'name' => 'EDEKA Nord', 'slug' => 'edeka-nord', 'tax_id' => 'DE 998877',
            'address' => 'Hamburg', 'phone' => '012345', 'is_active' => true,
        ])->assertRedirect();
        $supplier = Supplier::query()->firstOrFail();
        $this->assertSame('DE998877', $supplier->normalized_tax_id);
        $this->assertFalse($supplier->is_auto_created);

        $this->patch('/suppliers/'.$supplier->id, [
            'name' => 'EDEKA Nord GmbH', 'slug' => 'edeka-nord', 'tax_id' => 'DE998877',
            'address' => 'Hamburg Center', 'is_active' => true,
        ])->assertRedirect();
        $this->assertSame('EDEKA Nord GmbH', $supplier->fresh()->name);

        $this->delete('/suppliers/'.$supplier->id)->assertRedirect();
        $this->assertSame(0, Supplier::query()->count());
    }

    public function test_receipt_scan_and_confirm_return_clear_vietnamese_error_messages(): void
    {
        Storage::fake('local');
        $company = Company::query()->create(['name' => 'Demo GmbH']);
        $restaurant = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Berlin', 'address' => 'Berlin']);

        // Missing image & wrong MIME type return clear Vietnamese validation errors.
        $this->post('/receipts/scan', [
            'company_id' => $company->id,
            'restaurant_id' => $restaurant->id,
            'type' => 'buy',
            'image' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors([
            'image' => 'Định dạng ảnh không được hỗ trợ. Vui lòng chọn ảnh JPG, PNG hoặc WebP.',
        ]);

        // Malformed numeric/parse exception during Vision analysis returns Vietnamese error without HTTP 500.
        $this->app->instance(ReceiptVisionProviderInterface::class, new class implements ReceiptVisionProviderInterface
        {
            public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData
            {
                throw new \InvalidArgumentException('Invalid decimal value: abc');
            }

            public function name(): string { return 'fake'; }

            public function model(): string { return 'broken'; }
        });
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/d3sAAAAASUVORK5CYII=');
        $response = $this->post('/receipts/scan', [
            'company_id' => $company->id,
            'restaurant_id' => $restaurant->id,
            'type' => 'buy',
            'image' => UploadedFile::fake()->createWithContent('bad.png', $png),
        ]);
        $response->assertRedirect();
        $errors = session('errors')->getBag('default')->get('image');
        $this->assertStringContainsString('Không thể bóc tách dữ liệu từ ảnh hóa đơn', $errors[0]);
        $this->assertStringNotContainsString('Invalid decimal', $errors[0]);

        // Confirm validation errors are Vietnamese with 1-based line numbers.
        $receipt = ParsedReceiptData::fromPayload([
            'raw_text' => 'Test',
            'items' => [['raw_name' => 'A', 'normalized_name' => 'A', 'quantity' => '1', 'unit_price' => '1.00', 'line_total' => '1.00']],
            'tax_total' => '0.00', 'discount_amount' => '0.00', 'total_amount' => '1.00',
        ]);
        $this->withSession(['pending_scan' => [
            'scan_id' => 'vn-err-scan',
            'scan' => ['receipt' => $receipt],
            'image_path' => 'receipts/unused.png',
            'restaurant_id' => $restaurant->id,
            'type' => 'buy',
        ]])->post('/receipts/confirm', [
            'scan_id' => 'vn-err-scan',
            'currency' => 'EUR',
            'is_taxable' => true,
            'tax_total' => '0.00',
            'discount_amount' => '0.00',
            'total_amount' => '1.00',
            'items' => [[
                'raw_name' => 'Item 1',
                'normalized_name' => 'Item 1',
                'quantity' => 1,
                'unit_price' => '',
                'line_total' => '1.00',
            ]],
        ])->assertSessionHasErrors([
            'items.0.unit_price' => 'Dòng hàng #1: Vui lòng nhập đơn giá.',
        ]);
    }
}

final class Phase3FakeVisionProvider implements ReceiptVisionProviderInterface
{
    public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData
    {
        return ParsedReceiptData::fromPayload([
            'raw_text' => "MARKTKAUF\nG&G Paprika M 2,39 x 2 = 4,78 A",
            'receipt_code' => str_contains($imageBytes, 'SECOND_UPLOAD') ? 'BON-SECOND' : 'BON-100',
            'supplier' => ['name' => 'Marktkauf', 'address' => 'Berlin', 'tax_id' => 'DE123'],
            'issued_at' => '2026-12-07T10:00:00+01:00', 'currency' => 'EUR', 'is_taxable' => true,
            'items' => [['raw_name' => 'G&G Paprika M', 'normalized_name' => 'Paprika', 'category_name' => 'Rau củ', 'category_slug' => 'rau-cu', 'quantity' => '2', 'unit' => 'pcs', 'unit_price' => '2.39', 'tax_code' => 'A', 'tax_rate' => '7.00', 'line_total' => '4.78']],
            'subtotal_net' => '4.47', 'tax_total' => '0.31', 'discount_amount' => '0', 'total_amount' => '4.78',
            'tax_breakdown' => [['code' => 'A', 'rate' => '7.00', 'net' => '4.47', 'tax' => '0.31', 'gross' => '4.78']],
            'payment_details' => ['method' => 'card'], 'tse_info' => [],
        ]);
    }

    public function name(): string
    {
        return 'fake';
    }

    public function model(): string
    {
        return 'fixture';
    }
}
