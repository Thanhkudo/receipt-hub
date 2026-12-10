<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->string('type', 8);
            $table->boolean('is_taxable')->default(true)->index();
            $table->string('status', 20)->default('draft');
            $table->string('supplier_name')->nullable();
            $table->string('supplier_address')->nullable();
            $table->string('supplier_tax_id', 100)->nullable();
            $table->string('receipt_code', 120)->nullable()->index();
            $table->dateTime('issued_at')->nullable()->index();
            $table->char('currency', 3)->default('EUR');
            $table->decimal('subtotal_net', 12, 2)->nullable();
            $table->decimal('tax_total', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2);
            $table->string('payment_method', 30)->nullable();
            $table->text('notes')->nullable();
            $table->string('image_path');
            $table->char('image_hash', 64)->index();
            $table->string('ai_provider', 30)->nullable();
            $table->string('ai_model', 100)->nullable();
            $table->json('json_params')->nullable();
            $table->boolean('has_math_warning')->default(false);
            $table->text('math_warning_note')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['restaurant_id', 'type', 'is_taxable', 'issued_at'], 'invoices_report_filter_idx');
            $table->index(['restaurant_id', 'receipt_code'], 'invoices_duplicate_code_idx');
            $table->index(['status', 'issued_at']);
        });
    }

    public function down(): void { Schema::dropIfExists('invoices'); }
};
