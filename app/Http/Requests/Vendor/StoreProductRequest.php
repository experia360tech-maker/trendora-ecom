<?php

namespace App\Http\Requests\Vendor;

use App\Services\VendorProductService;
use Illuminate\Foundation\Http\FormRequest;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return VendorProductService::creationRules($this->user()->id);
    }
}
