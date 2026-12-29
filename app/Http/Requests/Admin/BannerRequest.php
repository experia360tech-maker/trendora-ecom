<?php

namespace App\Http\Requests\Admin;

use App\Models\Banner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BannerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->isSuperAdmin();
    }

    public function rules(): array
    {
        $presence = $this->route('banner') ? ['sometimes', 'required'] : ['required'];
        $image = ['sometimes', 'file', 'max:2048', 'mimes:jpeg,jpg,png,webp'];

        return [
            'title' => [...$presence, 'string', 'max:150'],
            'type' => [...$presence, Rule::in(Banner::TYPES)],
            'subtitle' => ['nullable', 'string', 'max:255'],
            'cta' => ['nullable', 'string', 'max:60'],
            'target_type' => ['sometimes', 'required', Rule::in(Banner::TARGETS)],
            'target_value' => ['nullable', 'string', 'max:2048'],
            'starts_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
            'ends_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
            'sort_order' => ['sometimes', 'integer', 'between:0,1000000'],
            'is_active' => ['sometimes', 'boolean'],
            'desktop_image' => $image,
            'mobile_image' => $image,
            'remove_mobile' => ['sometimes', 'boolean'],
        ];
    }
}
