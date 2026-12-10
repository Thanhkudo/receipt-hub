<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tạo bảng `activity_logs` lưu nhật ký toàn bộ thao tác người dùng và sự kiện hệ thống.
     */
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table): void {
            $table->comment('Nhật ký hoạt động người dùng và sự kiện hệ thống (đăng nhập, quét hóa đơn, thay đổi dữ liệu)');
            $table->id()->comment('Khóa chính tự tăng của bản ghi nhật ký');
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete()
                ->comment('ID người dùng thực hiện hành động (null nếu khách chưa đăng nhập hoặc tác vụ hệ thống)');
            $table->foreignId('company_id')
                ->nullable()
                ->constrained('companies')
                ->nullOnDelete()
                ->comment('ID công ty liên quan đến thao tác để lọc theo phạm vi tổ chức');
            $table->string('actor_name', 255)
                ->nullable()
                ->comment('Tên người thực hiện được lưu cố định tại thời điểm phát sinh');
            $table->string('actor_email', 255)
                ->nullable()
                ->comment('Email người thực hiện tại thời điểm phát sinh (hoặc email thử đăng nhập)');
            $table->string('module', 60)
                ->index()
                ->comment('Phân hệ phát sinh hành động (auth, receipt, invoice, company, restaurant, supplier, category, product, user, help_guide, system)');
            $table->string('action', 60)
                ->index()
                ->comment('Mã hành động cụ thể (login, login_failed, logout, register, scan_success, scan_failed, created, updated, deleted...)');
            $table->string('level', 20)
                ->default('info')
                ->index()
                ->comment('Mức độ sự kiện (info: thông thường, warning: cảnh báo/thất bại, error: lỗi hệ thống)');
            $table->string('subject_type', 120)
                ->nullable()
                ->comment('Tên lớp model đối tượng bị tác động');
            $table->unsignedBigInteger('subject_id')
                ->nullable()
                ->comment('ID bản ghi đối tượng bị tác động');
            $table->string('subject_label', 255)
                ->nullable()
                ->comment('Tên hoặc mã hiển thị ngắn gọn của đối tượng bị tác động');
            $table->string('description', 500)
                ->comment('Mô tả tiếng Việt ngắn gọn về hành động đã diễn ra');
            $table->json('properties')
                ->nullable()
                ->comment('Dữ liệu chi tiết dạng JSON (so sánh giá trị cũ/mới, thông tin quét AI, thông báo lỗi...)');
            $table->string('ip_address', 45)
                ->nullable()
                ->comment('Địa chỉ IP của thiết bị thực hiện thao tác');
            $table->string('user_agent', 500)
                ->nullable()
                ->comment('Chuỗi User-Agent trình duyệt / thiết bị');
            $table->string('url', 500)
                ->nullable()
                ->comment('Đường dẫn URL tiếp nhận yêu cầu');
            $table->string('method', 10)
                ->nullable()
                ->comment('Phương thức HTTP (GET, POST, PATCH, DELETE)');
            $table->timestamp('created_at')
                ->useCurrent()
                ->index()
                ->comment('Thời điểm phát sinh hoạt động');

            $table->index(['module', 'created_at'], 'activity_logs_module_created_idx');
            $table->index(['user_id', 'created_at'], 'activity_logs_user_created_idx');
            $table->index(['company_id', 'created_at'], 'activity_logs_company_created_idx');
            $table->index(['subject_type', 'subject_id'], 'activity_logs_subject_idx');
        });
    }

    /**
     * Xóa bảng `activity_logs` khi rollback migration.
     */
    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
