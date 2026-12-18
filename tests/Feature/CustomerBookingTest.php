<?php

use App\Models\Booking;
use App\Models\Court;
use App\Models\Payment;
use App\Models\Setting;

beforeEach(function () {
    Setting::current();

    $this->court = Court::create([
        'name' => 'Court 1',
        'is_active' => true,
        'sort_order' => 0,
    ]);
});

it('holds an online slot, then marks it paid with the payment simulator', function () {
    $this->post(route('booking.store'), [
        'court_id' => $this->court->id,
        'date' => today()->toDateString(),
        'start_hour' => 9,
        'hours' => 2,
        'name' => 'Maria Santos',
        'mobile' => '09171234567',
        'email' => 'maria@email.com',
        'agree' => '1',
    ])->assertRedirect(route('booking.pay', Booking::query()->first()->reference));

    $booking = Booking::query()->first();

    expect($booking)->not->toBeNull()
        ->and($booking->source)->toBe('online')
        ->and($booking->status)->toBe('pending')
        ->and($booking->hold_expires_at)->not->toBeNull()
        ->and((float) $booking->amount)->toBe(600.0)
        ->and($booking->reference)->toStartWith('RN-');

    $this->post(route('booking.pay.confirm', $booking->reference))
        ->assertRedirect(route('booking.confirmed', $booking->reference));

    $booking->refresh();

    expect($booking->status)->toBe('paid')
        ->and($booking->payment_method)->toBe('gcash')
        ->and($booking->paid_at)->not->toBeNull()
        ->and(Payment::query()->count())->toBe(1)
        ->and(Payment::query()->first()->provider)->toBe('simulated')
        ->and(Payment::query()->first()->status)->toBe('paid');
});

it('refuses an online booking on a slot that is already taken', function () {
    Booking::create([
        'reference' => 'RN-1001',
        'customer_name' => 'Juan Dela Cruz',
        'court_id' => $this->court->id,
        'booking_date' => today(),
        'start_hour' => 9,
        'hours' => 1,
        'source' => 'walkin',
        'status' => 'paid',
        'amount' => 300,
    ]);

    $this->post(route('booking.store'), [
        'court_id' => $this->court->id,
        'date' => today()->toDateString(),
        'start_hour' => 9,
        'hours' => 1,
        'name' => 'Maria Santos',
        'mobile' => '09171234567',
        'agree' => '1',
    ])->assertSessionHasErrors('slot');

    expect(Booking::query()->count())->toBe(1);
});

it('keeps the reference ready on the find page after a booking', function () {
    $booking = Booking::create([
        'reference' => 'RN-3001',
        'customer_name' => 'Maria Santos',
        'customer_mobile' => '09171234567',
        'court_id' => $this->court->id,
        'booking_date' => today(),
        'start_hour' => 18,
        'hours' => 1,
        'source' => 'online',
        'status' => 'paid',
        'amount' => 300,
    ]);

    $this->withSession(['own_bookings' => ['RN-3001']])
        ->get(route('booking.confirmed', $booking->reference))->assertOk();

    $this->get(route('booking.find'))
        ->assertOk()
        ->assertSee('value="RN-3001"', false)
        ->assertSee('value="09171234567"', false);
});

it('finds bookings by mobile number only', function () {
    Booking::create([
        'reference' => 'RN-4001',
        'customer_name' => 'Maria Santos',
        'customer_mobile' => '09171234567',
        'court_id' => $this->court->id,
        'booking_date' => today(),
        'start_hour' => 18,
        'hours' => 1,
        'source' => 'online',
        'status' => 'paid',
        'amount' => 300,
    ]);

    $this->post(route('booking.find.result'), [
        'mobile' => '09171234567',
    ])
        ->assertOk()
        ->assertSee('RN-4001');
});

it('finds a booking with the reference and the mobile number', function () {
    $booking = Booking::create([
        'reference' => 'RN-2001',
        'customer_name' => 'Maria Santos',
        'customer_mobile' => '09171234567',
        'court_id' => $this->court->id,
        'booking_date' => today(),
        'start_hour' => 18,
        'hours' => 1,
        'source' => 'online',
        'status' => 'paid',
        'amount' => 300,
    ]);

    $this->post(route('booking.find.result'), [
        'reference' => 'rn-2001',
        'mobile' => '09171234567',
    ])
        ->assertOk()
        ->assertSee($booking->reference);

    $this->post(route('booking.find.result'), [
        'reference' => 'RN-2001',
        'mobile' => '09000000000',
    ])
        ->assertOk()
        ->assertSee('No booking matches');
});

it('hides customer pages from a browser that did not make the booking', function () {
    $booking = Booking::create([
        'reference' => 'RN-5001',
        'customer_name' => 'Maria Santos',
        'customer_mobile' => '09171234567',
        'customer_email' => 'maria@email.com',
        'court_id' => $this->court->id,
        'booking_date' => today(),
        'start_hour' => 18,
        'hours' => 1,
        'source' => 'online',
        'status' => 'pending',
        'amount' => 300,
        'hold_expires_at' => now()->addMinutes(15),
    ]);

    $this->get(route('booking.confirmed', $booking->reference))->assertNotFound();
    $this->get(route('booking.pay', $booking->reference))->assertNotFound();
    $this->post(route('booking.pay.confirm', $booking->reference))->assertNotFound();

    expect($booking->refresh()->status)->toBe('pending');
});

it('refuses to pay for a booking whose hold has ended', function () {
    $booking = Booking::create([
        'reference' => 'RN-6001',
        'customer_name' => 'Maria Santos',
        'customer_mobile' => '09171234567',
        'court_id' => $this->court->id,
        'booking_date' => today(),
        'start_hour' => 18,
        'hours' => 1,
        'source' => 'online',
        'status' => 'pending',
        'amount' => 300,
        'hold_expires_at' => now()->subMinute(),
    ]);

    $this->withSession(['own_bookings' => ['RN-6001']])
        ->post(route('booking.pay.confirm', $booking->reference))
        ->assertSessionHasErrors('slot');

    expect($booking->refresh()->status)->toBe('pending')
        ->and(Payment::query()->count())->toBe(0);
});

it('gives online bookings a random reference', function () {
    $reference = Booking::nextReference('RN');

    expect($reference)->toMatch('/^RN-[A-HJ-NP-Z2-9]{6}$/');
});
