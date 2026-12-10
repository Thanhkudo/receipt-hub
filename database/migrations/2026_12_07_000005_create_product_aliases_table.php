<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('product_aliases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('raw_name');
            $table->string('normalized_key', 190);
            $table->string('supplier_name')->nullable();
            // NULL does not participate in a MySQL UNIQUE pair, so use an empty key for global aliases.
            $table->string('supplier_key', 190)->default('');
            $table->timestamps();
            $table->index('normalized_key');
            $table->unique(['normalized_key', 'supplier_key']);
        });
    }

    public function down(): void { Schema::dropIfExists('product_aliases'); }
};
