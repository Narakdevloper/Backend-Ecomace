<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('cod_collections')) {
            return;
        }

        DB::table('orders')->where('status', 'delivered')->where('payment_method', 'cod')
            ->orderBy('id')->chunkById(100, function ($orders): void {
                foreach ($orders as $order) {
                    DB::table('orders')->where('id', $order->id)->update([
                        'payment_status' => 'pending',
                        'paid_at' => null,
                    ]);
                    $sellerOrders = DB::table('seller_orders')->where('order_id', $order->id)->get();
                    foreach ($sellerOrders as $sellerOrder) {
                        DB::table('seller_orders')->where('id', $sellerOrder->id)->update(['payment_status' => 'pending']);
                        DB::table('financial_transactions')->whereIn('reference', [
                            'legacy-seller-earning:'.$sellerOrder->id,
                            'legacy-platform-commission:'.$sellerOrder->id,
                        ])->delete();
                        DB::table('cod_collections')->insertOrIgnore([
                            'seller_order_id' => $sellerOrder->id,
                            'expected_amount' => $sellerOrder->subtotal,
                            'collected_amount' => 0,
                            'status' => 'pending',
                            'created_at' => $order->updated_at,
                            'updated_at' => $order->updated_at,
                        ]);
                    }
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Corrected payment collection state is intentionally not reversed.
    }
};
