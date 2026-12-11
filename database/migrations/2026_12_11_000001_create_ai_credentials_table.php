<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tạo bảng `ai_credentials` lưu mã hóa các khóa API/mô hình AI trích xuất hóa đơn
     * và bảng `system_settings` lưu các thiết lập vận hành chung (VD: bật/tắt chế độ dự phòng AI).
     */
    public function up(): void
    {
        Schema::create('ai_credentials', function (Blueprint $table): void {
            $table->comment('Cấu hình API Key và mô hình AI trích xuất hóa đơn (dữ liệu xác thực được mã hóa AES-256)');
            $table->id()->comment('Khóa chính tự tăng');
            $table->string('provider', 40)
                ->index()
                ->comment('Hãng AI / OCR (gemini, openai, veryfi, mindee, tabscanner)');
            $table->string('name', 120)
                ->comment('Tên gợi nhớ do quản trị viên đặt cho cấu hình key');
            $table->string('model', 120)
                ->nullable()
                ->comment('Tên mô hình AI hoặc Model ID (VD: gemini-2.5-flash, gpt-4o-mini)');
            $table->text('credentials')
                ->comment('Chuỗi JSON đã mã hóa chứa api_key và các thông số xác thực riêng của từng hãng');
            $table->string('key_hint', 40)
                ->nullable()
                ->comment('Chuỗi API Key đã che phần giữa để hiển thị an toàn trên giao diện (VD: AQ.Ab…3KAw)');
            $table->boolean('is_default')
                ->default(false)
                ->index()
                ->comment('Đánh dấu 1 cấu hình duy nhất đang được chọn sử dụng chính tại thời điểm hiện tại');
            $table->boolean('is_active')
                ->default(true)
                ->index()
                ->comment('Trạng thái bật/tắt cấu hình (chỉ cấu hình đang bật mới có thể chạy chính hoặc dự phòng)');
            $table->unsignedSmallInteger('priority')
                ->default(10)
                ->comment('Thứ tự ưu tiên khi bật chế độ tự động chuyển dự phòng (số nhỏ ưu tiên trước)');
            $table->string('notes', 500)
                ->nullable()
                ->comment('Ghi chú quản trị (hạn mức gói free, ngày hết hạn, mục đích sử dụng...)');
            $table->unsignedInteger('usage_count')
                ->default(0)
                ->comment('Tổng số lượt quét hóa đơn thành công bằng cấu hình này');
            $table->unsignedInteger('failure_count')
                ->default(0)
                ->comment('Tổng số lượt quét thất bại hoặc lỗi API');
            $table->timestamp('last_used_at')
                ->nullable()
                ->comment('Thời điểm gần nhất quét hóa đơn thành công');
            $table->timestamp('last_error_at')
                ->nullable()
                ->comment('Thời điểm gần nhất phát sinh lỗi kết nối/quota');
            $table->string('last_error_message', 500)
                ->nullable()
                ->comment('Thông báo lỗi gần nhất để quản trị viên theo dõi sức khỏe key');
            $table->timestamp('cooldown_until')
                ->nullable()
                ->comment('Mốc tạm nghỉ tự động sau khi gặp lỗi quá giới hạn (429/402/503) trong chế độ dự phòng');
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete()
                ->comment('ID người tạo cấu hình');
            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete()
                ->comment('ID người cập nhật cấu hình gần nhất');
            $table->timestamps();

            $table->index(['is_active', 'is_default', 'priority'], 'ai_credentials_active_routing_idx');
        });

        Schema::create('system_settings', function (Blueprint $table): void {
            $table->comment('Thiết lập vận hành toàn hệ thống dạng khóa - giá trị');
            $table->string('key', 100)
                ->primary()
                ->comment('Tên khóa cấu hình duy nhất (VD: ai_fallback_enabled)');
            $table->text('value')
                ->nullable()
                ->comment('Giá trị cấu hình được lưu dạng chuỗi');
            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete()
                ->comment('ID người cập nhật thiết lập gần nhất');
            $table->timestamps();
        });
    }

    /**
     * Xóa bảng `system_settings` và `ai_credentials` khi rollback migration.
     */
    public function down(): void
    {
        Schema::dropIfExists('system_settings');
        Schema::dropIfExists('ai_credentials');
    }
};
