<?php

namespace App\Http\Requests;

use App\Services\ProductSearch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductSearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['size', 'color'] as $option) {
            if (is_string($this->input($option))) {
                $this->merge([$option => [$this->input($option)]]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:255'],
            'vendor_id' => ['nullable', 'integer', 'min:1'],
            'min_price' => ['nullable', 'numeric', 'between:0,99999999.99'],
            'max_price' => ['nullable', 'numeric', 'between:0,99999999.99', Rule::when($this->filled('min_price'), 'gte:min_price')],
            'min_rating' => ['nullable', 'numeric', 'between:0,5'],
            'in_stock' => ['nullable', 'boolean'],
            'on_sale' => ['nullable', 'boolean'],
            'min_discount' => ['nullable', 'numeric', 'decimal:0,2', 'between:0,100'],
            'new_only' => ['nullable', 'boolean'],
            'size' => ['nullable', 'array', 'list', 'max:20'],
            'size.*' => ['required', 'string', 'max:40'],
            'color' => ['nullable', 'array', 'list', 'max:20'],
            'color.*' => ['required', 'string', 'max:40'],
            'sort' => ['nullable', Rule::in(ProductSearch::SORTS)],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
