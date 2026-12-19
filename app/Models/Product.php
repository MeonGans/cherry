<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'quantity', 'value', 'image_path'];

    protected static function booted(): void
    {
        // Also protects route binding, bulk edits and both public catch handlers.
        if (\Illuminate\Support\Facades\Schema::hasColumn('products', 'stars_event_id')) {
            static::addGlobalScope('camp', fn ($query) => $query->whereNull('stars_event_id'));
        }
    }

    public function getImageUrlAttribute(): string
    {
        return asset($this->imagePath());
    }

    public function imagePath(): string
    {
        if ($this->image_path) {
            return $this->image_path;
        }

        foreach (['png', 'jpg', 'jpeg'] as $extension) {
            $path = "fort/images/products/{$this->id}.{$extension}";

            if (file_exists(public_path($path))) {
                return $path;
            }
        }

        return 'assets/images/file-preview.svg';
    }
}
