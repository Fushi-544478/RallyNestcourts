<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Court;
use App\Models\OpenPlaySession;
use App\Models\Payment;
use App\Models\Setting;
use App\Services\Availability;
use App\Services\Booker;
use App\Services\Xendit;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class CustomerBookingController extends Controller
{
    public function home(Availability $availability): View
    {
        return view('customer.home', [
            'setting' => $availability->setting(),
            'courts' => $availability->courts(),
        ]);
    }

    /**
     * The customer picks a date and a free hour. The chosen slot comes back
     * as query parameters, so the page needs no JavaScript.
     */
    public function slots(Request $request, Availability $availability): View
    {
        $date = $this->dateFrom($request);

        $data = $availability->forDate($date);

        $selection = $availability->selection(
            $data,
            $request->filled('court') ? (int) $request->input('court') : null,
            $request->filled('hour') ? (int) $request->input('hour') : null,
            limit: 4,
        );

        // The customer taps a free hour, then taps the next free hours to make
        // one booking. The count can never pass the free hours in a row.
        $picked = max(1, (int) $request->input('hours', 1));

        return view('customer.slots', [
            'date' => $date,
            'courts' => $data['courts'],
            'hours' => $data['hours'],
            'grid' => $data['grid'],
            'selected' => $selection['selected'],
            'picked' => min($picked, $selection['maxHours']),
            'maxHours' => $selection['maxHours'],
            'setting' => $availability->setting(),
            'days' => collect(range(0, 6))->map(fn (int $offset) => today()->addDays($offset)),
        ]);
    }

    public function details(Request $request, Availability $availability): View|RedirectResponse
    {
        $data = $request->validate([
            'court_id' => ['required', 'integer', 'exists:courts,id'],
            'date' => ['required', 'date', 'after_or_equal:today'],
            'start_hour' => ['required', 'integer', 'min:0', 'max:23'],
            'hours' => ['required', 'integer', 'min:1', 'max:4'],
        ]);

        $date = Carbon::parse($data['date'])->startOfDay();
        $court = Court::query()->find($data['court_id']);

        if (! $court || ! $availability->isFree((int) $data['court_id'], $date, (int) $data['start_hour'], (int) $data['hours'])) {
            return redirect()
                ->route('booking.slots', ['date' => $date->toDateString()])
                ->withErrors(['slot' => 'That slot is no longer free. Please pick another one.']);
        }

        return view('customer.details', [
            'court' => $court,
            'date' => $date,
            'startHour' => (int) $data['start_hour'],
            'hours' => (int) $data['hours'],
            'setting' => $availability->setting(),
            'total' => $availability->priceFor((int) $data['hours']),
        ]);
    }

    /**
     * The booking starts as pending and holds its slot for 15 minutes.
     * The customer then pays on the payment page.
     */
    public function store(Request $request, Availability $availability, Booker $booker): RedirectResponse
    {
        $data = $request->validate([
            'court_id' => ['required', 'integer', 'exists:courts,id'],
            'date' => ['required', 'date', 'after_or_equal:today'],
            'start_hour' => ['required', 'integer', 'min:0', 'max:23'],
            'hours' => ['required', 'integer', 'min:1', 'max:4'],
            'name' => ['required', 'string', 'max:100'],
            'mobile' => ['required', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:150'],
            'agree' => ['accepted'],
        ], [
            'agree.accepted' => 'Please agree to the booking and rain policy.',
        ]);

        $date = Carbon::parse($data['date'])->startOfDay();

        $booking = $booker->create(
            (int) $data['court_id'],
            $date,
            (int) $data['start_hour'],
            (int) $data['hours'],
            [
                'customer_name' => $data['name'],
                'customer_mobile' => $data['mobile'],
                'customer_email' => $data['email'] ?? null,
                'source' => 'online',
                'status' => 'pending',
                'amount' => $availability->priceFor((int) $data['hours']),
                'hold_expires_at' => now()->addMinutes(15),
            ],
            'RN',
        );

        if (! $booking) {
            return back()
                ->withInput()
                ->withErrors(['slot' => 'That slot was just booked. Please pick another time.']);
        }

        AuditLog::record('booking.created', $booking, [
            'reference' => $booking->reference,
            'court_id' => $booking->court_id,
            'date' => $booking->booking_date->toDateString(),
            'start_hour' => $booking->start_hour,
            'hours' => $booking->hours,
            'amount' => (float) $booking->amount,
        ]);

        self::rememberOwnBooking($booking);

        return redirect()->route('booking.pay', $booking->reference);
    }

    /**
     * The payment page: Xendit when its key is set, otherwise the simulator
     * for local use (PAYMENTS_SIMULATED).
     */
    public function pay(Booking $booking, Xendit $xendit): View|RedirectResponse
    {
        $this->ensureOwnBooking($booking);

        if ($booking->status === 'paid') {
            return redirect()->route('booking.confirmed', $booking->reference);
        }

        return view('customer.pay', [
            'booking' => $booking->load('court'),
            'xendit' => $xendit->enabled(),
            'simulated' => (bool) config('services.payments.simulate'),
            'checkoutStarted' => $booking->payments()->where('status', 'pending')->exists(),
        ]);
    }

    /**
     * Send the customer to Xendit's invoice page. The booking becomes paid
     * when Xendit's callback arrives, not when the customer returns.
     */
    public function checkout(Booking $booking, Xendit $xendit): RedirectResponse
    {
        $this->ensureOwnBooking($booking);

        abort_unless($xendit->enabled(), 404);

        if ($booking->status === 'paid') {
            return redirect()->route('booking.confirmed', $booking->reference);
        }

        if ($booking->status !== 'pending' || ($booking->hold_expires_at && $booking->hold_expires_at->isPast())) {
            return redirect()
                ->route('booking.slots', ['date' => $booking->booking_date->toDateString()])
                ->withErrors(['slot' => 'Your 15-minute hold ended before payment. Please book the slot again.']);
        }

        try {
            $checkout = $xendit->createInvoice($booking);
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['payment' => 'We could not reach Xendit. Please try again in a moment.']);
        }

        Payment::create([
            'booking_id' => $booking->id,
            'provider' => 'xendit',
            'amount' => $booking->amount,
            'status' => 'pending',
            'provider_reference' => $checkout['id'],
        ]);

        // Give the customer time to finish on Xendit's page.
        $booking->update(['hold_expires_at' => now()->addMinutes(30)]);

        return redirect()->away($checkout['url']);
    }

    /**
     * Marks the booking paid, the way the gateway callback would.
     */
    public function payConfirm(Booking $booking): RedirectResponse
    {
        return $this->markPaid($booking, 'gcash', 'pay_'.Str::random(24));
    }

    /**
     * Marks the booking paid after the customer enters a GCash number.
     */
    public function payGcash(Request $request, Booking $booking): RedirectResponse
    {
        $data = $request->validate([
            'gcash_number' => ['required', 'string', 'max:20'],
        ]);

        return $this->markPaid($booking, 'gcash', 'gcash_'.$data['gcash_number']);
    }

    /**
     * Marks the booking paid after the customer fills in the bank transfer
     * details. The bank transfer is simulated, like the GCash step.
     */
    public function payBank(Request $request, Booking $booking): RedirectResponse
    {
        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:100'],
            'account_name' => ['required', 'string', 'max:100'],
            'account_number' => ['required', 'string', 'max:50'],
            'reference_number' => ['required', 'string', 'max:50'],
        ]);

        return $this->markPaid($booking, 'bank_transfer', 'bank_'.$data['reference_number']);
    }

    /**
     * Mark a held booking paid. Only the customer who made the booking may
     * pay, only while the simulator is on, and only while the hold is live:
     * once the hold ends the slot may belong to someone else.
     */
    private function markPaid(Booking $booking, string $method, string $providerReference): RedirectResponse
    {
        $this->ensureOwnBooking($booking);

        abort_unless(config('services.payments.simulate'), 404);

        $paid = DB::transaction(function () use ($booking, $method, $providerReference) {
            $booking = Booking::query()->whereKey($booking->getKey())->lockForUpdate()->first();

            if ($booking->status === 'paid') {
                return true;
            }

            if ($booking->status !== 'pending'
                || ($booking->hold_expires_at && $booking->hold_expires_at->isPast())) {
                return false;
            }

            $booking->update([
                'status' => 'paid',
                'payment_method' => $method,
                'paid_at' => now(),
                'hold_expires_at' => null,
            ]);

            Payment::create([
                'booking_id' => $booking->id,
                'provider' => 'simulated',
                'method' => $method,
                'amount' => $booking->amount,
                'status' => 'paid',
                'provider_reference' => $providerReference,
                'paid_at' => now(),
            ]);

            AuditLog::record('booking.paid', $booking, [
                'reference' => $booking->reference,
                'amount' => (float) $booking->amount,
                'provider' => 'simulated',
            ]);

            return true;
        });

        if (! $paid) {
            return redirect()
                ->route('booking.slots', ['date' => $booking->booking_date->toDateString()])
                ->withErrors(['slot' => 'Your 15-minute hold ended before payment. Please book the slot again.']);
        }

        return redirect()->route('booking.confirmed', $booking->reference);
    }

    public function confirmed(Booking $booking): View
    {
        $this->ensureOwnBooking($booking);

        // Keep the reference on this phone, so the customer does not have to
        // type it again on the "Find my booking" page.
        session(['last_booking' => [
            'reference' => $booking->reference,
            'mobile' => $booking->customer_mobile,
        ]]);

        return view('customer.confirmed', [
            'booking' => $booking->load('court'),
        ]);
    }

    /**
     * The open play sessions a customer can join at the counter.
     */
    public function openPlay(Availability $availability): View
    {
        return view('customer.open-play', [
            'setting' => $availability->setting(),
            'sessions' => OpenPlaySession::query()
                ->where('status', 'open')
                ->whereDate('session_date', '>=', today())
                ->with('courts')
                ->orderBy('session_date')
                ->orderBy('start_hour')
                ->limit(10)
                ->get(),
        ]);
    }

    public function findForm(): View
    {
        return view('customer.find', [
            'booking' => null,
            'bookings' => null,
            'searched' => false,
            'byMobile' => false,
            'setting' => Setting::current(),
            'reference' => session('last_booking.reference'),
            'mobile' => session('last_booking.mobile'),
        ]);
    }

    public function find(Request $request): View
    {
        $data = $request->validate([
            'reference' => ['nullable', 'string', 'max:20'],
            'mobile' => ['required', 'string', 'max:20'],
        ]);

        $reference = trim((string) ($data['reference'] ?? ''));
        $mobile = $data['mobile'];

        // With a reference, match that one booking for this mobile number.
        if ($reference !== '') {
            $booking = Booking::query()
                ->with('court')
                ->whereRaw('upper(reference) = ?', [strtoupper($reference)])
                ->where('customer_mobile', $mobile)
                ->first();

            if ($booking) {
                self::rememberOwnBooking($booking);
            }

            return view('customer.find', [
                'booking' => $booking,
                'bookings' => null,
                'searched' => true,
                'byMobile' => false,
                'setting' => Setting::current(),
                'reference' => $reference,
                'mobile' => $mobile,
            ]);
        }

        // Without a reference, show every booking for this mobile number.
        $bookings = Booking::query()
            ->with('court')
            ->where('customer_mobile', $mobile)
            ->orderByDesc('booking_date')
            ->orderByDesc('start_hour')
            ->limit(20)
            ->get();

        return view('customer.find', [
            'booking' => null,
            'bookings' => $bookings,
            'searched' => true,
            'byMobile' => true,
            'setting' => Setting::current(),
            'reference' => '',
            'mobile' => $mobile,
        ]);
    }

    /**
     * Bookings this browser made or proved it owns (reference and mobile).
     * Pages keyed only by the reference check this list, so a guessed
     * reference shows nothing.
     */
    public static function rememberOwnBooking(Booking $booking): void
    {
        $own = session('own_bookings', []);

        if (! in_array($booking->reference, $own, true)) {
            $own[] = $booking->reference;
            session(['own_bookings' => array_slice($own, -20)]);
        }
    }

    public static function ensureOwnBooking(Booking $booking): void
    {
        abort_unless(in_array($booking->reference, session('own_bookings', []), true), 404);
    }

    /**
     * Read a Y-m-d date from the URL, or fall back to today.
     */
    private function dateFrom(Request $request): Carbon
    {
        $value = (string) $request->input('date', '');

        if ($value !== '' && Carbon::hasFormat($value, 'Y-m-d')) {
            return Carbon::parse($value)->startOfDay();
        }

        return today();
    }

    public function policy(Availability $availability): View
    {
        return view('customer.policy', [
            'setting' => $availability->setting(),
        ]);
    }
}
