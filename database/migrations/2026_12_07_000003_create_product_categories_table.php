<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('product_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('scope', 8)->default('both');
            $table->text('description')->nullable();
            $table->boolean('is_auto_created')->default(false);
            $table->timestamps();
            $table->index('scope');
        });
    }

    public function down(): void { Schema::dropIfExists('product_categories'); }
};
