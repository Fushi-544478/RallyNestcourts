<?php

namespace App\Services;

use App\Models\Booking;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Xendit hosted invoice. The customer pays on Xendit's page, and Xendit's
 * invoice callback marks the booking paid.
 */
class Xendit
{
    public function enabled(): bool
    {
        return (string) config('services.xendit.secret_key') !== '';
    }

    /**
     * Create an invoice for the booking.
     *
     * @return array{id: string, url: string}
     */
    public function createInvoice(Booking $booking): array
    {
        $booking->loadMissing('court');

        $body = [
            // Unique per attempt, so a customer can start a second checkout.
            'external_id' => $booking->reference.'-'.Str::lower(Str::random(6)),
            'amount' => (float) $booking->amount,
            'currency' => 'PHP',
            'description' => 'RallyNest court booking '.$booking->reference.' · '
                .($booking->court?->name ?? 'Court').' · '
                .$booking->booking_date->format('D j M').' · '
                .hour_label($booking->start_hour).' to '.hour_label($booking->endsAtHour()),
            // Matches the 30-minute hold below.
            'invoice_duration' => 1800,
            'success_redirect_url' => route('booking.pay', $booking->reference),
            'failure_redirect_url' => route('booking.pay', $booking->reference),
        ];

        if ($booking->customer_email) {
            $body['customer'] = ['email' => $booking->customer_email];
        }

        // Empty means every channel switched on in the Xendit dashboard.
        if ($methods = config('services.xendit.methods')) {
            $body['payment_methods'] = $methods;
        }

        $response = Http::withBasicAuth((string) config('services.xendit.secret_key'), '')
            ->acceptJson()
            ->timeout(15)
            ->post('https://api.xendit.co/v2/invoices', $body);

        $id = $response->json('id');
        $url = $response->json('invoice_url');

        if (! $response->successful() || ! $id || ! $url) {
            throw new RuntimeException('Xendit invoice failed: HTTP '.$response->status().' '.$response->body());
        }

        return ['id' => $id, 'url' => $url];
    }

    /**
     * Xendit sends the dashboard's webhook verification token in x-callback-token.
     */
    public function validToken(?string $token): bool
    {
        $expected = (string) config('services.xendit.callback_token');

        return $expected !== '' && $token !== null && hash_equals($expected, $token);
    }
}
