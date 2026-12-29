<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BannerRequest;
use App\Http\Resources\BannerResource;
use App\Models\Banner;
use App\Models\Category;
use App\Models\Product;
use App\Services\ProductImageStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BannerController extends Controller
{
    public function __construct(private ProductImageStorage $images) {}

    public function index(): AnonymousResourceCollection
    {
        return BannerResource::collection(Banner::orderBy('sort_order')->orderBy('id')->get());
    }

    public function show(Banner $banner): BannerResource
    {
        return new BannerResource($banner);
    }

    public function store(BannerRequest $request): BannerResource
    {
        return $this->save($request, null);
    }

    public function update(BannerRequest $request, int $banner): BannerResource
    {
        return $this->save($request, $banner);
    }

    private function save(BannerRequest $request, ?int $id): BannerResource
    {
        $data = $request->safe()->except(['desktop_image', 'mobile_image', 'remove_mobile']);
        foreach (['starts_at', 'ends_at'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = Carbon::parse($data[$key], config('shop.timezone'))->setTimezone(config('app.timezone'));
            }
        }
        $encoded = [];
        foreach (['desktop', 'mobile'] as $size) {
            if ($file = $request->file($size.'_image')) {
                $encoded[$size.'_path'] = $this->images->encode($file->getContent());
            }
        }

        return DB::transaction(function () use ($request, $id, $data, $encoded): BannerResource {
            $banner = $id === null ? new Banner : Banner::lockForUpdate()->findOrFail($id);
            $banner->fill($data);
            if ($banner->type !== 'announcement' && ! $banner->desktop_path && ! isset($encoded['desktop_path'])) {
                throw ValidationException::withMessages(['desktop_image' => 'Choose a desktop image.']);
            }
            if ($banner->type === 'flash_sale' && ! $banner->ends_at) {
                throw ValidationException::withMessages(['ends_at' => 'Set an end time for the flash sale.']);
            }
            if ($banner->starts_at && $banner->ends_at && $banner->ends_at <= $banner->starts_at) {
                throw ValidationException::withMessages(['ends_at' => 'End time must follow start time.']);
            }
            $this->checkTarget($banner);

            $previous = [$banner->desktop_path, $banner->mobile_path];
            if ($request->boolean('remove_mobile')) {
                $banner->mobile_path = null;
            }
            foreach ($encoded as $column => $bytes) {
                $banner->{$column} = $this->images->store($bytes);
            }
            $banner->save();
            foreach (array_diff(array_filter($previous), [$banner->desktop_path, $banner->mobile_path]) as $path) {
                $this->images->removeIfUnused($path);
            }

            return new BannerResource($banner->refresh());
        });
    }

    private function checkTarget(Banner $banner): void
    {
        $value = $banner->target_value;
        $valid = match ($banner->target_type) {
            'category' => $value && Category::active()->where('slug', $value)->exists(),
            'product' => $value && Product::visible()->where('slug', $value)->exists(),
            'vendor' => $value && ctype_digit($value) && Banner::vendors()->whereKey($value)->exists(),
            'custom' => $value && str_starts_with($value, 'https://') && filter_var($value, FILTER_VALIDATE_URL) && ! str_contains($value, '\\') && ! parse_url($value, PHP_URL_USER),
            default => true,
        };
        if (! $valid) {
            throw ValidationException::withMessages(['target_value' => 'Choose a visible listing, category, approved vendor or valid HTTPS URL.']);
        }
        if (! in_array($banner->target_type, ['category', 'product', 'vendor', 'custom'], true)) {
            $banner->target_value = null;
        }
        if ($banner->cta && ($banner->target_type ?? 'none') === 'none') {
            throw ValidationException::withMessages(['cta' => 'Choose a destination for the button.']);
        }
    }

    public function status(Request $request, Banner $banner): BannerResource
    {
        $banner->update($request->validate(['is_active' => 'required|boolean']));

        return new BannerResource($banner->refresh());
    }

    public function reorder(Request $request): Response
    {
        $ids = $request->validate(['ids' => 'required|array|list', 'ids.*' => 'required|integer|distinct'])['ids'];
        DB::transaction(function () use ($ids): void {
            $current = Banner::orderBy('id')->lockForUpdate()->pluck('id')->all();
            if (count($current) !== count($ids) || array_diff($current, $ids)) {
                throw ValidationException::withMessages(['ids' => 'Reload and include every banner exactly once.']);
            }
            foreach ($ids as $position => $id) {
                Banner::whereKey($id)->update(['sort_order' => $position]);
            }
        });

        return response()->noContent();
    }

    public function destroy(int $banner): Response
    {
        DB::transaction(function () use ($banner): void {
            $item = Banner::lockForUpdate()->findOrFail($banner);
            $item->delete();
            foreach (array_filter([$item->desktop_path, $item->mobile_path]) as $path) {
                $this->images->removeIfUnused($path);
            }
        });

        return response()->noContent();
    }
}
