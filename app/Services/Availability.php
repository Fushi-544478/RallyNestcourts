<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\OpenPlaySession;
use App\Models\Setting;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * One place that answers "is this court free at this hour?".
 * Online bookings, walk-ins, blocks and open play all share the same schedule.
 */
class Availability
{
    private Setting $setting;

    public function __construct(?Setting $setting = null)
    {
        $this->setting = $setting ?? Setting::current();
    }

    public function setting(): Setting
    {
        return $this->setting;
    }

    /** @return Collection<int, Court> */
    public function courts(): Collection
    {
        return Court::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** @return list<int> */
    public function hours(): array
    {
        return range($this->setting->open_hour, $this->setting->close_hour - 1);
    }

    public function priceFor(int $hours): float
    {
        return round((float) $this->setting->court_rate * $hours, 2);
    }

    /**
     * The grid of one day: every court and every hour with its state.
     *
     * @return array{courts: Collection<int, Court>, hours: list<int>, grid: array<int, array<int, array{state: string, booking: ?Booking, block: ?CourtBlock, session: ?OpenPlaySession}>>}
     */
    public function forDate(CarbonInterface $date): array
    {
        $day = $date->toDateString();
        $courts = $this->courts();
        $hours = $this->hours();

        $bookings = $this->activeBookings($day);
        $blocks = CourtBlock::query()->whereDate('block_date', $day)->get();
        $sessions = OpenPlaySession::query()
            ->whereDate('session_date', $day)
            ->where('status', 'open')
            ->with('courts')
            ->withCount(['players' => fn ($query) => $query->where('status', '!=', 'cancelled')])
            ->get();

        $isToday = $day === now()->toDateString();
        $nowHour = (int) now()->format('G');

        $grid = [];

        foreach ($courts as $court) {
            foreach ($hours as $hour) {
                $state = 'free';
                $booking = null;
                $block = null;
                $session = null;

                if ($isToday && $hour < $nowHour) {
                    $state = 'past';
                }

                foreach ($bookings as $candidate) {
                    if ($candidate->court_id === $court->id && $candidate->coversHour($hour)) {
                        $state = 'booked';
                        $booking = $candidate;
                        break;
                    }
                }

                if ($state === 'free') {
                    foreach ($sessions as $candidate) {
                        if ($candidate->courts->contains('id', $court->id) && $hour >= $candidate->start_hour && $hour < $candidate->start_hour + $candidate->hours) {
                            $state = 'openplay';
                            $session = $candidate;
                            break;
                        }
                    }
                }

                if ($state === 'free') {
                    foreach ($blocks as $candidate) {
                        if ($candidate->court_id === $court->id && $hour >= $candidate->start_hour && $hour < $candidate->start_hour + $candidate->hours) {
                            $state = 'blocked';
                            $block = $candidate;
                            break;
                        }
                    }
                }

                $grid[$court->id][$hour] = ['state' => $state, 'booking' => $booking, 'block' => $block, 'session' => $session];
            }
        }

        return ['courts' => $courts, 'hours' => $hours, 'grid' => $grid];
    }

    /**
     * The slot a page is showing, and how many free hours follow it.
     *
     * @param  array{grid: array<int, array<int, array{state: string}>>}  $data
     * @return array{selected: ?array{court_id: int, hour: int}, maxHours: int}
     */
    public function selection(array $data, ?int $courtId, ?int $hour, int $limit = 6): array
    {
        if ($courtId === null || $hour === null) {
            return ['selected' => null, 'maxHours' => 1];
        }

        if (($data['grid'][$courtId][$hour]['state'] ?? null) !== 'free') {
            return ['selected' => null, 'maxHours' => 1];
        }

        $maxHours = 0;

        for ($h = $hour; $h < $this->setting->close_hour; $h++) {
            if (($data['grid'][$courtId][$h]['state'] ?? null) !== 'free') {
                break;
            }

            $maxHours++;
        }

        return [
            'selected' => ['court_id' => $courtId, 'hour' => $hour],
            'maxHours' => max(1, min($limit, $maxHours)),
        ];
    }

    /**
     * True when the whole range is free. A pending booking holds its slot
     * until hold_expires_at passes.
     */
    public function isFree(int $courtId, CarbonInterface $date, int $startHour, int $hours, ?int $ignoreBookingId = null): bool
    {
        if ($hours < 1) {
            return false;
        }

        if ($startHour < $this->setting->open_hour) {
            return false;
        }

        if ($startHour + $hours > $this->setting->close_hour) {
            return false;
        }

        $day = $date->toDateString();

        // An hour that has already passed today cannot be booked.
        if ($day === now()->toDateString() && $startHour < (int) now()->format('G')) {
            return false;
        }
        $end = $startHour + $hours;

        $taken = $this->activeBookings($day)
            ->when($ignoreBookingId, fn (Collection $rows) => $rows->where('id', '!=', $ignoreBookingId))
            ->contains(fn (Booking $booking) => $booking->court_id === $courtId
                && $startHour < $booking->endsAtHour()
                && $end > $booking->start_hour);

        if ($taken) {
            return false;
        }

        $blocked = CourtBlock::query()
            ->whereDate('block_date', $day)
            ->where('court_id', $courtId)
            ->get()
            ->contains(fn (CourtBlock $block) => $startHour < $block->start_hour + $block->hours && $end > $block->start_hour);

        if ($blocked) {
            return false;
        }

        $openPlay = OpenPlaySession::query()
            ->whereDate('session_date', $day)
            ->where('status', 'open')
            ->whereHas('courts', fn ($query) => $query->where('courts.id', $courtId))
            ->get()
            ->contains(fn (OpenPlaySession $session) => $startHour < $session->start_hour + $session->hours && $end > $session->start_hour);

        return ! $openPlay;
    }

    /** @return Collection<int, Booking> */
    private function activeBookings(string $day): Collection
    {
        return Booking::query()
            ->whereDate('booking_date', $day)
            ->where(function ($query) {
                $query->where('status', 'paid')
                    ->orWhere(function ($pending) {
                        $pending->where('status', 'pending')
                            ->where(function ($hold) {
                                $hold->whereNull('hold_expires_at')
                                    ->orWhere('hold_expires_at', '>', now());
                            });
                    });
            })
            ->get();
    }
}
