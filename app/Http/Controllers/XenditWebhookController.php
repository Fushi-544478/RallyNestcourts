<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Payment;
use App\Services\Availability;
use App\Services\BookingLock;
use App\Services\Xendit;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Xendit calls this when an invoice changes. This is the only place that
 * marks an online booking paid when the real gateway is on.
 */
class XenditWebhookController extends Controller
{
    public function __invoke(Request $request, Xendit $xendit, Availability $availability, BookingLock $lock): Response
    {
        if (! $xendit->validToken($request->header('x-callback-token'))) {
            return response('Invalid token', 401);
        }

        if (! in_array($request->input('status'), ['PAID', 'SETTLED'], true)) {
            return response('Ignored', 200);
        }

        $invoiceId = (string) $request->input('id');
        $method = substr(strtolower((string) ($request->input('payment_channel') ?: $request->input('payment_method') ?: 'xendit')), 0, 20);
        $amount = round((float) ($request->input('paid_amount') ?? $request->input('amount', 0)), 2);

        DB::transaction(function () use ($invoiceId, $method, $amount, $availability, $lock) {
            $lock->hold();

            $payment = Payment::query()
                ->where('provider', 'xendit')
                ->where('provider_reference', $invoiceId)
                ->lockForUpdate()
                ->first();

            // Unknown invoice, or a repeat delivery (PAID then SETTLED) we already handled.
            if (! $payment || $payment->status === 'paid' || ! $payment->booking_id) {
                return;
            }

            $booking = Booking::query()->whereKey($payment->booking_id)->lockForUpdate()->first();

            $payment->update([
                'status' => 'paid',
                'method' => $method,
                'amount' => $amount ?: $payment->amount,
                'paid_at' => now(),
            ]);

            if ($booking && $booking->status === 'paid') {
                AuditLog::record('booking.paid_twice', $booking, [
                    'reference' => $booking->reference,
                    'invoice' => $invoiceId,
                    'amount' => $amount,
                    'note' => 'Booking was already paid. Refund this payment in Xendit.',
                ]);

                return;
            }

            // The hold may have run out while the customer paid. Keep the
            // booking only if nobody else has taken the slot since.
            $slotStillOurs = $booking
                && in_array($booking->status, ['pending', 'cancelled'], true)
                && $availability->isFree($booking->court_id, $booking->booking_date, $booking->start_hour, $booking->hours, $booking->id);

            if (! $slotStillOurs) {
                AuditLog::record('booking.payment_conflict', $booking ?? $payment, [
                    'reference' => $booking?->reference,
                    'invoice' => $invoiceId,
                    'amount' => $amount,
                    'note' => 'Paid after the slot was taken. Refund this payment in Xendit.',
                ]);

                return;
            }

            $booking->update([
                'status' => 'paid',
                'payment_method' => $method,
                'paid_at' => now(),
                'hold_expires_at' => null,
            ]);

            AuditLog::record('booking.paid', $booking, [
                'reference' => $booking->reference,
                'amount' => $amount,
                'provider' => 'xendit',
                'method' => $method,
            ]);
        });

        return response('OK', 200);
    }
}
