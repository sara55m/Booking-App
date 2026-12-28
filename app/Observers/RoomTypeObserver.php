<?php

namespace App\Observers;

use App\Models\RoomType;
use Illuminate\Support\Facades\Cache;

class RoomTypeObserver
{
    private function clearCache(RoomType $roomType): void
    {
        Cache::forget("property:{$roomType->property_id}"); // property details page
        Cache::forget('cache_versions:properties'); // property lists and city results
        Cache::forget('cache_versions:home'); // home page endpoints
    }

    /**
     * Handle the RoomType "created" event.
     */
    public function created(RoomType $roomType): void
    {
        $this->clearCache($roomType);
    }

    /**
     * Handle the RoomType "updated" event.
     */
    public function updated(RoomType $roomType): void
    {
        $this->clearCache($roomType);
    }

    /**
     * Handle the RoomType "deleted" event.
     */
    public function deleted(RoomType $roomType): void
    {
        $this->clearCache($roomType);
    }

    /**
     * Handle the RoomType "restored" event.
     */
    public function restored(RoomType $roomType): void
    {
        //
    }

    /**
     * Handle the RoomType "force deleted" event.
     */
    public function forceDeleted(RoomType $roomType): void
    {
        //
    }
}
