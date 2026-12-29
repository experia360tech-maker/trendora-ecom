<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Notifications\StockAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MarketplaceTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private User $seller;

    private User $admin;

    private Product $product;

    private OrderItem $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buyer = User::factory()->state(['is_active' => true])->create();
        $this->admin = User::factory()->state(['is_active' => true])->create(['role' => 'super_admin']);
        $this->seller = User::factory()->state(['is_active' => true])->create(['role' => 'vendor']);
        $this->seller->vendorProfile()->create(['business_name' => 'Shop', 'status' => 'approved']);
        $category = DB::table('categories')->insertGetId(['name' => 'Clothes', 'slug' => 'clothes']);
        $this->product = Product::create(['category_id' => $category, 'vendor_id' => $this->seller->id, 'name' => 'Shirt', 'sku' => 'RED', 'price' => 50, 'stock' => 3, 'status' => 'active']);
        $order = Order::create(['user_id' => $this->buyer->id, 'order_number' => 'ORD-1', 'status' => 'delivered', 'payment_method' => 'cod', 'payment_status' => 'paid', 'subtotal' => 100, 'grand_total' => 90, 'discount_total' => 10, 'ship_name' => 'Jane', 'ship_phone' => '1234567890', 'ship_address_line1' => '12 Main', 'ship_city' => 'Delhi', 'ship_state' => 'Delhi', 'ship_postal_code' => '110001', 'placed_at' => now()]);
        $part = $order->vendorOrders()->create(['vendor_id' => $this->seller->id, 'status' => 'delivered', 'subtotal' => 100]);
        $this->line = $part->items()->create(['order_id' => $order->id, 'vendor_id' => $this->seller->id, 'product_id' => $this->product->id, 'product_name' => 'Shirt', 'product_sku' => 'RED', 'quantity' => 2, 'unit_price' => 50, 'line_total' => 100]);
    }

    public function test_return_access_and_refund_once(): void
    {
        $payload = ['order_item_id' => $this->line->id, 'reason' => 'Wrong size'];
        $this->actingAs(User::factory()->state(['is_active' => true])->create())->postJson('/api/v1/returns', $payload)->assertNotFound();
        $id = $this->actingAs($this->buyer)->postJson('/api/v1/returns', $payload)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/returns', $payload)->assertUnprocessable();
        $url = "/api/v1/admin/returns/$id";
        $this->patchJson($url, ['status' => 'approved'])->assertForbidden();
        $refund = ['status' => 'refunded', 'reference' => 'COD-1', 'restock' => true];
        $this->actingAs($this->admin)->patchJson($url, $refund)->assertUnprocessable();
        $this->patchJson($url, ['status' => 'approved'])->assertOk();
        $this->patchJson($url, $refund)->assertOk();
        $this->patchJson($url, $refund)->assertUnprocessable();
        $this->assertDatabaseHas('order_returns', ['amount' => 90, 'status' => 'refunded']);
        $this->assertDatabaseHas('orders', ['payment_status' => 'refunded']);
        $this->assertSame(5, $this->product->refresh()->stock);
        $this->patchJson('/api/v1/admin/orders/'.$this->line->order_id.'/payment', ['payment_status' => 'paid'])->assertUnprocessable();
    }

    public function test_variant_visibility_and_cart(): void
    {
        $url = '/api/v1/vendor/products';
        $data = ['name' => 'Shirt', 'category_id' => $this->product->category_id, 'variant_group' => 'shirt', 'variant_size' => 'M', 'variant_color' => 'Blue', 'price' => 60, 'stock' => 2, 'sku' => 'BLUE'];
        $this->actingAs($this->seller)->patchJson($url.'/'.$this->product->id, ['variant_group' => 'shirt', 'variant_color' => 'Red'])->assertOk();
        $id = $this->postJson($url, $data)->assertCreated()->json('data.id');
        $this->postJson($url, array_replace($data, ['sku' => 'NEW']))->assertUnprocessable();
        $this->getJson('/api/v1/products/shirt')->assertJsonCount(1, 'data.variants');
        Product::findOrFail($id)->update(['status' => 'active']);
        $this->getJson('/api/v1/products/shirt')->assertJsonCount(2, 'data.variants');
        $this->actingAs($this->buyer)->postJson('/api/v1/cart/items', ['product_id' => $id, 'quantity' => 3])->assertUnprocessable();
        $this->postJson('/api/v1/cart/items', ['product_id' => $id, 'quantity' => 2])->assertSuccessful()->assertJsonPath('data.summary.subtotal', '120.00')->assertJsonPath('data.items.0.variant', 'M Blue');
        Notification::fake();
        $address = Address::create(['user_id' => $this->buyer->id, 'full_name' => 'Jane', 'phone' => '1234567890', 'address_line1' => 'Main', 'city' => 'Delhi', 'state' => 'Delhi', 'postal_code' => '110001', 'country' => 'IN']);
        $orderId = $this->postJson('/api/v1/orders', ['address_id' => $address->id, 'payment_method' => 'cod'])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('order_items', ['order_id' => $orderId, 'variant' => 'M Blue', 'product_sku' => 'BLUE']);
        $this->assertDatabaseHas('products', ['id' => $id, 'stock' => 0]);
        $this->postJson("/api/v1/orders/$orderId/cancel")->assertOk();
        $this->assertDatabaseHas('products', ['id' => $id, 'stock' => 2]);
        $this->assertSame(3, $this->product->refresh()->stock);
    }

    public function test_vendor_stock_alerts_follow_threshold_crossings_and_restocking(): void
    {
        Notification::fake();
        config(['shop.low_stock_threshold' => 2]);
        $url = '/api/v1/vendor/products/'.$this->product->id;
        $this->actingAs($this->seller)->patchJson($url, ['stock' => 2])->assertOk();
        Notification::assertSentTo($this->seller, StockAlertNotification::class,
            fn (StockAlertNotification $alert): bool => $alert->remaining === 2 && $alert->sku === 'RED'
                && $alert->toMail($this->seller)->subject === 'Low stock for product #'.$this->product->id);
        $this->patchJson($url, ['stock' => 1])->assertOk();
        $this->patchJson($url, ['price' => 55])->assertOk();
        Notification::assertSentToTimes($this->seller, StockAlertNotification::class, 1);
        $this->getJson('/api/v1/vendor/dashboard')->assertJsonPath('data.low_stock', 1)->assertJsonPath('data.out_of_stock', 0);

        $this->actingAs($this->admin)->patchJson('/api/v1/admin/products/'.$this->product->id, ['stock' => 0])->assertOk();
        Notification::assertSentTo($this->seller, StockAlertNotification::class,
            fn (StockAlertNotification $alert): bool => $alert->remaining === 0
                && $alert->toMail($this->seller)->subject === 'Out of stock for product #'.$this->product->id);
        $this->actingAs($this->seller)->getJson('/api/v1/vendor/dashboard')->assertJsonPath('data.low_stock', 0)->assertJsonPath('data.out_of_stock', 1);
        $this->patchJson($url, ['stock' => 4])->assertOk();
        Notification::assertSentToTimes($this->seller, StockAlertNotification::class, 2);
        $this->patchJson($url, ['stock' => 2])->assertOk();
        Notification::assertSentToTimes($this->seller, StockAlertNotification::class, 3);
        Notification::assertCount(3);
    }

    public function test_checkout_alerts_vendor_only_after_commit_and_skips_low_alert_on_sellout(): void
    {
        Notification::fake();
        config(['shop.low_stock_threshold' => 2]);
        $payload = ['address_id' => $this->checkoutAddress($this->buyer), 'payment_method' => 'cod'];
        $this->actingAs($this->buyer);
        foreach ([1, 2] as $quantity) {
            CartItem::create(['user_id' => $this->buyer->id, 'product_id' => $this->product->id, 'quantity' => $quantity]);
            $this->postJson('/api/v1/orders', $payload)->assertCreated();
        }
        Notification::assertSentToTimes($this->seller, StockAlertNotification::class, 2);
        Notification::assertSentTo($this->seller, StockAlertNotification::class, fn (StockAlertNotification $alert): bool => $alert->remaining === 2);
        Notification::assertSentTo($this->seller, StockAlertNotification::class, fn (StockAlertNotification $alert): bool => $alert->remaining === 0);
        Notification::assertNotSentTo($this->buyer, StockAlertNotification::class);
    }

    public function test_inactive_products_and_rolled_back_stock_changes_send_no_alerts(): void
    {
        Notification::fake();
        DB::beginTransaction();
        $this->product->update(['stock' => 0]);
        Notification::assertNothingSent();
        DB::rollBack();
        $this->product->refresh()->update(['stock' => 0, 'is_active' => false]);
        Notification::assertNothingSent();
    }

    public function test_vendor_dashboard_is_private(): void
    {
        $url = '/api/v1/vendor/dashboard';
        $this->actingAs($this->buyer)->getJson($url)->assertForbidden();
        $this->actingAs($this->seller)->getJson($url)->assertOk()->assertJsonPath('data.delivered_subtotal', '100.00')->assertJsonPath('data.low_stock', 1)->assertJsonPath('data.top_products.0.units', 2);
        $this->getJson($url.'?range=yesterday')->assertJsonPath('data.delivered_subtotal', '0.00');
        $other = User::factory()->state(['is_active' => true])->create(['role' => 'vendor']);
        $other->vendorProfile()->create(['business_name' => 'Other', 'status' => 'approved']);
        $this->actingAs($other)->getJson($url)->assertOk()->assertJsonPath('data.active_products', 0)->assertJsonPath('data.delivered_subtotal', '0.00')->assertJsonCount(0, 'data.top_products');
    }

    public function test_customer_management(): void
    {
        $url = '/api/v1/admin/customers';
        $detail = $url.'/'.$this->buyer->id;
        $this->buyer->createToken('website');
        $this->actingAs($this->seller)->getJson($url)->assertForbidden();
        $this->actingAs($this->admin)->getJson($url.'?search='.urlencode($this->buyer->email))->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.password');
        $this->getJson($detail)->assertJsonPath('orders.data.0.order_number', 'ORD-1');
        $this->patchJson($url.'/'.$this->seller->id.'/status', ['is_active' => false])->assertNotFound();
        $this->patchJson($detail.'/status', ['is_active' => false])->assertOk();
        $this->assertSame(0, $this->buyer->tokens()->count());
        $this->actingAs($this->buyer->refresh())->getJson('/api/v1/auth/me')->assertForbidden();
        $this->postJson('/api/v1/auth/login', ['email' => $this->buyer->email, 'password' => 'password', 'panel' => 'website'])->assertForbidden();
        $this->actingAs($this->admin)->patchJson($detail.'/status', ['is_active' => true])->assertJsonPath('data.is_active', true);
        $this->actingAs($this->buyer->refresh())->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_invoice_uses_snapshot_and_checks_ownership(): void
    {
        $path = '/orders/'.$this->line->order_id.'/invoice';
        $this->product->update(['name' => 'Changed']);
        $this->actingAs(User::factory()->state(['is_active' => true])->create())->getJson('/api/v1'.$path)->assertNotFound();
        $this->actingAs($this->buyer)->get('/api/v1'.$path)->assertOk()->assertSee('INV-ORD-1')->assertSee('Shirt')->assertDontSee('Changed')->assertSee('90.00')->assertSee('window.print()');
        $this->actingAs($this->admin)->get('/api/v1/admin'.$path)->assertOk();
        $this->line->order->update(['status' => 'cancelled']);
        $this->getJson('/api/v1/admin'.$path)->assertUnprocessable();
    }

    public function test_partial_refund_allocates_discount_and_rounding(): void
    {
        $this->line->update(['line_total' => 50, 'quantity' => 1]);
        $other = $this->line->replicate();
        $other->save();
        $this->line->order->update(['grand_total' => 89.99, 'discount_total' => 10.01]);
        foreach ([$this->line, $other] as $index => $line) {
            $id = $this->actingAs($this->buyer)->postJson('/api/v1/returns', ['order_item_id' => $line->id, 'reason' => 'Defect'])->assertCreated()->json('data.id');
            $url = "/api/v1/admin/returns/$id";
            $this->actingAs($this->admin)->patchJson($url, ['status' => 'approved'])->assertOk();
            $this->patchJson($url, ['status' => 'refunded', 'reference' => "RC-$index"])->assertOk();
            $this->assertDatabaseHas('order_returns', ['id' => $id, 'amount' => $index ? 44.99 : 45]);
            $this->assertDatabaseHas('orders', ['payment_status' => $index ? 'refunded' : 'paid']);
        }
        $this->assertSame(3, $this->product->refresh()->stock);
        $this->actingAs($this->seller)->getJson('/api/v1/vendor/dashboard')->assertJsonPath('data.customer_refunds', '89.99');
    }

    public function test_ineligible_and_rejected_returns(): void
    {
        $payload = ['order_item_id' => $this->line->id, 'reason' => 'Damaged'];
        $this->line->order->update(['payment_status' => 'pending']);
        $this->actingAs($this->buyer)->postJson('/api/v1/returns', $payload)->assertUnprocessable();
        $this->line->order->update(['payment_status' => 'paid', 'status' => 'shipped']);
        $this->postJson('/api/v1/returns', $payload)->assertUnprocessable();
        $this->line->order->update(['status' => 'delivered']);
        $id = $this->postJson('/api/v1/returns', $payload)->assertCreated()->json('data.id');
        $this->actingAs(User::factory()->create()->refresh())->getJson('/api/v1/returns')->assertJsonCount(0, 'data');
        $url = "/api/v1/admin/returns/$id";
        $this->actingAs($this->admin)->patchJson($url, ['status' => 'rejected'])->assertOk();
        $this->patchJson($url, ['status' => 'refunded', 'reference' => 'bad'])->assertUnprocessable();
        $this->assertDatabaseHas('orders', ['payment_status' => 'paid']);
    }

    public function test_admin_edits_and_deletes_products_without_losing_order_lines(): void
    {
        $url = '/api/v1/admin/products/'.$this->product->id;
        $this->actingAs($this->seller)->deleteJson($url)->assertForbidden();
        $this->actingAs($this->admin)->patchJson($url, ['price' => 55, 'compare_at_price' => 50])->assertUnprocessable();
        $this->putJson($url, ['price' => 55, 'vendor_id' => $this->buyer->id])->assertOk();
        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'price' => 55, 'vendor_id' => $this->seller->id]);
        $this->deleteJson($url)->assertOk();
        $this->assertSoftDeleted($this->product);
        $this->assertDatabaseHas('order_items', ['id' => $this->line->id, 'line_total' => 100]);
    }

    public function test_admin_can_edit_profiles_but_cannot_delete_accounts_with_orders(): void
    {
        $vendor = '/api/v1/admin/vendors/'.$this->seller->vendorProfile->id;
        $customer = '/api/v1/admin/customers/'.$this->buyer->id;
        $this->actingAs($this->buyer)->patchJson($customer, ['first_name' => 'Sam'])->assertForbidden();
        $this->actingAs($this->admin)->patchJson($customer, ['first_name' => 'Sam', 'role' => 'super_admin'])->assertOk()->assertJsonPath('data.first_name', 'Sam');
        $this->patchJson($vendor, ['business_name' => 'Store'])->assertOk()->assertJsonPath('business_name', 'Store');
        $this->deleteJson($vendor)->assertUnprocessable();
        $this->deleteJson($customer)->assertUnprocessable();
        $this->deleteJson('/api/v1/admin/customers/'.$this->admin->id)->assertNotFound();
    }

    public function test_admin_can_remove_unused_accounts_and_revoke_tokens(): void
    {
        $this->actingAs($this->admin);
        foreach (['customer', 'vendor'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $token = $user->createToken('test')->accessToken;
            $id = $role === 'vendor' ? $user->vendorProfile()->create(['business_name' => 'Unused'])->id : $user->id;
            $this->deleteJson('/api/v1/admin/'.$role.'s/'.$id)->assertOk();
            $this->assertModelMissing($user);
            $this->assertModelMissing($token);
        }
    }

    public function test_admin_edits_only_pending_orders_and_removes_only_cancelled_unpaid_orders(): void
    {
        $order = Order::findOrFail($this->line->order_id);
        $url = '/api/v1/admin/orders/'.$order->id;
        $this->actingAs($this->admin)->patchJson($url, ['notes' => 'Leave at door'])->assertUnprocessable();
        $order->update(['status' => 'pending']);
        $order->vendorOrders()->update(['status' => 'pending']);
        $this->patchJson($url, ['ship_city' => 'Mumbai', 'grand_total' => 0])->assertOk();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'ship_city' => 'Mumbai', 'grand_total' => 90]);
        $this->deleteJson($url)->assertUnprocessable();
        $order->update(['status' => 'cancelled']);
        $order->vendorOrders()->update(['status' => 'cancelled']);
        $this->deleteJson($url)->assertUnprocessable();
        $order->update(['payment_status' => 'pending']);
        $this->deleteJson($url)->assertOk();
        $this->assertModelMissing($order);
        $this->assertModelMissing($this->line);
    }

    private function checkoutAddress(User $buyer): int
    {
        return Address::create(['user_id' => $buyer->id, 'full_name' => 'Jane', 'phone' => '1234567890', 'address_line1' => 'Main', 'city' => 'Delhi', 'state' => 'Delhi', 'postal_code' => '110001', 'country' => 'IN'])->id;
    }

    public function test_checkout_retry_and_second_buyer_cannot_consume_the_last_unit_twice(): void
    {
        Notification::fake();
        $other = User::factory()->create(['is_active' => true]);
        $this->product->update(['stock' => 1]);
        foreach ([$this->buyer, $other] as $buyer) {
            CartItem::create(['user_id' => $buyer->id, 'product_id' => $this->product->id, 'quantity' => 1]);
        }

        $payload = ['address_id' => $this->checkoutAddress($this->buyer), 'payment_method' => 'cod'];
        $this->actingAs($this->buyer)->postJson('/api/v1/orders', $payload)->assertCreated();
        $this->postJson('/api/v1/orders', $payload)->assertUnprocessable()->assertJsonValidationErrors('cart');
        $payload['address_id'] = $this->checkoutAddress($other);
        $this->actingAs($other)->postJson('/api/v1/orders', $payload)->assertUnprocessable()->assertJsonValidationErrors('cart');
        $this->assertSame(0, $this->product->refresh()->stock);
        $this->assertSame(1, Order::where('status', 'pending')->count());
        $this->assertDatabaseHas('cart_items', ['user_id' => $other->id, 'product_id' => $this->product->id]);
    }

    public function test_checkout_leaves_new_cart_rows_added_during_order_creation(): void
    {
        Notification::fake();
        $newProduct = $this->product->replicate();
        $newProduct->sku = 'LATER';
        $newProduct->save();
        CartItem::create(['user_id' => $this->buyer->id, 'product_id' => $this->product->id, 'quantity' => 1]);
        Order::created(function () use ($newProduct): void {
            CartItem::create(['user_id' => $this->buyer->id, 'product_id' => $newProduct->id, 'quantity' => 1]);
        });
        $this->actingAs($this->buyer)->postJson('/api/v1/orders', [
            'address_id' => $this->checkoutAddress($this->buyer), 'payment_method' => 'cod',
        ])->assertCreated();
        $this->assertDatabaseHas('cart_items', ['product_id' => $newProduct->id]);
        $this->assertDatabaseMissing('cart_items', ['product_id' => $this->product->id]);
        $this->assertSame(3, $newProduct->refresh()->stock);
    }

    public function test_checkout_rolls_back_when_stock_disappears_after_validation(): void
    {
        Order::created(function (): void {
            $this->product->update(['stock' => 0]);
        });
        $this->assertCheckoutRolledBack();
    }

    public function test_checkout_rolls_back_when_a_cart_row_is_already_consumed(): void
    {
        Order::created(function (): void {
            CartItem::where('user_id', $this->buyer->id)->delete();
        });
        $this->assertCheckoutRolledBack();
    }

    private function assertCheckoutRolledBack(): void
    {
        Notification::fake();
        config(['shop.low_stock_threshold' => 2]);
        $cart = CartItem::create(['user_id' => $this->buyer->id, 'product_id' => $this->product->id, 'quantity' => 1]);
        $coupon = Coupon::create(['code' => 'SAVE', 'type' => 'fixed', 'value' => 5]);
        $this->actingAs($this->buyer)->postJson('/api/v1/orders', [
            'address_id' => $this->checkoutAddress($this->buyer), 'payment_method' => 'cod', 'coupon_code' => 'SAVE',
        ])->assertUnprocessable()->assertJsonValidationErrors('cart');
        Notification::assertNothingSent();
        $this->assertDatabaseMissing('orders', ['status' => 'pending']);
        $this->assertDatabaseHas('cart_items', ['id' => $cart->id]);
        $this->assertSame(3, $this->product->refresh()->stock);
        $this->assertSame(0, $coupon->refresh()->used_count);
        $this->assertDatabaseMissing('coupon_usages', ['coupon_id' => $coupon->id]);
    }

    public function test_partial_cancellation_reconciles_coupon_report_and_full_cancellation_releases_usage_once(): void
    {
        Notification::fake();
        $vendor = User::factory()->create(['role' => 'vendor', 'is_active' => true]);
        $vendor->vendorProfile()->create(['business_name' => 'Second Shop', 'status' => 'approved']);
        $second = $this->product->replicate();
        $second->vendor_id = $vendor->id;
        $second->sku = 'SECOND';
        $second->save();
        $coupon = Coupon::create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 10]);
        foreach ([$this->product, $second] as $product) {
            CartItem::create(['user_id' => $this->buyer->id, 'product_id' => $product->id, 'quantity' => 1]);
        }
        $id = $this->actingAs($this->buyer)->postJson('/api/v1/orders', [
            'address_id' => $this->checkoutAddress($this->buyer), 'payment_method' => 'cod', 'coupon_code' => 'SAVE10',
        ])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('orders', ['id' => $id, 'discount_total' => 10]);
        $part = Order::findOrFail($id)->vendorOrders()->where('vendor_id', $vendor->id)->firstOrFail();
        $url = "/api/v1/admin/orders/$id/vendor-orders/$part->id/status";
        $cancel = ['status' => 'cancelled', 'reason' => 'Unavailable'];
        $this->actingAs($this->admin)->patchJson($url, $cancel)->assertOk();
        $this->patchJson($url, $cancel)->assertUnprocessable();
        $this->assertDatabaseHas('orders', ['id' => $id, 'subtotal' => 50, 'discount_total' => 5]);
        $this->getJson('/api/v1/admin/reports/coupons')->assertOk()->assertJsonPath('data.0.discount_total', '5.00');
        $this->assertSame(1, $coupon->refresh()->used_count);
        $this->actingAs($this->buyer)->postJson("/api/v1/orders/$id/cancel")->assertOk();
        $this->postJson("/api/v1/orders/$id/cancel")->assertUnprocessable();
        $this->assertSame(3, $second->refresh()->stock);
        $this->assertSame(3, $this->product->refresh()->stock);
        $this->assertSame(0, $coupon->refresh()->used_count);
        $this->assertDatabaseMissing('coupon_usages', ['order_id' => $id]);
    }

    public function test_cod_updates_preserve_collection_time_and_protect_cancelled_and_refunded_orders(): void
    {
        $order = $this->line->order;
        $order->update(['payment_status' => 'pending']);
        $url = "/api/v1/admin/orders/$order->id/payment";
        $paid = ['payment_status' => 'paid'];
        $this->actingAs($this->buyer)->patchJson($url, $paid)->assertForbidden();
        $this->actingAs($this->admin)->patchJson($url, $paid)->assertOk();
        $collected = $order->refresh()->paid_at;
        $this->assertNotNull($collected);
        $this->travel(5)->minutes();
        $this->patchJson($url, $paid)->assertOk();
        $this->assertEquals($collected, $order->refresh()->paid_at);
        $this->patchJson($url, ['payment_status' => 'pending'])->assertOk();
        $this->assertNull($order->refresh()->paid_at);
        $order->update(['status' => 'cancelled']);
        $this->patchJson($url, $paid)->assertUnprocessable();
        $order->update(['status' => 'delivered', 'payment_status' => 'refunded']);
        $this->patchJson($url, $paid)->assertUnprocessable();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'payment_status' => 'refunded']);
    }
}
