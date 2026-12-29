<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\BannerResource;
use App\Models\Banner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class BannerController
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['type' => ['sometimes', Rule::in(Banner::TYPES)]]);
        $banners = Banner::published()
            ->when($request->type, fn ($query, $type) => $query->where('type', $type))
            ->orderBy('sort_order')->orderBy('id')->get();

        return BannerResource::collection($banners)->response()->header('Cache-Control', 'no-store');
    }

    public function track(Request $request, int $banner): Response
    {
        $event = $request->validate(['event' => ['required', 'in:impression,click']])['event'];
        $updated = Banner::published()->whereKey($banner)
            ->when($event === 'click', fn ($query) => $query->where('target_type', '!=', 'none'))
            ->increment($event === 'click' ? 'clicks' : 'impressions');
        abort_unless($updated, 404);

        return response()->noContent();
    }
}
