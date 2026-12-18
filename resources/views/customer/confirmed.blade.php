@php
    $method = match ($booking->payment_method) {
        'gcash' => 'GCash',
        'card' => 'card',
        'bank_transfer' => 'Bank transfer',
        'paymaya' => 'Maya',
        'qrph' => 'QR Ph',
        'credit_card' => 'card',
        default => 'online payment',
    };
@endphp

<x-customer-layout :title="__('Booked')">
    <div class="rn-done" aria-hidden="true"></div>
    <h1 class="rn-hero rn-center">You're booked</h1>
    <p class="rn-note rn-center">Show this reference at the counter when you arrive.</p>

    <div class="rn-card">
        <div class="rn-kv">
            <span class="rn-ref">{{ $booking->reference }}</span>
            <span class="rn-badge green">{{ $booking->status === 'paid' ? 'Paid' : ucfirst($booking->status) }}</span>
        </div>
        <div class="rn-kv">
            <span>Date</span>
            <span>{{ $booking->booking_date->format('D, j M Y') }}</span>
        </div>
        <div class="rn-kv">
            <span>Court</span>
            <span><x-court-mark />{{ $booking->court?->name }}</span>
        </div>
        <div class="rn-kv">
            <span>Time</span>
            <span>{{ hour_label($booking->start_hour) }} to {{ hour_label($booking->start_hour + $booking->hours) }}</span>
        </div>
        <div class="rn-kv">
            <span>Paid</span>
            <span>₱{{ number_format((float) $booking->amount, 2) }} via {{ $method }}</span>
        </div>
    </div>

    <div class="rn-stack">
        <a class="rn-btn full" href="{{ route('booking.find') }}">Find my booking</a>
        <a class="rn-btn full" href="{{ route('home') }}">Back to home</a>
    </div>

    @if ($booking->customer_email)
        <p class="rn-note rn-center">A copy was sent to {{ $booking->customer_email }}.</p>
    @endif
</x-customer-layout>
