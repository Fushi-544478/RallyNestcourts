# RallyNest Courts

Booking and front-desk app for a pickleball venue, built with Laravel.

- **Customers** (no login): pick a court and hour, hold it for 15 minutes, pay, find a booking, ask to reschedule.
- **Onsite manager**: today's courts, walk-ins, POS, open play sessions, inventory.
- **Manager**: plus bookings, reports, reschedule requests, rain moves, audit log.
- **Owner**: plus settings, staff accounts and courts.

## Run it locally

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
composer run dev   # or: php artisan serve and npm run dev
```

The scheduler cancels expired holds every minute: run `php artisan schedule:work` locally, or a cron entry for `schedule:run` in production.

## Payments (Xendit)

Online bookings are paid on Xendit's hosted invoice page (GCash, Maya, cards, QR Ph and whatever else is switched on in the Xendit dashboard).

1. In the Xendit dashboard, go to Settings > API keys and create a secret key with write access to Money-in. Put it in `XENDIT_SECRET_KEY` (`xnd_development_...` in test mode).
2. Go to Settings > Webhooks, set the Invoices "paid" URL to `https://<your-domain>/webhooks/xendit`, and copy the verification token into `XENDIT_CALLBACK_TOKEN`.
3. Optional: `XENDIT_PAYMENT_METHODS` limits the channels, for example `GCASH,PAYMAYA,CREDIT_CARD,QRPH`. Empty offers every channel switched on in the dashboard.

The booking turns paid only when Xendit's callback arrives with the right token. If a payment lands after the hold ended and someone else took the slot, the booking is not revived; the audit log records `booking.payment_conflict` so staff can refund it in Xendit.

Without a Xendit key, `PAYMENTS_SIMULATED=true` shows a fake payment form for local testing. It is off by default when `APP_ENV=production`.

## Tests

```bash
php artisan test
```
