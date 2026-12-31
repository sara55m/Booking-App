<?php

namespace Tests\Feature\Bookings;

use App\Enums\BookingCancellationReason;
use App\Enums\BookingPaymentStatus;
use App\Enums\BookingStatus;
use App\Jobs\ProcessExpiredBookingsJob;
use App\Models\Booking;
use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;
use App\Models\Room;
use App\Notifications\BookingExpiredAdminNotification;
use App\Notifications\BookingExpiredNotification;

class ProcessExpiredBookingsJobTest extends TestCase
{
    use RefreshDatabase;

    private function room(int $price=100): Room
    {
        $property=Property::factory()->create();

        $type=$property->roomTypes()->create([
            'name' => 'Double',
            'capacity' => 2,
            'base_price' => $price,
        ]);

        return $type->rooms()->create([
            'property_id' => $property->id,
            'description' => 'Test room',
        ]);
    }

    private function booking(array $data = []): Booking // helper: an expired, unpaid booking
    {
        $room = $this->room();
        return Booking::forceCreate(array_merge([
            'user_id' => User::factory()->create()->id,
            'property_id' => $room->property->id,
            'room_id' => $room->id,
            'guests_count' => 1,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(13)->toDateString(),
            'nights_count' => 3,
            'status' => BookingStatus::PENDING, // not confirmed
            'payment_status' => BookingPaymentStatus::UNPAID, // not paid
            'expires_at' => now()->subMinute(), // expired a minute ago
            'original_price' => 300,
            'discount_amount' => 0,
            'total_price' => 300,
        ], $data));
    }

    public function test_expired_unpaid_booking_is_cancelled(): void
    {
        Notification::fake(); // nothing is really sent
        //create the booking
        $booking = $this->booking();

        (new ProcessExpiredBookingsJob)->handle(); // run the job directly

        // Check
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => BookingStatus::CANCELLED, // it was cancelled
            'cancellation_reason' => BookingCancellationReason::PAYMENT_EXPIRED, // with the reason
        ]);
    }

    public function test_user_and_admins_are_notified(): void
    {
        Notification::fake(); // record notifications without sending them
        $admin = User::factory()->create(['role' => 'admin']);
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $booking = $this->booking(); // expired and unpaid

        // Run the job
        (new ProcessExpiredBookingsJob)->handle();

        // Check the user received the expiration notification
        Notification::assertSentTo($booking->user, BookingExpiredNotification::class);

        // Check both kinds of admin
        Notification::assertSentTo([$admin, $superAdmin], BookingExpiredAdminNotification::class);

        // Each side gets only its own notification
        Notification::assertNotSentTo($booking->user, BookingExpiredAdminNotification::class);
        Notification::assertNotSentTo($admin, BookingExpiredNotification::class);
    }
}
