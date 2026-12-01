<?php

namespace Tests\Feature;

use App\Models\BankTransferTransaction;
use App\Models\Booking;
use App\Models\BookingOrder;
use App\Models\Court;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Services\Payments\SePayWebhookService;
use Carbon\CarbonImmutable;
use Database\Seeders\CourtCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SePayWebhookProcessingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-11-03 09:00:00');
        config([
            'sepay.environment' => 'test',
            'sepay.payment_prefix' => 'BBPAY',
            'sepay.auto_confirm_enabled' => true,
        ]);
        $this->seed(CourtCatalogSeeder::class);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_matching_incoming_transfer_confirms_an_unexpired_order(): void
    {
        [$order, $booking, $payment, $reference] = $this->createPaymentFixture('2026-11-03 09:04:59');
        $eventId = 81001;

        app(SePayWebhookService::class)->receive($this->payload($eventId, $reference));

        $transfer = BankTransferTransaction::query()->firstOrFail();
        $event = PaymentWebhookEvent::query()->where('provider_event_id', (string) $eventId)->firstOrFail();

        $this->assertSame('PAID', $order->fresh()->status);
        $this->assertNotNull($payment->fresh()->paid_at);
        $this->assertSame('MATCHED', $transfer->status);
        $this->assertSame($booking->id, (int) $transfer->booking_id);
        $this->assertSame('PROCESSED', $event->processing_status);
        $this->assertSame('APPLIED', $event->outcome);
        $this->assertDatabaseHas('booking_status_history', [
            'booking_id' => $booking->id,
            'old_status' => 'PENDING_PAYMENT',
            'new_status' => 'PAID',
            'change_source' => 'PAYMENT_WEBHOOK',
        ]);
    }

    public function test_late_transfer_is_recorded_for_review_without_confirming_the_order(): void
    {
        [$order, , $payment, $reference] = $this->createPaymentFixture('2026-11-03 08:59:59');
        $eventId = 81002;

        app(SePayWebhookService::class)->receive($this->payload($eventId, $reference));

        $transfer = BankTransferTransaction::query()->firstOrFail();
        $event = PaymentWebhookEvent::query()->where('provider_event_id', (string) $eventId)->firstOrFail();

        $this->assertSame('PENDING_PAYMENT', $order->fresh()->status);
        $this->assertNull($order->fresh()->paid_at);
        $this->assertNull($payment->fresh()->paid_at);
        $this->assertSame('NEEDS_REVIEW', $transfer->status);
        $this->assertSame('NEEDS_REVIEW', $event->outcome);
    }

    public function test_amount_mismatch_is_recorded_for_review_without_confirming_the_order(): void
    {
        [$order, , $payment, $reference] = $this->createPaymentFixture('2026-11-03 09:04:59');
        $eventId = 81003;

        app(SePayWebhookService::class)->receive($this->payload($eventId, $reference, '70000.00'));

        $transfer = BankTransferTransaction::query()->firstOrFail();
        $event = PaymentWebhookEvent::query()->where('provider_event_id', (string) $eventId)->firstOrFail();

        $this->assertSame('PENDING_PAYMENT', $order->fresh()->status);
        $this->assertNull($order->fresh()->paid_at);
        $this->assertNull($payment->fresh()->paid_at);
        $this->assertSame('NEEDS_REVIEW', $transfer->status);
        $this->assertSame('NEEDS_REVIEW', $event->outcome);
    }

    /** @return array{BookingOrder, Booking, Payment, string} */
    private function createPaymentFixture(string $deadline): array
    {
        $court = Court::query()->firstOrFail();
        $reference = 'BBPAYABC1234567';
        $bookingCode = 'BB-'.strtoupper(bin2hex(random_bytes(6)));
        $order = BookingOrder::query()->create([
            'booking_code' => $bookingCode,
            'status' => 'PENDING_PAYMENT',
            'status_token_hash' => hash('sha256', random_bytes(32)),
            'payment_reference' => $reference,
            'customer_name' => 'Test Guest',
            'customer_email' => 'guest@example.test',
            'customer_phone' => '0900000000',
            'payment_deadline_at' => $deadline,
            'base_amount' => '75000.00',
            'discount_amount' => '0.00',
            'total_amount' => '75000.00',
            'currency' => 'VND',
        ]);
        $booking = Booking::query()->create([
            'booking_order_id' => $order->id,
            'booking_code' => $bookingCode,
            'court_id' => $court->id,
            'customer_name' => $order->customer_name,
            'customer_email' => $order->customer_email,
            'customer_phone' => $order->customer_phone,
            'starts_at' => CarbonImmutable::parse('2026-11-04 10:00:00', 'Asia/Ho_Chi_Minh')->utc(),
            'ends_at' => CarbonImmutable::parse('2026-11-04 10:30:00', 'Asia/Ho_Chi_Minh')->utc(),
            'base_amount' => '75000.00',
            'discount_amount' => '0.00',
            'total_amount' => '75000.00',
            'currency' => 'VND',
        ]);
        $payment = Payment::query()->create([
            'booking_id' => $booking->id,
            'provider' => 'SEPAY',
            'amount' => '75000.00',
            'currency' => 'VND',
            'payment_method' => 'QR',
            'qr_payload' => $reference,
            'provider_metadata' => ['bank_code' => 'VPBank'],
        ]);

        return [$order, $booking, $payment, $reference];
    }

    private function payload(int $eventId, string $reference, string $amount = '75000.00'): array
    {
        return [
            'id' => $eventId,
            'gateway' => 'VPBank',
            'transactionDate' => '2026-11-03 16:02:00',
            'accountNumber' => '0123456789',
            'code' => $reference,
            'content' => 'Thanh toan '.$reference,
            'transferType' => 'in',
            'transferAmount' => $amount,
            'referenceCode' => 'REF-'.$eventId,
        ];
    }
}
