<?php

namespace Tests\Feature;

use App\Models\Adress;
use App\Models\Cart;
use App\Models\Categories;
use App\Models\CodCollection;
use App\Models\Order;
use App\Models\PayoutRequest;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\Finance\CodCollectionService;
use App\Services\Finance\SellerFinanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MultiVendorFinanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_builds_one_parent_and_a_commission_snapshot_for_each_seller(): void
    {
        [$customer, $address, $cart, $category] = $this->makeCustomerCart();
        [$sellerA, $storeA] = $this->makeSellerStore('First store', 10);
        [$sellerB, $storeB] = $this->makeSellerStore('Second store', 15);
        $firstProduct = $this->makeProduct($category, $storeA, 'Shoes', 20, 4);
        $secondProduct = $this->makeProduct($category, $storeB, 'Bag', 10, 3);
        $cart->items()->create(['product_id' => $firstProduct->id, 'quantity' => 2, 'price' => 20]);
        $cart->items()->create(['product_id' => $secondProduct->id, 'quantity' => 1, 'price' => 10]);

        $response = $this->actingAs($customer, 'sanctum')->postJson('/api/orders', [
            'address_id' => $address->id,
            'payment_method' => 'mock',
        ]);

        $response->assertCreated()
            ->assertJsonPath('order.total_amount', 50)
            ->assertJsonPath('order.payment_status', 'paid')
            ->assertJsonCount(2, 'order.seller_orders');

        $order = Order::with('sellerOrders.items')->findOrFail($response->json('order.id'));
        $this->assertSame(2, $order->sellerOrders->count());
        $this->assertEquals(5.50, $order->commission_amount);
        $this->assertEqualsCanonicalizing([$storeA->id, $storeB->id], $order->sellerOrders->pluck('store_id')->all());
        $firstSuborder = $order->sellerOrders->firstWhere('store_id', $storeA->id);
        $secondSuborder = $order->sellerOrders->firstWhere('store_id', $storeB->id);
        $this->assertEquals(4, $firstSuborder->commission_amount);
        $this->assertEquals(36, $firstSuborder->seller_earnings);
        $this->assertEquals(1.50, $secondSuborder->commission_amount);
        $this->assertEquals(8.50, $secondSuborder->seller_earnings);
        $this->assertSame(2, $order->items->count());
        $this->assertSame(2, $firstProduct->fresh()->stock);
        $this->assertSame(2, $secondProduct->fresh()->stock);
        $this->assertDatabaseHas('payment_transactions', [
            'order_id' => $order->id,
            'provider' => 'mock',
            'status' => 'paid',
        ]);
        $this->assertDatabaseCount('financial_transactions', 0);

        $firstItem = $firstSuborder->items->first();
        foreach (['confirmed', 'processing', 'shipped', 'delivered'] as $status) {
            $this->actingAs($sellerA, 'sanctum')->patchJson("/api/seller/orders/{$order->id}/items/{$firstItem->id}/status", [
                'status' => $status,
            ])->assertOk();
        }

        $this->assertDatabaseHas('financial_transactions', [
            'seller_order_id' => $firstSuborder->id,
            'account' => 'seller',
            'kind' => 'seller_earning',
            'direction' => 'credit',
            'status' => 'available',
            'amount' => 36,
        ]);
        $this->assertDatabaseHas('financial_transactions', [
            'seller_order_id' => $firstSuborder->id,
            'account' => 'platform',
            'kind' => 'commission_revenue',
            'amount' => 4,
        ]);

        $this->actingAs($sellerA, 'sanctum')->patchJson("/api/seller/products/{$secondProduct->id}", [
            'stock' => 50,
            'inventory_reason' => 'unauthorized attempt',
        ])->assertNotFound();
        $this->assertSame(2, $secondProduct->fresh()->stock);
    }

    public function test_cod_reconciliation_and_admin_approved_payout_keep_balances_consistent(): void
    {
        [$customer, $address, $cart, $category] = $this->makeCustomerCart();
        [$seller, $store] = $this->makeSellerStore('COD store', 10);
        $product = $this->makeProduct($category, $store, 'Headphones', 100, 5);
        $cart->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 100]);
        $response = $this->actingAs($customer, 'sanctum')->postJson('/api/orders', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
        ])->assertCreated();
        $order = Order::with('sellerOrders.items')->findOrFail($response->json('order.id'));
        $sellerOrder = $order->sellerOrders->first();
        $item = $sellerOrder->items->first();

        foreach (['confirmed', 'processing', 'shipped', 'delivered'] as $status) {
            $this->actingAs($seller, 'sanctum')->patchJson("/api/seller/orders/{$order->id}/items/{$item->id}/status", [
                'status' => $status,
            ])->assertOk();
        }
        $collection = CodCollection::where('seller_order_id', $sellerOrder->id)->firstOrFail();
        $admin = User::factory()->create();
        $admin->forceFill(['role' => 'admin'])->save();
        $collectionService = app(CodCollectionService::class);

        $collectionService->reconcile($sellerOrder, 90, $admin, 'Short cash count');
        $this->assertSame('short', $collection->fresh()->status);
        $this->assertEquals(0, app(SellerFinanceService::class)->availableBalance($store));

        $collectionService->reconcile($sellerOrder, 100, $admin, 'Full COD received');
        $this->assertSame('paid', $sellerOrder->fresh()->payment_status);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertEquals(90, app(SellerFinanceService::class)->availableBalance($store));

        $payoutResponse = $this->actingAs($seller, 'sanctum')->postJson('/api/seller/payouts', ['amount' => 90]);
        $payoutResponse->assertCreated();
        $payout = PayoutRequest::findOrFail($payoutResponse->json('payout.id'));
        $this->assertEquals(0, app(SellerFinanceService::class)->availableBalance($store));

        $finance = app(SellerFinanceService::class);
        $finance->reviewPayout($payout, $admin, 'approved', 'Approved');
        $finance->reviewPayout($payout->fresh(), $admin, 'paid', 'Manual transfer completed');
        $this->assertSame('paid', $payout->fresh()->status);
        $this->assertEquals(0, app(SellerFinanceService::class)->availableBalance($store));
        $this->assertDatabaseHas('financial_transactions', [
            'payout_request_id' => $payout->id,
            'kind' => 'payout',
            'direction' => 'debit',
            'status' => 'posted',
            'amount' => 90,
        ]);
    }

    private function makeCustomerCart(): array
    {
        $customer = User::factory()->create();
        $address = Adress::create(['user_id' => $customer->id, 'street' => '12 Market Road', 'city' => 'Phnom Penh']);
        $cart = Cart::create(['user_id' => $customer->id, 'status' => 'active']);
        $category = Categories::create(['name' => fake()->unique()->word(), 'description' => 'Test category']);

        return [$customer, $address, $cart, $category];
    }

    private function makeSellerStore(string $name, float $commissionRate): array
    {
        $seller = User::factory()->create();
        $seller->forceFill(['role' => 'seller'])->save();
        $store = Store::create([
            'user_id' => $seller->id,
            'name' => $name,
            'slug' => str($name)->slug().'-'.fake()->unique()->numerify('###'),
            'description' => 'Test seller store',
            'status' => 'active',
            'commission_rate' => $commissionRate,
        ]);

        return [$seller, $store];
    }

    private function makeProduct(Categories $category, Store $store, string $name, float $price, int $stock): Product
    {
        return Product::create([
            'name' => $name,
            'stock' => $stock,
            'description' => 'Test product',
            'price' => $price,
            'category_id' => $category->id,
            'store_id' => $store->id,
            'is_available' => true,
            'is_featured' => false,
        ]);
    }
}
