<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('invoice_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('raw_name');
            $table->decimal('quantity', 10, 3)->default(1);
            $table->string('unit', 30)->nullable();
            $table->decimal('unit_price', 12, 2);
            $table->string('tax_code', 10)->nullable();
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->decimal('line_total', 12, 2);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['product_id', 'invoice_id']);
        });
    }

    public function down(): void { Schema::dropIfExists('invoice_items'); }
};
