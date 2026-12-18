<?php

use App\Models\Setting;

it('sends browser security headers', function () {
    Setting::current();

    $this->get(route('policy'))
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
});

it('stops one visitor from holding many slots in a minute', function () {
    foreach (range(1, 5) as $i) {
        $this->post(route('booking.store'))->assertStatus(302);
    }

    $this->post(route('booking.store'))->assertStatus(429);
});
