<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Expand phase (docs/migration-policy.md): one nullable column without default is a catalog-only change on
        // PostgreSQL (no rewrite). The previous release never writes it and keeps working; old rows stay NULL.
        Schema::table('order_items', function (Blueprint $table): void {
            $table->string('product_name', 200)->nullable(); // Catalog product name at order time
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('product_name');
        });
    }
};
