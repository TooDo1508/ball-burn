<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingOrder;
use App\Models\Court;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminBookingManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        CarbonImmutable::setTestNow('2026-11-03 09:00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_admin_can_view_filtered_booking_list_and_order_detail(): void
    {
        $admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        $booking = $this->createBooking($this->createCourt(), 'PAID', '2026-11-04 10:00:00', null);

        $this->actingAs($admin)->get('/admin/bookings?search='.$booking->order->booking_code)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/bookings/Index')
                ->where('bookings.total', 1)
                ->where('bookings.data.0.booking_code', $booking->order->booking_code)
                ->where('bookings.data.0.status', 'PAID'));

        $this->actingAs($admin)->get("/admin/bookings/{$booking->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/bookings/Show')
                ->where('booking.booking_code', $booking->order->booking_code)
                ->where('booking.status', 'PAID')
                ->has('booking.payments', 0));
    }

    public function test_regular_user_cannot_access_booking_management(): void
    {
        $user = User::factory()->create(['role' => 'USER', 'is_active' => true]);

        $this->actingAs($user)->get('/admin/bookings')->assertForbidden();
    }

    private function createCourt(): Court
    {
        return Court::query()->create([
            'name' => 'Sân đối soát',
            'slug' => 'san-doi-soat',
            'price_per_hour' => 150000,
            'currency' => 'VND',
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    private function createBooking(Court $court, string $status, string $startsAt, ?string $deadline): Booking
    {
        $timezone = (string) config('venue.timezone');
        $bookingCode = 'BB-'.strtoupper(bin2hex(random_bytes(6)));
        $name = 'Khách BALLBURN';

        $order = BookingOrder::query()->create([
            'booking_code' => $bookingCode,
            'status' => $status,
            'status_token_hash' => hash('sha256', random_bytes(32)),
            'customer_name' => $name,
            'customer_email' => 'guest@example.test',
            'customer_phone' => '0900000000',
            'payment_deadline_at' => $deadline,
            'paid_at' => $status === 'PAID' ? now() : null,
            'base_amount' => 75000,
            'discount_amount' => 0,
            'total_amount' => 75000,
            'currency' => 'VND',
        ]);

        return Booking::query()->create([
            'booking_order_id' => $order->id,
            'booking_code' => $bookingCode,
            'court_id' => $court->id,
            'customer_name' => $name,
            'customer_email' => 'guest@example.test',
            'customer_phone' => '0900000000',
            'starts_at' => CarbonImmutable::parse($startsAt, $timezone)->utc(),
            'ends_at' => CarbonImmutable::parse($startsAt, $timezone)->addMinutes(30)->utc(),
            'base_amount' => 75000,
            'discount_amount' => 0,
            'total_amount' => 75000,
            'currency' => 'VND',
        ]);
    }
}
