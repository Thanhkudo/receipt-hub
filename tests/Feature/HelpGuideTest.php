<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\HelpGuide;
use App\Models\Invoice;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\HelpGuideSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class HelpGuideTest extends TestCase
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

    public function test_admin_can_crud_and_toggle_help_guides_with_url_normalization(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->get('/help-guides')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HelpGuides/Index')
                ->has('guides', 0)
                ->has('suggestedUrls')
            );

        // Tạo mới với URL đầy đủ kèm dấu / cuối và query string -> tự chuẩn hóa về /receipts/scan
        $this->actingAs($admin)->post('/help-guides', [
            'url_pattern' => 'https://receipt-hub.test/receipts/scan/?tab=1',
            'title' => 'Hướng dẫn quét bill',
            'summary' => 'Tóm tắt cách quét bill nhanh',
            'content' => "## Bước 1\n1. Chọn chi nhánh\n2. Chụp ảnh",
            'is_active' => true,
            'sort_order' => 5,
        ])->assertRedirect();

        $guide = HelpGuide::query()->firstOrFail();
        $this->assertSame('/receipts/scan', $guide->url_pattern);
        $this->assertSame($admin->id, $guide->created_by);
        $this->assertSame($admin->id, $guide->updated_by);

        // Chặn tạo trùng URL sau khi chuẩn hóa
        $this->actingAs($admin)->post('/help-guides', [
            'url_pattern' => 'receipts/scan',
            'title' => 'Trùng URL',
            'content' => 'Nội dung trùng',
        ])->assertSessionHasErrors('url_pattern');

        // Cập nhật hướng dẫn
        $this->actingAs($admin)->patch("/help-guides/{$guide->id}", [
            'url_pattern' => '/receipts/scan',
            'title' => 'Hướng dẫn quét bill (bản mới)',
            'summary' => 'Đã cập nhật',
            'content' => "## Nội dung mới\n- Gạch đầu dòng",
            'is_active' => true,
            'sort_order' => 1,
        ])->assertRedirect();

        $guide->refresh();
        $this->assertSame('Hướng dẫn quét bill (bản mới)', $guide->title);
        $this->assertSame(1, $guide->sort_order);

        // Bật/tắt nhanh trạng thái hiển thị
        $this->actingAs($admin)->patch("/help-guides/{$guide->id}/toggle")->assertRedirect();
        $this->assertFalse($guide->fresh()->is_active);

        // Xóa hướng dẫn
        $this->actingAs($admin)->delete("/help-guides/{$guide->id}")->assertRedirect();
        $this->assertDatabaseMissing('help_guides', ['id' => $guide->id]);
    }

    public function test_regular_user_cannot_manage_help_guides_but_receives_matching_guide_per_url(): void
    {
        $admin = $this->makeAdmin();
        [$staff, , $restaurant] = $this->makeStaffUser();

        $invoice = Invoice::query()->create([
            'restaurant_id' => $restaurant->id,
            'type' => 'buy',
            'status' => 'confirmed',
            'receipt_code' => 'INV-001',
            'supplier_name' => 'Marktkauf',
            'issued_at' => now(),
            'currency' => 'EUR',
            'is_taxable' => true,
            'subtotal_net' => '10.00',
            'tax_total' => '1.90',
            'discount_amount' => '0.00',
            'total_amount' => '11.90',
            'payable_amount' => '11.90',
            'image_path' => 'receipts/test.jpg',
            'image_hash' => hash('sha256', 'test-invoice'),
        ]);

        $scanGuide = HelpGuide::query()->create([
            'url_pattern' => '/receipts/scan',
            'title' => 'HD Quét hóa đơn',
            'summary' => 'Hướng dẫn quét',
            'content' => 'Nội dung quét bill',
            'is_active' => true,
            'created_by' => $admin->id,
        ]);

        HelpGuide::query()->create([
            'url_pattern' => '/invoices',
            'title' => 'HD Danh sách hóa đơn',
            'content' => 'Nội dung danh sách',
            'is_active' => true,
        ]);

        HelpGuide::query()->create([
            'url_pattern' => '/invoices/*',
            'title' => 'HD Chi tiết hóa đơn',
            'content' => 'Nội dung chi tiết',
            'is_active' => true,
        ]);

        HelpGuide::query()->create([
            'url_pattern' => '/reports',
            'title' => 'HD Báo cáo đang tắt',
            'content' => 'Nội dung đang tắt',
            'is_active' => false,
        ]);

        // Nhân viên thường bị chặn 403 trên mọi route quản trị cấu hình hướng dẫn
        $this->actingAs($staff)->get('/help-guides')->assertForbidden();
        $this->actingAs($staff)->post('/help-guides', [
            'url_pattern' => '/suppliers',
            'title' => 'Không được phép',
            'content' => 'Nội dung',
        ])->assertForbidden();
        $this->actingAs($staff)->patch("/help-guides/{$scanGuide->id}", [
            'url_pattern' => '/receipts/scan',
            'title' => 'Sửa trái phép',
            'content' => 'Nội dung',
        ])->assertForbidden();
        $this->actingAs($staff)->patch("/help-guides/{$scanGuide->id}/toggle")->assertForbidden();
        $this->actingAs($staff)->delete("/help-guides/{$scanGuide->id}")->assertForbidden();

        // Nhân viên thường xem được đúng hướng dẫn tương ứng với từng URL hiện tại kèm tên màn hình tiếng Việt
        $this->actingAs($staff)->get('/receipts/scan')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('currentHelpGuide.url_pattern', '/receipts/scan')
                ->where('currentHelpGuide.page_label', 'Quét hóa đơn mới')
                ->where('currentHelpGuide.title', 'HD Quét hóa đơn')
            );

        // Khớp chính xác /invoices ưu tiên hơn wildcard /invoices/*
        $this->actingAs($staff)->get('/invoices')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('currentHelpGuide.url_pattern', '/invoices')
                ->where('currentHelpGuide.page_label', 'Danh sách hóa đơn')
                ->where('currentHelpGuide.title', 'HD Danh sách hóa đơn')
            );

        // Trang chi tiết /invoices/{id} tự khớp wildcard /invoices/*
        $this->actingAs($staff)->get("/invoices/{$invoice->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('currentHelpGuide.url_pattern', '/invoices/*')
                ->where('currentHelpGuide.page_label', 'Chi tiết hóa đơn')
                ->where('currentHelpGuide.title', 'HD Chi tiết hóa đơn')
            );

        // Hướng dẫn đang tạm ẩn (is_active = false) không trả ra giao diện
        $this->actingAs($staff)->get('/reports')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('currentHelpGuide', null)
            );

        // Khi admin tạm ẩn hướng dẫn /receipts/scan, cache tự làm mới ngay lập tức
        $this->actingAs($admin)->patch("/help-guides/{$scanGuide->id}/toggle")->assertRedirect();

        $this->actingAs($staff)->get('/receipts/scan')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('currentHelpGuide', null)
            );
    }

    public function test_guest_is_redirected_from_help_guides_management(): void
    {
        $this->get('/help-guides')->assertRedirect('/login');
    }

    public function test_admin_can_upload_guide_image_and_staff_can_view_but_cannot_upload(): void
    {
        Storage::fake('local');

        $admin = $this->makeAdmin();
        [$staff] = $this->makeStaffUser();

        $png1x1 = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $file = UploadedFile::fake()->createWithContent('huong-dan-quet.png', (string) $png1x1);

        // Nhân viên thường không được tải ảnh hướng dẫn lên
        $this->actingAs($staff)->postJson('/help-guides/upload-image', ['image' => $file])->assertForbidden();

        // Quản trị tải ảnh thành công và nhận về URL + markdown
        $res = $this->actingAs($admin)->postJson('/help-guides/upload-image', ['image' => $file])
            ->assertOk()
            ->assertJsonStructure(['url', 'alt', 'markdown']);

        $url = (string) $res->json('url');
        $this->assertStringStartsWith('/help-guides/images/', $url);
        $this->assertStringContainsString($url, (string) $res->json('markdown'));

        // Cả nhân viên thường lẫn quản trị đều xem được ảnh minh họa đã tải lên
        $this->actingAs($staff)->get($url)->assertOk();
        $this->actingAs($admin)->get($url)->assertOk();

        // Khách chưa đăng nhập bị chuyển hướng sang trang đăng nhập
        $this->app['auth']->logout();
        $this->get($url)->assertRedirect('/login');
    }

    public function test_help_guide_seeder_populates_all_18_pages_with_valid_illustrations(): void
    {
        $this->seed(HelpGuideSeeder::class);

        $expectedUrls = [
            '/login',
            '/register',
            '/',
            '/reports',
            '/receipts/scan',
            '/receipts/review',
            '/invoices',
            '/invoices/*',
            '/companies',
            '/restaurants',
            '/suppliers',
            '/categories',
            '/products',
            '/roles',
            '/users',
            '/help-guides',
            '/activity-logs',
            '/ai-keys',
        ];

        $this->assertSame(count($expectedUrls), HelpGuide::query()->count());

        foreach ($expectedUrls as $url) {
            $guide = HelpGuide::query()->where('url_pattern', $url)->first();
            $this->assertNotNull($guide, "Thiếu hướng dẫn mẫu cho URL {$url}");
            $this->assertTrue($guide->is_active);
            $this->assertStringContainsString('## 1. Mô tả chung', $guide->content);
            $this->assertStringContainsString('## 2. Hướng dẫn thao tác từng bước', $guide->content);
            $this->assertStringContainsString('## 3. Lưu ý để thao tác đúng luồng', $guide->content);
            $this->assertMatchesRegularExpression('/!\[[^\]]+\]\(\/images\/guides\/[a-z0-9-]+\.svg\)/', $guide->content);

            preg_match('/!\[[^\]]+\]\((\/images\/guides\/[a-z0-9-]+\.svg)\)/', $guide->content, $m);
            $this->assertFileExists(public_path(ltrim($m[1], '/')));
        }

        // Khách chưa đăng nhập xem được đúng hướng dẫn của trang /login và /register
        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Login')
                ->where('currentHelpGuide.url_pattern', '/login')
                ->where('currentHelpGuide.page_label', 'Đăng nhập hệ thống')
            );

        $this->get('/register')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Register')
                ->where('currentHelpGuide.url_pattern', '/register')
                ->where('currentHelpGuide.page_label', 'Đăng ký tài khoản')
            );
    }

    public function test_admin_can_auto_seed_missing_guides_without_overwriting_existing_ones(): void
    {
        $admin = $this->makeAdmin();
        [$staff] = $this->makeStaffUser();

        HelpGuide::query()->create([
            'url_pattern' => '/',
            'title' => 'Hướng dẫn tùy chỉnh riêng cho Dashboard',
            'summary' => 'Bản tùy chỉnh của quản trị viên',
            'content' => '## Nội dung riêng',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        // Nhân viên thường không được gọi chức năng tự bổ sung
        $this->actingAs($staff)->post('/help-guides/seed-missing')->assertForbidden();

        // Quản trị viên thấy còn thiếu 17 trang mặc định
        $this->actingAs($admin)->get('/help-guides')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('missingDefaultCount', 17)
            );

        // Bấm bổ sung -> tự điền đúng 17 trang còn thiếu và giữ nguyên bài tùy chỉnh ở '/'
        $this->actingAs($admin)->post('/help-guides/seed-missing')->assertRedirect();

        $this->assertSame(18, HelpGuide::query()->count());
        $this->assertSame(
            'Hướng dẫn tùy chỉnh riêng cho Dashboard',
            HelpGuide::query()->where('url_pattern', '/')->value('title'),
        );

        // Sau khi bổ sung đầy đủ thì missingDefaultCount = 0
        $this->actingAs($admin)->get('/help-guides')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('missingDefaultCount', 0)
            );
    }
}
