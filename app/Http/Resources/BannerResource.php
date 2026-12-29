<?php

namespace App\Http\Resources;

use App\Services\ProductImageStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BannerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'type' => $this->type, 'title' => $this->title,
            'subtitle' => $this->subtitle, 'cta' => $this->cta,
            'target_type' => $this->target_type, 'target_value' => $this->target_value,
            'desktop_image' => ProductImageStorage::url($this->desktop_path),
            'mobile_image' => ProductImageStorage::url($this->mobile_path),
            'sort_order' => $this->sort_order,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            $this->mergeWhen($request->routeIs('admin.banners.*'), [
                'is_active' => $this->is_active,
                'impressions' => $this->impressions,
                'clicks' => $this->clicks,
                'ctr_percent' => $this->impressions ? round(100 * $this->clicks / $this->impressions, 2) : 0,
            ]),
        ];
    }
}
