<?php

namespace Tests\Feature\Bookings;

use App\Enums\BookingPaymentStatus;
use App\Enums\BookingStatus;
use App\Events\BookingCreated;
use App\Models\Booking;
use App\Models\Property;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Illuminate\Support\Facades\Event;
use App\Models\Offer;
use App\Listeners\SendBookingPaymentReminderListener;
use App\Notifications\BookingExpirationReminderAdminNotification;
use App\Notifications\BookingPaymentReminderNotification;
use Illuminate\Support\Facades\Notification;

class CreateBookingTest extends TestCase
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

    private function user(): User
    {
        return User::factory()->create();
    }

    public function test_user_can_create_a_booking(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it
        $this->freezeSecond(); // stop the clock, so times can be compared
        $user=$this->user();

        $room = $this->room(); //create room

        $response=$this->actingAs($user,'sanctum') //login
        ->postJson('/api/bookings',[ //send booking create request
            'property_id' => $room->property_id,
            'room_id' => $room->id,
            'guests_count' => 2,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(13)->toDateString(),
        ]);

        // Check the response
        $response->assertCreated(); // expect 201

        //Check what was saved
        $this->assertDatabaseHas('bookings',[
            'user_id' => $user->id,
            'room_id' => $room->id,
            'nights_count' => 3,
            'total_price' => 300, // 100 x 3
            'status' => BookingStatus::PENDING,
            'payment_status' => BookingPaymentStatus::UNPAID,
        ]);

        //Check booking expiration time
        $this->assertSame(now()->addMinutes(15)->toDateTimeString(),Booking::first()->expires_at->toDateTimeString());

        //Check the event was fired
        Event::assertDispatched(BookingCreated::class);
    }

    public function test_guest_cannot_create_a_booking(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it
        $room = $this->room();

        // send request without logging in
        $response = $this->postJson('/api/bookings', [
            'property_id' => $room->property_id,
            'room_id' => $room->id,
            'guests_count' => 2,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(13)->toDateString(),
        ]);

        // Check the response
        $response->assertUnauthorized(); // expect 401

        // Check that nothing happened
        $this->assertDatabaseCount('bookings', 0); // no booking was saved
        Event::assertNotDispatched(BookingCreated::class); // so no reminder either
    }

    public function test_room_must_belong_to_property(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it
        $this->freezeSecond(); // stop the clock, so times can be compared

        $room = $this->room(); //create room
        $another=Property::factory()->create();//create another property

        $response=$this->actingAs($this->user(),'sanctum') //login
        ->postJson('/api/bookings',[ //send booking create request
            'property_id' =>$another->id,
            'room_id' => $room->id,
            'guests_count' => 2,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(13)->toDateString(),
        ]);

        // Check the response
        $response->assertUnprocessable() // expect 422
        ->assertJsonPath('message', __('messages.room_does_not_belong_to_property'));

        //Check nothing was saved
        $this->assertDatabaseCount('bookings',0);

        Event::assertNotDispatched(BookingCreated::class); // so no reminder either
    }

    public function test_cannot_book_in_an_inactive_property_or_city(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it
        $this->freezeSecond(); // stop the clock, so times can be compared

        $roomInClosedProperty = $this->room(); //create room
        $roomInClosedProperty->property->update(['is_active'=>false]); //inactive property

        $roomInClosedCity = $this->room(); //create room
        $roomInClosedCity->property->city->update(['is_active'=>false]); //inactive city

        foreach([$roomInClosedProperty,$roomInClosedCity] as $room){
            $this->actingAs($this->user(),'sanctum') //login
            ->postJson('/api/bookings',[ //send booking create request
                'property_id' =>$room->property_id,
                'room_id' => $room->id,
                'guests_count' => 4,
                'check_in' => now()->addDays(10)->toDateString(),
                'check_out' => now()->addDays(13)->toDateString(),
            ])->assertUnprocessable() // expect 422
            ->assertJsonPath('message', __('messages.property_not_available'));
        }

        //Check nothing was saved
        $this->assertDatabaseCount('bookings',0);

        Event::assertNotDispatched(BookingCreated::class); // so no reminder either
    }

    public function test_guests_cannot_exceed_room_capacity(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it

        $room = $this->room(); //create room

        // Act
        $response = $this->actingAs($this->user(), 'sanctum') // log in
            ->postJson('/api/bookings', [
                'property_id' => $room->property_id,
                'room_id' => $room->id,
                'guests_count' => 3,
                'check_in' => now()->addDays(10)->toDateString(),
                'check_out' => now()->addDays(13)->toDateString(),
            ]);

        // Check the response
        $response->assertUnprocessable() // expect 422
            ->assertJsonPath('message', __('messages.number_of_guests_exceeds_capacity'));

        // Check that nothing happened
        $this->assertDatabaseCount('bookings', 0); // nothing saved
        Event::assertNotDispatched(BookingCreated::class); // no reminder
    }

    public function test_invalid_dates_are_rejected(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it
        $this->freezeSecond(); // stop the clock, so times can be compared

        $room = $this->room(); //create room

        $data = [ // the values shared by both cases
            'property_id' => $room->property_id,
            'room_id' => $room->id,
            'guests_count' => 2,
        ];

        //case1:check_in date in the past
        $this->actingAs($this->user(),'sanctum') //login
        ->postJson('/api/bookings',$data +[ //send booking create request
            'check_in' => now()->subDay()->toDateString(), //yesterday
            'check_out' => now()->addDays(3)->toDateString(),
        ])->assertJsonValidationErrors(['check_in']);

        //case2:check_out date before check_in date
        $this->actingAs($this->user(),'sanctum') //login
        ->postJson('/api/bookings',$data +[ //send booking create request
            'check_in' => now()->addDays(3)->toDateString(),
            'check_out' => now()->addDays(2)->toDateString(),
        ])->assertJsonValidationErrors(['check_out']);

        // Case 3: zero nights
        $this->actingAs($this->user(), 'sanctum')
        ->postJson('/api/bookings', $data + [
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(10)->toDateString(), // same day
        ])
        ->assertJsonValidationErrors(['check_out']); // 422 on check_out

        //Check nothing was saved
        $this->assertDatabaseCount('bookings',0);

        Event::assertNotDispatched(BookingCreated::class); // so no reminder either
    }

    public function test_cannot_book_overlapping_dates(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it
        $this->freezeSecond(); // stop the clock, so times can be compared

        $room = $this->room(); //create room

        $data=[
            'property_id' =>$room->property_id,
            'room_id' => $room->id,
            'guests_count' => 2,
        ];

        //create booking
        $this->actingAs($this->user(),'sanctum') //login
        ->postJson('/api/bookings',$data + [ //send booking create request
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(13)->toDateString(),
        ])->assertCreated(); //expected 201

        //create overlapping booking
        $response=$this->actingAs($this->user(),'sanctum') //login
        ->postJson('/api/bookings',$data +[ //send booking create request
            'check_in' => now()->addDays(12)->toDateString(),
            'check_out' => now()->addDays(15)->toDateString(),
        ]);

        // Check the response
        $response->assertUnprocessable() // expect 422
        ->assertJsonPath('message', __('messages.room_not_available_in_these_dates'));

        //Check nothing was saved
        $this->assertDatabaseCount('bookings',1);

        Event::assertDispatchedTimes(BookingCreated::class,1); // only one reminder sent ofr the first booking
    }

    public function test_back_to_back_bookings_are_allowed(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it
        $room = $this->room();

        $data = [
            'property_id' => $room->property_id,
            'room_id' => $room->id,
            'guests_count' => 2,
        ];

        // The first user books days 10 to 13
        $this->actingAs($this->user(), 'sanctum')
            ->postJson('/api/bookings', $data + [
                'check_in' => now()->addDays(10)->toDateString(),
                'check_out' => now()->addDays(13)->toDateString(),
            ])
            ->assertCreated(); //201 created

        // Act: a second user arrives the day the first one leaves
        $response = $this->actingAs($this->user(), 'sanctum')
            ->postJson('/api/bookings', $data + [
                'check_in' => now()->addDays(13)->toDateString(), // same as first check_out
                'check_out' => now()->addDays(15)->toDateString(),
            ]);

        // Check
        $response->assertCreated(); // expect 201
        $this->assertDatabaseCount('bookings', 2); // both were saved
        Event::assertDispatchedTimes(BookingCreated::class, 2); // one event each
    }

    public function test_cancelled_and_expired_bookings_do_not_block_the_room(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it
        $checkIn = now()->addDays(10)->toDateString();
        $checkOut = now()->addDays(13)->toDateString();

        $book=function(Room $room) use ($checkIn,$checkOut){
            return $this->actingAs($this->user(), 'sanctum')
            ->postJson('/api/bookings', [
                'property_id' => $room->property_id,
                'room_id' => $room->id,
                'guests_count' => 2,
                'check_in' => $checkIn,
                'check_out' => $checkOut,
            ]);
        };

        // Case 1: the first booking is cancelled
        $cancelledRoom=$this->room(); //create room
        $book($cancelledRoom)->assertCreated(); // first booking

        //update the booking status to cANCELLED
        Booking::where('room_id',$cancelledRoom->id)->update(['status'=>BookingStatus::CANCELLED]);

        $book($cancelledRoom)->assertCreated(); // same room in same dates work again

        // Case 2: the first booking expires
        $expiredRoom = $this->room();
        $book($expiredRoom)->assertCreated(); // PENDING for 15 minutes

        $this->travel(16)->minutes(); // move the clock past the expiry

        $book($expiredRoom)->assertCreated(); // same dates work again

        // Check
        $this->assertDatabaseCount('bookings',4);  // two per room
        Event::assertDispatchedTimes(BookingCreated::class, 4); // one event each
    }

    public function test_property_offer_is_applied_automatically(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it
        $room = $this->room();

        $offer = Offer::forceCreate([ // a running offer for this property
            'title' => 'Sale',
            'property_id' => $room->property_id,
            'discount_type' => 'percentage',
            'discount_value' => 10, // 10% off
            'is_active' => true,
            'starts_at' => now()->subDay(), // already started
            'ends_at' => now()->addWeek(), // not ended
        ]);

        // Act: no "code" is sent
        $response = $this->actingAs($this->user(), 'sanctum')
            ->postJson('/api/bookings', [
                'property_id' => $room->property_id,
                'room_id' => $room->id,
                'guests_count' => 2,
                'check_in' => now()->addDays(10)->toDateString(),
                'check_out' => now()->addDays(13)->toDateString(), // 3 nights
            ]);

        // Check
        $response->assertCreated(); // expect 201

        $this->assertDatabaseHas('bookings', [
            'offer_id' => $offer->id, // the offer was attached
            'original_price' => 300, // 100 x 3
            'discount_amount' => 30, // 10% of 300
            'total_price' => 270, // what the user pays
        ]);
    }

    public function test_valid_coupon_code_applies_the_discount(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it
        $room = $this->room();

        $offer = Offer::forceCreate([ // a running general offer
            'title' => 'Welcome',
            'code' => 'SAVE50',
            'property_id' => null,
            'discount_type' => 'fixed',
            'discount_value' => 50,
            'is_active' => true,
            'starts_at' => now()->subDay(), // already started
            'ends_at' => now()->addWeek(), // not ended
        ]);

        // Act: offer code is sent
        $response = $this->actingAs($this->user(), 'sanctum')
            ->postJson('/api/bookings', [
                'property_id' => $room->property_id,
                'room_id' => $room->id,
                'guests_count' => 2,
                'check_in' => now()->addDays(10)->toDateString(),
                'check_out' => now()->addDays(13)->toDateString(), // 3 nights
                'code' => 'SAVE50', // the coupon
            ]);

        // Check
        $response->assertCreated(); // expect 201

        $this->assertDatabaseHas('bookings', [
            'offer_id' => $offer->id, // the offer was attached
            'original_price' => 300, // 100 x 3
            'discount_amount' => 50,
            'total_price' => 250, // what the user pays
        ]);
    }

    public function test_unknown_or_expired_coupon_is_rejected(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it
        $room = $this->room();

        Offer::forceCreate([ // a coupon that ended yesterday
            'title' => 'Old sale',
            'code' => 'OLD50',
            'discount_type' => 'fixed',
            'discount_value' => 50,
            'is_active' => true,
            'starts_at' => now()->subWeek(),
            'ends_at' => now()->subDay(), // expired
        ]);

        //Case 1:wrong coupon code
        $this->actingAs($this->user(), 'sanctum')
            ->postJson('/api/bookings', [
                'property_id' => $room->property_id,
                'room_id' => $room->id,
                'guests_count' => 2,
                'check_in' => now()->addDays(10)->toDateString(),
                'check_out' => now()->addDays(13)->toDateString(), // 3 nights
                'code' => 'NOPE123', // wrong coupon
            ])
            ->assertJsonValidationErrors(['code']); // 422 with an error on "code"

        //Case 2:invalid offer
        $this->actingAs($this->user(), 'sanctum')
        ->postJson('/api/bookings', [
            'property_id' => $room->property_id,
            'room_id' => $room->id,
            'guests_count' => 2,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(13)->toDateString(), // 3 nights
            'code' => 'OLD50', // the coupon
        ])
        ->assertUnprocessable() // expect 422
        ->assertJsonPath('message', __('messages.offer_has_expired'));

        // Check that nothing happened
        $this->assertDatabaseCount('bookings', 0);
        Event::assertNotDispatched(BookingCreated::class);
    }

    public function test_pending_booking_counts_toward_the_coupon_limit(): void
    {
        Event::fake([BookingCreated::class]); // watch the event without running it
        $room = $this->room();
        $user = $this->user();

        Offer::forceCreate([
            'title' => 'Once only',
            'code' => 'ONCE50',
            'discount_type' => 'fixed',
            'discount_value' => 50,
            'per_user_limit' => 1, // each user may use it once
            'is_active' => true,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addWeek(),
        ]);

        // books with the coupon, starting $day days from now, for 2 nights
        $book = function (User $who, int $day) use ($room) {
            return $this->actingAs($who, 'sanctum')
                ->postJson('/api/bookings', [
                    'property_id' => $room->property_id,
                    'room_id' => $room->id,
                    'guests_count' => 2,
                    'check_in' => now()->addDays($day)->toDateString(),
                    'check_out' => now()->addDays($day + 2)->toDateString(),
                    'code' => 'ONCE50',
                ]);
        };

        // First use works
        $book($user, 10)->assertCreated();

        // Second use, different dates, while the first is still pending
        $book($user, 20)
            ->assertUnprocessable() // expect 422
            ->assertJsonPath('message', __('messages.user_offer_limit_reached'));

        // Another user still has their own use
        $book($this->user(), 30)->assertCreated();

        // After the pending booking expires, the first user can use it again
        $this->travel(16)->minutes();
        $book($user, 40)->assertCreated();

        // Check
        $this->assertDatabaseCount('bookings', 3); // the rejected one wasn't saved
    }

    public function test_payment_reminder_is_sent_to_the_user_and_admins(): void
    {
        Event::fake([BookingCreated::class]); // we will run the listener ourselves
        Notification::fake(); // record notifications without sending them
        $user = $this->user();
        $admin = User::factory()->create(['role' => 'admin']);//create admin
        $room = $this->room();

        $this->actingAs($user, 'sanctum') // create a real booking
        ->postJson('/api/bookings', [
            'property_id' => $room->property_id,
            'room_id' => $room->id,
            'guests_count' => 2,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(13)->toDateString(),
        ])
        ->assertCreated();

        //check that the listener is connected to the event
        Event::assertListening(BookingCreated::class,SendBookingPaymentReminderListener::class);

        // Act: run the listener directly
        (new SendBookingPaymentReminderListener)->handle(new BookingCreated(Booking::first()));

        //check who received the notifications
        Notification::assertSentTo($user,BookingPaymentReminderNotification::class);

        Notification::assertSentTo($admin,BookingExpirationReminderAdminNotification::class);

        Notification::assertNotSentTo($admin, BookingPaymentReminderNotification::class); // not for admins
    }

    public function test_no_reminder_is_sent_for_an_expired_booking(): void
    {
        Event::fake([BookingCreated::class]); // we will run the listener ourselves
        Notification::fake(); // record notifications without sending them
        User::factory()->create(['role' => 'admin']); // an admin who could receive one
        $room = $this->room();

        $this->actingAs($this->user(), 'sanctum') // create a booking
            ->postJson('/api/bookings', [
                'property_id' => $room->property_id,
                'room_id' => $room->id,
                'guests_count' => 2,
                'check_in' => now()->addDays(10)->toDateString(),
                'check_out' => now()->addDays(13)->toDateString(),
            ])
            ->assertCreated();

        $this->travel(16)->minutes(); // the queue is late: the booking has expired

        // Act: run the listener now
        (new SendBookingPaymentReminderListener)->handle(new BookingCreated(Booking::first()));

        // Check
        Notification::assertNothingSent(); // nothing to the user or the admin
    }

    public function test_reminder_email_shows_the_expiry_time(): void
    {
        // Prepare
        $expires = now()->addMinutes(15); // when the booking expires
        $booking = (new Booking)->forceFill(['expires_at' => $expires]); // not saved

        // Act: build the email
        $mail = (new BookingPaymentReminderNotification($booking))
            ->toMail((object) ['name' => 'Test User']); // a simple stand-in for the user

        // Check
        $this->assertStringContainsString(
            $expires->format('Y-m-d h:i A'), // the time we expect
            implode(' ', $mail->introLines) // all the email's lines as one text
        );
    }

}
