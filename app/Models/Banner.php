<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Banner extends Model
{
    use HasFactory;

    public const TYPES = ['hero', 'promotion', 'category', 'new_arrivals', 'featured_collection', 'flash_sale', 'announcement'];

    public const TARGETS = ['none', 'product', 'category', 'vendor', 'latest_arrivals', 'products', 'custom'];

    protected $fillable = ['type', 'title', 'subtitle', 'cta', 'target_type', 'target_value', 'sort_order', 'is_active', 'starts_at', 'ends_at'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'impressions' => 'integer', 'clicks' => 'integer'];
    }

    public function scopePublished(Builder $query): Builder
    {
        $now = now();

        return $query->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->where(fn (Builder $q) => $q->where('target_type', '!=', 'product')->orWhereIn('target_value', Product::visible()->select('slug')))
            ->where(fn (Builder $q) => $q->where('target_type', '!=', 'category')->orWhereIn('target_value', Category::active()->select('slug')))
            ->where(fn (Builder $q) => $q->where('target_type', '!=', 'vendor')->orWhereIn('target_value', self::vendors()->select('id')));
    }

    public static function vendors(): Builder
    {
        return User::where('role', 'vendor')->where('is_active', true)
            ->whereHas('vendorProfile', fn (Builder $q) => $q->where('status', 'approved'));
    }
}
