<?php

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class BannerTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/v1/admin/banners';

    private const FEED = '/api/v1/banners';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.timezone' => 'Asia/Kolkata']);
        $this->admin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
    }

    public function test_preview_and_admin_pages_load_without_exposing_saved_records(): void
    {
        Banner::factory()->create(['title' => 'Private campaign']);
        $this->get('/admin/banners')->assertOk()->assertSee('Admin sign in')->assertDontSee('Private campaign');
        $this->get('/banners/preview')->assertOk()->assertSee('marketplace-banners.js')->assertDontSee('Private campaign');
        $this->getJson(self::FEED)->assertJsonCount(0, 'data');
    }

    public function test_product_and_vendor_banners_follow_catalog_availability(): void
    {
        $seller = User::factory()->create(['is_active' => true, 'role' => 'vendor']);
        $seller->vendorProfile()->create(['business_name' => 'Shop', 'status' => 'approved']);
        $category = Category::create(['name' => 'Tops', 'is_active' => true]);
        $product = Product::create(['name' => 'Silk top', 'price' => 200, 'vendor_id' => $seller->id, 'category_id' => $category->id, 'status' => 'active']);
        $this->actingAs($this->admin);
        foreach (['product' => $product->slug, 'vendor' => (string) $seller->id, 'custom' => 'https://example.com/sale'] as $type => $value) {
            $this->postJson(self::ADMIN, [
                'type' => 'announcement', 'title' => 'Sale', 'target_type' => $type,
                'target_value' => $value, 'is_active' => true,
            ])->assertCreated();
        }
        $this->getJson(self::FEED)->assertJsonCount(3, 'data');
        $product->delete();
        $this->getJson(self::FEED)->assertJsonCount(2, 'data');
        $seller->update(['is_active' => false]);
        $this->getJson(self::FEED)->assertJsonCount(1, 'data')->assertJsonPath('data.0.target_type', 'custom');
    }

    public function test_management_requires_super_admin(): void
    {
        $this->getJson(self::ADMIN)->assertUnauthorized();
        $buyer = User::factory()->create(['is_active' => true]);
        $this->actingAs($buyer)->postJson(self::ADMIN, ['title' => 'Sale', 'type' => 'announcement'])->assertForbidden();
        $this->getJson(self::ADMIN)->assertForbidden();
        $this->assertDatabaseCount('banners', 0);
    }

    public function test_images_are_encoded_replaced_and_removed_without_leaking_admin_fields(): void
    {
        $response = $this->actingAs($this->admin)->postJson(self::ADMIN, [
            'title' => 'Hero', 'type' => 'hero', 'target_type' => 'products', 'cta' => 'Browse',
            'desktop_image' => UploadedFile::fake()->image('banner.jpg', 80, 40),
            'mobile_image' => UploadedFile::fake()->image('mobile.png', 40, 80),
        ])->assertCreated()->assertJsonPath('data.is_active', false);
        $id = $response->json('data.id');
        $this->get($response->json('data.desktop_image'))->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertDatabaseCount('product_image_blobs', 2);
        $this->getJson(self::FEED)->assertJsonCount(0, 'data');
        $url = self::ADMIN.'/'.$id;
        $this->patchJson($url.'/status', ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
        $this->getJson(self::FEED.'?type=hero')->assertJsonPath('data.0.id', $id)->assertJsonMissingPath('data.0.clicks')->assertJsonMissingPath('data.0.is_active');
        $this->post($url, ['_method' => 'PATCH', 'desktop_image' => UploadedFile::fake()->image('second.png'), 'remove_mobile' => '1'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.mobile_image', null);
        $this->get($response->json('data.desktop_image'))->assertNotFound();
        $this->assertDatabaseCount('product_image_blobs', 1);
        $this->deleteJson($url)->assertNoContent();
        $this->assertDatabaseCount('product_image_blobs', 0);
        $this->assertDatabaseCount('banners', 0);
    }

    public function test_schedule_uses_shop_time_and_excludes_expired_events(): void
    {
        $this->travelTo(now()->parse('2027-01-01 04:29:59 UTC'));
        $id = $this->actingAs($this->admin)->postJson(self::ADMIN, [
            'title' => 'New year', 'type' => 'flash_sale', 'desktop_image' => UploadedFile::fake()->image('sale.png'),
            'target_type' => 'latest_arrivals', 'starts_at' => '2027-01-01 10:00:00', 'ends_at' => '2027-01-01 11:00:00', 'is_active' => true,
        ])->assertCreated()->json('data.id');
        $this->getJson(self::FEED)->assertJsonCount(0, 'data');
        $this->patchJson(self::ADMIN.'/'.$id, ['starts_at' => '2027-01-01 12:00:00'])->assertUnprocessable();
        $this->travel(1)->seconds();
        $this->getJson(self::FEED)->assertJsonCount(1, 'data');
        $event = self::FEED.'/'.$id.'/events';
        foreach (['impression', 'impression', 'click'] as $action) {
            $this->postJson($event, ['event' => $action])->assertNoContent();
        }
        $this->postJson($event, ['event' => 'invalid'])->assertUnprocessable();
        $this->getJson(self::ADMIN.'/'.$id)->assertJsonPath('data.ctr_percent', 50)->assertJsonPath('data.impressions', 2);
        $this->travel(1)->hours();
        $this->getJson(self::FEED)->assertJsonCount(0, 'data');
        $this->postJson($event, ['event' => 'click'])->assertNotFound();
    }

    public function test_reordering_is_atomic_and_filters_hidden_destinations(): void
    {
        $category = Category::create(['name' => 'Tops', 'is_active' => true]);
        $first = Banner::factory()->create(['is_active' => true, 'target_type' => 'category', 'target_value' => $category->slug]);
        $second = Banner::factory()->create(['is_active' => true]);
        $this->actingAs($this->admin)->putJson(self::ADMIN.'/reorder', ['ids' => [$second->id]])->assertUnprocessable();
        $this->putJson(self::ADMIN.'/reorder', ['ids' => [$second->id, $first->id]])->assertNoContent();
        $this->getJson(self::FEED)->assertJsonPath('data.0.id', $second->id)->assertJsonCount(2, 'data');
        $category->update(['is_active' => false]);
        $this->getJson(self::FEED)->assertJsonCount(1, 'data');
        $this->getJson(self::ADMIN)->assertJsonCount(2, 'data');
    }

    public function test_invalid_images_unsafe_links_and_missing_destinations_are_rejected(): void
    {
        $this->actingAs($this->admin);
        foreach (['hero', 'promotion', 'category', 'featured_collection', 'new_arrivals'] as $type) {
            $this->postJson(self::ADMIN, ['title' => 'Sale', 'type' => $type])->assertJsonValidationErrors('desktop_image');
        }
        $this->postJson(self::ADMIN, ['type' => 'hero', 'title' => 'Sale', 'desktop_image' => UploadedFile::fake()->createWithContent('bad.jpg', 'invalid')])->assertUnprocessable();
        foreach (['custom' => 'javascript:alert(1)', 'vendor' => '99', 'category' => 'missing', 'product' => 'missing'] as $type => $value) {
            $this->postJson(self::ADMIN, ['title' => 'Banner', 'type' => 'announcement', 'target_type' => $type, 'target_value' => $value])->assertJsonValidationErrors('target_value');
        }
        $this->assertDatabaseCount('banners', 0);
    }
}
