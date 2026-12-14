<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tạo hệ thống phân quyền tinh gọn Phương án A:
 * - Bảng `roles` lưu vai trò, danh sách mã quyền (JSON) và phạm vi dữ liệu 3 tầng (`data_scope`).
 * - Cột `users.role_id` gắn mỗi nhân viên vào 1 vai trò nghiệp vụ.
 * - Bảng `user_restaurants` phân công nhiều chi nhánh cụ thể cho tài khoản có phạm vi chi nhánh/cá nhân.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->comment('Vai trò phân quyền nghiệp vụ gồm tập mã quyền và phạm vi dữ liệu 3 tầng.');
            $table->id()->comment('Khóa chính vai trò');
            $table->string('name', 120)->comment('Tên hiển thị của vai trò (VD: Quản lý công ty, Kế toán)');
            $table->string('slug', 120)->unique()->comment('Mã định danh duy nhất không dấu của vai trò');
            $table->string('description', 500)->nullable()->comment('Mô tả ngắn gọn trách nhiệm và phạm vi vai trò');
            $table->json('permissions')->comment('Mảng JSON các mã quyền được cấp (theo App\\Support\\Permissions)');
            $table->string('data_scope', 32)->default('all_company')->comment('Phạm vi dữ liệu: all_company, assigned_branches hoặc own_only');
            $table->boolean('is_system')->default(false)->comment('Đánh dấu vai trò mẫu mặc định của hệ thống (không cho xóa)');
            $table->boolean('is_active')->default(true)->comment('Trạng thái kích hoạt vai trò (false = tạm thu hồi quyền)');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete()->comment('ID người tạo bản ghi');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete()->comment('ID người cập nhật gần nhất');
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('role_id')
                ->nullable()
                ->after('role')
                ->constrained('roles')
                ->nullOnDelete()
                ->comment('ID vai trò phân quyền nghiệp vụ gắn cho nhân viên (bảng roles)');
        });

        Schema::create('user_restaurants', function (Blueprint $table): void {
            $table->comment('Bảng phân công danh sách chi nhánh được phép truy cập cho từng tài khoản nhân viên.');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete()->comment('ID tài khoản nhân viên');
            $table->foreignId('restaurant_id')->constrained('restaurants')->cascadeOnDelete()->comment('ID chi nhánh được phép truy cập');
            $table->primary(['user_id', 'restaurant_id']);
            $table->index('restaurant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_restaurants');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('role_id');
        });

        Schema::dropIfExists('roles');
    }
};
