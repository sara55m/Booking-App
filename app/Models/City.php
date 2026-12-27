<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class City extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'country_id',
        'is_active',
        'is_featured',
        'description',
        'latitude',
        'longitude',
    ];

    protected $casts=[
        'is_active'=>'boolean',
        'is_featured'=>'boolean',
        'latitude'=>'decimal:2',
        'longitude'=>'decimal:2'
    ];

    public function images(){
        return $this->hasMany(CityImage::class);
    }

    public function coverImage()
    {
        return $this->hasOne(CityImage::class)
        ->where('is_cover', true);
    }

    public function properties()
    {
        return $this->hasMany(Property::class);
    }

    public function country()
    {
        return $this->belongsTo(Country::class);
    }

    public function travelCategories()
    {
        return $this->belongsToMany(TravelCategory::class,'city_travel_category');
    }
}
