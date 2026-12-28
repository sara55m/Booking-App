<?php

namespace App\Observers;

use App\Models\Room;
use Illuminate\Support\Facades\Cache;

class RoomObserver
{

    private function clearCache(Room $room): void
    {
        Cache::forget("property:{$room->property_id}"); // the details page lists rooms
        Cache::forget('cache_versions:properties'); // date searches depend on rooms
    }

    /**
     * Handle the Room "created" event.
     */
    public function created(Room $room): void
    {
        $this->clearCache($room);
    }

    /**
     * Handle the Room "updated" event.
     */
    public function updated(Room $room): void
    {
        $this->clearCache($room);
    }

    /**
     * Handle the Room "deleted" event.
     */
    public function deleted(Room $room): void
    {
        $this->clearCache($room);
    }

    /**
     * Handle the Room "restored" event.
     */
    public function restored(Room $room): void
    {
        //
    }

    /**
     * Handle the Room "force deleted" event.
     */
    public function forceDeleted(Room $room): void
    {
        //
    }
}
