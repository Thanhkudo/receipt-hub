<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Receipts\SaveReceiptAction;
use App\Actions\Receipts\ScanReceiptAction;
use App\DTOs\AnalyticsFilterData;
use App\DTOs\ParsedReceiptData;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductAlias;
use App\Models\ProductCategory;
use App\Models\Restaurant;
use App\Models\Supplier;
use App\Services\Analytics\InvoiceAnalyticsService;
use App\Services\Vision\Contracts\ReceiptVisionProviderInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class ReceiptEngineTest extends TestCase
{
    use RefreshDatabase;

    private string $imagePath;

    private FakeReceiptVisionProvider $fake;

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->restaurant = Restaurant::query()->create([
            'company_id' => Company::query()->create(['name' => 'Demo GmbH'])->id,
            'name' => 'Berlin', 'address' => 'Berlin',
        ]);
        $this->fake = new FakeReceiptVisionProvider($this->marktkauf());
        $this->app->instance(ReceiptVisionProviderInterface::class, $this->fake);
        $this->imagePath = tempnam(sys_get_temp_dir(), 'receipt_');
        file_put_contents($this->imagePath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/d3sAAAAASUVORK5CYII='));
    }

    protected function tearDown(): void
    {
        if (isset($this->imagePath) && is_file($this->imagePath)) {
            unlink($this->imagePath);
        }
        parent::tearDown();
    }

    public function test_scan_save_alias_reuse_and_duplicate_detection(): void
    {
        $scan = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy, 'de');
        $this->assertCount(2, $scan['items']);
        $this->assertTrue($scan['items'][0]->isNewProduct);
        $this->assertSame('4.78', $scan['receipt']->items[0]->lineTotal);
        $this->assertSame('7.00', $scan['receipt']->items[0]->taxRate);
        $this->assertSame('19.00', $scan['receipt']->items[1]->taxRate);
        $this->assertSame('0.50', $scan['receipt']->discountAmount);
        $this->assertSame([], $scan['duplicates']);
        $this->assertFalse($scan['math_audit']['has_warning']);
        $this->assertSame(0, Product::query()->count(), 'Scanning must not write catalog records.');

        $invoice = app(SaveReceiptAction::class)->execute($scan, $this->restaurant->id, InvoiceType::Buy, 'receipts/marktkauf.png');
        $this->assertSame(InvoiceStatus::Confirmed, $invoice->status);
        $this->assertTrue($invoice->is_taxable);
        $this->assertSame('5.47', $invoice->total_amount);
        $this->assertSame('5.47', $invoice->payable_amount);
        $this->assertSame("MARKTKAUF\nG&G Paprika M 2,39 x 2 = 4,78 A\nDiscount-Ticket -0,50", $invoice->json_params['raw_text']);
        $this->assertSame('0.50', $invoice->json_params['payment_details']['discount_ticket_amount']);
        $this->assertCount(2, $invoice->items);
        $this->assertSame(2, ProductCategory::query()->count());
        $this->assertSame(2, Product::query()->where('is_auto_created', true)->count());
        $this->assertSame(2, ProductAlias::query()->count());

        $this->fake->payload['receipt_code'] = 'BON-002';
        $this->fake->payload['items'][0]['normalized_name'] = 'Different AI guess';
        file_put_contents($this->imagePath, 'new photo', FILE_APPEND);
        $scan2 = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy);
        $this->assertSame('alias', $scan2['items'][0]->matchSource);
        $this->assertSame($invoice->items[0]->product_id, $scan2['items'][0]->productId);
        app(SaveReceiptAction::class)->execute($scan2, $this->restaurant->id, InvoiceType::Buy, 'receipts/marktkauf2.png');
        $this->assertSame(2, Product::query()->count());
        $this->assertSame(2, ProductAlias::query()->count());

        $repeat = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy);
        $this->assertNotEmpty($repeat['duplicates']);
        $this->assertSame('/invoices/2', $repeat['duplicates'][0]['url']);
        try {
            app(SaveReceiptAction::class)->execute($repeat, $this->restaurant->id, InvoiceType::Buy, 'receipts/repeat.png');
            $this->fail('Duplicate save should be blocked.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('receipt', $exception->errors());
        }
        $this->assertSame(2, Invoice::query()->count());
    }

    public function test_math_warning_tax_free_override_and_exact_analytics_filters(): void
    {
        $scan = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy);
        app(SaveReceiptAction::class)->execute($scan, $this->restaurant->id, InvoiceType::Buy, 'receipts/buy.png');

        $this->fake->payload = $this->taxFree();
        file_put_contents($this->imagePath, 'sell photo', FILE_APPEND);
        $sell = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Sell);
        $this->assertFalse($sell['receipt']->isTaxable);
        app(SaveReceiptAction::class)->execute($sell, $this->restaurant->id, InvoiceType::Sell, 'receipts/sell.png');

        $this->fake->payload = $this->marktkauf();
        $this->fake->payload['receipt_code'] = 'BON-003';
        $this->fake->payload['total_amount'] = '6,00';
        file_put_contents($this->imagePath, 'warning photo', FILE_APPEND);
        $bad = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy);
        $this->assertTrue($bad['math_audit']['has_warning']);
        $invoice = app(SaveReceiptAction::class)->execute($bad, $this->restaurant->id, InvoiceType::Buy, 'receipts/bad.png', false);
        $this->assertTrue($invoice->has_math_warning);
        $this->assertFalse($invoice->is_taxable, 'Review override must take precedence.');

        $analytics = app(InvoiceAnalyticsService::class);
        $all = $analytics->overview(new AnalyticsFilterData);
        $this->assertSame(['invoice_count' => 3, 'buy_total' => '10.97', 'sell_total' => '10.00',
            'net_total' => '-0.97', 'tax_total' => '1.00', 'taxable_count' => 1,
            'non_taxable_count' => 2, 'taxable_total' => '5.47', 'non_taxable_total' => '15.50'], $all);
        $this->assertSame('10.00', $analytics->overview(new AnalyticsFilterData(type: InvoiceType::Sell))['sell_total']);
        $this->assertSame(2, $analytics->overview(new AnalyticsFilterData(isTaxable: false))['invoice_count']);
        $this->assertSame(1, count($analytics->byRestaurant(new AnalyticsFilterData)));
        $this->assertSame('2.000', $analytics->byProduct(new AnalyticsFilterData(type: InvoiceType::Sell))[0]['quantity']);
        $this->assertSame('10.00', $analytics->byCategory(new AnalyticsFilterData(type: InvoiceType::Sell))[0]['sell_total']);
        $this->assertSame('7.00', $analytics->byTaxRate(new AnalyticsFilterData)[0]['tax_rate']);
        $this->assertSame('2026-12-07', $analytics->trend(new AnalyticsFilterData)[0]['period']);

        $invoice->delete();
        $this->assertSame('5.47', $analytics->overview(new AnalyticsFilterData)['buy_total']);
    }

    public function test_save_rolls_back_invoice_and_catalog_on_item_failure(): void
    {
        $scan = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy);
        InvoiceItem::creating(function ($item): void {
            if ($item->raw_name === 'Ajona Zahncre') {
                throw new \RuntimeException('Simulated write failure');
            }
        });
        try {
            app(SaveReceiptAction::class)->execute($scan, $this->restaurant->id, InvoiceType::Buy, 'receipts/failed.png');
            $this->fail('Save should fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated write failure', $exception->getMessage());
        }
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, ProductCategory::query()->count());
        $this->assertSame(0, Product::query()->count());
        $this->assertSame(0, ProductAlias::query()->count());
        $this->assertSame(0, Supplier::query()->count());
    }

    public function test_unreadable_amounts_stay_null_until_review(): void
    {
        $this->fake->payload['total_amount'] = null;
        $this->fake->payload['tax_total'] = null;
        $this->fake->payload['discount_amount'] = null;
        $this->fake->payload['items'][0]['unit_price'] = null;
        $scan = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy);
        $this->assertNull($scan['receipt']->totalAmount);
        $this->assertNull($scan['receipt']->taxTotal);
        $this->assertSame('0.50', $scan['receipt']->discountAmount, 'Discount-Ticket supplies the missing discount.');
        $this->assertNull($scan['receipt']->items[0]->unitPrice);
        $this->assertTrue($scan['math_audit']['has_warning']);
        $this->expectException(ValidationException::class);
        app(SaveReceiptAction::class)->execute($scan, $this->restaurant->id, InvoiceType::Buy, 'receipts/unreadable.png');
    }

    public function test_marktkauf_wilhelmshaven_saves_cleanly_and_detects_duplicates_across_supplier_name_variants(): void
    {
        $this->fake->payload = [
            'raw_text' => "Marktkauf 7302 Wilhelmshaven\nFlutstr. 94\n26388 Wilhelmshaven\nG&G Paprika M 2,39 € x 2 4,78 A\nLAUCHZWIEBELN 0,59 A\nG&G Eier BDH 2,49 A\nHerz.Eier FLH 2,99 A\nKalanchoe 2,49 € x 2 4,98 A\nSUMME € 15,83\nBar € 20,00\nMwSt A 7% NETTO 14,79 MwSt 1,04 UMSATZ 15,83\nFür Ihren Einkauf auf rabattfähige Artikel hätten Sie PAYBACK erhalten!\n0010665031226008008402\n03.12.26 14:46",
            'receipt_code' => '0010665031226008008402',
            'supplier' => ['name' => 'Marktkauf 7302 Wilhelmshaven', 'address' => 'Flutstr. 94, 26388 Wilhelmshaven', 'tax_id' => 'DE266067317'],
            'issued_at' => '03.12.26 14:46',
            'currency' => 'EUR',
            'is_taxable' => true,
            'items' => [
                ['raw_name' => 'G&G Paprika M', 'normalized_name' => 'Paprika Mix', 'category_name' => 'Rau củ', 'category_slug' => 'rau-cu', 'quantity' => '2', 'unit' => 'pcs', 'unit_price' => '2,39', 'tax_code' => 'A', 'tax_rate' => null, 'line_total' => '4,78'],
                ['raw_name' => 'LAUCHZWIEBELN', 'normalized_name' => 'Lauchzwiebeln', 'category_name' => 'Rau củ', 'category_slug' => 'rau-cu', 'quantity' => '1', 'unit' => 'pcs', 'unit_price' => null, 'tax_code' => 'A', 'tax_rate' => null, 'line_total' => '0,59'],
                ['raw_name' => 'G&G Eier BDH', 'normalized_name' => 'Eier Bodenhaltung', 'category_name' => 'Trứng & Sữa', 'category_slug' => 'trung-sua', 'quantity' => '1', 'unit' => 'pack', 'unit_price' => null, 'tax_code' => 'A', 'tax_rate' => null, 'line_total' => '2,49'],
                ['raw_name' => 'Herz.Eier FLH', 'normalized_name' => 'Eier Freilandhaltung', 'category_name' => 'Trứng & Sữa', 'category_slug' => 'trung-sua', 'quantity' => '1', 'unit' => 'pack', 'unit_price' => null, 'tax_code' => 'A', 'tax_rate' => null, 'line_total' => '2,99'],
                ['raw_name' => 'Kalanchoe', 'normalized_name' => 'Kalanchoe', 'category_name' => 'Hoa & Trang trí', 'category_slug' => 'hoa-trang-tri', 'quantity' => '2', 'unit' => 'pcs', 'unit_price' => '2,49', 'tax_code' => 'A', 'tax_rate' => null, 'line_total' => '4,98'],
            ],
            'subtotal_net' => '14,79',
            'tax_total' => '1,04',
            'discount_amount' => null,
            'total_amount' => '15,83',
            'tax_breakdown' => [['code' => 'A', 'rate' => '7', 'net' => '14,79', 'tax' => '1,04', 'gross' => '15,83']],
            'payment_details' => ['method' => 'Bar', 'cash_given' => '20,00', 'change_amount' => '-4,17'],
            'tse_info' => ['barcode' => '0010665031226008008402', 'tse_transaction_number' => '142385', 'pos_terminal' => '008', 'bon_number' => '8402'],
        ];

        $scan = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy, 'de');
        $this->assertFalse($scan['math_audit']['has_warning']);
        $this->assertSame('0.00', $scan['receipt']->discountAmount);
        $this->assertSame('cash', $scan['receipt']->paymentDetails['method']);
        $this->assertSame('2026-12-03 14:46:00', $scan['receipt']->issuedAt);

        $invoice = app(SaveReceiptAction::class)->execute($scan, $this->restaurant->id, InvoiceType::Buy, 'receipts/marktkauf-whv.png');
        $this->assertSame('cash', $invoice->payment_method);
        $this->assertSame('0.00', $invoice->discount_amount);
        $this->assertFalse($invoice->has_math_warning);
        $this->assertSame(5, Product::query()->count(), 'Distinct egg variants and flowers must stay separate products.');

        // Re-scan different photo bytes where AI extracts the footer legal company name instead of the header store name
        $this->fake->payload['supplier']['name'] = 'EDEKA Minden-Hannover Stiftung & Co. KG';
        $this->fake->payload['supplier']['tax_id'] = 'DE 266067317';
        file_put_contents($this->imagePath, 're-photographed angle', FILE_APPEND);
        $rescan = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy, 'de');
        $this->assertNotEmpty($rescan['duplicates']);
        $this->assertSame('receipt_code', $rescan['duplicates'][0]['reason']);

        // Short bon number at an unrelated supplier must not trigger a false duplicate
        $invoice->update(['receipt_code' => '8402']);
        $this->fake->payload['receipt_code'] = '8402';
        $this->fake->payload['supplier']['name'] = 'ALDI Nord';
        $this->fake->payload['supplier']['tax_id'] = 'DE999999999';
        file_put_contents($this->imagePath, 'aldi photo', FILE_APPEND);
        $differentStore = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy, 'de');
        $this->assertSame([], $differentStore['duplicates']);
    }

    public function test_fuzzy_alias_recovers_minor_ocr_typos_like_schlaufentraga(): void
    {
        $category = ProductCategory::query()->create(['name' => 'Bao bì', 'slug' => 'bao-bi', 'scope' => 'buy']);
        $bag = Product::query()->create(['category_id' => $category->id, 'name' => 'Schlaufentragetasche', 'slug' => 'schlaufentragetasche']);
        ProductAlias::query()->create([
            'product_id' => $bag->id,
            'raw_name' => 'Schlaufentrageta.',
            'normalized_key' => 'schlaufentrageta.',
            'supplier_name' => 'Marktkauf 7302 Wilhelmshaven',
            'supplier_key' => 'marktkauf 7302 wilhelmshaven',
        ]);

        $this->fake->payload = [
            'raw_text' => "Marktkauf 7302 Wilhelmshaven\nSchlaufentraga. 0,30 B\nSUMME 0,30",
            'receipt_code' => 'BON-FUZZY-1',
            'supplier' => ['name' => 'Marktkauf 7302 Wilhelmshaven'],
            'issued_at' => '24.10.26 14:46', 'currency' => 'EUR', 'is_taxable' => true,
            'items' => [[
                'raw_name' => 'Schlaufentraga.', 'normalized_name' => 'Schlaufentrager',
                'category_name' => 'Khác', 'quantity' => '1', 'unit_price' => '0.30', 'tax_code' => 'B', 'tax_rate' => '19', 'line_total' => '0.30',
            ]],
            'subtotal_net' => '0.25', 'tax_total' => '0.05', 'discount_amount' => '0.00', 'total_amount' => '0.30',
            'tax_breakdown' => [['code' => 'B', 'rate' => '19', 'net' => '0.25', 'tax' => '0.05', 'gross' => '0.30']],
            'payment_details' => ['method' => 'cash'], 'tse_info' => [],
        ];

        $scan = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy, 'de');
        $this->assertSame('alias', $scan['items'][0]->matchSource);
        $this->assertSame($bag->id, $scan['items'][0]->productId);
        $this->assertSame('Schlaufentragetasche', $scan['items'][0]->productName);
        $this->assertFalse($scan['items'][0]->isNewProduct);
    }

    public function test_supplier_auto_creates_on_save_reuses_by_tax_id_and_aggregates_analytics(): void
    {
        $scan = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy, 'de');
        $this->assertSame(0, Supplier::query()->count(), 'Scanning must not create suppliers.');
        $this->assertTrue($scan['supplier']->isNew);

        $first = app(SaveReceiptAction::class)->execute($scan, $this->restaurant->id, InvoiceType::Buy, 'receipts/s1.png');
        $this->assertSame(1, Supplier::query()->count());
        $supplier = Supplier::query()->firstOrFail();
        $this->assertTrue($supplier->is_auto_created);
        $this->assertSame('DE123', $supplier->normalized_tax_id);
        $this->assertSame($supplier->id, $first->supplier_id);

        // Second bill with torn header (missing supplier name/address) but matching tax_id with space
        $this->fake->payload['receipt_code'] = 'BON-TORN-HEADER';
        $this->fake->payload['supplier'] = ['name' => null, 'address' => null, 'tax_id' => 'DE 123'];
        file_put_contents($this->imagePath, 'torn header photo', FILE_APPEND);
        $scan2 = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Buy, 'de');
        $this->assertFalse($scan2['supplier']->isNew);
        $this->assertSame('tax_id', $scan2['supplier']->matchSource);
        $this->assertSame($supplier->id, $scan2['supplier']->supplierId);
        $this->assertSame('Marktkauf', $scan2['supplier']->name);

        $second = app(SaveReceiptAction::class)->execute($scan2, $this->restaurant->id, InvoiceType::Buy, 'receipts/s2.png');
        $this->assertSame(1, Supplier::query()->count());
        $this->assertSame($supplier->id, $second->supplier_id);
        $this->assertSame('Marktkauf', $second->supplier_name);

        $bySupplier = app(InvoiceAnalyticsService::class)->bySupplier(new AnalyticsFilterData);
        $this->assertCount(1, $bySupplier);
        $this->assertSame($supplier->id, $bySupplier[0]['supplier_id']);
        $this->assertSame(2, $bySupplier[0]['invoice_count']);
        $this->assertSame('10.94', $bySupplier[0]['buy_total']);

        // Sell receipt (own restaurant's sales bill) must NOT auto-create a supplier or appear in bySupplier
        $this->fake->payload = $this->taxFree();
        file_put_contents($this->imagePath, 'sell restaurant bill', FILE_APPEND);
        $sellScan = app(ScanReceiptAction::class)->execute($this->imagePath, $this->restaurant->id, InvoiceType::Sell, 'vi');
        $this->assertNull($sellScan['supplier']);
        $sellInvoice = app(SaveReceiptAction::class)->execute($sellScan, $this->restaurant->id, InvoiceType::Sell, 'receipts/sell-own.png');
        $this->assertNull($sellInvoice->supplier_id);
        $this->assertSame(1, Supplier::query()->count());
        $this->assertCount(1, app(InvoiceAnalyticsService::class)->bySupplier(new AnalyticsFilterData));
    }

    private function marktkauf(): array
    {
        return [
            'raw_text' => "MARKTKAUF\nG&G Paprika M 2,39 x 2 = 4,78 A\nDiscount-Ticket -0,50",
            'receipt_code' => 'BON-001', 'supplier' => ['name' => 'Marktkauf', 'address' => 'Berlin', 'tax_id' => 'DE123'],
            'issued_at' => '2026-12-07T10:00:00+01:00', 'currency' => 'EUR', 'is_taxable' => true,
            'items' => [
                ['raw_name' => 'G&G Paprika M', 'normalized_name' => 'Paprika', 'category_name' => 'Rau củ', 'category_slug' => 'rau-cu', 'quantity' => '2', 'unit' => 'pcs', 'unit_price' => '2,39', 'tax_code' => 'A', 'tax_rate' => null, 'line_total' => '4,78'],
                ['raw_name' => 'Ajona Zahncre', 'normalized_name' => 'Kem đánh răng', 'category_name' => 'Vệ sinh', 'category_slug' => 've-sinh', 'quantity' => '1', 'unit' => 'pcs', 'unit_price' => '1,19', 'tax_code' => 'B', 'tax_rate' => null, 'line_total' => '1,19'],
                ['raw_name' => 'Discount-Ticket', 'normalized_name' => 'Discount', 'quantity' => '1', 'unit_price' => '-0,50', 'line_total' => '-0,50'],
            ],
            'subtotal_net' => '5,47', 'tax_total' => '0,50', 'discount_amount' => '0', 'total_amount' => '5,47',
            'tax_breakdown' => [
                ['code' => 'A', 'rate' => '7', 'net' => '4,47', 'tax' => '0,31', 'gross' => '4,78'],
                ['code' => 'B', 'rate' => '19', 'net' => '1,00', 'tax' => '0,19', 'gross' => '1,19'],
            ],
            'payment_details' => ['method' => 'card', 'discount_ticket_amount' => '0.50'],
            'tse_info' => ['barcode' => null, 'tse_transaction_number' => 'TSE-ABC', 'pos_terminal' => null, 'bon_number' => 'BON-001'],
        ];
    }

    private function taxFree(): array
    {
        return [
            'raw_text' => 'Bán món ăn\nTổng 10,00', 'receipt_code' => 'SELL-001',
            'supplier' => ['name' => 'Berlin Restaurant'], 'issued_at' => '2026-12-07T12:00:00+01:00',
            'currency' => 'EUR', 'is_taxable' => false,
            'items' => [['raw_name' => 'Pho', 'normalized_name' => 'Phở', 'category_name' => 'Món ăn', 'category_slug' => 'mon-an', 'quantity' => '2', 'unit' => 'bowl', 'unit_price' => '5,00', 'tax_code' => null, 'tax_rate' => null, 'line_total' => '10,00']],
            'subtotal_net' => '10,00', 'tax_total' => '0', 'discount_amount' => '0', 'total_amount' => '10,00',
            'tax_breakdown' => [], 'payment_details' => ['method' => 'cash'], 'tse_info' => [],
        ];
    }
}

final class FakeReceiptVisionProvider implements ReceiptVisionProviderInterface
{
    public function __construct(public array $payload) {}

    public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData
    {
        if ($mimeType !== 'image/png' || ! str_contains($prompt, 'product_categories') && ! str_contains($prompt, 'category')) {
            throw new \RuntimeException('Missing image or catalog context.');
        }

        return ParsedReceiptData::fromPayload($this->payload);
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
