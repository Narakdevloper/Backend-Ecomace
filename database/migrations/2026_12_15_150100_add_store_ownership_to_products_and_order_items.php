<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->after('category_id')->constrained()->nullOnDelete();
            $table->index(['store_id', 'is_available']);
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->string('seller_status', 20)->default('pending');
            $table->decimal('commission_rate', 5, 2)->default(10);
            $table->decimal('commission_amount', 10, 2)->default(0);
            $table->index(['store_id', 'seller_status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'is_available']);
            $table->dropConstrainedForeignId('store_id');
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'seller_status']);
            $table->dropConstrainedForeignId('store_id');
            $table->dropColumn(['seller_status', 'commission_rate', 'commission_amount']);
        });
    }
};
