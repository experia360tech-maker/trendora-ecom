<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductImportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/vendor/products/import';

    private const HEADER = "category_id,name,sku,price,stock\n";

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seller = User::factory()->create(['is_active' => true, 'role' => 'vendor']);
        $this->seller->vendorProfile()->create(['business_name' => 'Shop', 'status' => 'approved']);
        DB::table('categories')->insert(['id' => 1, 'name' => 'Clothes', 'slug' => 'clothes']);
    }

    private function upload(string $csv): TestResponse
    {
        return $this->postJson(self::URL, ['file' => UploadedFile::fake()->createWithContent('products.csv', $csv)]);
    }

    public function test_template_creates_pending_variants_and_simple_products_for_the_authenticated_vendor(): void
    {
        $this->actingAs($this->seller);
        $csv = "\xEF\xBB\xBF".file_get_contents(base_path('postman/products.csv'));
        $ids = $this->upload($csv)->assertCreated()->assertJsonPath('data.created', 3)->json('data.product_ids');
        $this->assertCount(3, $ids);
        $this->assertDatabaseHas('products', ['id' => $ids[0], 'vendor_id' => $this->seller->id, 'status' => 'pending', 'variant_size' => 'S', 'description' => 'Cotton, regular fit']);
        $this->assertDatabaseHas('products', ['id' => $ids[1], 'variant_size' => 'M']);
        $this->assertDatabaseHas('products', ['id' => $ids[2], 'stock' => 0, 'is_active' => true, 'variant_group' => null]);
        $this->upload($csv)->assertUnprocessable()->assertJsonValidationErrors('rows.2.sku');
        $this->assertDatabaseCount('products', 3);
    }

    public function test_validation_errors_roll_back_valid_rows_and_identify_duplicate_skus_and_variants(): void
    {
        $this->actingAs($this->seller);
        $this->upload("category_id,name,sku,price,stock,variant_group,variant_size\n"
            ."1,Tee,ONE,25,2,tee,M\n1,Shirt,ONE,25,2,,\n1,Tee,TWO,25,1,tee,M\n"
            ."999,Bag,,-1,-1,,\n1,Hat,HAT,100,2,hats,\n")
            ->assertUnprocessable()->assertJsonValidationErrors([
                'rows.3.sku', 'rows.4.variant_group', 'rows.5.category_id', 'rows.5.sku',
                'rows.5.price', 'rows.5.stock', 'rows.6.variant_group',
            ]);
        $this->assertDatabaseCount('products', 0);
    }

    public function test_skus_are_scoped_to_the_vendor_and_zero_values_are_preserved(): void
    {
        $other = User::factory()->create(['role' => 'vendor']);
        Product::create(['name' => 'Other', 'category_id' => 1, 'vendor_id' => $other->id, 'sku' => 'A', 'price' => 1]);
        $this->actingAs($this->seller);
        $this->upload("name,category_id,sku,stock,price,is_active\r\n\r\nBag,1,A,0,0,0\r\n")->assertCreated();
        $this->assertDatabaseHas('products', ['vendor_id' => $this->seller->id, 'sku' => 'A', 'is_active' => false, 'price' => 0]);
    }

    public function test_only_approved_vendors_can_import(): void
    {
        $this->postJson(self::URL)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_active' => true]))->postJson(self::URL)->assertForbidden();
        $this->seller->vendorProfile()->update(['status' => 'pending']);
        $this->actingAs($this->seller)->postJson(self::URL)->assertForbidden();
    }

    public function test_upload_requires_a_csv_file_within_the_size_limit(): void
    {
        $this->actingAs($this->seller);
        $this->postJson(self::URL)->assertJsonValidationErrors('file');
        $this->postJson(self::URL, ['file' => UploadedFile::fake()->create('products.csv', 1025, 'text/csv')])->assertJsonValidationErrors('file');
        $this->postJson(self::URL, ['file' => UploadedFile::fake()->createWithContent('items.txt', self::HEADER.'1,Bag,A,2,1')])->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('products', 0);
    }

    public static function invalidFiles(): array
    {
        return [
            'missing column' => ["name,price\nBag,1"],
            'duplicate column' => ["category_id,name,sku,price,stock,name\n"],
            'ownership override' => ["category_id,name,sku,price,stock,vendor_id\n1,Bag,A,5,1,2"],
            'status override' => ["category_id,name,sku,price,stock,status\n1,Bag,A,5,1,active"],
            'header alone' => [self::HEADER],
            'incorrect column count' => [self::HEADER.'1,Bag,A,2'],
            'invalid encoding' => [self::HEADER."1,Bag,\xff,2,1"],
            'too many records' => [self::HEADER.str_repeat("1,Bag,A,2,1\n", 101)],
        ];
    }

    #[DataProvider('invalidFiles')]
    public function test_invalid_files_are_rejected_with_422(string $csv): void
    {
        $this->actingAs($this->seller);
        $this->upload($csv)->assertUnprocessable();
        $this->assertDatabaseCount('products', 0);
    }
}
