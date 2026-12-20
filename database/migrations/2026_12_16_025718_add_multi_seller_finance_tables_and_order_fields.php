<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_status', 20)->default('pending')->index();
            $table->string('payment_provider', 40)->nullable();
            $table->string('payment_reference')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->decimal('commission_amount', 10, 2)->default(0);
            $table->timestamp('paid_at')->nullable();
        });
        Schema::table('stores', function (Blueprint $table) {
            $table->decimal('commission_rate', 5, 2)->default(10);
        });

        Schema::create('seller_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->string('store_name');
            $table->string('order_number')->unique();
            $table->string('status', 20)->default('pending')->index();
            $table->string('payment_status', 20)->default('pending')->index();
            $table->string('currency', 3)->default('USD');
            $table->decimal('subtotal', 10, 2)->default(0);
            $table->decimal('commission_rate', 5, 2)->default(10);
            $table->decimal('commission_amount', 10, 2)->default(0);
            $table->decimal('seller_earnings', 10, 2)->default(0);
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'status']);
            $table->index(['order_id', 'store_id']);
        });
        Schema::create('seller_order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->index(['seller_order_id', 'created_at']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('seller_order_id')->nullable()->after('order_id')
                ->constrained('seller_orders')->nullOnDelete();
        });

        Schema::create('payment_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('original_transaction_id')->nullable()
                ->constrained('payment_transactions')->nullOnDelete();
            $table->string('kind', 20)->default('payment');
            $table->string('provider', 40);
            $table->string('provider_reference')->nullable()->unique();
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('USD');
            $table->string('status', 20)->default('pending')->index();
            $table->json('request_data')->nullable();
            $table->json('response_data')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['order_id', 'kind']);
        });

        Schema::create('payout_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference')->unique();
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('USD');
            $table->text('payout_details')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->text('review_note')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'status']);
        });

        Schema::create('financial_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('seller_order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('payout_request_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('account', 20);
            $table->string('kind', 40);
            $table->string('direction', 10);
            $table->string('status', 20)->default('pending')->index();
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('USD');
            $table->string('reference')->unique();
            $table->string('description');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'account', 'status']);
            $table->index(['order_id', 'kind']);
        });

        Schema::create('cod_collections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_order_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('expected_amount', 10, 2);
            $table->decimal('collected_amount', 10, 2)->default(0);
            $table->string('status', 20)->default('pending')->index();
            $table->text('note')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamps();
        });

        DB::table('stores')->whereNull('commission_rate')->update(['commission_rate' => 10]);

        $this->backfillSellerOrders();
        $this->backfillDeliveredSellerLedger();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cod_collections');
        Schema::dropIfExists('financial_transactions');
        Schema::dropIfExists('payout_requests');
        Schema::dropIfExists('payment_transactions');
        Schema::dropIfExists('seller_order_status_histories');
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('seller_order_id');
        });
        Schema::dropIfExists('seller_orders');
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn('commission_rate');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['payment_status']);
            $table->dropColumn(['payment_status', 'payment_provider', 'payment_reference', 'currency', 'commission_amount', 'paid_at']);
        });
    }

    private function backfillSellerOrders(): void
    {
        DB::table('orders')->orderBy('id')->chunkById(100, function ($orders): void {
            foreach ($orders as $order) {
                $items = DB::table('order_items')->where('order_id', $order->id)->get();
                foreach ($items->groupBy('store_id') as $storeItems) {
                    $storeId = $storeItems->first()->store_id;
                    $storeName = $storeId
                        ? DB::table('stores')->where('id', $storeId)->value('name')
                        : 'Ecomace';
                    $subtotal = round($storeItems->sum(fn ($item) => (float) $item->price * (int) $item->quantity), 2);
                    $commission = round($storeItems->sum(fn ($item) => (float) $item->commission_amount), 2);
                    $sellerOrderId = DB::table('seller_orders')->insertGetId([
                        'order_id' => $order->id,
                        'store_id' => $storeId,
                        'store_name' => $storeName ?: 'Ecomace',
                        'order_number' => 'SO-'.$order->id.'-'.($storeId ?: 'platform'),
                        'status' => $order->status,
                        'payment_status' => $order->status === 'delivered' && $order->payment_method !== 'cod' ? 'paid' : 'pending',
                        'currency' => 'USD',
                        'subtotal' => $subtotal,
                        'commission_rate' => 10,
                        'commission_amount' => $commission,
                        'seller_earnings' => max(0, round($subtotal - $commission, 2)),
                        'delivered_at' => $order->status === 'delivered' ? $order->updated_at : null,
                        'created_at' => $order->created_at,
                        'updated_at' => $order->updated_at,
                    ]);
                    DB::table('order_items')->whereIn('id', $storeItems->pluck('id'))
                        ->update(['seller_order_id' => $sellerOrderId]);
                    if ($order->status === 'delivered' && $order->payment_method === 'cod') {
                        DB::table('cod_collections')->insertOrIgnore([
                            'seller_order_id' => $sellerOrderId,
                            'expected_amount' => $subtotal,
                            'collected_amount' => 0,
                            'status' => 'pending',
                            'created_at' => $order->updated_at,
                            'updated_at' => $order->updated_at,
                        ]);
                    }
                }
                DB::table('orders')->where('id', $order->id)->update([
                    'commission_amount' => round($items->sum(fn ($item) => (float) $item->commission_amount), 2),
                ]);
            }
        });

        DB::table('orders')->where('status', 'delivered')->where('payment_method', '!=', 'cod')->update([
            'payment_status' => 'paid',
            'paid_at' => DB::raw('updated_at'),
        ]);
    }

    private function backfillDeliveredSellerLedger(): void
    {
        DB::table('seller_orders')->where('status', 'delivered')->where('payment_status', 'paid')
            ->whereNotNull('store_id')->orderBy('id')->chunkById(100, function ($sellerOrders): void {
                foreach ($sellerOrders as $sellerOrder) {
                    DB::table('financial_transactions')->insert([
                        'store_id' => $sellerOrder->store_id,
                        'order_id' => $sellerOrder->order_id,
                        'seller_order_id' => $sellerOrder->id,
                        'account' => 'seller',
                        'kind' => 'seller_earning',
                        'direction' => 'credit',
                        'status' => 'available',
                        'amount' => $sellerOrder->seller_earnings,
                        'currency' => $sellerOrder->currency,
                        'reference' => 'legacy-seller-earning:'.$sellerOrder->id,
                        'description' => 'Migrated seller earnings for '.$sellerOrder->order_number,
                        'created_at' => $sellerOrder->updated_at,
                        'updated_at' => $sellerOrder->updated_at,
                    ]);
                    if ((float) $sellerOrder->commission_amount > 0) {
                        DB::table('financial_transactions')->insert([
                            'store_id' => $sellerOrder->store_id,
                            'order_id' => $sellerOrder->order_id,
                            'seller_order_id' => $sellerOrder->id,
                            'account' => 'platform',
                            'kind' => 'commission_revenue',
                            'direction' => 'credit',
                            'status' => 'posted',
                            'amount' => $sellerOrder->commission_amount,
                            'currency' => $sellerOrder->currency,
                            'reference' => 'legacy-platform-commission:'.$sellerOrder->id,
                            'description' => 'Migrated commission for '.$sellerOrder->order_number,
                            'created_at' => $sellerOrder->updated_at,
                            'updated_at' => $sellerOrder->updated_at,
                        ]);
                    }
                }
            });
    }
};
