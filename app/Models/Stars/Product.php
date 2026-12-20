<?php

namespace App\Models\Stars;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class Product extends Model
{
    protected $table = 'stars_products';

    // Finished allocations retain their closing quantities for history, but no longer reserve units.
    public static function catalog(SchoolClass $class): Builder
    {
        $reserved = $class->rows('product_allocations')
            ->whereColumn('product_id', 'stars_products.id')
            ->whereIn('event_id', $class->rows('wheel_events')->where('status', '<>', 'finished')->select('id'))
            ->selectRaw('COALESCE(SUM(quantity), 0)');

        return static::where('class_id', $class->class_id)->select('stars_products.*')
            ->selectSub($reserved, 'reserved')->orderBy('name')->orderBy('id');
    }

    public function getImageUrlAttribute(): string
    {
        return asset($this->image_path ?: 'assets/images/file-preview.svg');
    }

    public function getThumbnailUrlAttribute(): string
    {
        return str_starts_with((string) $this->image_path, 'assets/stars/wheel-prizes/')
            ? asset(str_replace('/images/', '/thumbs/', $this->image_path)) : $this->image_url;
    }
}
