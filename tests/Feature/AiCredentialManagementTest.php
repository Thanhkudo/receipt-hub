<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\AiCredential;
use App\Models\Company;
use App\Models\User;
use App\Services\Vision\VisionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

final class AiCredentialManagementTest extends TestCase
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

    private function makeStaff(): User
    {
        $company = Company::query()->create(['name' => 'Alpha GmbH', 'is_active' => true]);

        return User::query()->create([
            'name' => 'Nhân viên A',
            'email' => 'staff@example.com',
            'role' => UserRole::User,
            'company_id' => $company->id,
            'password' => 'password123',
            'is_active' => true,
        ]);
    }

    public function test_only_global_admin_can_access_and_manage_ai_keys(): void
    {
        $admin = $this->makeAdmin();
        $staff = $this->makeStaff();

        $cred = AiCredential::query()->create([
            'provider' => 'gemini',
            'name' => 'Gemini Chính',
            'model' => 'gemini-2.5-flash',
            'credentials' => ['api_key' => 'secret-gemini-123456'],
            'key_hint' => 'secre…3456',
            'is_default' => true,
            'is_active' => true,
            'priority' => 1,
        ]);

        // Khách chưa đăng nhập bị chuyển hướng về login
        $this->get('/ai-keys')->assertRedirect('/login');
        $this->post('/ai-keys', [])->assertRedirect('/login');

        // Nhân viên thường bị chặn 403 trên mọi hành động quản lý API AI
        $this->actingAs($staff)->get('/ai-keys')->assertForbidden();
        $this->actingAs($staff)->post('/ai-keys', [
            'provider' => 'openai',
            'name' => 'Trái phép',
            'api_key' => 'sk-1234567890',
        ])->assertForbidden();
        $this->actingAs($staff)->patch("/ai-keys/{$cred->id}", [
            'provider' => 'gemini',
            'name' => 'Sửa trái phép',
        ])->assertForbidden();
        $this->actingAs($staff)->patch("/ai-keys/{$cred->id}/activate")->assertForbidden();
        $this->actingAs($staff)->patch("/ai-keys/{$cred->id}/toggle")->assertForbidden();
        $this->actingAs($staff)->postJson("/ai-keys/{$cred->id}/test")->assertForbidden();
        $this->actingAs($staff)->patch('/ai-keys/settings', ['fallback_enabled' => true])->assertForbidden();
        $this->actingAs($staff)->delete("/ai-keys/{$cred->id}")->assertForbidden();

        // Tài khoản quản trị toàn hệ thống truy cập thành công
        $this->actingAs($admin)->get('/ai-keys')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('AiKeys/Index')
                ->has('credentials', 1)
                ->where('fallbackEnabled', false)
                ->has('providers', 5)
            );
    }

    public function test_secrets_are_encrypted_never_exposed_to_ui_or_logs_and_preserved_on_blank_edit(): void
    {
        $admin = $this->makeAdmin();
        $plainSecret = 'AQ.SuperSecretGeminiKey9999';

        $this->actingAs($admin)->post('/ai-keys', [
            'provider' => 'gemini',
            'name' => 'Gemini Chính',
            'model' => 'gemini-2.5-flash',
            'api_key' => $plainSecret,
            'priority' => 1,
            'is_active' => true,
        ])->assertRedirect();

        $cred = AiCredential::query()->firstOrFail();
        $this->assertTrue($cred->is_default);
        $this->assertSame('AQ.Su…9999', $cred->key_hint);
        $this->assertSame($plainSecret, $cred->credentials['api_key'] ?? null);

        // Cột raw trong DB phải được mã hóa, tuyệt đối không chứa chuỗi key nguyên văn
        $rawEncrypted = (string) DB::table('ai_credentials')->where('id', $cred->id)->value('credentials');
        $this->assertStringNotContainsString($plainSecret, $rawEncrypted);

        // Phản hồi Inertia & activity_logs tuyệt đối không chứa key nguyên văn
        $pageResponse = $this->actingAs($admin)->get('/ai-keys')->assertOk();
        $this->assertStringNotContainsString($plainSecret, $pageResponse->getContent() ?: '');

        $allLogsJson = json_encode(ActivityLog::query()->get()->toArray()) ?: '';
        $this->assertStringNotContainsString($plainSecret, $allLogsJson);

        // Cập nhật tên & model nhưng để trống ô api_key -> giữ nguyên khóa cũ
        $this->actingAs($admin)->patch("/ai-keys/{$cred->id}", [
            'provider' => 'gemini',
            'name' => 'Gemini Chính (Đổi tên)',
            'model' => 'gemini-2.5-pro',
            'api_key' => '',
            'priority' => 1,
            'is_active' => true,
            'is_default' => true,
        ])->assertRedirect();

        $fresh = $cred->fresh();
        $this->assertSame('Gemini Chính (Đổi tên)', $fresh->name);
        $this->assertSame('gemini-2.5-pro', $fresh->model);
        $this->assertSame($plainSecret, $fresh->credentials['api_key'] ?? null);
    }

    public function test_single_selected_mode_uses_only_selected_api_and_supports_one_click_switch(): void
    {
        $admin = $this->makeAdmin();

        $gemini = AiCredential::query()->create([
            'provider' => 'gemini',
            'name' => 'Gemini #1',
            'model' => 'gemini-2.5-flash',
            'credentials' => ['api_key' => 'gem-live-key-1111'],
            'key_hint' => 'gem-l…1111',
            'is_default' => true,
            'is_active' => true,
            'priority' => 1,
        ]);

        $openai = AiCredential::query()->create([
            'provider' => 'openai',
            'name' => 'OpenAI #2',
            'model' => 'gpt-4o-mini',
            'credentials' => ['api_key' => 'oai-live-key-2222'],
            'key_hint' => 'oai-l…2222',
            'is_default' => false,
            'is_active' => true,
            'priority' => 10,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Overloaded']], 503),
            'api.openai.com/*' => Http::response([
                'status' => 'completed',
                'output' => [['content' => [['type' => 'output_text', 'text' => json_encode($this->samplePayload())]]]],
            ]),
        ]);

        // 1. Mặc định fallback = TẮT: Gemini lỗi 503 -> báo lỗi thẳng, TUYỆT ĐỐI KHÔNG tự nhảy sang OpenAI
        try {
            app(VisionManager::class)->driver()->analyze('bytes', 'image/png', 'prompt');
            $this->fail('Kỳ vọng ném RuntimeException khi Gemini 503 và chế độ dự phòng đang tắt.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('quá tải', $e->getMessage());
        }

        Http::assertNotSent(fn ($req): bool => str_contains($req->url(), 'api.openai.com'));
        $this->assertSame(1, $gemini->fresh()->failure_count);
        $this->assertSame(0, $openai->fresh()->usage_count);

        // 2. Quản trị bấm "Chọn dùng" sang OpenAI -> lập tức chuyển sang gọi OpenAI
        $this->actingAs($admin)->patch("/ai-keys/{$openai->id}/activate")->assertRedirect();
        $this->assertFalse($gemini->fresh()->is_default);
        $this->assertTrue($openai->fresh()->is_default);

        $driver = app(VisionManager::class)->driver();
        $parsed = $driver->analyze('bytes', 'image/png', 'prompt');

        $this->assertSame('Bill OK', $parsed->rawText);
        $this->assertSame('openai', $driver->name());
        $this->assertSame('gpt-4o-mini', $driver->model());
        $this->assertSame(1, $openai->fresh()->usage_count);
        Http::assertSent(fn ($req): bool => $req->url() === 'https://api.openai.com/v1/responses'
            && $req->hasHeader('Authorization', 'Bearer oai-live-key-2222'));
    }

    public function test_fallback_mode_automatically_switches_to_backup_key_when_enabled(): void
    {
        $admin = $this->makeAdmin();

        $gemini = AiCredential::query()->create([
            'provider' => 'gemini',
            'name' => 'Gemini Chính',
            'model' => 'gemini-2.5-flash',
            'credentials' => ['api_key' => 'gem-quota-key-1111'],
            'key_hint' => 'gem-q…1111',
            'is_default' => true,
            'is_active' => true,
            'priority' => 1,
        ]);

        $openai = AiCredential::query()->create([
            'provider' => 'openai',
            'name' => 'OpenAI Dự phòng',
            'model' => 'gpt-4o-mini',
            'credentials' => ['api_key' => 'oai-backup-key-2222'],
            'key_hint' => 'oai-b…2222',
            'is_default' => false,
            'is_active' => true,
            'priority' => 10,
        ]);

        // Bật công tắc dự phòng tự động
        $this->actingAs($admin)->patch('/ai-keys/settings', ['fallback_enabled' => true])->assertRedirect();

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Quota exceeded']], 429),
            'api.openai.com/*' => Http::response([
                'status' => 'completed',
                'output' => [['content' => [['type' => 'output_text', 'text' => json_encode($this->samplePayload())]]]],
            ]),
        ]);

        $driver = app(VisionManager::class)->driver();
        $parsed = $driver->analyze('bytes', 'image/png', 'prompt');

        $this->assertSame('Bill OK', $parsed->rawText);
        $this->assertSame('openai', $driver->name());
        $this->assertSame(1, $gemini->fresh()->failure_count);
        $this->assertNotNull($gemini->fresh()->cooldown_until);
        $this->assertSame(1, $openai->fresh()->usage_count);
        $this->assertDatabaseHas('activity_logs', [
            'module' => 'ai_key',
            'action' => 'failover',
            'level' => 'warning',
        ]);
    }

    public function test_connection_tests_for_gemini_mindee_v2_and_tabscanner_and_db_only_requirement(): void
    {
        $admin = $this->makeAdmin();

        // Khi chưa có cấu hình API nào trong DB -> isConfigured() = false (không phụ thuộc .env)
        $this->assertFalse(app(VisionManager::class)->isConfigured());

        $gemini = AiCredential::query()->create([
            'provider' => 'gemini',
            'name' => 'Gemini Chính',
            'model' => 'gemini-2.5-flash',
            'credentials' => ['api_key' => 'gem-test-key-9999'],
            'key_hint' => 'gem-t…9999',
            'is_default' => true,
            'is_active' => true,
            'priority' => 1,
        ]);

        $mindee = AiCredential::query()->create([
            'provider' => 'mindee',
            'name' => 'Mindee V2',
            'model' => '5a4cd9e3-1875-466f-afc8-99a7327e2d32',
            'credentials' => ['api_key' => 'md_valid_key_1234'],
            'key_hint' => 'md_va…1234',
            'is_default' => false,
            'is_active' => true,
            'priority' => 10,
        ]);

        $mindeeBad = AiCredential::query()->create([
            'provider' => 'mindee',
            'name' => 'Mindee Sai Key',
            'model' => '5a4cd9e3-1875-466f-afc8-99a7327e2d32',
            'credentials' => ['api_key' => 'md_invalid_key_0000'],
            'key_hint' => 'md_in…0000',
            'is_default' => false,
            'is_active' => true,
            'priority' => 20,
        ]);

        $tabscanner = AiCredential::query()->create([
            'provider' => 'tabscanner',
            'name' => 'Tabscanner OK',
            'model' => 'tabscanner-v2',
            'credentials' => ['api_key' => 'tab-valid-key-1234', 'region' => 'de'],
            'key_hint' => 'tab-v…1234',
            'is_default' => false,
            'is_active' => true,
            'priority' => 30,
        ]);

        $tabscannerBad = AiCredential::query()->create([
            'provider' => 'tabscanner',
            'name' => 'Tabscanner Sai Key',
            'model' => 'tabscanner-v2',
            'credentials' => ['api_key' => 'tab-bad-key-0000', 'region' => 'de'],
            'key_hint' => 'tab-b…0000',
            'is_default' => false,
            'is_active' => true,
            'priority' => 40,
        ]);

        $this->assertTrue(app(VisionManager::class)->isConfigured());

        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash*' => Http::response([
                'name' => 'models/gemini-2.5-flash',
                'displayName' => 'Gemini 2.5 Flash',
            ], 200),
            'api-v2.mindee.net/v2/products/extraction/enqueue*' => function ($request) {
                if ($request->hasHeader('Authorization', 'md_valid_key_1234')) {
                    return Http::response(['status' => 422, 'code' => '422-002', 'detail' => 'Invalid file'], 422);
                }

                return Http::response(['status' => 401, 'code' => '401-001', 'detail' => 'The provided API key is invalid.'], 401);
            },
            'api.tabscanner.com/api/credit*' => function ($request) {
                if ($request->hasHeader('apikey', 'tab-valid-key-1234')) {
                    return Http::response('197', 200);
                }

                return Http::response(['success' => false, 'code' => 400, 'message' => 'ERROR_CLIENT: API key not found'], 200);
            },
        ]);

        // 1. Gemini OK
        $this->actingAs($admin)->postJson("/ai-keys/{$gemini->id}/test")
            ->assertOk()
            ->assertJson(['ok' => true]);

        // 2. Mindee V2: key đúng trả 422 (Invalid file, 0 credit) -> ok = true; key sai trả 401 -> ok = false
        $this->actingAs($admin)->postJson("/ai-keys/{$mindee->id}/test")
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->actingAs($admin)->postJson("/ai-keys/{$mindeeBad->id}/test")
            ->assertOk()
            ->assertJson(['ok' => false]);

        // 3. Tabscanner: GET /api/credit trả "197" -> ok = true & credits = 197; key sai trả success=false -> ok = false
        $this->actingAs($admin)->postJson("/ai-keys/{$tabscanner->id}/test")
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'meta' => ['credits' => 197],
            ]);

        $this->actingAs($admin)->postJson("/ai-keys/{$tabscannerBad->id}/test")
            ->assertOk()
            ->assertJson(['ok' => false]);

        $this->assertDatabaseHas('activity_logs', [
            'module' => 'ai_key',
            'action' => 'test_connection',
            'level' => 'info',
        ]);
    }

    /** @return array<string, mixed> */
    private function samplePayload(): array
    {
        return [
            'raw_text' => 'Bill OK',
            'receipt_code' => 'R-100',
            'supplier' => ['name' => 'Marktkauf', 'address' => null, 'tax_id' => null],
            'issued_at' => null,
            'currency' => 'EUR',
            'is_taxable' => false,
            'items' => [],
            'subtotal_net' => '10.00',
            'tax_total' => '0.00',
            'discount_amount' => '0.00',
            'total_amount' => '10.00',
            'tax_breakdown' => [],
            'payment_details' => ['method' => null, 'cash_given' => null, 'change_amount' => null, 'discount_ticket_amount' => null],
            'tse_info' => ['barcode' => null, 'tse_transaction_number' => null, 'pos_terminal' => null, 'cashier_code' => null, 'bon_number' => null],
        ];
    }
}
