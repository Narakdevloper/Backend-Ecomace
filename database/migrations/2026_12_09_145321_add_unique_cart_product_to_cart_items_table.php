<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * A product may appear only once per cart.
     */
    public function up(): void
    {
        // The original create_cart_items_table migration already creates
        // this unique index. Keep this legacy migration as a no-op so it can
        // safely complete on databases where the earlier migration ran.
    }

    public function down(): void
    {
        // The index belongs to create_cart_items_table and must remain there.
    }
};
