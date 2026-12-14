<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DataScope;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Support\Permissions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class RolePermissionTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::query()->create([
            'name' => 'Quản trị hệ thống',
            'email' => 'admin@example.com',
            'role' => UserRole::Superadmin,
            'company_id' => null,
            'password' => 'password123',
            'is_active' => true,
        ]);
    }

    private function makeInvoice(Restaurant $restaurant, User $creator, string $code, float $amount = 50.0): Invoice
    {
        return Invoice::query()->create([
            'restaurant_id' => $restaurant->id,
            'type' => InvoiceType::Buy,
            'status' => InvoiceStatus::Confirmed,
            'is_taxable' => true,
            'supplier_name' => 'Supplier '.$code,
            'receipt_code' => $code,
            'issued_at' => now(),
            'currency' => 'EUR',
            'subtotal_net' => $amount,
            'tax_total' => 0,
            'discount_amount' => 0,
            'total_amount' => $amount,
            'payable_amount' => $amount,
            'image_path' => "receipts/{$code}.jpg",
            'image_hash' => hash('sha256', $code),
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ]);
    }

    public function test_admin_can_crud_duplicate_toggle_and_protect_system_or_in_use_roles(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = $this->makeAdmin();
        $company = Company::query()->create(['name' => 'Alpha GmbH', 'is_active' => true]);
        $staffRole = Role::query()->where('slug', 'receipt-staff')->firstOrFail();

        $staff = User::query()->create([
            'name' => 'Nhân viên A',
            'email' => 'staff@example.com',
            'role' => UserRole::User,
            'role_id' => $staffRole->id,
            'company_id' => $company->id,
            'password' => 'password123',
            'is_active' => true,
        ]);

        // Nhân viên thường không được truy cập /roles
        $this->actingAs($staff)->get('/roles')->assertForbidden();
        $this->actingAs($staff)->post('/roles', [
            'name' => 'Hack Role',
            'slug' => 'hack-role',
            'data_scope' => DataScope::AllCompany->value,
            'permissions' => ['dashboard.view'],
        ])->assertForbidden();

        // Quản trị xem danh sách 4 vai trò mặc định
        $this->actingAs($admin)->get('/roles')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Roles/Index')
                ->has('roles', 4)
                ->has('permissionGroups', 5)
                ->has('dataScopes', 3)
            );

        // Tạo mới vai trò tùy chỉnh với `invoices.update` -> tự mở rộng quyền ngụ ý `invoices.view`
        $this->actingAs($admin)->post('/roles', [
            'name' => 'Kiểm soát viên',
            'slug' => 'kiem-soat-vien',
            'description' => 'Chỉ đối soát trạng thái bill',
            'data_scope' => DataScope::AssignedBranches->value,
            'permissions' => ['invoices.update'],
            'is_active' => true,
        ])->assertRedirect();

        $custom = Role::query()->where('slug', 'kiem-soat-vien')->firstOrFail();
        $this->assertFalse($custom->is_system);
        $this->assertEqualsCanonicalizing(['invoices.update', 'invoices.view'], $custom->permissions);

        // Nhân bản vai trò
        $this->actingAs($admin)->post("/roles/{$custom->id}/duplicate")->assertRedirect();
        $cloned = Role::query()->where('slug', 'kiem-soat-vien-copy')->firstOrFail();
        $this->assertFalse($cloned->is_system);

        // Cập nhật và bật/tắt trạng thái
        $this->actingAs($admin)->patch("/roles/{$custom->id}", [
            'name' => 'Kiểm soát viên cấp 2',
            'slug' => 'kiem-soat-vien',
            'data_scope' => DataScope::OwnOnly->value,
            'permissions' => ['invoices.view'],
            'is_active' => true,
        ])->assertRedirect();
        $this->assertSame(DataScope::OwnOnly, $custom->fresh()->data_scope);

        $this->actingAs($admin)->patch("/roles/{$custom->id}/toggle")->assertRedirect();
        $this->assertFalse($custom->fresh()->is_active);

        // Không được xóa vai trò mặc định hệ thống
        $this->actingAs($admin)->delete("/roles/{$staffRole->id}")->assertSessionHasErrors('role');
        $this->assertDatabaseHas('roles', ['id' => $staffRole->id]);

        // Không được xóa vai trò tùy chỉnh đang có người dùng gắn vào
        $staff->update(['role_id' => $custom->id]);
        $this->actingAs($admin)->delete("/roles/{$custom->id}")->assertSessionHasErrors('role');
        $this->assertDatabaseHas('roles', ['id' => $custom->id]);

        // Vai trò nhân bản chưa có ai dùng -> xóa thành công
        $this->actingAs($admin)->delete("/roles/{$cloned->id}")->assertRedirect();
        $this->assertDatabaseMissing('roles', ['id' => $cloned->id]);

        // Chế độ tự động sinh mã (`__auto__`) không bao giờ lỗi trùng khi tạo 2 vai trò trùng tên
        $this->actingAs($admin)->post('/roles', [
            'name' => 'Thu ngân ca tối',
            'slug' => '__auto__',
            'data_scope' => DataScope::OwnOnly->value,
            'permissions' => ['receipts.scan'],
        ])->assertRedirect();
        $this->actingAs($admin)->post('/roles', [
            'name' => 'Thu ngân ca tối',
            'slug' => '__auto__',
            'data_scope' => DataScope::OwnOnly->value,
            'permissions' => ['receipts.scan'],
        ])->assertRedirect();

        $this->assertDatabaseHas('roles', ['slug' => 'thu-ngan-ca-toi']);
        $this->assertDatabaseHas('roles', ['slug' => 'thu-ngan-ca-toi-2']);
    }

    public function test_feature_permissions_enforce_route_access_for_receipt_staff_and_accountant(): void
    {
        $this->seed(RoleSeeder::class);
        $company = Company::query()->create(['name' => 'Alpha GmbH', 'is_active' => true]);
        $branch = Restaurant::query()->create([
            'company_id' => $company->id,
            'name' => 'Chi nhánh 1',
            'address' => 'Street 1',
            'is_active' => true,
        ]);

        $receiptStaffRole = Role::query()->where('slug', 'receipt-staff')->firstOrFail();
        $accountantRole = Role::query()->where('slug', 'accountant')->firstOrFail();

        $staff = User::query()->create([
            'name' => 'Thu ngân',
            'email' => 'cashier@example.com',
            'role' => UserRole::User,
            'role_id' => $receiptStaffRole->id,
            'company_id' => $company->id,
            'restaurant_id' => $branch->id,
            'password' => 'password123',
            'is_active' => true,
        ]);
        $staff->assignedRestaurants()->sync([$branch->id]);

        $accountant = User::query()->create([
            'name' => 'Kế toán',
            'email' => 'acc@example.com',
            'role' => UserRole::User,
            'role_id' => $accountantRole->id,
            'company_id' => $company->id,
            'password' => 'password123',
            'is_active' => true,
        ]);

        $invoice = $this->makeInvoice($branch, $staff, 'INV-100');

        // Nhân viên quét hóa đơn: được quét & xem hóa đơn, bị chặn báo cáo, sửa/xóa hóa đơn, sản phẩm, tạo chi nhánh
        $this->actingAs($staff)->get('/receipts/scan')->assertOk();
        $this->actingAs($staff)->get('/invoices')->assertOk();
        $this->actingAs($staff)->get("/invoices/{$invoice->id}")->assertOk();
        $this->actingAs($staff)->get('/reports')->assertForbidden();
        $this->actingAs($staff)->get('/products')->assertForbidden();
        $this->actingAs($staff)->get('/categories')->assertForbidden();
        $this->actingAs($staff)->patch("/invoices/{$invoice->id}", ['status' => 'draft', 'notes' => 'x'])->assertForbidden();
        $this->actingAs($staff)->delete("/invoices/{$invoice->id}")->assertForbidden();
        $this->actingAs($staff)->post('/restaurants', [
            'company_id' => $company->id,
            'name' => 'New Branch',
            'address' => 'Addr',
            'is_active' => true,
        ])->assertForbidden();

        // Kế toán: được xem Dashboard, Báo cáo, Hóa đơn, cập nhật trạng thái bill, xem Công ty/Chi nhánh/NCC; bị chặn Quét bill, Xóa bill, tạo Chi nhánh/NCC
        $this->actingAs($accountant)->get('/')->assertOk();
        $this->actingAs($accountant)->get('/reports')->assertOk();
        $this->actingAs($accountant)->get('/invoices')->assertOk();
        $this->actingAs($accountant)->patch("/invoices/{$invoice->id}", ['status' => 'draft', 'notes' => 'Đã kiểm'])->assertRedirect();
        $this->actingAs($accountant)->get('/companies')->assertOk();
        $this->actingAs($accountant)->get('/restaurants')->assertOk();
        $this->actingAs($accountant)->get('/suppliers')->assertOk();
        $this->actingAs($accountant)->get('/receipts/scan')->assertForbidden();
        $this->actingAs($accountant)->delete("/invoices/{$invoice->id}")->assertForbidden();
        $this->actingAs($accountant)->post('/suppliers', ['name' => 'New Sup', 'slug' => 'new-sup'])->assertForbidden();
    }

    public function test_missing_dashboard_redirects_to_first_accessible_url_and_deactivating_role_revokes_immediately(): void
    {
        $admin = $this->makeAdmin();
        $company = Company::query()->create(['name' => 'Alpha GmbH', 'is_active' => true]);
        $branch = Restaurant::query()->create([
            'company_id' => $company->id,
            'name' => 'Chi nhánh 1',
            'address' => 'Street 1',
            'is_active' => true,
        ]);

        $scanOnlyRole = Role::query()->create([
            'name' => 'Chỉ quét bill',
            'slug' => 'scan-only',
            'data_scope' => DataScope::AssignedBranches,
            'permissions' => ['receipts.scan', 'invoices.view'],
            'is_system' => false,
            'is_active' => true,
        ]);

        $user = User::query()->create([
            'name' => 'NV Ca sáng',
            'email' => 'morning@example.com',
            'role' => UserRole::User,
            'role_id' => $scanOnlyRole->id,
            'company_id' => $company->id,
            'restaurant_id' => $branch->id,
            'password' => 'password123',
            'is_active' => true,
        ]);
        $user->assignedRestaurants()->sync([$branch->id]);

        // Không có quyền dashboard.view -> truy cập GET / tự chuyển hướng về /receipts/scan thay vì báo 403 khó hiểu
        $this->actingAs($user)->get('/')->assertRedirect('/receipts/scan');
        $this->actingAs($user)->get('/receipts/scan')->assertOk();

        // Quản trị tắt vai trò -> cache tự xóa, tài khoản mất quyền ngay lập tức
        $this->actingAs($admin)->patch("/roles/{$scanOnlyRole->id}/toggle")->assertRedirect();

        $this->actingAs($user)->get('/receipts/scan')->assertForbidden();
        $this->actingAs($user)->get('/invoices')->assertForbidden();
        $this->actingAs($user)->get('/')->assertForbidden();
    }

    public function test_assigned_branches_data_scope_isolates_branches_within_same_company(): void
    {
        $this->seed(RoleSeeder::class);
        $company = Company::query()->create(['name' => 'Chuỗi Phở', 'is_active' => true]);
        $b1 = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Cơ sở 1', 'address' => 'Addr 1', 'is_active' => true]);
        $b2 = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Cơ sở 2', 'address' => 'Addr 2', 'is_active' => true]);
        $b3 = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'Cơ sở 3', 'address' => 'Addr 3', 'is_active' => true]);

        $branchManagerRole = Role::query()->where('slug', 'branch-manager')->firstOrFail();

        $manager = User::query()->create([
            'name' => 'QL Cơ sở 1-2',
            'email' => 'bm@example.com',
            'role' => UserRole::User,
            'role_id' => $branchManagerRole->id,
            'company_id' => $company->id,
            'restaurant_id' => $b1->id,
            'password' => 'password123',
            'is_active' => true,
        ]);
        $manager->assignedRestaurants()->sync([$b1->id, $b2->id]);

        $inv1 = $this->makeInvoice($b1, $manager, 'B1-001', 100.0);
        $inv2 = $this->makeInvoice($b2, $manager, 'B2-001', 200.0);
        $inv3 = $this->makeInvoice($b3, $manager, 'B3-001', 999.0);

        // Dashboard: chỉ thấy 2 chi nhánh B1, B2 và 2 hóa đơn (300 EUR, không gồm 999 EUR của B3)
        $this->actingAs($manager)->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('overview.invoice_count', 2)
                ->where('overview.buy_total', '300.00')
                ->has('restaurants', 2)
                ->has('recent', 2)
            );

        // Báo cáo: chỉ tính B1 & B2
        $this->actingAs($manager)->get('/reports')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports')
                ->where('overview.invoice_count', 2)
                ->has('byRestaurant', 2)
                ->has('restaurants', 2)
            );

        // Danh sách hóa đơn: chỉ thấy 2 bill của B1, B2; cố lọc theo B3 ra 0 bản ghi
        $this->actingAs($manager)->get('/invoices')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('invoices.total', 2)
                ->has('restaurants', 2)
            );
        $this->actingAs($manager)->get("/invoices?restaurant_id={$b3->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('invoices.total', 0));

        // Trang chi nhánh & quét bill: chỉ thấy 2 chi nhánh được gán
        $this->actingAs($manager)->get('/restaurants')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('restaurants', 2));
        $this->actingAs($manager)->get('/receipts/scan')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('restaurants', 2));

        // Xem bill thuộc B1, B2 hợp lệ; xem bill B3 hoặc quét vào B3 bị chặn 403
        $this->actingAs($manager)->get("/invoices/{$inv1->id}")->assertOk();
        $this->actingAs($manager)->get("/invoices/{$inv2->id}")->assertOk();
        $this->actingAs($manager)->get("/invoices/{$inv3->id}")->assertForbidden();

        $this->actingAs($manager)->post('/receipts/scan', [
            'restaurant_id' => $b3->id,
            'type' => InvoiceType::Buy->value,
            'image' => UploadedFile::fake()->image('bill.jpg', 400, 600),
        ])->assertForbidden();
    }

    public function test_own_only_data_scope_restricts_user_to_their_own_invoices(): void
    {
        $company = Company::query()->create(['name' => 'Alpha GmbH', 'is_active' => true]);
        $branch = Restaurant::query()->create(['company_id' => $company->id, 'name' => 'CN Trung tâm', 'address' => 'Addr 1', 'is_active' => true]);

        $ownRole = Role::query()->create([
            'name' => 'Thu ngân tự quản',
            'slug' => 'own-only-staff',
            'data_scope' => DataScope::OwnOnly,
            'permissions' => ['dashboard.view', 'reports.view', 'invoices.view', 'receipts.scan'],
            'is_system' => false,
            'is_active' => true,
        ]);

        $staffA = User::query()->create([
            'name' => 'Nhân viên A',
            'email' => 'a@example.com',
            'role' => UserRole::User,
            'role_id' => $ownRole->id,
            'company_id' => $company->id,
            'restaurant_id' => $branch->id,
            'password' => 'password123',
            'is_active' => true,
        ]);
        $staffA->assignedRestaurants()->sync([$branch->id]);

        $staffB = User::query()->create([
            'name' => 'Nhân viên B',
            'email' => 'b@example.com',
            'role' => UserRole::User,
            'role_id' => $ownRole->id,
            'company_id' => $company->id,
            'restaurant_id' => $branch->id,
            'password' => 'password123',
            'is_active' => true,
        ]);
        $staffB->assignedRestaurants()->sync([$branch->id]);

        $invA = $this->makeInvoice($branch, $staffA, 'OWN-A', 40.0);
        $invB = $this->makeInvoice($branch, $staffB, 'OWN-B', 90.0);

        // Nhân viên A chỉ thấy duy nhất hóa đơn do chính mình tạo trên Dashboard, Reports và Invoices
        $this->actingAs($staffA)->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.invoice_count', 1)
                ->where('overview.buy_total', '40.00')
                ->has('recent', 1)
            );

        $this->actingAs($staffA)->get('/reports')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.invoice_count', 1)
                ->where('overview.buy_total', '40.00')
            );

        $this->actingAs($staffA)->get('/invoices')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('invoices.total', 1));

        // Xem bill của chính mình -> 200; xem bill của đồng nghiệp cùng chi nhánh -> 403
        $this->actingAs($staffA)->get("/invoices/{$invA->id}")->assertOk();
        $this->actingAs($staffA)->get("/invoices/{$invB->id}")->assertForbidden();
    }

    public function test_admin_can_assign_role_and_multiple_branches_and_blocks_cross_company_branches(): void
    {
        $this->seed(RoleSeeder::class);
        $admin = $this->makeAdmin();
        $compA = Company::query()->create(['name' => 'Công ty A', 'is_active' => true]);
        $compB = Company::query()->create(['name' => 'Công ty B', 'is_active' => true]);
        $branchA1 = Restaurant::query()->create(['company_id' => $compA->id, 'name' => 'A1', 'address' => '1', 'is_active' => true]);
        $branchA2 = Restaurant::query()->create(['company_id' => $compA->id, 'name' => 'A2', 'address' => '2', 'is_active' => true]);
        $branchB1 = Restaurant::query()->create(['company_id' => $compB->id, 'name' => 'B1', 'address' => '3', 'is_active' => true]);

        $branchManagerRole = Role::query()->where('slug', 'branch-manager')->firstOrFail();

        // Chặn gán chi nhánh của Công ty B cho nhân viên Công ty A
        $this->actingAs($admin)->post('/users', [
            'name' => 'Sai công ty',
            'email' => 'wrong@example.com',
            'company_id' => $compA->id,
            'role_id' => $branchManagerRole->id,
            'restaurant_ids' => [$branchA1->id, $branchB1->id],
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertSessionHasErrors('restaurant_ids.1');

        // Tạo nhân viên hợp lệ với 2 chi nhánh thuộc Công ty A
        $this->actingAs($admin)->post('/users', [
            'name' => 'QL A1-A2',
            'email' => 'valid@example.com',
            'company_id' => $compA->id,
            'restaurant_id' => $branchA1->id,
            'role_id' => $branchManagerRole->id,
            'restaurant_ids' => [$branchA1->id, $branchA2->id],
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'is_active' => true,
        ])->assertRedirect();

        $user = User::query()->where('email', 'valid@example.com')->firstOrFail();
        $this->assertSame($branchManagerRole->id, $user->role_id);
        $this->assertEqualsCanonicalizing([$branchA1->id, $branchA2->id], $user->allowedRestaurantIds());

        // Chuyển nhân viên sang Công ty B -> tự làm sạch chi nhánh của Công ty A
        $this->actingAs($admin)->patch("/users/{$user->id}", [
            'name' => 'QL B1',
            'email' => 'valid@example.com',
            'company_id' => $compB->id,
            'restaurant_id' => $branchB1->id,
            'role_id' => $branchManagerRole->id,
            'is_active' => true,
        ])->assertRedirect();

        $user->refresh();
        $user->forgetAllowedRestaurantCache();
        $this->assertSame($compB->id, $user->company_id);
        $this->assertSame([$branchB1->id], $user->allowedRestaurantIds());
    }

    public function test_self_registration_assigns_default_roles_and_syncs_branch_when_roles_are_seeded(): void
    {
        $this->seed(RoleSeeder::class);
        $existingCompany = Company::query()->create(['name' => 'Existing Co', 'is_active' => true]);
        $existingBranch = Restaurant::query()->create([
            'company_id' => $existingCompany->id,
            'name' => 'Existing Branch',
            'address' => '123 Main',
            'is_active' => true,
        ]);

        // Đăng ký nhân viên vào công ty có sẵn -> gán vai trò `receipt-staff` và gắn chi nhánh chọn vào `user_restaurants`
        $this->post('/register', [
            'name' => 'NV Mới',
            'email' => 'newstaff@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'company_mode' => 'existing',
            'company_id' => $existingCompany->id,
            'restaurant_id' => $existingBranch->id,
        ])->assertRedirect('/');

        $staffUser = User::query()->where('email', 'newstaff@example.com')->firstOrFail();
        $this->assertSame('receipt-staff', $staffUser->assignedRole?->slug);
        $this->assertSame([$existingBranch->id], $staffUser->allowedRestaurantIds());

        $this->post('/logout');

        // Đăng ký chủ công ty mới -> gán vai trò `company-manager` và chuyển về Dashboard `/`
        $this->post('/register', [
            'name' => 'Chủ mới',
            'email' => 'owner@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'company_mode' => 'new',
            'company_name' => 'New Restaurant Group',
            'restaurant_name' => 'Flagship Store',
            'restaurant_address' => '99 Center',
        ])->assertRedirect('/');

        $ownerUser = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $this->assertSame('company-manager', $ownerUser->assignedRole?->slug);
        $this->assertNull($ownerUser->allowedRestaurantIds());
    }

    public function test_delegated_admin_permissions_grant_admin_modules_with_company_isolation_and_anti_escalation(): void
    {
        $this->seed(RoleSeeder::class);
        $this->makeAdmin();

        $compA = Company::query()->create(['name' => 'Company A', 'is_active' => true]);
        $compB = Company::query()->create(['name' => 'Company B', 'is_active' => true]);
        $branchA = Restaurant::query()->create(['company_id' => $compA->id, 'name' => 'Branch A', 'address' => '1', 'is_active' => true]);
        $branchB = Restaurant::query()->create(['company_id' => $compB->id, 'name' => 'Branch B', 'address' => '2', 'is_active' => true]);

        $staffRole = Role::query()->where('slug', 'receipt-staff')->firstOrFail();
        $superOperatorRole = Role::query()->create([
            'name' => 'Toàn quyền vận hành',
            'slug' => 'super-operator',
            'data_scope' => DataScope::AllCompany,
            'permissions' => Permissions::allCodes(),
            'is_system' => false,
            'is_active' => true,
        ]);

        // Vai trò quản trị ủy quyền cho Công ty A: có users.manage, activity_logs.view, help_guides.manage, ai_keys.manage
        // nhưng KHÔNG có roles.manage và KHÔNG có activity_logs.prune
        $delegatedRole = Role::query()->create([
            'name' => 'Quản trị công ty A',
            'slug' => 'company-admin-a',
            'data_scope' => DataScope::AllCompany,
            'permissions' => array_merge(
                Permissions::operationalCodes(),
                ['users.manage', 'activity_logs.view', 'help_guides.manage', 'ai_keys.manage'],
            ),
            'is_system' => false,
            'is_active' => true,
        ]);

        $delegatedAdmin = User::query()->create([
            'name' => 'Admin A',
            'email' => 'admin-a@example.com',
            'role' => UserRole::User,
            'role_id' => $delegatedRole->id,
            'company_id' => $compA->id,
            'restaurant_id' => $branchA->id,
            'password' => 'password123',
            'is_active' => true,
        ]);

        $userA = User::query()->create([
            'name' => 'Staff A',
            'email' => 'staff-a@example.com',
            'role' => UserRole::User,
            'role_id' => $staffRole->id,
            'company_id' => $compA->id,
            'restaurant_id' => $branchA->id,
            'password' => 'password123',
            'is_active' => true,
        ]);

        $userB = User::query()->create([
            'name' => 'Staff B',
            'email' => 'staff-b@example.com',
            'role' => UserRole::User,
            'role_id' => $staffRole->id,
            'company_id' => $compB->id,
            'restaurant_id' => $branchB->id,
            'password' => 'password123',
            'is_active' => true,
        ]);

        ActivityLog::query()->create([
            'company_id' => $compA->id,
            'module' => 'invoice',
            'action' => 'created',
            'level' => 'info',
            'description' => 'Log công ty A',
        ]);
        ActivityLog::query()->create([
            'company_id' => $compB->id,
            'module' => 'invoice',
            'action' => 'created',
            'level' => 'info',
            'description' => 'Log công ty B',
        ]);
        ActivityLog::query()->create([
            'company_id' => null,
            'module' => 'system',
            'action' => 'pruned',
            'level' => 'warning',
            'description' => 'Log toàn hệ thống',
        ]);

        // 1. Được truy cập /users nhưng chỉ thấy nhân sự Công ty A (Admin A + Staff A = 2, không thấy Staff B hay tài khoản toàn hệ thống)
        $this->actingAs($delegatedAdmin)->get('/users')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Users/Index')
                ->has('users', 2)
                ->has('companies', 1)
            );

        // Tạo nhân viên mới thuộc Công ty A với vai trò thấp hơn -> OK
        $this->actingAs($delegatedAdmin)->post('/users', [
            'name' => 'Staff A2',
            'email' => 'staff-a2@example.com',
            'company_id' => $compA->id,
            'restaurant_id' => $branchA->id,
            'role_id' => $staffRole->id,
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'is_active' => true,
        ])->assertRedirect();
        $this->assertDatabaseHas('users', ['email' => 'staff-a2@example.com', 'company_id' => $compA->id]);

        // Chặn tạo/xóa nhân sự Công ty B (403) và chặn leo thang quyền khi gán vai trò có `roles.manage`
        $this->actingAs($delegatedAdmin)->post('/users', [
            'name' => 'Cross Co',
            'email' => 'cross@example.com',
            'company_id' => $compB->id,
            'role_id' => $staffRole->id,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertForbidden();
        $this->actingAs($delegatedAdmin)->delete("/users/{$userB->id}")->assertForbidden();

        $this->actingAs($delegatedAdmin)->post('/users', [
            'name' => 'Escalate',
            'email' => 'escalate@example.com',
            'company_id' => $compA->id,
            'role_id' => $superOperatorRole->id,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertSessionHasErrors('role_id');

        // 2. Nhật ký hoạt động: chỉ thấy đúng 2 log của Công ty A (log mẫu + log vừa tạo Staff A2), không thấy log Công ty B hay hệ thống; không được dọn log vì thiếu `activity_logs.prune`
        $this->actingAs($delegatedAdmin)->get('/activity-logs')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ActivityLogs/Index')
                ->where('logs.total', 2)
                ->where('logs.data.0.company_id', $compA->id)
                ->where('logs.data.1.company_id', $compA->id)
            );
        $this->actingAs($delegatedAdmin)->delete('/activity-logs/prune', ['days' => 90])->assertForbidden();

        // 3. Được truy cập & thao tác /help-guides và /ai-keys, bị chặn /roles
        $this->actingAs($delegatedAdmin)->get('/help-guides')->assertOk();
        $this->actingAs($delegatedAdmin)->get('/ai-keys')->assertOk();
        $this->actingAs($delegatedAdmin)->get('/roles')->assertForbidden();

        // 4. Quyền chỉ xem người dùng (`users.view` không có `users.manage`): xem được danh sách nhưng bị chặn thêm/xóa
        $viewerRole = Role::query()->create([
            'name' => 'Xem nhân sự',
            'slug' => 'users-viewer',
            'data_scope' => DataScope::AllCompany,
            'permissions' => ['users.view'],
            'is_system' => false,
            'is_active' => true,
        ]);
        $userA->update(['role_id' => $viewerRole->id]);
        $this->actingAs($userA)->get('/users')->assertOk();
        $this->actingAs($userA)->post('/users', [
            'name' => 'No Perm',
            'email' => 'noperm@example.com',
            'company_id' => $compA->id,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertForbidden();
    }

    public function test_delegated_role_manager_cannot_escalate_permissions_beyond_own_role(): void
    {
        $company = Company::query()->create(['name' => 'Alpha GmbH', 'is_active' => true]);

        $higherRole = Role::query()->create([
            'name' => 'Vận hành AI',
            'slug' => 'ai-operator',
            'data_scope' => DataScope::AllCompany,
            'permissions' => ['dashboard.view', 'ai_keys.manage'],
            'is_system' => false,
            'is_active' => true,
        ]);

        $roleManagerRole = Role::query()->create([
            'name' => 'Quản lý vai trò giới hạn',
            'slug' => 'limited-role-manager',
            'data_scope' => DataScope::AllCompany,
            'permissions' => ['roles.manage', 'dashboard.view', 'invoices.view'],
            'is_system' => false,
            'is_active' => true,
        ]);

        $roleManager = User::query()->create([
            'name' => 'Manager Roles',
            'email' => 'role-mgr@example.com',
            'role' => UserRole::User,
            'role_id' => $roleManagerRole->id,
            'company_id' => $company->id,
            'password' => 'password123',
            'is_active' => true,
        ]);

        // Xem và tạo vai trò trong phạm vi quyền mình sở hữu -> thành công
        $this->actingAs($roleManager)->get('/roles')->assertOk();
        $this->actingAs($roleManager)->post('/roles', [
            'name' => 'Xem hóa đơn',
            'slug' => '__auto__',
            'data_scope' => DataScope::AssignedBranches->value,
            'permissions' => ['invoices.view'],
        ])->assertRedirect();
        $this->assertDatabaseHas('roles', ['slug' => 'xem-hoa-don']);

        // Cố tạo vai trò chứa `ai_keys.manage` (quyền mình không có) -> bị chặn lỗi validation
        $this->actingAs($roleManager)->post('/roles', [
            'name' => 'Hack AI',
            'slug' => '__auto__',
            'data_scope' => DataScope::AllCompany->value,
            'permissions' => ['ai_keys.manage'],
        ])->assertSessionHasErrors('permissions');

        // Cố sửa, bật/tắt hoặc xóa vai trò có quyền cao hơn mình -> bị chặn 403
        $this->actingAs($roleManager)->patch("/roles/{$higherRole->id}/toggle")->assertForbidden();
        $this->actingAs($roleManager)->delete("/roles/{$higherRole->id}")->assertForbidden();
    }
}
