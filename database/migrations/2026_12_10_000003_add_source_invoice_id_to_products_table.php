<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Thêm cột `source_invoice_id` vào bảng `products` để lưu hóa đơn gốc đầu tiên đã sinh ra sản phẩm (nếu có),
     * đồng thời tự động điền ngược (backfill) cho các sản phẩm do AI tạo đã tồn tại trước đó.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->foreignId('source_invoice_id')
                ->nullable()
                ->after('is_auto_created')
                ->constrained('invoices')
                ->nullOnDelete()
                ->comment('ID hóa đơn đầu tiên đã tự động sinh ra sản phẩm này (null nếu tạo thủ công hoặc hóa đơn nguồn đã xóa vĩnh viễn)');
        });

        // Backfill cho các sản phẩm đã được AI tạo trước đó dựa trên hóa đơn sớm nhất trong invoice_items
        $firstInvoices = DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->select('invoice_items.product_id', DB::raw('MIN(invoice_items.invoice_id) as first_invoice_id'))
            ->whereNotNull('invoice_items.product_id')
            ->groupBy('invoice_items.product_id')
            ->get();

        foreach ($firstInvoices as $row) {
            DB::table('products')
                ->where('id', $row->product_id)
                ->where('is_auto_created', true)
                ->whereNull('source_invoice_id')
                ->update(['source_invoice_id' => $row->first_invoice_id]);
        }
    }

    /**
     * Gỡ khóa ngoại và cột `source_invoice_id` khỏi bảng `products` khi rollback.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('source_invoice_id');
        });
    }
};
