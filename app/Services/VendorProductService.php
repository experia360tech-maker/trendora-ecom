<?php

namespace App\Services;

use App\Enums\ProductStatus;
use App\Models\Product;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VendorProductService
{
    public function create(int $vendorId, array $data): Product
    {
        return Product::create([
            ...$this->options($data, $vendorId),
            'vendor_id' => $vendorId,
            'status' => ProductStatus::Pending,
        ]);
    }

    public function options(array $data, int $vendorId, ?Product $item = null): array
    {
        if (! array_intersect(['variant_group', 'variant_color', 'variant_size', 'sku'], array_keys($data))) {
            return $data;
        }
        $group = array_key_exists('variant_group', $data) ? $data['variant_group'] : $item?->variant_group;
        $size = array_key_exists('variant_size', $data) ? $data['variant_size'] : $item?->variant_size;
        $color = array_key_exists('variant_color', $data) ? $data['variant_color'] : $item?->variant_color;
        $sku = array_key_exists('sku', $data) ? $data['sku'] : $item?->sku;
        if ($group !== null) {
            if (blank($sku) || (blank($size) && blank($color))) {
                throw ValidationException::withMessages(['variant_group' => 'Supply a SKU and a size or color.']);
            }
            if (Product::withTrashed()->where('vendor_id', $vendorId)->where('variant_group', $group)->where('variant_size', $size ?? '')->where('variant_color', $color ?? '')->when($item, fn ($q) => $q->whereKeyNot($item->id))->exists()) {
                throw ValidationException::withMessages(['variant_group' => 'This combination already exists.']);
            }
        }
        $data['variant_size'] = $group === null ? '' : ($size ?? '');
        $data['variant_color'] = $group === null ? '' : ($color ?? '');

        return $data;
    }

    public static function creationRules(int $vendorId): array
    {
        return [
            'variant_group' => ['nullable', 'required_with:variant_size,variant_color', 'string', 'max:80'],
            'variant_size' => ['nullable', 'string', 'max:40'],
            'variant_color' => ['nullable', 'string', 'max:40'],
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'name' => ['required', 'string', 'max:255'],
            'sku' => [
                'nullable', 'string', 'max:100',
                Rule::unique('products', 'sku')->where('vendor_id', $vendorId),
            ],
            'description' => ['nullable', 'string', 'max:10000'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'compare_at_price' => ['nullable', 'numeric', 'gte:price', 'max:99999999.99'],
            'stock' => ['required', 'integer', 'min:0', 'max:1000000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
