<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private User $seller;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buyer = User::factory()->state(['is_active' => true])->create();

        $this->seller = User::factory()->state(['is_active' => true])->create(['role' => 'vendor']);
        $this->seller->vendorProfile()->create(['business_name' => 'Shop', 'status' => 'approved']);
        $category = DB::table('categories')->insertGetId(['name' => 'Clothes', 'slug' => 'clothes']);
        $this->product = Product::create(['category_id' => $category, 'vendor_id' => $this->seller->id, 'name' => 'Shirt', 'sku' => 'RED', 'price' => 50, 'stock' => 3, 'status' => 'active']);
    }

    private function product(string $name, array $attributes = []): Product
    {
        return Product::create($attributes + ['category_id' => $this->product->category_id, 'vendor_id' => $this->seller->id, 'name' => $name, 'price' => 60, 'stock' => 2, 'status' => 'active']);
    }

    public function test_search_prioritizes_exact_then_prefix_and_substring_over_other_fields(): void
    {
        $this->freezeTime();
        $this->product->update(['sku' => 'INTERNAL-402']);
        $prefix = $this->product('Shirt dress');
        $contains = $this->product('Linen shirt');
        $other = $this->product('Top', ['description' => 'Collared shirt']);
        $this->product('Secret shirt', ['status' => 'pending']);
        $this->product('Hidden', ['is_active' => false, 'description' => 'shirt']);
        $response = $this->getJson('/api/v1/products?search=SHIRT')->assertOk();
        $this->assertSame([$this->product->id, $prefix->id, $contains->id, $other->id], array_column($response->json('data'), 'id'));
        $this->getJson('/api/v1/products?search=internal-402')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/products?search=shirt&sort=price_desc')->assertJsonPath('data.0.id', $other->id);
    }

    public function test_multiword_search_combines_public_fields_and_treats_wildcards_literally(): void
    {
        $item = $this->product('Tunic', ['description' => '100% cotton _!', 'variant_color' => 'Blue', 'variant_size' => 'XL']);
        $this->product('Tunic', ['description' => '100x cotton A!']);
        $this->getJson('/api/v1/products?search=shop+clothes+blue+cotton+xl')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $item->id);
        foreach (['100%', '_!'] as $term) {
            $this->getJson('/api/v1/products?search='.rawurlencode($term))->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $item->id);
        }
        $this->getJson('/api/v1/products?search=0')->assertJsonCount(2, 'data');
        $this->seller->vendorProfile()->update(['status' => 'rejected']);
        $this->getJson('/api/v1/products?search=shop')->assertJsonCount(0, 'data');
    }

    public function test_option_stock_price_and_rating_filters_apply_to_the_same_visible_variant(): void
    {
        $parent = Category::create(['name' => 'Fashion']);
        $this->product->category->update(['parent_id' => $parent->id]);
        $attributes = ['variant_group' => 'tee', 'variant_size' => 'XL', 'variant_color' => 'Blue'];
        $match = $this->product('Tee', $attributes);
        $match->forceFill(['rating_avg' => 4.5, 'rating_count' => 3])->save();
        $this->product('Tee', ['variant_size' => 'S'] + $attributes);
        $this->product('Tee', ['variant_color' => 'Red'] + $attributes);
        $this->product('Tee', ['variant_size' => 'M', 'stock' => 0] + $attributes);
        $url = '/api/v1/products?category=fashion&vendor_id='.$this->seller->id.'&size[]=xl&size[]=m&color=blue';
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($url.'&in_stock=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $match->id);
        $this->getJson($url.'&min_price=60&max_price=60&min_rating=4.5')->assertJsonCount(1, 'data');
        $this->getJson($url.'&max_price=0')->assertJsonCount(0, 'data');
        $parent->update(['is_active' => false]);
        $this->getJson('/api/v1/products?search=tee&color=Blue')->assertJsonCount(0, 'data');
    }

    public function test_sale_discount_and_new_arrivals_use_inclusive_prices_and_configured_cutoff(): void
    {
        $this->freezeTime();
        $this->product->forceFill(['price' => 80, 'compare_at_price' => 100, 'created_at' => now()->subDays(14)])->save();
        $half = $this->product('Half price', ['price' => 10, 'compare_at_price' => 20]);
        $this->product('Regular', ['compare_at_price' => 60]);
        $this->product('Full price');
        $this->getJson('/api/v1/products?on_sale=1&sort=discount')->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $half->id)->assertJsonPath('data.1.id', $this->product->id);
        $this->getJson('/api/v1/products?min_discount=20')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/products?min_discount=20.01')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/products?new_only=1&on_sale=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_new', true);
        $this->getJson('/api/v1/products?on_sale=0')->assertJsonCount(4, 'data');
    }

    public function test_discount_cutoff_includes_exact_fractional_prices(): void
    {
        $this->product->update(['price' => 0.07, 'compare_at_price' => 0.10]);
        $this->getJson('/api/v1/products?min_discount=30')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/products?min_discount=30.01')->assertJsonCount(0, 'data');
    }

    public function test_pagination_keeps_filters_and_sorts_equal_prices_by_id(): void
    {
        $this->freezeTime();
        $older = $this->product('Canvas bag', ['variant_color' => 'Blue']);
        $newer = $this->product('Travel bag', ['variant_color' => 'Blue']);
        $first = $this->getJson('/api/v1/products?search=bag&color=blue&sort=price_asc&per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $newer->id);
        $this->getJson($first->json('links.next'))->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $older->id);
        $older->forceFill(['rating_avg' => 4, 'rating_count' => 7, 'created_at' => now()->subDays(3)])->save();
        $newer->forceFill(['rating_avg' => 5, 'rating_count' => 1])->save();
        foreach (['oldest' => $older, 'most_reviewed' => $older, 'name' => $older, 'rating' => $newer, 'newest' => $newer, 'name_desc' => $newer] as $sort => $expected) {
            $this->getJson('/api/v1/products?search=bag&sort='.$sort)->assertJsonPath('data.0.id', $expected->id);
        }
    }

    public function test_invalid_catalog_filters_return_422(): void
    {
        $this->getJson('/api/v1/products?sort=unknown&min_price=10&max_price=2&min_rating=6&per_page=0&page=-1&min_discount=101&in_stock=maybe&search[]=shirt&size[][]=M')
            ->assertUnprocessable()->assertJsonValidationErrors(['sort', 'max_price', 'min_rating', 'per_page', 'page', 'min_discount', 'in_stock', 'search', 'size.0']);
        $this->getJson('/api/v1/products?search=one+two+three+four+five+six+seven+eight+nine+ten+eleven')
            ->assertUnprocessable()->assertJsonValidationErrors('search');
    }

    public function test_history_is_private_ordered_and_clearable(): void
    {
        $url = '/api/v1/recently-viewed';
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($this->seller)->getJson($url)->assertForbidden();
        $this->actingAs($this->buyer);
        $second = $this->product('Second');
        foreach ([$this->product, $second, $this->product] as $product) {
            $this->postJson($url, ['product_id' => $product->id])->assertNoContent();
        }
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $this->product->id)->assertJsonMissingPath('data.0.sku');
        $this->actingAs(User::factory()->create()->refresh())->getJson($url)->assertJsonCount(0, 'data');
        $this->deleteJson("$url/{$second->id}")->assertNoContent();
        $this->actingAs($this->buyer)->getJson($url)->assertJsonCount(2, 'data');
        $this->deleteJson("$url/{$second->id}")->assertNoContent();
        $this->getJson($url)->assertJsonCount(1, 'data');
        $this->deleteJson($url)->assertNoContent();
        $this->getJson($url)->assertJsonCount(0, 'data');
    }

    public function test_history_caps_distinct_views_and_filters_hidden_products(): void
    {
        $url = '/api/v1/recently-viewed';
        $this->actingAs($this->buyer);
        for ($i = 0; $i < 21; $i++) {
            $item = $this->product("item $i");
            $this->postJson($url, ['product_id' => $item->id])->assertNoContent();
        }
        $this->assertDatabaseCount('recent_product_views', 20);
        $this->getJson($url.'?limit=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $item->id);
        $item->update(['is_active' => false]);
        $this->getJson($url)->assertJsonCount(19, 'data');
        $this->postJson($url, ['product_id' => $item->id])->assertNotFound();
        $this->getJson($url.'?limit=21')->assertUnprocessable();
    }

    public function test_related_products_prioritize_price_and_exclude_sibling_options(): void
    {
        $this->product->update(['variant_group' => 'shirt']);
        $near = $this->product('Similar', ['price' => 51]);
        $this->product('Expensive', ['price' => 100]);
        $this->product('Sibling', ['variant_group' => 'shirt', 'variant_size' => 'XL', 'price' => 50]);
        $this->product('Sold out', ['stock' => 0]);
        $this->product('Hidden', ['status' => 'pending']);
        $url = '/api/v1/products/shirt/recommendations';
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $near->id);
        $this->getJson($url.'?limit=1')->assertJsonCount(1, 'data');
        $this->product->update(['is_active' => false]);
        $this->getJson($url)->assertNotFound();
    }

    public function test_recommendations_use_only_current_customers_interests_with_fallback(): void
    {
        $url = '/api/v1/recommendations';
        $match = $this->product('Jeans');
        $category = DB::table('categories')->insertGetId(['name' => 'Tools', 'slug' => 'tools']);
        $fallback = $this->product('Drill', ['category_id' => $category]);
        $fallback->forceFill(['rating_avg' => 5, 'rating_count' => 10])->save();
        $this->product('No stock', ['stock' => 0]);
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($this->seller)->getJson($url)->assertForbidden();
        $this->actingAs($this->buyer)->getJson($url)->assertJsonPath('data.0.id', $fallback->id);
        $this->postJson('/api/v1/recently-viewed', ['product_id' => $this->product->id])->assertNoContent();
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $match->id)->assertJsonMissingPath('data.0.rejection_reason');
        $this->deleteJson('/api/v1/recently-viewed')->assertNoContent();
        $this->postJson('/api/v1/wishlist', ['product_id' => $this->product->id])->assertSuccessful();
        $this->getJson($url.'?limit=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $match->id);
        $this->getJson($url.'?limit=0')->assertUnprocessable();
        $this->actingAs(User::factory()->create()->refresh())->getJson($url)->assertJsonPath('data.0.id', $fallback->id);
    }

    public function test_latest_arrivals_and_badges_share_creation_cutoff(): void
    {
        $this->freezeSecond();
        $this->product->forceFill(['created_at' => now()->subDays(14)])->save();
        $recent = $this->product('Recent');
        $recent->forceFill(['created_at' => now()->subDays(14)->addSecond()])->save();
        $latest = $this->product('Latest');
        $this->product('Hidden', ['status' => 'pending']);
        $this->product('Future')->forceFill(['created_at' => now()->addDay()])->save();
        $url = '/api/v1/latest-arrivals';
        $this->getJson($url)->assertOk()->assertJsonPath('duration_days', 14)->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $latest->id)->assertJsonPath('data.1.id', $recent->id)->assertJsonPath('data.1.is_new', true);
        $this->getJson($url.'?category=clothes&per_page=1&page=2')->assertJsonPath('data.0.id', $recent->id)->assertJsonPath('meta.total', 2);
        $this->getJson($url.'?category=missing')->assertJsonCount(0, 'data');
        $this->getJson($url.'?per_page=51')->assertUnprocessable();
        $this->getJson('/api/v1/products/shirt')->assertJsonPath('data.is_new', false);
        $this->getJson('/api/v1/products?search=Recent')->assertJsonPath('data.0.is_new', true);
        $this->travel(1)->second();
        $this->getJson('/api/v1/products/recent')->assertJsonPath('data.is_new', false);
    }

    public function test_only_super_admin_can_change_arrival_duration(): void
    {
        $settings = '/api/v1/admin/settings/latest-arrivals';
        $this->product->forceFill(['created_at' => now()->subDays(8)])->save();
        $this->getJson($settings)->assertUnauthorized();
        $this->actingAs($this->buyer)->getJson($settings)->assertForbidden();
        $this->actingAs($this->seller)->putJson($settings, ['duration_days' => 7])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'super_admin', 'is_active' => true]));
        $this->getJson($settings)->assertJsonPath('data.duration_days', 14);
        foreach ([0, 366, 1.5] as $days) {
            $this->putJson($settings, ['duration_days' => $days])->assertJsonValidationErrors('duration_days');
        }
        $this->putJson($settings, ['duration_days' => 7])->assertOk()->assertJsonPath('data.duration_days', 7);
        auth()->forgetGuards();
        $this->getJson('/api/v1/latest-arrivals')->assertJsonPath('duration_days', 7)->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/products/shirt')->assertJsonPath('data.is_new', false);
    }

    public function test_catalog_keeps_working_during_arrival_settings_rollout(): void
    {
        Schema::shouldReceive('hasTable')->with('arrival_settings')->andReturn(false);
        $this->getJson('/api/v1/latest-arrivals')->assertOk()->assertJsonPath('duration_days', 14)->assertJsonPath('data.0.is_new', true);
        $this->getJson('/api/v1/products/shirt')->assertOk()->assertJsonPath('data.is_new', true);
        $this->actingAs(User::factory()->create(['role' => 'super_admin', 'is_active' => true]))
            ->putJson('/api/v1/admin/settings/latest-arrivals', ['duration_days' => 30])->assertStatus(503);
    }

    public function test_admin_controls_category_order_and_inherited_visibility(): void
    {
        $this->get('/admin/categories')->assertOk()->assertSee('Admin sign in')->assertHeaderMissing('Set-Cookie');
        $root = Category::create(['name' => 'Fashion', 'sort_order' => 2]);
        $other = Category::create(['name' => 'Accessories', 'sort_order' => 1]);
        $child = $this->product->category;
        $child->update(['parent_id' => $root->id]);
        $url = '/api/v1/admin/categories/';
        $this->actingAs($this->buyer)->patchJson($url.$root->id, ['is_active' => false])->assertForbidden();
        $this->actingAs($this->seller)->patchJson($url.$root->id, ['sort_order' => 0])->assertForbidden();
        $admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->actingAs($admin)->patchJson($url.$root->id, ['sort_order' => -1])->assertUnprocessable();
        $this->patchJson($url.$root->id, ['sort_order' => 0])->assertOk();
        $this->getJson('/api/v1/categories')->assertJsonPath('data.0.id', $root->id);
        $this->patchJson($url.$root->id, ['is_active' => false])->assertOk();
        $this->getJson($url.$child->id)->assertJsonPath('data.is_active', true)->assertJsonPath('data.is_visible', false);
        $this->getJson('/api/v1/categories/clothes')->assertNotFound();
        $this->getJson('/api/v1/products/shirt')->assertNotFound();
        $this->getJson('/api/v1/latest-arrivals')->assertJsonCount(0, 'data');
        $this->actingAs($this->buyer)->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertUnprocessable();
        $this->actingAs($admin)->patchJson($url.$root->id, ['is_active' => true])->assertOk();
        $this->getJson('/api/v1/products/shirt')->assertOk();
        $this->patchJson($url.$child->id, ['is_active' => false])->assertOk();
        $this->getJson('/api/v1/categories/fashion')->assertJsonCount(0, 'data.children');
        $this->getJson('/api/v1/products?category=fashion')->assertJsonCount(0, 'data');
    }
}
