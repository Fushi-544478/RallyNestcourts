<x-customer-layout :title="__('Payment')">
    <h1 class="rn-hero rn-center">Payment</h1>
    <p class="rn-note rn-center">Choose how you want to pay.</p>

    <div class="rn-card">
        <div class="rn-kv">
            <span>Reference</span>
            <span class="rn-ref">{{ $booking->reference }}</span>
        </div>
        <div class="rn-kv">
            <span>{{ $booking->court?->name }}</span>
            <span>{{ $booking->booking_date->format('D j M') }} · {{ hour_label($booking->start_hour) }} to {{ hour_label($booking->start_hour + $booking->hours) }}</span>
        </div>
        <div class="rn-kv">
            <span>Total</span>
            <span>₱{{ number_format((float) $booking->amount, 2) }}</span>
        </div>
    </div>

    @error('payment') <div class="rn-err">{{ $message }}</div> @enderror

    @if ($xendit)
        @if ($checkoutStarted)
            <p class="rn-note rn-center">If you already paid on Xendit, we are waiting for their confirmation. Refresh this page in a moment.</p>
        @endif

        <form method="POST" action="{{ route('booking.pay.checkout', $booking->reference) }}" class="rn-form">
            @csrf
            <button type="submit" class="rn-btn primary full">Pay online (GCash, Maya, card, QR Ph)</button>
        </form>
    @elseif (! $simulated)
        <p class="rn-note rn-center">Online payment is not available yet. Please book and pay at the counter.</p>
    @else
    <div class="rn-stack" style="flex-direction:row;gap:8px;">
        <button type="button" id="tab-gcash" class="rn-btn primary full">GCash</button>
        <button type="button" id="tab-bank" class="rn-btn full">Bank transfer</button>
    </div>

    <div id="gcash-section">
        <p class="rn-note">Enter your GCash number to pay.</p>

        <form method="POST" action="{{ route('booking.pay.gcash', $booking->reference) }}" class="rn-form">
            @csrf

            <label class="rn-field">GCash number
                <input type="tel" name="gcash_number" value="{{ old('gcash_number') }}" maxlength="20" placeholder="09XX XXX XXXX" required>
            </label>
            @error('gcash_number') <div class="rn-err">{{ $message }}</div> @enderror

            <button type="submit" class="rn-btn primary full">Pay with GCash</button>
        </form>
    </div>

    <div id="bank-section" style="display:none;">
        <p class="rn-note">Fill in your bank transfer details to continue.</p>

        <form method="POST" action="{{ route('booking.pay.bank', $booking->reference) }}" class="rn-form">
            @csrf

            <label class="rn-field">Bank name
                <input type="text" name="bank_name" value="{{ old('bank_name') }}" required>
            </label>
            @error('bank_name') <div class="rn-err">{{ $message }}</div> @enderror

            <label class="rn-field">Account name
                <input type="text" name="account_name" value="{{ old('account_name') }}" required>
            </label>
            @error('account_name') <div class="rn-err">{{ $message }}</div> @enderror

            <label class="rn-field">Account number
                <input type="text" name="account_number" value="{{ old('account_number') }}" required>
            </label>
            @error('account_number') <div class="rn-err">{{ $message }}</div> @enderror

            <label class="rn-field">Reference number
                <input type="text" name="reference_number" value="{{ old('reference_number') }}" required>
            </label>
            @error('reference_number') <div class="rn-err">{{ $message }}</div> @enderror

            <button type="submit" class="rn-btn primary full">Pay by bank transfer</button>
        </form>
    </div>

    <script>
        (function () {
            function show(method) {
                document.getElementById('gcash-section').style.display = method === 'gcash' ? 'block' : 'none';
                document.getElementById('bank-section').style.display = method === 'bank' ? 'block' : 'none';
            }
            document.getElementById('tab-gcash').addEventListener('click', function () { show('gcash'); });
            document.getElementById('tab-bank').addEventListener('click', function () { show('bank'); });
            show('gcash');
        })();
    </script>
    @endif
</x-customer-layout>
