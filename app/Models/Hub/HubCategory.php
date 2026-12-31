<?php

namespace App\Models\Hub;

use App\Models\Concerns\UsesLandlordDatabase;
use Illuminate\Database\Eloquent\Model;

/** A training category on /partners/training, shown in `sort` order. */
class HubCategory extends Model
{
    use UsesLandlordDatabase;

    protected $table = 'hub_categories';

    protected $fillable = ['name', 'slug', 'sort'];

    public function materials()
    {
        return $this->hasMany(HubMaterial::class, 'category_id');
    }

    public static function ordered()
    {
        return static::query()->orderBy('sort')->orderBy('name')->get();
    }
}
