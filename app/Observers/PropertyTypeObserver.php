<?php

namespace App\Observers;

use App\Models\PropertyType;
use Illuminate\Support\Facades\Cache;

class PropertyTypeObserver
{

    private function clearCache(PropertyType $propertyType): void
    {
        Cache::forget('cache_versions:home:property-types'); 
        Cache::forget('cache_versions:properties'); // searches filtered by type

        // details pages of properties with this type
        $propertyType->properties()->pluck('id')
            ->each(fn ($id) => Cache::forget("property:{$id}"));
    }
    /**
     * Handle the PropertyType "created" event.
     */
    public function created(PropertyType $propertyType): void
    {
        $this->clearCache($propertyType);
    }

    /**
     * Handle the PropertyType "updated" event.
     */
    public function updated(PropertyType $propertyType): void
    {
        $this->clearCache($propertyType);
    }

    /**
     * Handle the PropertyType "deleted" event.
     */
    public function deleted(PropertyType $propertyType): void
    {
        $this->clearCache($propertyType);
    }

    /**
     * Handle the PropertyType "restored" event.
     */
    public function restored(PropertyType $propertyType): void
    {
        //
    }

    /**
     * Handle the PropertyType "force deleted" event.
     */
    public function forceDeleted(PropertyType $propertyType): void
    {
        //
    }
}
