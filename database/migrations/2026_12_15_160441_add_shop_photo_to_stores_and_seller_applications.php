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
        Schema::table('stores', function (Blueprint $table) {
            $table->string('photo_path')->nullable();
        });

        Schema::table('seller_applications', function (Blueprint $table) {
            $table->string('shop_photo_path')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('seller_applications', function (Blueprint $table) {
            $table->dropColumn('shop_photo_path');
        });

        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn('photo_path');
        });
    }
};
