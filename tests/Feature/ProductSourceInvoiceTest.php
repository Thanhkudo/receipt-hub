<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Receipts\SaveReceiptAction;
use App\DTOs\ParsedReceiptData;
use App\Enums\InvoiceType;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class ProductSourceInvoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_auto_created_product_records_first_source_invoice_and_scopes_visibility_by_company(): void
    {
        $companyA = Company::query()->create(['name' => 'Alpha Food GmbH', 'is_active' => true]);
        $branchA = Restaurant::query()->create([
            'company_id' => $companyA->id,
            'name' => 'Alpha Berlin',
            'address' => 'Berlin 1',
            'is_active' => true,
        ]);
        $userA = User::query()->create([
            'name' => 'Nhân viên Alpha',
            'email' => 'alpha@example.com',
            'role' => UserRole::User,
            'company_id' => $companyA->id,
            'password' => 'password123',
            'is_active' => true,
        ]);

        $companyB = Company::query()->create(['name' => 'Beta Bistro GmbH', 'is_active' => true]);
        $userB = User::query()->create([
            'name' => 'Nhân viên Beta',
            'email' => 'beta@example.com',
            'role' => UserRole::User,
            'company_id' => $companyB->id,
            'password' => 'password123',
            'is_active' => true,
        ]);

        $admin = User::query()->create([
            'name' => 'Quản trị viên',
            'email' => 'admin@example.com',
            'role' => UserRole::Superadmin,
            'company_id' => null,
            'password' => 'password123',
            'is_active' => true,
        ]);

        // 1. Lưu hóa đơn đầu tiên -> tự động tạo sản phẩm mới kèm source_invoice_id = invoice1->id
        $saveAction = app(SaveReceiptAction::class);
        $payload1 = [
            'raw_text' => 'Marktkauf Avocado 4,98',
            'receipt_code' => 'BON-1001',
            'supplier' => ['name' => 'Marktkauf 7302'],
            'currency' => 'EUR',
            'items' => [[
                'raw_name' => 'Herz.Avocados',
                'normalized_name' => 'Avocado',
                'category_name' => 'Rau củ quả',
                'category_slug' => 'rau-cu-qua',
                'quantity' => '2',
                'unit' => 'pcs',
                'unit_price' => '2.49',
                'line_total' => '4.98',
            ]],
            'tax_total' => '0.33',
            'discount_amount' => '0.00',
            'total_amount' => '4.98',
        ];

        $invoice1 = $saveAction->execute(
            ['receipt' => ParsedReceiptData::fromPayload($payload1), 'image_hash' => hash('sha256', 'bill-1')],
            $branchA->id,
            InvoiceType::Buy,
            'receipts/bill-1.jpg',
            true,
            false,
        );

        $product = Product::query()->where('name', 'Avocado')->firstOrFail();
        $this->assertTrue($product->is_auto_created);
        $this->assertSame($invoice1->id, $product->source_invoice_id);
        $this->assertSame('BON-1001', $product->sourceInvoice?->receipt_code);

        // 2. Lưu hóa đơn thứ hai dùng lại đúng sản phẩm -> giữ nguyên source_invoice_id là hóa đơn đầu tiên
        $payload2 = $payload1;
        $payload2['receipt_code'] = 'BON-2002';
        $saveAction->execute(
            ['receipt' => ParsedReceiptData::fromPayload($payload2), 'image_hash' => hash('sha256', 'bill-2')],
            $branchA->id,
            InvoiceType::Buy,
            'receipts/bill-2.jpg',
            true,
            false,
        );

        $this->assertSame($invoice1->id, $product->fresh()->source_invoice_id);

        // 3. Tạo sản phẩm thủ công -> source_invoice_id phải là null
        $category = ProductCategory::query()->firstOrFail();
        $this->actingAs($userA)->post('/products', [
            'category_id' => $category->id,
            'name' => 'Chanh tươi',
            'slug' => 'chanh-tuoi',
        ])->assertRedirect();

        $manualProduct = Product::query()->where('slug', 'chanh-tuoi')->firstOrFail();
        $this->assertFalse($manualProduct->is_auto_created);
        $this->assertNull($manualProduct->source_invoice_id);

        // 4. Nhân viên cùng công ty Alpha thấy được hóa đơn nguồn BON-1001
        $this->actingAs($userA)->get('/products?auto=1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Catalog/Products')
                ->where('products.data.0.source_invoice_id', $invoice1->id)
                ->where('products.data.0.source_invoice.receipt_code', 'BON-1001')
            );

        // 5. Quản trị toàn hệ thống cũng thấy được hóa đơn nguồn BON-1001
        $this->actingAs($admin)->get('/products?auto=1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('products.data.0.source_invoice.id', $invoice1->id)
            );

        // 6. Nhân viên công ty khác (Beta) KHÔNG được thấy hóa đơn nguồn hay ID hóa đơn của công ty Alpha
        $this->actingAs($userB)->get('/products?auto=1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('products.data.0.source_invoice', null)
                ->where('products.data.0.source_invoice_id', null)
            );
    }
}
