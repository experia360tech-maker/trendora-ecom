<?php

namespace App\Services;

use App\Http\Requests\ProductSearchRequest;
use App\Models\Category;
use App\Models\VendorProfile;
use App\Support\ArrivalWindow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductSearch
{
    public const SORTS = ['relevance', 'newest', 'oldest', 'price_asc', 'price_desc', 'name', 'name_desc', 'rating', 'most_reviewed', 'discount'];

    public function apply(Builder $query, ProductSearchRequest $request): Builder
    {
        $filters = $request->validated();
        $search = $filters['search'] ?? '';
        $sort = $filters['sort'] ?? ($search === '' ? 'newest' : 'relevance');
        if ($search !== '') {
            $this->search($query, $search, $sort === 'relevance');
        }

        $comparisons = [
            'vendor_id' => ['vendor_id', '='],
            'min_price' => ['price', '>='],
            'max_price' => ['price', '<='],
            'min_rating' => ['rating_avg', '>='],
        ];
        foreach ($comparisons as $key => [$column, $operator]) {
            if (isset($filters[$key])) {
                $query->where($column, $operator, $filters[$key]);
            }
        }
        foreach (['size', 'color'] as $option) {
            if (! empty($filters[$option])) {
                $query->whereIn(DB::raw("lower(variant_$option)"), array_map('mb_strtolower', $filters[$option]));
            }
        }
        if ($request->boolean('in_stock')) {
            $query->where('stock', '>', 0);
        }
        if ($request->boolean('on_sale') || ($filters['min_discount'] ?? 0) > 0) {
            $query->whereColumn('compare_at_price', '>', 'price');
        }
        if (($filters['min_discount'] ?? 0) > 0) {
            // Compare whole cents and basis points so exact discounts survive floating-point storage.
            $payable = 10000 - (int) round((float) $filters['min_discount'] * 100);
            $query->whereRaw('ROUND(price * 100) * 10000 <= ROUND(compare_at_price * 100) * ?', [$payable]);
        }
        if ($request->boolean('new_only')) {
            // Use the same request clock as ProductResource, including at the expiry boundary.
            $window = ArrivalWindow::current(request());
            $query->where('created_at', '>', $window->cutoff)->where('created_at', '<=', $window->now);
        }

        match ($sort) {
            'price_asc' => $query->orderBy('price'),
            'price_desc' => $query->orderByDesc('price'),
            'name' => $query->orderBy('name'),
            'name_desc' => $query->orderByDesc('name'),
            'rating' => $query->orderByDesc('rating_avg')->orderByDesc('rating_count'),
            'most_reviewed' => $query->orderByDesc('rating_count')->orderByDesc('rating_avg'),
            'discount' => $query->orderByRaw('CASE WHEN compare_at_price > price THEN 1.0 - price * 1.0 / compare_at_price ELSE 0 END DESC'),
            'oldest' => $query->oldest(),
            default => $query->latest(),
        };

        return $query->orderByDesc('id');
    }

    private function search(Builder $query, string $search, bool $rank): void
    {
        $phrase = mb_strtolower($search);
        $terms = array_unique(preg_split('/\s+/u', $phrase, -1, PREG_SPLIT_NO_EMPTY));
        if (count($terms) > 10) {
            throw ValidationException::withMessages(['search' => 'Search with up to 10 distinct words.']);
        }

        foreach ($terms as $term) {
            $pattern = '%'.$this->escape($term).'%';
            $query->where(function (Builder $match) use ($pattern): void {
                $match->whereRaw("lower(name) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("lower(description) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("lower(variant_color) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("lower(variant_size) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereIn('category_id', Category::select('id')->whereRaw("lower(name) LIKE ? ESCAPE '!'", [$pattern]))
                    ->orWhereIn('vendor_id', VendorProfile::select('user_id')->whereRaw("lower(business_name) LIKE ? ESCAPE '!'", [$pattern]));
            });
        }

        if ($rank) {
            $literal = $this->escape($phrase);
            $query->orderByRaw("CASE WHEN lower(name) = ? THEN 0
                WHEN lower(name) LIKE ? ESCAPE '!' THEN 1
                WHEN lower(name) LIKE ? ESCAPE '!' THEN 2 ELSE 3 END", [$phrase, $literal.'%', '%'.$literal.'%']);
        }
    }

    private function escape(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }
}
