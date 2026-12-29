<?php

namespace App\Http\Controllers\Api\V1\Vendor;

use App\Enums\ProductStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\StoreProductRequest;
use App\Http\Requests\Vendor\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\ProductCsvImport;
use App\Services\VendorProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function __construct(private VendorProductService $products) {}

    private function findOwned(Request $request, string $id): Product
    {
        // Other vendors' products return 404, so their existence is not leaked
        return Product::where('vendor_id', $request->user()->id)->findOrFail($id);
    }

    public function index(Request $request)
    {
        $products = Product::with('category')
            ->where('vendor_id', $request->user()->id)
            ->when($request->search, fn ($q, $s) => $q->where('name', 'like', "%{$s}%"))
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->category_id))
            ->latest()
            ->paginate(min($request->integer('per_page', 15), 100));

        return ProductResource::collection($products);
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $product = $this->products->create($request->user()->id, $request->validated());

        return (new ProductResource($product->load('category')))
            ->response()
            ->setStatusCode(201);
    }

    public function import(Request $request, ProductCsvImport $import): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:1024', 'extensions:csv', 'mimes:csv,txt']]);
        $ids = $import->import($request->file('file'), $request->user()->id);

        return response()->json(['data' => ['created' => count($ids), 'product_ids' => $ids]], 201);
    }

    public function show(Request $request, string $product)
    {
        return new ProductResource($this->findOwned($request, $product)->load('category'));
    }

    public function update(UpdateProductRequest $request, string $product)
    {
        $item = $this->findOwned($request, $product);
        $data = $this->products->options($request->validated(), $request->user()->id, $item);

        // Editing a rejected product sends it back for review
        if ($item->status === ProductStatus::Rejected) {
            $data['status'] = ProductStatus::Pending;
            $data['rejection_reason'] = null;
        }

        $item->update($data);

        return new ProductResource($item->load('category'));
    }

    public function destroy(Request $request, string $product): JsonResponse
    {
        $this->findOwned($request, $product)->delete();

        return response()->json(['message' => 'Product deleted.']);
    }
}
