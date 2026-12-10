<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tạo bảng `help_guides` lưu cấu hình hướng dẫn sử dụng theo từng đường dẫn URL.
     */
    public function up(): void
    {
        Schema::create('help_guides', function (Blueprint $table): void {
            $table->comment('Cấu hình tài liệu hướng dẫn sử dụng hiển thị theo từng đường dẫn URL trong hệ thống');
            $table->id()->comment('Khóa chính tự tăng của hướng dẫn');
            $table->string('url_pattern', 255)
                ->unique()
                ->comment('Đường dẫn URL khớp hướng dẫn (hỗ trợ khớp chính xác như /receipts/scan hoặc wildcard như /invoices/*)');
            $table->string('title', 255)
                ->comment('Tiêu đề hiển thị trên thanh hướng dẫn bên phải');
            $table->string('summary', 500)
                ->nullable()
                ->comment('Mô tả tóm tắt ngắn gọn mục đích của màn hình');
            $table->longText('content')
                ->comment('Nội dung chi tiết hướng dẫn sử dụng (hỗ trợ tiêu đề, danh sách bước, gạch đầu dòng, ghi chú)');
            $table->boolean('is_active')
                ->default(true)
                ->index()
                ->comment('Trạng thái hiển thị hướng dẫn (1: đang bật, 0: tạm ẩn)');
            $table->unsignedInteger('sort_order')
                ->default(0)
                ->comment('Thứ tự ưu tiên khi nhiều mẫu wildcard cùng khớp một URL (số nhỏ ưu tiên trước)');
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete()
                ->comment('ID người dùng đã tạo hướng dẫn');
            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete()
                ->comment('ID người dùng cập nhật hướng dẫn gần nhất');
            $table->timestamps();
        });
    }

    /**
     * Xóa bảng `help_guides` khi rollback migration.
     */
    public function down(): void
    {
        Schema::dropIfExists('help_guides');
    }
};
