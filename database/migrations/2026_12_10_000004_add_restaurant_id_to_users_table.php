<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bổ sung cột `restaurant_id` vào bảng `users` để gắn chi nhánh mặc định cho nhân viên
     * (tự động chọn sẵn chi nhánh này mỗi khi nhân viên mở màn hình quét hóa đơn).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('restaurant_id')
                ->nullable()
                ->after('company_id')
                ->constrained('restaurants')
                ->nullOnDelete()
                ->comment('ID chi nhánh / nhà hàng mặc định của nhân viên (tự động chọn sẵn khi quét hóa đơn)');
        });
    }

    /**
     * Gỡ khóa ngoại và cột `restaurant_id` khỏi bảng `users` khi rollback.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('restaurant_id');
        });
    }
};
