<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTOs\ParsedReceiptData;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Vision\Contracts\ReceiptVisionProviderInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

final class ActivityLogTest extends TestCase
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

    /**
     * @return array{0: User, 1: Company, 2: Restaurant}
     */
    private function makeStaffUser(): array
    {
        $company = Company::query()->create(['name' => 'Alpha GmbH', 'is_active' => true]);
        $restaurant = Restaurant::query()->create([
            'company_id' => $company->id,
            'name' => 'Berlin Mitte',
            'address' => 'Alexanderplatz 1',
            'is_active' => true,
        ]);
        $user = User::query()->create([
            'name' => 'Nhân viên A',
            'email' => 'staff@example.com',
            'role' => UserRole::User,
            'company_id' => $company->id,
            'password' => 'password123',
            'is_active' => true,
        ]);

        return [$user, $company, $restaurant];
    }

    public function test_only_global_admin_can_access_activity_logs_and_prune(): void
    {
        $admin = $this->makeAdmin();
        [$staff] = $this->makeStaffUser();

        // Khách chưa đăng nhập bị chuyển hướng về trang login
        $this->get('/activity-logs')->assertRedirect('/login');
        $this->delete('/activity-logs/prune', ['days' => 90])->assertRedirect('/login');

        // Nhân viên thường bị chặn 403
        $this->actingAs($staff)->get('/activity-logs')->assertForbidden();
        $this->actingAs($staff)->delete('/activity-logs/prune', ['days' => 90])->assertForbidden();

        // Quản trị toàn hệ thống truy cập bình thường
        $this->actingAs($admin)->get('/activity-logs')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ActivityLogs/Index')
                ->has('logs.data')
                ->has('stats', fn (Assert $s) => $s
                    ->has('filtered_total')
                    ->has('today_total')
                    ->has('scans_today')
                    ->has('alerts_7d')
                )
                ->has('users')
                ->has('companies')
                ->has('modules')
                ->has('actions')
            );
    }

    public function test_auth_events_are_recorded_cleanly(): void
    {
        [$staff, $company] = $this->makeStaffUser();

        // 1. Đăng nhập sai mật khẩu -> ghi cảnh báo login_failed
        $this->post('/login', [
            'email' => $staff->email,
            'password' => 'wrong-secret',
        ])->assertSessionHasErrors('email');

        $failedLog = ActivityLog::query()->latest('id')->firstOrFail();
        $this->assertSame('auth', $failedLog->module);
        $this->assertSame('login_failed', $failedLog->action);
        $this->assertSame('warning', $failedLog->level);
        $this->assertSame($staff->email, $failedLog->actor_email);
        $this->assertSame('invalid_credentials', $failedLog->properties['reason'] ?? null);
        $this->assertStringNotContainsString('wrong-secret', json_encode($failedLog->toArray()) ?: '');

        // 2. Tài khoản bị khóa -> ghi cảnh báo account_inactive
        $staff->forceFill(['is_active' => false])->save();
        $this->post('/login', [
            'email' => $staff->email,
            'password' => 'password123',
        ])->assertSessionHasErrors('email');

        $lockedLog = ActivityLog::query()->latest('id')->firstOrFail();
        $this->assertSame('auth', $lockedLog->module);
        $this->assertSame('login_failed', $lockedLog->action);
        $this->assertSame('account_inactive', $lockedLog->properties['reason'] ?? null);
        $this->assertSame($staff->id, $lockedLog->user_id);

        // 3. Đăng nhập thành công + Đăng xuất
        $staff->forceFill(['is_active' => true])->save();
        $this->post('/login', [
            'email' => $staff->email,
            'password' => 'password123',
        ])->assertRedirect(route('home'));

        $loginLog = ActivityLog::query()->latest('id')->firstOrFail();
        $this->assertSame('auth', $loginLog->module);
        $this->assertSame('login', $loginLog->action);
        $this->assertSame($staff->id, $loginLog->user_id);
        $this->assertSame($company->id, $loginLog->company_id);

        $this->post('/logout')->assertRedirect(route('login'));

        $logoutLog = ActivityLog::query()->latest('id')->firstOrFail();
        $this->assertSame('auth', $logoutLog->module);
        $this->assertSame('logout', $logoutLog->action);
        $this->assertSame($staff->id, $logoutLog->user_id);

        // 4. Đăng ký tài khoản mới
        $this->post('/register', [
            'name' => 'Người Dùng Mới',
            'email' => 'newbie@example.com',
            'password' => 'SuperSecret99!',
            'password_confirmation' => 'SuperSecret99!',
            'company_mode' => 'new',
            'company_name' => 'Beta Food GmbH',
            'company_code' => 'BETA',
        ])->assertRedirect(route('home'));

        $registerLog = ActivityLog::query()->latest('id')->firstOrFail();
        $this->assertSame('auth', $registerLog->module);
        $this->assertSame('register', $registerLog->action);
        $this->assertSame('newbie@example.com', $registerLog->actor_email);
        $this->assertNotNull($registerLog->company_id);
        $this->assertStringNotContainsString('SuperSecret99!', json_encode($registerLog->toArray()) ?: '');
    }

    public function test_model_crud_records_created_updated_diff_and_deleted_with_password_masking(): void
    {
        $admin = $this->makeAdmin();
        [$staff, $company] = $this->makeStaffUser();

        // Tạo công ty mới
        $this->actingAs($admin)->post('/companies', [
            'name' => 'Gamma Bistro GmbH',
            'code' => 'GAMMA',
            'is_active' => true,
        ])->assertRedirect();

        $createdCompany = Company::query()->where('code', 'GAMMA')->firstOrFail();
        $createLog = ActivityLog::query()
            ->where('module', 'company')
            ->where('action', 'created')
            ->where('subject_id', $createdCompany->id)
            ->firstOrFail();
        $this->assertSame($admin->id, $createLog->user_id);
        $this->assertSame($createdCompany->id, $createLog->company_id);

        // Cập nhật công ty -> ghi nhận diff cũ -> mới
        $this->actingAs($admin)->patch("/companies/{$createdCompany->id}", [
            'name' => 'Gamma Bistro Group',
            'code' => 'GAMMA',
            'is_active' => true,
        ])->assertRedirect();

        $updateLog = ActivityLog::query()
            ->where('module', 'company')
            ->where('action', 'updated')
            ->where('subject_id', $createdCompany->id)
            ->firstOrFail();
        $this->assertSame('Gamma Bistro GmbH', $updateLog->properties['changes']['name']['old'] ?? null);
        $this->assertSame('Gamma Bistro Group', $updateLog->properties['changes']['name']['new'] ?? null);

        // Đổi mật khẩu người dùng -> ghi nhận trường mat_khau đã che, không bao giờ lưu mật khẩu gốc
        $this->actingAs($admin)->patch("/users/{$staff->id}", [
            'name' => $staff->name,
            'email' => $staff->email,
            'company_id' => $company->id,
            'password' => 'BrandNewPass2026!',
            'password_confirmation' => 'BrandNewPass2026!',
            'is_active' => true,
        ])->assertRedirect();

        $pwLog = ActivityLog::query()
            ->where('module', 'user')
            ->where('action', 'updated')
            ->where('subject_id', $staff->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('Đã đổi mật khẩu', $pwLog->properties['changes']['mat_khau']['new'] ?? null);
        $this->assertStringNotContainsString('BrandNewPass2026!', json_encode($pwLog->toArray()) ?: '');

        // Xóa công ty -> ghi nhận deleted ở mức warning
        $this->actingAs($admin)->delete("/companies/{$createdCompany->id}")->assertRedirect();

        $deleteLog = ActivityLog::query()
            ->where('module', 'company')
            ->where('action', 'deleted')
            ->where('subject_id', $createdCompany->id)
            ->firstOrFail();
        $this->assertSame('warning', $deleteLog->level);
    }

    public function test_receipt_scan_success_failure_and_discard_are_logged(): void
    {
        Storage::fake('local');
        [$staff, $company, $restaurant] = $this->makeStaffUser();

        $this->app->instance(ReceiptVisionProviderInterface::class, new class implements ReceiptVisionProviderInterface
        {
            public function analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData
            {
                if (str_contains($imageBytes, 'FAIL_NOW')) {
                    throw new RuntimeException('Ảnh quá mờ không thể nhận diện.');
                }

                return ParsedReceiptData::fromPayload([
                    'raw_text' => 'SUMME 12.50 EUR',
                    'receipt_code' => 'BON-7788',
                    'supplier' => ['name' => 'Marktkauf 7302'],
                    'currency' => 'EUR',
                    'items' => [[
                        'raw_name' => 'Bananen',
                        'normalized_name' => 'Bananen',
                        'quantity' => '1',
                        'unit_price' => '12.50',
                        'line_total' => '12.50',
                    ]],
                    'tax_total' => '0.82',
                    'discount_amount' => '0.00',
                    'total_amount' => '12.50',
                ]);
            }

            public function name(): string
            {
                return 'fake';
            }

            public function model(): string
            {
                return 'fake-v1';
            }
        });

        $validPng = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);

        // 1. Quét thành công
        $okResponse = $this->actingAs($staff)->post('/receipts/scan', [
            'restaurant_id' => $restaurant->id,
            'type' => 'buy',
            'image' => UploadedFile::fake()->createWithContent('ok.png', $validPng.'GOOD_RECEIPT'),
        ]);
        $okResponse->assertRedirect();

        $scanOkLog = ActivityLog::query()
            ->where('module', 'receipt')
            ->where('action', 'scan_success')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame($staff->id, $scanOkLog->user_id);
        $this->assertSame($company->id, $scanOkLog->company_id);
        $this->assertSame('12.50', $scanOkLog->properties['total_amount'] ?? null);
        $this->assertSame(1, $scanOkLog->properties['items_count'] ?? null);

        // 2. Hủy bản quét đang chờ đối soát
        $scanId = (string) ($scanOkLog->properties['scan_id'] ?? '');
        $this->assertNotSame('', $scanId);
        $this->actingAs($staff)->delete('/receipts/pending', ['scan_id' => $scanId])
            ->assertRedirect(route('receipts.scan'));

        $discardLog = ActivityLog::query()
            ->where('module', 'receipt')
            ->where('action', 'discard_scan')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame($scanId, $discardLog->properties['scan_id'] ?? null);

        // 3. Quét thất bại -> ghi mức warning kèm thông báo lỗi
        $this->actingAs($staff)->post('/receipts/scan', [
            'restaurant_id' => $restaurant->id,
            'type' => 'buy',
            'image' => UploadedFile::fake()->createWithContent('bad.png', $validPng.'FAIL_NOW'),
        ])->assertSessionHasErrors('image');

        $scanFailLog = ActivityLog::query()
            ->where('module', 'receipt')
            ->where('action', 'scan_failed')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('warning', $scanFailLog->level);
        $this->assertStringContainsString('quá mờ', (string) ($scanFailLog->properties['error'] ?? ''));
    }

    public function test_activity_logs_filtering_pruning_and_sensitive_masking(): void
    {
        $admin = $this->makeAdmin();
        [$staff, $company] = $this->makeStaffUser();

        // Che kín đệ quy các trường nhạy cảm trong ActivityLogger
        $masked = ActivityLogger::log(
            module: 'system',
            action: 'updated',
            description: 'Kiểm tra che dữ liệu nhạy cảm',
            properties: [
                'api_key' => 'sk-live-secret',
                'nested' => ['password' => 'raw123', 'token' => 'tok999', 'safe' => 'giữ nguyên'],
            ],
            actor: $admin,
        );
        $this->assertNotNull($masked);
        $this->assertSame('***', $masked->properties['api_key']);
        $this->assertSame('***', $masked->properties['nested']['password']);
        $this->assertSame('***', $masked->properties['nested']['token']);
        $this->assertSame('giữ nguyên', $masked->properties['nested']['safe']);

        // Tạo 1 dòng log cũ 120 ngày và 1 dòng log cảnh báo hôm nay thuộc danh mục
        ActivityLog::query()->create([
            'user_id' => $staff->id,
            'company_id' => $company->id,
            'actor_name' => $staff->name,
            'actor_email' => $staff->email,
            'module' => 'supplier',
            'action' => 'deleted',
            'level' => 'warning',
            'description' => 'Xóa nhà cung cấp cũ',
            'created_at' => now()->subDays(120),
        ]);

        ActivityLog::query()->create([
            'user_id' => $staff->id,
            'company_id' => $company->id,
            'actor_name' => $staff->name,
            'actor_email' => $staff->email,
            'module' => 'product',
            'action' => 'created',
            'level' => 'info',
            'description' => 'Tạo mới sản phẩm: Táo hữu cơ',
            'created_at' => now(),
        ]);

        // Lọc theo nhóm ảo module=catalog & tìm theo từ khóa
        $this->actingAs($admin)->get('/activity-logs?module=catalog&q=Táo')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ActivityLogs/Index')
                ->has('logs.data', 1)
                ->where('logs.data.0.description', 'Tạo mới sản phẩm: Táo hữu cơ')
            );

        // Lọc theo nhóm cảnh báo & lỗi (level=alerts)
        $this->actingAs($admin)->get('/activity-logs?level=alerts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('logs.data', 1)
                ->where('logs.data.0.action', 'deleted')
            );

        // Dọn nhật ký cũ hơn 90 ngày -> xóa bản ghi 120 ngày, giữ lại bản ghi mới và tự ghi sự kiện pruned
        $this->actingAs($admin)->delete('/activity-logs/prune', ['days' => 90])->assertRedirect();

        $this->assertDatabaseMissing('activity_logs', ['description' => 'Xóa nhà cung cấp cũ']);
        $this->assertDatabaseHas('activity_logs', ['description' => 'Tạo mới sản phẩm: Táo hữu cơ']);
        $this->assertDatabaseHas('activity_logs', [
            'module' => 'system',
            'action' => 'pruned',
            'level' => 'warning',
        ]);
    }
}
