<?php

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Court;
use App\Models\Payment;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Setting::current();

    config([
        'services.xendit.secret_key' => 'xnd_development_example',
        'services.xendit.callback_token' => 'cb_token_example',
    ]);

    $this->court = Court::create(['name' => 'Court 1', 'is_active' => true, 'sort_order' => 0]);

    $this->booking = Booking::create([
        'reference' => 'RN-XND001',
        'customer_name' => 'Maria Santos',
        'customer_mobile' => '09171234567',
        'court_id' => $this->court->id,
        'booking_date' => today(),
        'start_hour' => 18,
        'hours' => 1,
        'source' => 'online',
        'status' => 'pending',
        'amount' => 300,
        'hold_expires_at' => now()->addMinutes(15),
    ]);

    $this->paidCallback = [
        'id' => 'inv_123',
        'external_id' => 'RN-XND001-abc123',
        'status' => 'PAID',
        'amount' => 300,
        'paid_amount' => 300,
        'payment_method' => 'EWALLET',
        'payment_channel' => 'GCASH',
        'currency' => 'PHP',
    ];
});

it('sends the customer to the Xendit invoice page', function () {
    Http::fake(['api.xendit.co/*' => Http::response([
        'id' => 'inv_123',
        'invoice_url' => 'https://checkout-staging.xendit.co/web/inv_123',
    ])]);

    $this->withSession(['own_bookings' => ['RN-XND001']])
        ->post(route('booking.pay.checkout', 'RN-XND001'))
        ->assertRedirect('https://checkout-staging.xendit.co/web/inv_123');

    Http::assertSent(fn ($request) => (float) $request['amount'] === 300.0
        && $request['currency'] === 'PHP'
        && str_starts_with($request['external_id'], 'RN-XND001-'));

    expect(Payment::query()->where('provider_reference', 'inv_123')->value('status'))->toBe('pending')
        ->and($this->booking->refresh()->status)->toBe('pending');
});

it('marks the booking paid from the callback, once', function () {
    Payment::create(['booking_id' => $this->booking->id, 'provider' => 'xendit', 'amount' => 300, 'status' => 'pending', 'provider_reference' => 'inv_123']);

    $headers = ['x-callback-token' => 'cb_token_example'];

    $this->postJson(route('webhooks.xendit'), $this->paidCallback, $headers)->assertOk();
    $this->postJson(route('webhooks.xendit'), ['status' => 'SETTLED'] + $this->paidCallback, $headers)->assertOk();

    expect($this->booking->refresh()->status)->toBe('paid')
        ->and($this->booking->payment_method)->toBe('gcash')
        ->and(Payment::query()->where('status', 'paid')->count())->toBe(1);
});

it('rejects a callback with the wrong token', function () {
    Payment::create(['booking_id' => $this->booking->id, 'provider' => 'xendit', 'amount' => 300, 'status' => 'pending', 'provider_reference' => 'inv_123']);

    $this->postJson(route('webhooks.xendit'), $this->paidCallback, ['x-callback-token' => 'wrong'])->assertStatus(401);
    $this->postJson(route('webhooks.xendit'), $this->paidCallback)->assertStatus(401);

    expect($this->booking->refresh()->status)->toBe('pending');
});

it('does not double-book when payment lands after the slot was taken', function () {
    Payment::create(['booking_id' => $this->booking->id, 'provider' => 'xendit', 'amount' => 300, 'status' => 'pending', 'provider_reference' => 'inv_123']);
    $this->booking->update(['status' => 'cancelled']);

    Booking::create([
        'reference' => 'W-OTHER1', 'customer_name' => 'Walk-in', 'court_id' => $this->court->id,
        'booking_date' => today(), 'start_hour' => 18, 'hours' => 1, 'source' => 'walkin', 'status' => 'paid', 'amount' => 300,
    ]);

    $this->postJson(route('webhooks.xendit'), $this->paidCallback, ['x-callback-token' => 'cb_token_example'])->assertOk();

    expect($this->booking->refresh()->status)->toBe('cancelled')
        ->and(AuditLog::query()->where('action', 'booking.payment_conflict')->exists())->toBeTrue();
});
