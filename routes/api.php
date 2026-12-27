<?php

use Illuminate\Http\Request;
use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use App\Models\User;
use App\Http\Controllers\Api\HomeController;
use App\Http\Controllers\Api\PropertyController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\RewardPointsController;
use App\Http\Controllers\Api\TravelCategoryController;
use App\Http\Controllers\Api\CityController;
use App\Http\Controllers\Api\AITravelAssistantController;
use App\Http\Controllers\Api\AITripPlannerController;

Route::middleware('throttle:3,1')->group(function(){
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/verify-otp', [AuthController::class, 'verifyOtp']);
    Route::post('/resend-otp', [AuthController::class, 'resendOtp']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [AuthController::class, 'resetPassword']);
});
//email verification route
Route::get('/email/verify/{id}/{hash}', function ($id, $hash, Request $request) {

    if (! URL::hasValidSignature($request)) {
        return response()->json(['message' => 'Invalid or expired link'], 403);
    }

    $user = User::findOrFail($id);

    if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
        return response()->json(['message' => 'Invalid hash'], 403);
    }

    if ($user->hasVerifiedEmail()) {
        return response()->json(['message' => 'Already verified']);
    }
    //fill email_verified_at column with current timestamp
    $user->markEmailAsVerified();

    $user->update([
        'otp' => null,
        'otp_expires_at' => null,
    ]);

    return response()->json([
        'message' => 'Email verified successfully'
    ]);

})->middleware('signed')->name('verification.verify');


Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', fn (Request $request) => $request->user());
    Route::post('/email/resend', [AuthController::class, 'resend'])->middleware('throttle:3,1');;
    Route::post('/logout', [AuthController::class, 'logout']);

    //profile
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::put('/profile', [ProfileController::class, 'update']);
    Route::patch('/profile/preferences', [
        ProfileController::class,
        'userPreferences'
    ]);
    Route::put('/profile/password', [ProfileController::class, 'updatePassword']);
    Route::delete('/profile/image', [ProfileController::class, 'deleteImage']);
    Route::delete('/profile',[ProfileController::class, 'destroy']);
    //user reviews
    Route::get('profile/reviews',[ProfileController::class, 'reviews']);
    //favorite properties
    Route::get('profile/favorites',[ProfileController::class, 'favorites']);
    //saved user payment methods
    Route::get('profile/payment-methods',[ProfileController::class, 'paymentMethods']);
    Route::patch('profile/payment-methods/{paymentMethod}/default',[ProfileController::class, 'setDefaultPaymentMethod']);
    Route::delete(
        '/profile/payment-methods/{paymentMethod}',
        [ProfileController::class, 'deletePaymentMethod']
    );
    //user transactions(payments)
    Route::get('profile/transactions',[ProfileController::class, 'transactions']);

    //user trip plans
    Route::get('profile/trip-plans',[ProfileController::class, 'tripPlans']);

    //reward points
    Route::get('/rewards',[RewardPointsController::class , 'summary']);
    Route::get('/history',[RewardPointsController::class , 'history']);
    Route::post('rewards/calculate',[RewardPointsController::class , 'calculate']);

    //homepage
    Route::get('/home/popular-cities', [HomeController::class, 'popularCities']);
    Route::get('/home/property-types', [HomeController::class, 'propertyTypes']);
    Route::get('/home/featured-properties', [HomeController::class, 'featuredProperties']);
    Route::get('/home/top-rated-properties', [HomeController::class, 'topRatedProperties']);
    Route::get('/home/general_offers', [HomeController::class, 'generalOffers']);
    Route::get('/home/deals-and-offers', [HomeController::class, 'dealsAndOffers']);

    //travel categories
    Route::get('travel-categories', [TravelCategoryController::class, 'index']);
    Route::get('travel-categories/{travelCategory:slug}/cities', [TravelCategoryController::class, 'cities']);

    //cities
    Route::get('cities/{city:slug}',[CityController::class,'show']);
    //city properties
    Route::get('cities/{city:slug}/properties',[CityController::class,'properties']);

    //properties
    //ai search endpoint
    Route::post('/properties/ai_search', [PropertyController::class, 'aiSearch']);

    //ai search assistant endpoint
    Route::post(
        'ai/travel_assistant',
        AITravelAssistantController::class
    );

    //ai trip planner endpoint
    Route::post(
    'ai/trip_planner',
    [AITripPlannerController::class, 'tripPlanner']
    );

    Route::post(
        'ai/trip_planner/stream',
        [AITripPlannerController::class, 'tripPlannerStream']
    );

    //save a trip plan
    Route::post(
        '/trip-plans',
        [AITripPlannerController::class, 'store']
    );

    Route::get('/properties', [PropertyController::class, 'index']);
    Route::get('/properties/{property}', [PropertyController::class, 'show']);

    Route::post('/properties/{property}/availability', [PropertyController::class, 'availability']);

    Route::post('/properties/{property}/favorites', [PropertyController::class, 'addToFavorites']);
    Route::delete('/properties/{property}/favorites', [PropertyController::class, 'removeFromFavorites']);

    Route::get('/properties/{property}/reviews', [PropertyController::class, 'topReviews']);

    //bookings
    Route::get('/bookings', [BookingController::class, 'index']);
    Route::post('/bookings', [BookingController::class, 'store']);
    Route::get('/bookings/{booking}', [BookingController::class, 'show']);
    Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel']);
    //payment
    Route::post('/bookings/{booking}/checkout', [PaymentController::class, 'checkout']);

    //reviews
    Route::get('/properties/{property}/reviews', [ReviewController::class, 'index']);
    Route::post('/reviews', [ReviewController::class, 'store']);
    Route::get('/reviews/{review}', [ReviewController::class, 'show']);
    Route::put('/reviews/{review}', [ReviewController::class, 'update']);
    Route::delete('/reviews/{review}', [ReviewController::class, 'destroy']);
});

//webhook route for stripe
Route::post(
    '/stripe/webhook',
    [PaymentController::class, 'webhook']
);
