<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\CourtBlockController;
use App\Http\Controllers\CourtManageController;
use App\Http\Controllers\CourtScheduleController;
use App\Http\Controllers\CustomerBookingController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OpenPlayController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RainController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RescheduleController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\StaffAccountController;
use App\Http\Controllers\WalkInController;
use App\Http\Controllers\XenditWebhookController;
use Illuminate\Support\Facades\Route;

// Customer pages. No login: a customer books as a guest.
Route::get('/', [CustomerBookingController::class, 'home'])->name('home');
Route::get('/book', [CustomerBookingController::class, 'slots'])->name('booking.slots');
Route::get('/book/details', [CustomerBookingController::class, 'details'])->name('booking.details');
// Each online booking holds a slot for 15 minutes, so cap how fast one visitor can make them.
Route::post('/book', [CustomerBookingController::class, 'store'])->name('booking.store')->middleware('throttle:5,1');
Route::get('/book/pay/{booking:reference}', [CustomerBookingController::class, 'pay'])->name('booking.pay');
Route::post('/book/pay/{booking:reference}', [CustomerBookingController::class, 'payConfirm'])->name('booking.pay.confirm')->middleware('throttle:10,1');
Route::post('/book/pay/{booking:reference}/checkout', [CustomerBookingController::class, 'checkout'])->name('booking.pay.checkout')->middleware('throttle:10,1');
Route::post('/webhooks/xendit', XenditWebhookController::class)->name('webhooks.xendit');
Route::post('/book/pay/{booking:reference}/bank', [CustomerBookingController::class, 'payBank'])->name('booking.pay.bank')->middleware('throttle:10,1');
Route::post('/book/pay/{booking:reference}/gcash', [CustomerBookingController::class, 'payGcash'])->name('booking.pay.gcash')->middleware('throttle:10,1');
Route::post('/book/reschedule', [RescheduleController::class, 'request'])->name('booking.reschedule')->middleware('throttle:10,1');
Route::get('/book/reschedule/sent/{booking:reference}', [RescheduleController::class, 'sent'])->name('booking.reschedule.sent');
Route::get('/book/confirmed/{booking:reference}', [CustomerBookingController::class, 'confirmed'])->name('booking.confirmed');
Route::get('/find', [CustomerBookingController::class, 'findForm'])->name('booking.find');
Route::post('/find', [CustomerBookingController::class, 'find'])->name('booking.find.result')->middleware('throttle:20,1');
Route::get('/policy', [CustomerBookingController::class, 'policy'])->name('policy');
Route::get('/join-open-play', [CustomerBookingController::class, 'openPlay'])->name('join-open-play');

Route::middleware('auth')->group(function () {
    Route::middleware('role:owner,manager')->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    });

    Route::middleware('role:owner,manager,onsite_manager')->group(function () {
        Route::get('/courts', [CourtScheduleController::class, 'index'])->name('courts.index');
        Route::post('/walk-in', [WalkInController::class, 'store'])->name('walkin.store');
        Route::get('/walk-in-reschedule', [RescheduleController::class, 'walkIn'])->name('walkin-reschedule.index')->middleware('throttle:60,1');
        Route::post('/walk-in-reschedule', [RescheduleController::class, 'sendWalkIn'])->name('walkin-reschedule.send');
        Route::post('/bookings/{booking}/move', [RescheduleController::class, 'move'])->name('bookings.move');
        Route::post('/courts/block', [CourtBlockController::class, 'store'])->name('blocks.store');
        Route::delete('/courts/block/{courtBlock}', [CourtBlockController::class, 'destroy'])->name('blocks.destroy');

        Route::get('/pos', [PosController::class, 'index'])->name('pos.index');
        Route::post('/pos/items', [PosController::class, 'addItem'])->name('pos.items.add');
        Route::delete('/pos/lines', [PosController::class, 'clear'])->name('pos.lines.clear');
        Route::patch('/pos/lines/{index}', [PosController::class, 'updateQuantity'])->name('pos.lines.quantity');
        Route::delete('/pos/lines/{index}', [PosController::class, 'removeLine'])->name('pos.lines.remove');
        Route::post('/pos/checkout', [PosController::class, 'checkout'])->name('pos.checkout');

        Route::get('/open-play', [OpenPlayController::class, 'index'])->name('open-play.index');
        Route::post('/open-play', [OpenPlayController::class, 'store'])->name('open-play.store');
        Route::get('/open-play/{session}', [OpenPlayController::class, 'show'])->name('open-play.show');
        Route::post('/open-play/{session}/players', [OpenPlayController::class, 'addPlayer'])->name('open-play.players.add');
        Route::post('/open-play/{session}/games', [OpenPlayController::class, 'startGame'])->name('open-play.games.start');
        Route::post('/open-play/{session}/games/{game}/end', [OpenPlayController::class, 'endGame'])->name('open-play.games.end');
        Route::post('/open-play/{session}/players/{player}/charge', [OpenPlayController::class, 'chargePlayer'])->name('open-play.players.charge');
        Route::post('/open-play/{session}/close', [OpenPlayController::class, 'close'])->name('open-play.close');

        Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
        Route::post('/inventory', [InventoryController::class, 'store'])->name('inventory.store');
        Route::get('/inventory/movements', [InventoryController::class, 'movements'])->name('inventory.movements');
        Route::post('/inventory/stock', [InventoryController::class, 'stockFromPanel'])->name('inventory.stock-panel');
        Route::patch('/inventory/{item}', [InventoryController::class, 'update'])->name('inventory.update');
        Route::post('/inventory/{item}/stock', [InventoryController::class, 'stock'])->name('inventory.stock');
    });

    Route::middleware('role:owner,manager')->group(function () {
        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/sales', [ReportController::class, 'sales'])->name('reports.sales');
        Route::get('/reports/supplies', [ReportController::class, 'supplies'])->name('reports.supplies');
        Route::get('/audit', [AuditLogController::class, 'index'])->name('audit.index');
        Route::get('/bookings', [BookingController::class, 'index'])->name('bookings.index');
        Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel'])->name('bookings.cancel');

        Route::get('/rain', [RainController::class, 'index'])->name('rain.index');
        Route::post('/rain', [RainController::class, 'move'])->name('rain.move');

        Route::get('/reschedules', [RescheduleController::class, 'index'])->name('reschedules.index');
        Route::post('/reschedules/{rescheduleRequest}/approve', [RescheduleController::class, 'approve'])->name('reschedules.approve');
        Route::post('/reschedules/{rescheduleRequest}/decline', [RescheduleController::class, 'decline'])->name('reschedules.decline');
    });

    Route::middleware('role:owner,manager')->group(function () {
        Route::get('/settings', [SettingController::class, 'edit'])->name('settings.index');
    });

    Route::middleware('role:owner')->group(function () {
        Route::patch('/settings', [SettingController::class, 'update'])->name('settings.update');

        Route::get('/staff', [StaffAccountController::class, 'index'])->name('staff-accounts.index');
        Route::post('/staff', [StaffAccountController::class, 'store'])->name('staff-accounts.store');
        Route::post('/staff/password', [StaffAccountController::class, 'password'])->name('staff-accounts.password');
        Route::patch('/staff/{user}', [StaffAccountController::class, 'update'])->name('staff-accounts.update');

        Route::get('/courts-manage', [CourtManageController::class, 'index'])->name('courts-manage.index');
        Route::post('/courts-manage', [CourtManageController::class, 'store'])->name('courts-manage.store');
        Route::patch('/courts-manage/{court}', [CourtManageController::class, 'update'])->name('courts-manage.update');
    });
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
