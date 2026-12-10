<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTOs\ParsedReceiptData;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductAlias;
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

final class AuthAndAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_login_and_auth_pages_render(): void
    {
        foreach (['/', '/reports', '/receipts/scan', '/invoices', '/companies', '/restaurants', '/users'] as $path) {
            $this->get($path)->assertRedirect('/login');
        }

        $this->get('/login')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/Login'));

        $this->get('/register')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/Register'));
    }

    public function test_user_can_register_with_existing_company_and_cannot_escalate_role(): void
    {
        $company = Company::query()->create(['name' => 'Alpha GmbH', 'is_active' => true]);

        $this->post('/register', [
            'name' => 'Nguyen Van A',
            'email' => 'UserA@Example.com',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
            'company_mode' => 'existing',
            'company_id' => $company->id,
            'role' => 'superadmin',
        ])->assertRedirect('/');

        $this->assertAuthenticated();
        $user = User::query()->where('email', 'usera@example.com')->firstOrFail();
        $this->assertSame(UserRole::User, $user->role);
        $this->assertSame($company->id, $user->company_id);
        $this->assertSame($user->id, $user->created_by);
        $this->assertSame($user->id, $user->updated_by);
    }

    public function test_user_can_register_and_create_a_new_company(): void
    {
        $this->post('/register', [
            'name' => 'Tran Thi B',
            'email' => 'userb@example.com',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
            'company_mode' => 'new',
            'company_name' => 'Pho Saigon GmbH',
            'company_code' => 'PSG',
            'company_tax_code' => 'DE999888777',
        ])->assertRedirect('/');

        $this->assertAuthenticated();
        $company = Company::query()->where('code', 'PSG')->firstOrFail();
        $user = User::query()->where('email', 'userb@example.com')->firstOrFail();

        $this->assertSame($company->id, $user->company_id);
        $this->assertSame(UserRole::User, $user->role);
        $this->assertSame($user->id, $company->created_by);
        $this->assertSame($user->id, $company->updated_by);
        $this->assertSame($user->id, $user->created_by);
        $this->assertSame($user->id, $user->updated_by);
    }

    public function test_user_registers_with_company_and_branch_and_receives_default_branch_on_scan(): void
    {
        $companyA = Company::query()->create(['name' => 'Alpha GmbH', 'is_active' => true]);
        $branchA1 = Restaurant::query()->create(['company_id' => $companyA->id, 'name' => 'Berlin Mitte', 'address' => 'Alex 1', 'is_active' => true]);
        $branchA2 = Restaurant::query()->create(['company_id' => $companyA->id, 'name' => 'Berlin Kreuzberg', 'address' => 'Oranien 10', 'is_active' => true]);

        $companyB = Company::query()->create(['name' => 'Beta GmbH', 'is_active' => true]);
        $branchB1 = Restaurant::query()->create(['company_id' => $companyB->id, 'name' => 'Munich Center', 'address' => 'Marienplatz 1', 'is_active' => true]);

        // Trang đăng ký trả cả danh sách công ty và chi nhánh hoạt động
        $this->get('/register')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Register')
                ->has('companies', 2)
                ->has('restaurants', 3)
            );

        // Nếu công ty đã có chi nhánh thì bắt buộc chọn chi nhánh
        $this->post('/register', [
            'name' => 'Nhân viên thiếu CN',
            'email' => 'missing-branch@example.com',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
            'company_mode' => 'existing',
            'company_id' => $companyA->id,
        ])->assertSessionHasErrors('restaurant_id');

        // Không được chọn chi nhánh của công ty khác
        $this->post('/register', [
            'name' => 'Nhân viên sai CN',
            'email' => 'wrong-branch@example.com',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
            'company_mode' => 'existing',
            'company_id' => $companyA->id,
            'restaurant_id' => $branchB1->id,
        ])->assertSessionHasErrors('restaurant_id');

        // Đăng ký hợp lệ kèm chi nhánh Branch A2
        $this->post('/register', [
            'name' => 'Nhân viên Kreuzberg',
            'email' => 'kreuzberg@example.com',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
            'company_mode' => 'existing',
            'company_id' => $companyA->id,
            'restaurant_id' => $branchA2->id,
        ])->assertRedirect('/');

        $user = User::query()->where('email', 'kreuzberg@example.com')->firstOrFail();
        $this->assertSame($companyA->id, $user->company_id);
        $this->assertSame($branchA2->id, $user->restaurant_id);

        // Khi mở trang Quét hóa đơn, Inertia chia sẻ đúng restaurant_id & restaurant_name của nhân viên để tự động selected
        $this->actingAs($user)->get('/receipts/scan')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receipts/Scan')
                ->where('auth.user.company_id', $companyA->id)
                ->where('auth.user.restaurant_id', $branchA2->id)
                ->where('auth.user.restaurant_name', 'Berlin Kreuzberg')
                ->has('restaurants', 2)
                ->etc()
            );

        // Quản trị viên có thể đổi chi nhánh mặc định tại /users (nhưng bị chặn nếu chọn chi nhánh công ty khác)
        $admin = User::factory()->superadmin()->create();
        $this->actingAs($admin)->patch('/users/'.$user->id, [
            'name' => $user->name,
            'email' => $user->email,
            'company_id' => $companyA->id,
            'restaurant_id' => $branchB1->id,
            'is_active' => true,
        ])->assertSessionHasErrors('restaurant_id');

        $this->actingAs($admin)->patch('/users/'.$user->id, [
            'name' => $user->name,
            'email' => $user->email,
            'company_id' => $companyA->id,
            'restaurant_id' => $branchA1->id,
            'is_active' => true,
        ])->assertRedirect();

        $this->assertSame($branchA1->id, $user->fresh()->restaurant_id);
    }

    public function test_user_can_register_new_company_with_initial_branch(): void
    {
        $this->post('/register', [
            'name' => 'Chủ Quán Phở',
            'email' => 'owner@phohanoi.test',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
            'company_mode' => 'new',
            'company_name' => 'Phở Hà Nội GmbH',
            'company_code' => 'PHN',
            'restaurant_name' => 'Cơ sở Hamburg',
            'restaurant_address' => 'Mönckebergstr. 7, Hamburg',
        ])->assertRedirect('/');

        $user = User::query()->where('email', 'owner@phohanoi.test')->firstOrFail();
        $branch = Restaurant::query()->where('company_id', $user->company_id)->firstOrFail();

        $this->assertSame('Cơ sở Hamburg', $branch->name);
        $this->assertSame($branch->id, $user->restaurant_id);
        $this->assertSame($user->id, $branch->created_by);
        $this->assertSame($user->id, $branch->updated_by);
    }

    public function test_login_logout_and_inactive_user_restrictions(): void
    {
        $company = Company::query()->create(['name' => 'Alpha GmbH', 'is_active' => true]);
        $activeUser = User::factory()->forCompany($company)->create([
            'email' => 'active@example.com',
            'password' => 'password123',
            'is_active' => true,
        ]);
        $lockedUser = User::factory()->forCompany($company)->create([
            'email' => 'locked@example.com',
            'password' => 'password123',
            'is_active' => false,
        ]);

        $this->post('/login', ['email' => 'active@example.com', 'password' => 'wrong-pass'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('/login', ['email' => 'locked@example.com', 'password' => 'password123'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('/login', ['email' => 'active@example.com', 'password' => 'password123'])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($activeUser);

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();

        // Even if a user becomes locked mid-session, EnsureUserIsActive blocks and logs them out.
        $this->actingAs($lockedUser)->get('/')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_company_user_is_strictly_scoped_to_own_company(): void
    {
        Storage::fake('local');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/d3sAAAAASUVORK5CYII=');
        Storage::disk('local')->put('receipts/a.png', $png);
        Storage::disk('local')->put('receipts/b.png', $png);

        $companyA = Company::query()->create(['name' => 'Company A', 'is_active' => true]);
        $companyB = Company::query()->create(['name' => 'Company B', 'is_active' => true]);
        $restA = Restaurant::query()->create(['company_id' => $companyA->id, 'name' => 'Branch A', 'address' => 'Berlin A', 'is_active' => true]);
        $restB = Restaurant::query()->create(['company_id' => $companyB->id, 'name' => 'Branch B', 'address' => 'Munich B', 'is_active' => true]);

        $invoiceA = Invoice::query()->create([
            'restaurant_id' => $restA->id, 'type' => 'buy', 'status' => 'confirmed',
            'is_taxable' => true, 'supplier_name' => 'Supplier A', 'receipt_code' => 'INV-A',
            'currency' => 'EUR', 'total_amount' => '100.00', 'tax_total' => '7.00', 'discount_amount' => '0.00',
            'image_path' => 'receipts/a.png', 'image_hash' => hash('sha256', 'a'),
        ]);
        $invoiceB = Invoice::query()->create([
            'restaurant_id' => $restB->id, 'type' => 'buy', 'status' => 'confirmed',
            'is_taxable' => true, 'supplier_name' => 'Supplier B', 'receipt_code' => 'INV-B',
            'currency' => 'EUR', 'total_amount' => '900.00', 'tax_total' => '63.00', 'discount_amount' => '0.00',
            'image_path' => 'receipts/b.png', 'image_hash' => hash('sha256', 'b'),
        ]);

        $userA = User::factory()->forCompany($companyA)->create();
        $userB = User::factory()->forCompany($companyB)->create();

        // Dashboard, Reports, Invoices only show Company A data even when querying Company B IDs.
        $this->actingAs($userA)->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('overview.invoice_count', 1)
            ->where('overview.buy_total', '100.00')
            ->has('recent', 1)
            ->where('recent.0.id', $invoiceA->id)
            ->has('companies', 1)
            ->where('companies.0.id', $companyA->id)
            ->has('restaurants', 1)
            ->where('restaurants.0.id', $restA->id)
            ->etc());

        $this->actingAs($userA)->get('/?company_id='.$companyB->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('overview.invoice_count', 1)
            ->where('overview.buy_total', '100.00')
            ->etc());

        $this->actingAs($userA)->get('/reports?restaurant_id='.$restB->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('overview.invoice_count', 0)
            ->where('overview.buy_total', '0.00')
            ->etc());

        $this->actingAs($userA)->get('/invoices')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('invoices.total', 1)
            ->where('invoices.data.0.id', $invoiceA->id)
            ->has('companies', 1)
            ->has('restaurants', 1)
            ->etc());

        // Own company invoice access works.
        $this->actingAs($userA)->get('/invoices/'.$invoiceA->id)->assertOk();
        $this->actingAs($userA)->get('/invoices/'.$invoiceA->id.'/image')->assertOk();
        $this->actingAs($userA)->patch('/invoices/'.$invoiceA->id, ['status' => 'confirmed', 'notes' => 'Checked'])->assertRedirect();
        $this->assertSame($userA->id, $invoiceA->fresh()->updated_by);

        // Cross-company invoice access is forbidden (403).
        $this->actingAs($userA)->get('/invoices/'.$invoiceB->id)->assertForbidden();
        $this->actingAs($userA)->get('/invoices/'.$invoiceB->id.'/image')->assertForbidden();
        $this->actingAs($userA)->patch('/invoices/'.$invoiceB->id, ['status' => 'draft', 'notes' => 'Hack'])->assertForbidden();
        $this->actingAs($userA)->delete('/invoices/'.$invoiceB->id)->assertForbidden();

        // Cross-company receipt scan is forbidden (403), even without sending company_id.
        $upload = UploadedFile::fake()->createWithContent('bill.png', $png);
        $this->actingAs($userA)->post('/receipts/scan', [
            'company_id' => $companyB->id,
            'restaurant_id' => $restB->id,
            'type' => 'buy',
            'image' => $upload,
        ])->assertForbidden();

        $this->actingAs($userA)->post('/receipts/scan', [
            'restaurant_id' => $restB->id,
            'type' => 'buy',
            'image' => UploadedFile::fake()->createWithContent('bill-b.png', $png),
        ])->assertForbidden();

        // Own-company receipt scan works without submitting company_id (auto-filled from authenticated user).
        $this->app->instance(ReceiptVisionProviderInterface::class, new class implements ReceiptVisionProviderInterface
        {
            public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData
            {
                return ParsedReceiptData::fromPayload([
                    'raw_text' => 'Test 5,00',
                    'items' => [['raw_name' => 'Test', 'normalized_name' => 'Test', 'quantity' => '1', 'unit_price' => '5.00', 'line_total' => '5.00']],
                    'tax_total' => '0.00', 'discount_amount' => '0.00', 'total_amount' => '5.00',
                ]);
            }

            public function name(): string { return 'fake'; }

            public function model(): string { return 'fixture'; }
        });
        $scanResponse = $this->actingAs($userA)->post('/receipts/scan', [
            'restaurant_id' => $restA->id,
            'type' => 'buy',
            'image' => UploadedFile::fake()->createWithContent('bill-a.png', $png),
        ]);
        $scanResponse->assertRedirect(route('receipts.review', ['scan' => session('pending_scan.scan_id')]));

        // Company & Restaurant authorization.
        $this->actingAs($userA)->post('/companies', ['name' => 'Unauthorized Co', 'is_active' => true])->assertForbidden();
        $this->actingAs($userA)->patch('/companies/'.$companyB->id, ['name' => 'Hacked B', 'is_active' => true])->assertForbidden();
        $this->actingAs($userA)->delete('/companies/'.$companyA->id)->assertForbidden();
        $this->actingAs($userA)->patch('/companies/'.$companyA->id, ['name' => 'Company A Renamed', 'is_active' => true])->assertRedirect();
        $this->assertSame('Company A Renamed', $companyA->fresh()->name);

        $this->actingAs($userA)->post('/restaurants', [
            'company_id' => $companyB->id, 'name' => 'Sneaky Branch', 'address' => 'Nowhere', 'is_active' => true,
        ])->assertForbidden();
        $this->actingAs($userA)->patch('/restaurants/'.$restB->id, [
            'company_id' => $companyB->id, 'name' => 'Hacked Branch', 'address' => 'Nowhere', 'is_active' => true,
        ])->assertForbidden();
        $this->actingAs($userA)->delete('/restaurants/'.$restB->id)->assertForbidden();
        $this->actingAs($userA)->post('/restaurants', [
            'company_id' => $companyA->id, 'name' => 'Branch A2', 'address' => 'Berlin A2', 'is_active' => true,
        ])->assertRedirect();

        // Regular users cannot access /users management.
        $this->actingAs($userA)->get('/users')->assertForbidden();
        $this->actingAs($userA)->post('/users', [
            'name' => 'X', 'email' => 'x@example.com', 'role' => 'user',
            'company_id' => $companyA->id, 'password' => 'secret1234', 'password_confirmation' => 'secret1234',
        ])->assertForbidden();
        $this->actingAs($userA)->delete('/users/'.$userB->id)->assertForbidden();
    }

    public function test_regular_user_without_company_sees_no_data(): void
    {
        $company = Company::query()->create(['name' => 'Company A', 'is_active' => true]);
        $rest = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Branch A', 'address' => 'Berlin', 'is_active' => true]);
        Invoice::query()->create([
            'restaurant_id' => $rest->id, 'type' => 'buy', 'status' => 'confirmed',
            'is_taxable' => true, 'currency' => 'EUR', 'total_amount' => '50.00',
            'tax_total' => '0.00', 'discount_amount' => '0.00',
            'image_path' => 'receipts/a.png', 'image_hash' => hash('sha256', 'orphan'),
        ]);

        $orphanUser = User::factory()->create(['company_id' => null, 'role' => UserRole::User]);

        $this->actingAs($orphanUser)->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('overview.invoice_count', 0)
            ->has('recent', 0)
            ->has('companies', 0)
            ->has('restaurants', 0)
            ->etc());

        $this->actingAs($orphanUser)->get('/invoices')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('invoices.total', 0)
            ->etc());
    }

    public function test_superadmin_sees_all_companies_and_manages_users(): void
    {
        $companyA = Company::query()->create(['name' => 'Company A', 'is_active' => true]);
        $companyB = Company::query()->create(['name' => 'Company B', 'is_active' => true]);
        $restA = Restaurant::query()->create(['company_id' => $companyA->id, 'name' => 'Branch A', 'address' => 'Berlin', 'is_active' => true]);
        $restB = Restaurant::query()->create(['company_id' => $companyB->id, 'name' => 'Branch B', 'address' => 'Munich', 'is_active' => true]);

        $invoiceA = Invoice::query()->create([
            'restaurant_id' => $restA->id, 'type' => 'buy', 'status' => 'confirmed',
            'is_taxable' => true, 'currency' => 'EUR', 'total_amount' => '100.00',
            'tax_total' => '0.00', 'discount_amount' => '0.00',
            'image_path' => 'receipts/a.png', 'image_hash' => hash('sha256', 'sa-a'),
        ]);
        $invoiceB = Invoice::query()->create([
            'restaurant_id' => $restB->id, 'type' => 'buy', 'status' => 'confirmed',
            'is_taxable' => true, 'currency' => 'EUR', 'total_amount' => '250.00',
            'tax_total' => '0.00', 'discount_amount' => '0.00',
            'image_path' => 'receipts/b.png', 'image_hash' => hash('sha256', 'sa-b'),
        ]);

        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('overview.invoice_count', 2)
            ->where('overview.buy_total', '350.00')
            ->has('companies', 2)
            ->has('restaurants', 2)
            ->etc());

        $this->actingAs($superadmin)->get('/invoices/'.$invoiceA->id)->assertOk();
        $this->actingAs($superadmin)->get('/invoices/'.$invoiceB->id)->assertOk();

        // Superadmin manages company users via /users; superadmin accounts are completely hidden and untouchable via HTTP.
        $this->actingAs($superadmin)->get('/users')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Users/Index')
                ->has('users', 0)
                ->etc());

        $this->actingAs($superadmin)->post('/users', [
            'name' => 'Another Superadmin',
            'email' => 'sa2@example.com',
            'role' => 'superadmin',
            'company_id' => $companyA->id,
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
            'is_active' => true,
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'sa2@example.com']);

        $this->actingAs($superadmin)->post('/users', [
            'name' => 'Staff Member',
            'email' => 'staff@example.com',
            'company_id' => $companyA->id,
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
            'is_active' => true,
        ])->assertRedirect();

        $staff = User::query()->where('email', 'staff@example.com')->firstOrFail();
        $this->assertSame(UserRole::User, $staff->role);
        $this->assertSame($companyA->id, $staff->company_id);
        $this->assertSame($superadmin->id, $staff->created_by);
        $this->assertSame($superadmin->id, $staff->updated_by);

        $this->actingAs($superadmin)->get('/users')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Users/Index')
                ->has('users', 1)
                ->where('users.0.email', 'staff@example.com')
                ->etc());

        // Cannot promote a regular user to superadmin via HTTP.
        $this->actingAs($superadmin)->patch('/users/'.$staff->id, [
            'name' => 'Staff Promoted',
            'email' => 'staff@example.com',
            'role' => 'superadmin',
            'company_id' => $companyA->id,
            'is_active' => true,
        ])->assertForbidden();
        $this->assertSame(UserRole::User, $staff->fresh()->role);

        // Update staff company without changing password or role.
        $this->actingAs($superadmin)->patch('/users/'.$staff->id, [
            'name' => 'Staff Updated',
            'email' => 'staff@example.com',
            'company_id' => $companyB->id,
            'is_active' => false,
        ])->assertRedirect();
        $this->assertSame(UserRole::User, $staff->fresh()->role);
        $this->assertSame($companyB->id, $staff->fresh()->company_id);
        $this->assertFalse($staff->fresh()->is_active);

        // Superadmin accounts cannot be edited, deactivated, or deleted via HTTP.
        $this->actingAs($superadmin)->patch('/users/'.$superadmin->id, [
            'name' => 'Root Superadmin',
            'email' => $superadmin->email,
            'company_id' => $companyA->id,
            'is_active' => true,
        ])->assertForbidden();
        $this->assertSame(UserRole::Superadmin, $superadmin->fresh()->role);
        $this->assertNull($superadmin->fresh()->company_id);

        $this->actingAs($superadmin)->delete('/users/'.$superadmin->id)->assertForbidden();

        // Can delete another regular user.
        $this->actingAs($superadmin)->delete('/users/'.$staff->id)->assertRedirect();
        $this->assertDatabaseMissing('users', ['id' => $staff->id]);
    }

    public function test_audit_columns_created_by_and_updated_by_are_tracked_on_all_tables(): void
    {
        $creator = User::factory()->superadmin()->create(['name' => 'Creator Admin']);
        $editor = User::factory()->superadmin()->create(['name' => 'Editor Admin']);

        $this->actingAs($creator);

        $company = Company::query()->create(['name' => 'Audit Co', 'is_active' => true]);
        $restaurant = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Audit Branch', 'address' => 'Berlin', 'is_active' => true]);
        $supplier = Supplier::query()->create(['name' => 'Audit Supplier', 'slug' => 'audit-supplier', 'is_active' => true]);
        $category = ProductCategory::query()->create(['name' => 'Audit Cat', 'slug' => 'audit-cat', 'scope' => 'buy']);
        $product = Product::query()->create(['category_id' => $category->id, 'name' => 'Audit Prod', 'slug' => 'audit-prod']);
        $alias = ProductAlias::query()->create(['product_id' => $product->id, 'raw_name' => 'Audit Alias', 'normalized_key' => 'audit alias', 'supplier_key' => '']);
        $invoice = Invoice::query()->create([
            'restaurant_id' => $restaurant->id, 'supplier_id' => $supplier->id, 'type' => 'buy', 'status' => 'confirmed',
            'is_taxable' => true, 'currency' => 'EUR', 'total_amount' => '10.00', 'tax_total' => '0.70', 'discount_amount' => '0.00',
            'image_path' => 'receipts/audit.png', 'image_hash' => hash('sha256', 'audit'),
        ]);
        $item = InvoiceItem::query()->create([
            'invoice_id' => $invoice->id, 'product_id' => $product->id, 'raw_name' => 'Audit Item',
            'quantity' => '1.000', 'unit_price' => '10.00', 'line_total' => '10.00', 'sort_order' => 0,
        ]);
        $managedUser = User::query()->create([
            'company_id' => $company->id, 'name' => 'Managed User', 'email' => 'managed@example.com',
            'role' => UserRole::User, 'password' => 'secret1234', 'is_active' => true,
        ]);

        foreach ([$company, $restaurant, $supplier, $category, $product, $alias, $invoice, $item, $managedUser] as $model) {
            $this->assertSame($creator->id, $model->created_by, get_class($model).' created_by mismatch');
            $this->assertSame($creator->id, $model->updated_by, get_class($model).' updated_by mismatch');
        }

        $this->actingAs($editor);

        $company->update(['name' => 'Audit Co 2']);
        $restaurant->update(['name' => 'Audit Branch 2']);
        $supplier->update(['name' => 'Audit Supplier 2']);
        $category->update(['name' => 'Audit Cat 2']);
        $product->update(['name' => 'Audit Prod 2']);
        $alias->update(['raw_name' => 'Audit Alias 2']);
        $invoice->update(['notes' => 'Updated by editor']);
        $item->update(['raw_name' => 'Audit Item 2']);
        $managedUser->update(['name' => 'Managed User 2']);

        foreach ([$company, $restaurant, $supplier, $category, $product, $alias, $invoice, $item, $managedUser] as $model) {
            $fresh = $model->fresh();
            $this->assertSame($creator->id, $fresh->created_by, get_class($model).' created_by should stay original creator');
            $this->assertSame($editor->id, $fresh->updated_by, get_class($model).' updated_by should change to editor');
        }
    }
}
