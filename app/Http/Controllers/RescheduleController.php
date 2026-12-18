<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\RescheduleRequest;
use App\Models\Setting;
use App\Services\Availability;
use App\Services\Rescheduler;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RescheduleController extends Controller
{
    /**
     * Customer page: the requests that wait for the owner or the manager.
     */
    public function index(Request $request): View
    {
        $tab = in_array($request->query('tab'), ['pending', 'approved', 'declined'], true)
            ? $request->query('tab')
            : 'pending';

        $requests = RescheduleRequest::query()
            ->where('status', $tab)
            ->with(['booking', 'court'])
            ->when($tab === 'pending', fn ($query) => $query->orderBy('id'))
            ->when($tab !== 'pending', fn ($query) => $query->latest('decided_at'))
            ->limit(50)
            ->get();

        $selected = $request->filled('request')
            ? $requests->firstWhere('id', (int) $request->query('request'))
            : null;

        return view('reschedules.index', [
            'tab' => $tab,
            'requests' => $requests,
            'selected' => $selected,
            'counts' => [
                'pending' => RescheduleRequest::query()->pending()->count(),
                'approved' => RescheduleRequest::query()->where('status', 'approved')->count(),
                'declined' => RescheduleRequest::query()->where('status', 'declined')->count(),
            ],
            'fee' => (float) Setting::current()->reschedule_fee,
        ]);
    }

    /**
     * A customer asks for a new time from the find page.
     */
    public function request(Request $request, Rescheduler $rescheduler): RedirectResponse
    {
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:20'],
            'mobile' => ['required', 'string', 'max:20'],
            'date' => ['required', 'date', 'after_or_equal:today'],
            'start_hour' => ['required', 'integer', 'min:0', 'max:23'],
            'reason' => ['required', 'in:rain,schedule_conflict,other'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $setting = Setting::current();
        $startHour = (int) $data['start_hour'];

        if ($startHour < $setting->open_hour || $startHour >= $setting->close_hour) {
            return back()
                ->withInput()
                ->withErrors(['start_hour' => 'Pick a time inside our open hours.']);
        }

        $booking = Booking::query()
            ->whereRaw('upper(reference) = ?', [strtoupper($data['reference'])])
            ->where('customer_mobile', $data['mobile'])
            ->first();

        if (! $booking) {
            return back()
                ->withInput()
                ->withErrors(['reference' => 'No booking matches that reference and mobile number.']);
        }

        if (! in_array($booking->status, ['paid', 'pending'], true) || $booking->booking_date->lt(today())) {
            return back()
                ->withInput()
                ->withErrors(['reference' => 'This booking can no longer be moved. Please call the counter.']);
        }

        if ($booking->rescheduleRequests()->pending()->exists()) {
            return back()
                ->withInput()
                ->withErrors(['reference' => 'You already asked to move this booking. Please wait for our call.']);
        }

        $rescheduler->request(
            $booking,
            Carbon::parse($data['date'])->startOfDay(),
            $startHour,
            $data['reason'],
            $data['note'] ?? null,
        );

        CustomerBookingController::rememberOwnBooking($booking);

        return redirect()->route('booking.reschedule.sent', $booking->reference);
    }

    /**
     * Customer page: the request is in, the owner has not decided yet.
     */
    public function sent(Booking $booking): View|RedirectResponse
    {
        CustomerBookingController::ensureOwnBooking($booking);

        $reschedule = $booking->rescheduleRequests()->latest('id')->first();

        if (! $reschedule) {
            return redirect()->route('booking.find');
        }

        return view('customer.reschedule-sent', [
            'booking' => $booking->load('court'),
            'reschedule' => $reschedule,
            'fee' => (float) Setting::current()->reschedule_fee,
        ]);
    }

    /**
     * Staff move at the desk, for example when rain stops play.
     */
    public function move(Request $request, Booking $booking, Rescheduler $rescheduler): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date', 'after_or_equal:today'],
            'start_hour' => ['required', 'integer', 'min:0', 'max:23'],
            'reason' => ['required', 'in:rain,schedule_conflict,other'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $booking->load('court');
        $newDate = Carbon::parse($data['date'])->startOfDay();

        if ($this->feeIsWaiting($booking)) {
            return back()->withErrors(['slot' => 'This booking already has a reschedule fee waiting in the POS cart. Finish or remove that sale first.']);
        }

        if ($booking->booking_date->isSameDay($newDate) && (int) $data['start_hour'] === $booking->start_hour) {
            return back()->withErrors(['slot' => 'Pick a new time for this booking.']);
        }

        $from = slot_label($booking->booking_date, $booking->start_hour);

        $rescheduler->moveNow(
            $booking,
            $newDate,
            (int) $data['start_hour'],
            $data['reason'],
            $data['note'] ?? null,
            $request->user(),
        );

        $fee = $this->addFeeToCart($booking);

        return redirect()
            ->route('pos.index')
            ->with('status', 'Booking '.$booking->reference.' moved from '.$from
                .' to '.slot_label($booking->booking_date, $booking->start_hour)
                .'. The ₱'.number_format($fee, 2).' reschedule fee is in the cart.');
    }

    public function approve(Request $request, RescheduleRequest $rescheduleRequest, Rescheduler $rescheduler): RedirectResponse
    {
        if ($rescheduleRequest->booking && $this->feeIsWaiting($rescheduleRequest->booking)) {
            return back()->withErrors(['request' => 'This booking already has a reschedule fee waiting in the POS cart. Finish or remove that sale first.']);
        }

        $rescheduler->approve($rescheduleRequest, $request->user());

        $booking = $rescheduleRequest->booking;
        $fee = $this->addFeeToCart($booking);

        return redirect()
            ->route('reschedules.index')
            ->with('status', 'Approved. '.$booking->reference.' is now on '
                .slot_label($booking->booking_date, $booking->start_hour)
                .'. The ₱'.number_format($fee, 2).' fee is in the POS cart.');
    }

    public function decline(Request $request, RescheduleRequest $rescheduleRequest, Rescheduler $rescheduler): RedirectResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $rescheduler->decline($rescheduleRequest, $request->user(), $data['note'] ?? null);

        return redirect()
            ->route('reschedules.index')
            ->with('status', 'Request declined. The booking stays where it is.');
    }

    /**
     * Desk screen: find a paid booking and move it for a customer at the counter.
     */
    public function walkIn(Request $request, Availability $availability): View
    {
        $reference = strtoupper(trim((string) $request->input('reference', '')));
        $booking = null;
        $lookupError = null;

        if ($reference !== '') {
            $booking = Booking::query()
                ->with('court')
                ->whereRaw('upper(reference) = ?', [$reference])
                ->first();

            if (! $booking) {
                $lookupError = 'No booking with that reference.';
            } elseif ($booking->status !== 'paid') {
                $lookupError = 'Only paid bookings can be moved here.';
                $booking = null;
            } elseif ($booking->booking_date->lt(today())) {
                $lookupError = 'That booking is already in the past.';
                $booking = null;
            } elseif ($this->feeIsWaiting($booking)) {
                $lookupError = 'This booking already has a reschedule fee waiting in the POS cart. Finish or remove that sale first.';
                $booking = null;
            }
        }

        $date = $booking?->booking_date ?? today();

        if ($request->filled('date') && Carbon::hasFormat((string) $request->input('date'), 'Y-m-d')) {
            $date = Carbon::parse((string) $request->input('date'))->startOfDay();
        }

        $data = $booking ? $availability->forDate($date) : null;

        $courtId = $request->filled('court') ? (int) $request->input('court') : null;
        $startHour = $request->filled('start') ? (int) $request->input('start') : null;
        $selected = null;
        $slotError = null;

        if ($booking && $courtId !== null && $startHour !== null && $data['courts']->contains('id', $courtId)) {
            if ($availability->isFree($courtId, $date, $startHour, $booking->hours, $booking->id)) {
                $selected = ['court_id' => $courtId, 'hour' => $startHour];
            } else {
                $slotError = 'That time is not free. Pick another time.';
            }
        }

        return view('reschedules.walk-in', [
            'reference' => $reference,
            'sample' => Booking::query()
                ->where('status', 'paid')
                ->whereDate('booking_date', '>=', today())
                ->orderBy('booking_date')
                ->orderBy('start_hour')
                ->value('reference'),
            'booking' => $booking,
            'lookupError' => $lookupError,
            'date' => $date,
            'courts' => $data['courts'] ?? collect(),
            'hours' => $data['hours'] ?? [],
            'grid' => $data['grid'] ?? [],
            'selected' => $selected,
            'slotError' => $slotError,
            'fee' => (float) Setting::current()->reschedule_fee,
            'days' => collect(range(0, 6))->map(fn (int $offset) => today()->addDays($offset)),
        ]);
    }

    /**
     * Desk screen: move the booking now and put the fee in the POS cart.
     */
    public function sendWalkIn(Request $request, Rescheduler $rescheduler): RedirectResponse
    {
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:20'],
            'date' => ['required', 'date', 'after_or_equal:today'],
            'court_id' => ['required', 'integer', 'exists:courts,id'],
            'start_hour' => ['required', 'integer', 'min:0', 'max:23'],
        ]);

        $booking = Booking::query()
            ->whereRaw('upper(reference) = ?', [strtoupper(trim($data['reference']))])
            ->first();

        if (! $booking) {
            return back()->withErrors(['reference' => 'No booking with that reference.']);
        }

        if ($booking->status !== 'paid') {
            return back()->withErrors(['reference' => 'Only paid bookings can be moved here.']);
        }

        if ($booking->booking_date->lt(today())) {
            return back()->withErrors(['reference' => 'That booking is already in the past.']);
        }

        if ($this->feeIsWaiting($booking)) {
            return back()->withErrors(['reference' => 'This booking already has a reschedule fee waiting in the POS cart. Finish or remove that sale first.']);
        }

        $newDate = Carbon::parse($data['date'])->startOfDay();

        if ($booking->booking_date->isSameDay($newDate)
            && (int) $data['court_id'] === $booking->court_id
            && (int) $data['start_hour'] === $booking->start_hour) {
            return back()->withErrors(['reference' => 'Pick a new time for this booking.']);
        }

        $from = slot_label($booking->booking_date, $booking->start_hour);

        $rescheduler->moveNow(
            $booking,
            $newDate,
            (int) $data['start_hour'],
            'other',
            'Walk-in reschedule at the counter',
            $request->user(),
            (int) $data['court_id'],
        );

        $fee = $this->addFeeToCart($booking);

        return redirect()
            ->route('pos.index')
            ->with('status', 'Booking '.$booking->reference.' moved from '.$from
                .' to '.slot_label($booking->booking_date, $booking->start_hour)
                .'. The ₱'.number_format($fee, 2).' reschedule fee is in the cart.');
    }

    /**
     * True when the POS cart already holds a reschedule fee for this booking.
     */
    private function feeIsWaiting(Booking $booking): bool
    {
        foreach (session('pos_cart', []) as $line) {
            if (($line['kind'] ?? null) === 'reschedule_fee'
                && (int) ($line['booking_id'] ?? 0) === $booking->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Put the reschedule fee in the POS cart, so staff collect it at the counter.
     */
    private function addFeeToCart(Booking $booking): float
    {
        $fee = round((float) Setting::current()->reschedule_fee, 2);

        $cart = session('pos_cart', []);
        $cart[] = [
            'kind' => 'reschedule_fee',
            'item_id' => null,
            'booking_id' => $booking->id,
            'description' => 'Reschedule fee · '.$booking->reference,
            'quantity' => 1,
            'unit_price' => $fee,
        ];
        session(['pos_cart' => $cart]);

        return $fee;
    }
}
