<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('category_id')->constrained('product_categories')->restrictOnDelete();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('default_unit', 30)->nullable();
            $table->decimal('default_tax_rate', 5, 2)->nullable();
            $table->boolean('is_auto_created')->default(false);
            $table->timestamps();
            $table->index(['category_id', 'is_auto_created']);
        });
    }

    public function down(): void { Schema::dropIfExists('products'); }
};
