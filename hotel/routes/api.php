<?php

use App\Http\Controllers\Audit\AuditLogController;
use App\Http\Controllers\Auth\AuthenticatedTokenController;
use App\Http\Controllers\Auth\CurrentUserController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\BusinessDate\BusinessDateController;
use App\Http\Controllers\Config\ConfigController;
use App\Http\Controllers\FoodAndBeverage\IngredientController;
use App\Http\Controllers\FoodAndBeverage\KitchenDisplayController;
use App\Http\Controllers\FoodAndBeverage\KitchenInventoryController;
use App\Http\Controllers\FoodAndBeverage\MenuController;
use App\Http\Controllers\FoodAndBeverage\OutletController;
use App\Http\Controllers\FoodAndBeverage\RestaurantPosController;
use App\Http\Controllers\FrontDesk\ArrivalQueueController;
use App\Http\Controllers\FrontDesk\ArrivalsDeparturesReportController;
use App\Http\Controllers\FrontDesk\AvailabilityController;
use App\Http\Controllers\FrontDesk\BillingAccountController;
use App\Http\Controllers\FrontDesk\CashboxController;
use App\Http\Controllers\FrontDesk\CheckInDetailsController;
use App\Http\Controllers\FrontDesk\FolioController;
use App\Http\Controllers\FrontDesk\GroupBookingController;
use App\Http\Controllers\FrontDesk\GuestController;
use App\Http\Controllers\FrontDesk\InHouseReportController;
use App\Http\Controllers\FrontDesk\InventoryController;
use App\Http\Controllers\FrontDesk\NightAuditController;
use App\Http\Controllers\FrontDesk\NoShowCancellationReportController;
use App\Http\Controllers\FrontDesk\RateQuoteController;
use App\Http\Controllers\FrontDesk\ReservationCancellationController;
use App\Http\Controllers\FrontDesk\ReservationChangeController;
use App\Http\Controllers\FrontDesk\ReservationConfirmationController;
use App\Http\Controllers\FrontDesk\ReservationController;
use App\Http\Controllers\FrontDesk\ReservationPayerController;
use App\Http\Controllers\FrontDesk\RoomBlockController;
use App\Http\Controllers\FrontDesk\RoomCountReportController;
use App\Http\Controllers\FrontDesk\RoomTransferController;
use App\Http\Controllers\FrontDesk\SecurityDepositController;
use App\Http\Controllers\FrontDesk\WaitlistController;
use App\Http\Controllers\Hotel\HotelSummaryController;
use App\Http\Controllers\Hotel\StaffController;
use App\Http\Controllers\Housekeeping\HousekeepingBoardController;
use App\Http\Controllers\Housekeeping\HousekeepingTaskController;
use App\Http\Controllers\Housekeeping\LaundryController;
use App\Http\Controllers\Housekeeping\LostAndFoundController;
use App\Http\Controllers\Housekeeping\MaintenanceRequestController;
use App\Http\Controllers\Housekeeping\QueueRoomController;
use App\Http\Controllers\Properties\PropertyController;
use App\Http\Controllers\RoleProfiles\RoleProfileController;
use App\Http\Controllers\Roles\PermissionController;
use App\Http\Controllers\Roles\RoleController;
use App\Http\Controllers\Users\UserController;
use App\Http\Controllers\Users\UserPropertyController;
use App\Http\Controllers\Users\UserRoleController;
use Illuminate\Support\Facades\Route;

// A property in the address is always an id. Anything else is a 404, not a database error.
Route::pattern('property', '[0-9]+');

Route::get('/health', function () {
    return response()->json([
        'status' => 'success',
        'message' => 'API is running',
    ]);
});

Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('/register', [RegisteredUserController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('register');
    Route::post('/login', [AuthenticatedTokenController::class, 'store'])->name('login');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [AuthenticatedTokenController::class, 'destroy'])->name('logout');
        Route::get('/me', CurrentUserController::class)->name('me');
    });
});

// Staff accounts
Route::middleware(['auth:sanctum', 'permission:users.view'])->prefix('users')->name('users.')->group(function () {
    Route::get('/', [UserController::class, 'index'])->name('index');
    Route::get('/{user}', [UserController::class, 'show'])->name('show');
});

Route::middleware(['auth:sanctum', 'permission:users.manage'])->prefix('users')->name('users.')->group(function () {
    Route::post('/', [UserController::class, 'store'])->name('store');
    Route::patch('/{user}', [UserController::class, 'update'])->name('update');
    Route::post('/{user}/password', [UserController::class, 'resetPassword'])->name('password');
});

Route::middleware(['auth:sanctum', 'permission:users.assign_roles'])->prefix('users')->name('users.')->group(function () {
    Route::put('/{user}/roles', [UserRoleController::class, 'sync'])->name('roles');
    Route::post('/{user}/role-profile', [UserRoleController::class, 'applyProfile'])->name('role-profile');
    Route::put('/{user}/properties', [UserPropertyController::class, 'sync'])->name('properties');
});

// Roles, permissions and role profiles
Route::middleware(['auth:sanctum', 'permission:roles.view'])->group(function () {
    Route::get('/permissions', [PermissionController::class, 'index'])->name('permissions.index');
    Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
    Route::get('/roles/{role}', [RoleController::class, 'show'])->name('roles.show');
    Route::get('/role-profiles', [RoleProfileController::class, 'index'])->name('role-profiles.index');
    Route::get('/role-profiles/{roleProfile}', [RoleProfileController::class, 'show'])->name('role-profiles.show');
});

Route::middleware(['auth:sanctum', 'permission:roles.manage'])->group(function () {
    Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
    Route::patch('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
    Route::post('/role-profiles', [RoleProfileController::class, 'store'])->name('role-profiles.store');
    Route::patch('/role-profiles/{roleProfile}', [RoleProfileController::class, 'update'])->name('role-profiles.update');
});

// Properties
Route::middleware(['auth:sanctum', 'permission:properties.view'])->prefix('properties')->name('properties.')->group(function () {
    Route::get('/', [PropertyController::class, 'index'])->name('index');
    Route::get('/{property}', [PropertyController::class, 'show'])->middleware('property.access')->name('show');
});

Route::middleware(['auth:sanctum', 'permission:properties.manage'])->prefix('properties')->name('properties.')->group(function () {
    Route::post('/', [PropertyController::class, 'store'])->name('store');
    Route::patch('/{property}', [PropertyController::class, 'update'])->middleware('property.access')->name('update');
});

// Business date (per property)
Route::middleware(['auth:sanctum', 'permission:business_date.view', 'property.access'])
    ->prefix('properties/{property}/business-date')
    ->name('business-date.')
    ->group(function () {
        Route::get('/', [BusinessDateController::class, 'show'])->name('show');
    });

Route::middleware(['auth:sanctum', 'permission:business_date.advance', 'property.access'])
    ->prefix('properties/{property}/business-date')
    ->name('business-date.')
    ->group(function () {
        Route::post('/advance', [BusinessDateController::class, 'advance'])->name('advance');
    });

// Pre-close checks are read only, so front desk staff can review them without the right to close the day.
Route::middleware(['auth:sanctum', 'permission:front_desk.view', 'property.access'])
    ->prefix('properties/{property}/night-audit')
    ->name('night-audit.')
    ->group(function () {
        Route::get('/checks', [NightAuditController::class, 'checks'])->name('checks');
        Route::get('/history', [NightAuditController::class, 'history'])->name('history');
        Route::get('/packs/{date}', [NightAuditController::class, 'pack'])->where('date', '\d{4}-\d{2}-\d{2}')->name('pack');
    });

Route::middleware(['auth:sanctum', 'permission:night_audit.close', 'property.access'])
    ->prefix('properties/{property}/night-audit')
    ->name('night-audit.')
    ->group(function () {
        Route::post('/close', [NightAuditController::class, 'close'])->name('close');
        Route::put('/notes', [NightAuditController::class, 'saveNotes'])->name('notes');
    });

// Marking a booking no-show changes what the night audit sees, so it needs the same right as closing the day.
Route::middleware(['auth:sanctum', 'permission:night_audit.close', 'property.access'])
    ->prefix('properties/{property}')
    ->group(function () {
        Route::post('/reservations/{reservation}/no-show', [ReservationController::class, 'markNoShow'])->whereNumber('reservation')->name('front-desk.reservations.no-show');
    });

// Audit log (read-only)
Route::middleware(['auth:sanctum', 'permission:audit.view'])->group(function () {
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
});

// Hotel configuration (per property). {resource} is a key from ConfigRegistry.
Route::middleware(['auth:sanctum', 'permission:config.view'])->group(function () {
    Route::get('/config/resources', [ConfigController::class, 'resources'])->name('config.resources');

    Route::middleware('property.access')
        ->prefix('properties/{property}/config/{resource}')
        ->name('config.')
        ->group(function () {
            Route::get('/', [ConfigController::class, 'index'])->middleware('read.cache')->name('index');
            Route::get('/{record}', [ConfigController::class, 'show'])->whereNumber('record')->name('show');
        });
});

Route::middleware(['auth:sanctum', 'permission:config.manage', 'property.access'])
    ->prefix('properties/{property}/config/{resource}')
    ->name('config.')
    ->group(function () {
        Route::post('/', [ConfigController::class, 'store'])->name('store');
        Route::patch('/{record}', [ConfigController::class, 'update'])->whereNumber('record')->name('update');
        Route::delete('/{record}', [ConfigController::class, 'destroy'])->whereNumber('record')->name('destroy');
    });

// Hotel portal (per property)
Route::middleware(['auth:sanctum', 'property.access'])->prefix('properties/{property}')->group(function () {
    Route::get('/summary', HotelSummaryController::class)->middleware('read.cache')->name('hotel.summary');

    Route::middleware('permission:front_desk.view')->group(function () {
        Route::get('/reservations', [ReservationController::class, 'index'])->middleware('read.cache')->name('front-desk.reservations.index');
        Route::get('/in-house', [ReservationController::class, 'inHouse'])->middleware('read.cache')->name('front-desk.in-house');
        Route::get('/room-types', [ReservationController::class, 'roomTypes'])->middleware('read.cache')->name('front-desk.room-types');
        Route::get('/booking-options', [ReservationController::class, 'bookingOptions'])->middleware('read.cache')->name('front-desk.booking-options');
        Route::get('/rate-quote', [RateQuoteController::class, 'show'])->name('front-desk.rate-quote');
        Route::get('/availability', [AvailabilityController::class, 'show'])->name('front-desk.availability');
        Route::get('/inventory', [InventoryController::class, 'show'])->middleware('read.cache')->name('front-desk.inventory');
        Route::get('/waitlist', [WaitlistController::class, 'index'])->name('front-desk.waitlist.index');
        Route::post('/waitlist', [WaitlistController::class, 'store'])->name('front-desk.waitlist.store');
        Route::post('/waitlist/{reservation}/book', [WaitlistController::class, 'book'])->whereNumber('reservation')->name('front-desk.waitlist.book');
        Route::post('/waitlist/{reservation}/cancel', [WaitlistController::class, 'cancel'])->whereNumber('reservation')->name('front-desk.waitlist.cancel');
        Route::get('/room-blocks', [RoomBlockController::class, 'index'])->name('front-desk.room-blocks.index');
        Route::post('/room-blocks', [RoomBlockController::class, 'store'])->name('front-desk.room-blocks.store');
        Route::post('/room-blocks/{block}/release', [RoomBlockController::class, 'release'])->whereNumber('block')->name('front-desk.room-blocks.release');
        Route::get('/guests', [GuestController::class, 'index'])->name('front-desk.guests.index');
        Route::get('/guests/lookup', [GuestController::class, 'lookup'])->name('front-desk.guests.lookup');
        Route::get('/guests/search', [GuestController::class, 'search'])->name('front-desk.guests.search');
        Route::get('/guests/{guest}/booking-history', [GuestController::class, 'bookingHistory'])->whereNumber('guest')->name('front-desk.guests.booking-history');
        Route::get('/group-bookings', [GroupBookingController::class, 'index'])->name('front-desk.group-bookings.index');
        Route::post('/group-bookings', [GroupBookingController::class, 'store'])->name('front-desk.group-bookings.store');
        Route::get('/group-bookings/restrictions', [GroupBookingController::class, 'restrictions'])->name('front-desk.group-bookings.restrictions');
        Route::get('/group-bookings/{group}', [GroupBookingController::class, 'show'])->whereNumber('group')->name('front-desk.group-bookings.show');
        Route::post('/group-bookings/quotations', [GroupBookingController::class, 'storeQuotation'])->name('front-desk.group-bookings.quotations.store');
        Route::get('/group-bookings/{group}/quotation', [GroupBookingController::class, 'quotation'])->whereNumber('group')->name('front-desk.group-bookings.quotation');
        Route::post('/group-bookings/{group}/book', [GroupBookingController::class, 'book'])->whereNumber('group')->name('front-desk.group-bookings.book');
        Route::post('/group-bookings/{group}/rooming', [GroupBookingController::class, 'updateRooming'])->whereNumber('group')->name('front-desk.group-bookings.rooming');
        Route::post('/group-bookings/{group}/check-in', [GroupBookingController::class, 'checkIn'])->whereNumber('group')->name('front-desk.group-bookings.check-in');
        Route::get('/reports/room-count', [RoomCountReportController::class, 'show'])->name('front-desk.reports.room-count');
        Route::get('/reports/arrivals-departures', [ArrivalsDeparturesReportController::class, 'show'])->name('front-desk.reports.arrivals-departures');
        Route::get('/reports/no-shows-cancellations', [NoShowCancellationReportController::class, 'show'])->name('front-desk.reports.no-shows-cancellations');
        Route::get('/reports/in-house', [InHouseReportController::class, 'show'])->name('front-desk.reports.in-house');
        Route::get('/billing-accounts', [BillingAccountController::class, 'index'])->name('front-desk.billing-accounts.index');
        Route::post('/billing-accounts', [BillingAccountController::class, 'store'])->middleware('permission:folio.post')->name('front-desk.billing-accounts.store');
        Route::get('/billing-accounts/{kind}/{account}', [BillingAccountController::class, 'show'])->whereIn('kind', ['company', 'travel_agent'])->whereNumber('account')->name('front-desk.billing-accounts.show');
        Route::patch('/billing-accounts/{kind}/{account}', [BillingAccountController::class, 'update'])->whereIn('kind', ['company', 'travel_agent'])->whereNumber('account')->middleware('permission:folio.post')->name('front-desk.billing-accounts.update');
        Route::post('/billing-accounts/{kind}/{account}/payments', [BillingAccountController::class, 'recordPayment'])->whereIn('kind', ['company', 'travel_agent'])->whereNumber('account')->middleware('permission:folio.post')->name('front-desk.billing-accounts.payments.store');
        Route::post('/billing-accounts/{kind}/{account}/payments/{entry}/reverse', [BillingAccountController::class, 'reversePayment'])->whereIn('kind', ['company', 'travel_agent'])->whereNumber(['account', 'entry'])->middleware('permission:folio.adjust')->name('front-desk.billing-accounts.payments.reverse');
        Route::get('/folios', [FolioController::class, 'index'])->name('front-desk.folios.index');
        Route::get('/folios/{folio}', [FolioController::class, 'show'])->whereNumber('folio')->name('front-desk.folios.show');
        Route::post('/folios/{folio}/charges', [FolioController::class, 'postCharge'])->whereNumber('folio')->middleware('permission:folio.post')->name('front-desk.folios.charges');
        Route::post('/folios/{folio}/payments', [FolioController::class, 'recordPayment'])->whereNumber('folio')->middleware('permission:folio.post')->name('front-desk.folios.payments');
        Route::post('/folios/{folio}/refunds', [FolioController::class, 'refund'])->whereNumber('folio')->middleware('permission:folio.refund')->name('front-desk.folios.refunds');
        Route::post('/folios/{folio}/payments/{payment}/reverse', [FolioController::class, 'reversePayment'])->whereNumber(['folio', 'payment'])->middleware('permission:folio.adjust')->name('front-desk.folios.payments.reverse');
        Route::post('/folios/{folio}/charges/{charge}/reverse', [FolioController::class, 'reverseCharge'])->whereNumber(['folio', 'charge'])->middleware('permission:folio.adjust')->name('front-desk.folios.charges.reverse');
        Route::post('/folios/{folio}/charges/{charge}/adjust', [FolioController::class, 'adjustCharge'])->whereNumber(['folio', 'charge'])->middleware('permission:folio.adjust')->name('front-desk.folios.charges.adjust');
        Route::post('/reservations', [ReservationController::class, 'store'])->name('front-desk.reservations.store');
        Route::post('/reservations/room-assignments', [ReservationController::class, 'assignRooms'])->name('front-desk.reservations.assign-rooms');
        Route::patch('/reservations/{reservation}/times', [ReservationController::class, 'updateTimes'])->whereNumber('reservation')->name('front-desk.reservations.times');
        Route::post('/reservations/{reservation}/check-in', [ReservationController::class, 'checkIn'])->whereNumber('reservation')->name('front-desk.reservations.check-in');
        Route::get('/arrival-queue', [ArrivalQueueController::class, 'index'])->name('front-desk.arrival-queue.index');
        Route::post('/reservations/{reservation}/arrival-queue', [ArrivalQueueController::class, 'store'])->whereNumber('reservation')->name('front-desk.arrival-queue.store');
        Route::patch('/reservations/{reservation}/arrival-queue', [ArrivalQueueController::class, 'update'])->whereNumber('reservation')->name('front-desk.arrival-queue.update');
        Route::delete('/reservations/{reservation}/arrival-queue', [ArrivalQueueController::class, 'destroy'])->whereNumber('reservation')->name('front-desk.arrival-queue.destroy');
        Route::get('/reservations/{reservation}', [ReservationController::class, 'show'])->whereNumber('reservation')->name('front-desk.reservations.show');
        Route::patch('/reservations/{reservation}/special-requests', [ReservationController::class, 'updateSpecialRequests'])->whereNumber('reservation')->name('front-desk.reservations.special-requests');
        Route::post('/reservations/{reservation}/confirmations', [ReservationConfirmationController::class, 'store'])->whereNumber('reservation')->name('front-desk.reservations.confirmations.store');
        Route::patch('/reservations/{reservation}/identity', [CheckInDetailsController::class, 'updateIdentity'])->whereNumber('reservation')->name('front-desk.reservations.identity');
        Route::put('/reservations/{reservation}/occupants', [CheckInDetailsController::class, 'syncOccupants'])->whereNumber('reservation')->name('front-desk.reservations.occupants');
        Route::put('/reservations/{reservation}/card-signature', [CheckInDetailsController::class, 'signCard'])->whereNumber('reservation')->name('front-desk.reservations.card-signature');
        Route::put('/reservations/{reservation}/payer', [ReservationPayerController::class, 'update'])->whereNumber('reservation')->middleware('permission:folio.post')->name('front-desk.reservations.payer');
        Route::patch('/reservations/{reservation}/charges-allowed', [CheckInDetailsController::class, 'updateChargesAllowed'])->whereNumber('reservation')->name('front-desk.reservations.charges-allowed');
        Route::post('/reservations/{reservation}/advance', [CheckInDetailsController::class, 'recordAdvance'])->whereNumber('reservation')->middleware('permission:folio.post')->name('front-desk.reservations.advance');
        Route::post('/reservations/{reservation}/security-deposit', [CheckInDetailsController::class, 'recordSecurityDeposit'])->whereNumber('reservation')->middleware('permission:deposits.collect')->name('front-desk.reservations.security-deposit');
        Route::get('/reservations/{reservation}/security-deposit', [SecurityDepositController::class, 'show'])->whereNumber('reservation')->name('front-desk.reservations.security-deposit.show');
        Route::post('/reservations/{reservation}/security-deposit/refund', [SecurityDepositController::class, 'refund'])->whereNumber('reservation')->middleware('permission:deposits.settle')->name('front-desk.reservations.security-deposit.refund');
        Route::post('/reservations/{reservation}/security-deposit/apply', [SecurityDepositController::class, 'apply'])->whereNumber('reservation')->middleware('permission:deposits.settle')->name('front-desk.reservations.security-deposit.apply');
        Route::post('/reservations/{reservation}/security-deposit/withhold', [SecurityDepositController::class, 'withhold'])->whereNumber('reservation')->middleware('permission:deposits.withhold')->name('front-desk.reservations.security-deposit.withhold');
        Route::post('/reservations/{reservation}/security-deposit/transactions/{transaction}/reverse', [SecurityDepositController::class, 'reverse'])->whereNumber(['reservation', 'transaction'])->middleware('permission:folio.adjust')->name('front-desk.reservations.security-deposit.reverse');
        Route::get('/reservations/{reservation}/room-transfer-options', [RoomTransferController::class, 'options'])->whereNumber('reservation')->name('front-desk.reservations.room-transfer-options');
        Route::post('/reservations/{reservation}/room-transfer', [RoomTransferController::class, 'transfer'])->whereNumber('reservation')->name('front-desk.reservations.room-transfer');
        Route::get('/reservations/{reservation}/cancellation-quote', [ReservationCancellationController::class, 'quote'])->whereNumber('reservation')->name('front-desk.reservations.cancellation-quote');
        Route::post('/reservations/{reservation}/cancel', [ReservationCancellationController::class, 'cancel'])->whereNumber('reservation')->middleware('permission:reservations.cancel')->name('front-desk.reservations.cancel');
        Route::get('/reservations/{reservation}/history', [ReservationCancellationController::class, 'history'])->whereNumber('reservation')->name('front-desk.reservations.history');
        Route::post('/reservations/{reservation}/amendment-quote', [ReservationChangeController::class, 'amendmentQuote'])->whereNumber('reservation')->name('front-desk.reservations.amendment-quote');
        Route::post('/reservations/{reservation}/amend', [ReservationChangeController::class, 'amend'])->whereNumber('reservation')->middleware('permission:reservations.amend')->name('front-desk.reservations.amend');
        Route::post('/reservations/{reservation}/confirm', [ReservationChangeController::class, 'confirm'])->whereNumber('reservation')->middleware('permission:reservations.amend')->name('front-desk.reservations.confirm');
        Route::get('/reservations/{reservation}/no-show-quote', [ReservationChangeController::class, 'noShowQuote'])->whereNumber('reservation')->name('front-desk.reservations.no-show-quote');
        Route::post('/reservations/{reservation}/guarantee', [ReservationChangeController::class, 'guarantee'])->whereNumber('reservation')->middleware('permission:reservations.amend')->name('front-desk.reservations.guarantee');
        Route::get('/cashbox', [CashboxController::class, 'show'])->name('front-desk.cashbox.show');
        Route::post('/cashbox/open', [CashboxController::class, 'open'])->middleware('permission:folio.post')->name('front-desk.cashbox.open');
        Route::post('/cashbox/close', [CashboxController::class, 'close'])->middleware('permission:folio.post')->name('front-desk.cashbox.close');
        Route::post('/reservations/{reservation}/room-night', [ReservationController::class, 'chargeRoomNight'])->whereNumber('reservation')->middleware('permission:folio.post')->name('front-desk.reservations.room-night');
        Route::post('/reservations/{reservation}/check-out-preview', [ReservationController::class, 'previewCheckOut'])->whereNumber('reservation')->name('front-desk.reservations.check-out-preview');
        Route::post('/reservations/{reservation}/check-out', [ReservationController::class, 'checkOut'])->whereNumber('reservation')->name('front-desk.reservations.check-out');
        Route::post('/reservations/{reservation}/instructions', [ReservationController::class, 'addInstruction'])->whereNumber('reservation')->name('front-desk.reservations.instructions.store');
        Route::patch('/reservations/{reservation}/instructions/{instruction}', [ReservationController::class, 'setInstructionDone'])->whereNumber(['reservation', 'instruction'])->name('front-desk.reservations.instructions.done');
    });

    // Housekeeping portal. Supervisor-only actions also check housekeeping.supervise in the controller.
    Route::middleware('permission:housekeeping.view')->prefix('housekeeping')->name('housekeeping.')->group(function () {
        Route::get('/board', [HousekeepingBoardController::class, 'board'])->middleware('read.cache')->name('board');
        Route::get('/summary', [HousekeepingBoardController::class, 'summary'])->name('summary');
        Route::get('/housekeepers', [HousekeepingBoardController::class, 'housekeepers'])->name('housekeepers');
        Route::get('/tasks', [HousekeepingTaskController::class, 'index'])->name('tasks.index');
        Route::get('/queue-rooms', [QueueRoomController::class, 'index'])->name('queue-rooms.index');
        Route::get('/lost-and-found', [LostAndFoundController::class, 'index'])->name('lost-and-found.index');
        Route::get('/maintenance', [MaintenanceRequestController::class, 'index'])->name('maintenance.index');
        Route::get('/laundry', [LaundryController::class, 'index'])->name('laundry.index');
        Route::get('/laundry/rates', [LaundryController::class, 'rates'])->name('laundry.rates');

        Route::middleware('permission:housekeeping.update')->group(function () {
            Route::patch('/rooms/{room}/status', [HousekeepingBoardController::class, 'updateStatus'])->whereNumber('room')->name('rooms.status');
            Route::post('/tasks', [HousekeepingTaskController::class, 'store'])->name('tasks.store');
            Route::post('/tasks/stayovers', [HousekeepingTaskController::class, 'queueStayovers'])->name('tasks.stayovers');
            Route::post('/tasks/{task}/take', [HousekeepingTaskController::class, 'take'])->whereNumber('task')->name('tasks.take');
            Route::post('/tasks/{task}/decline', [HousekeepingTaskController::class, 'decline'])->whereNumber('task')->name('tasks.decline');
            Route::post('/tasks/{task}/start', [HousekeepingTaskController::class, 'start'])->whereNumber('task')->name('tasks.start');
            Route::post('/tasks/{task}/complete', [HousekeepingTaskController::class, 'complete'])->whereNumber('task')->name('tasks.complete');
            Route::post('/tasks/{task}/fail', [HousekeepingTaskController::class, 'fail'])->whereNumber('task')->name('tasks.fail');
            Route::patch('/tasks/{task}/assign', [HousekeepingTaskController::class, 'assign'])->whereNumber('task')->name('tasks.assign');
            Route::post('/lost-and-found', [LostAndFoundController::class, 'store'])->name('lost-and-found.store');
            Route::patch('/lost-and-found/{item}', [LostAndFoundController::class, 'update'])->whereNumber('item')->name('lost-and-found.update');
            Route::post('/maintenance', [MaintenanceRequestController::class, 'store'])->name('maintenance.store');
            Route::patch('/maintenance/{ticket}', [MaintenanceRequestController::class, 'update'])->whereNumber('ticket')->name('maintenance.update');
            Route::post('/laundry', [LaundryController::class, 'store'])->name('laundry.store');
            Route::post('/laundry/rates', [LaundryController::class, 'storeRate'])->name('laundry.rates.store');
            Route::patch('/laundry/rates/{rate}', [LaundryController::class, 'updateRate'])->whereNumber('rate')->name('laundry.rates.update');
            Route::post('/laundry/{order}/advance', [LaundryController::class, 'advance'])->whereNumber('order')->name('laundry.advance');
            Route::post('/laundry/{order}/deliver', [LaundryController::class, 'deliver'])->whereNumber('order')->name('laundry.deliver');
            Route::post('/laundry/{order}/cancel', [LaundryController::class, 'cancel'])->whereNumber('order')->name('laundry.cancel');
        });
    });

    // Food and beverage portal: the restaurant point of sale. Every action needs fb.view for now.
    Route::middleware('permission:fb.view')
        ->prefix('fb/pos')
        ->name('fb.pos.')
        ->group(function () {
            Route::get('/menu', [RestaurantPosController::class, 'menu'])->name('menu');
            Route::get('/rooms', [RestaurantPosController::class, 'rooms'])->name('rooms');
            Route::get('/checks', [RestaurantPosController::class, 'checks'])->name('checks.index');
            Route::post('/checks', [RestaurantPosController::class, 'store'])->name('checks.store');
            Route::get('/checks/{check}', [RestaurantPosController::class, 'show'])->whereNumber('check')->name('checks.show');
            Route::post('/checks/{check}/items', [RestaurantPosController::class, 'addItem'])->whereNumber('check')->name('checks.items.store');
            Route::patch('/checks/{check}/items/{item}', [RestaurantPosController::class, 'updateItem'])->whereNumber(['check', 'item'])->name('checks.items.update');
            Route::delete('/checks/{check}/items/{item}', [RestaurantPosController::class, 'removeItem'])->whereNumber(['check', 'item'])->name('checks.items.destroy');
            Route::post('/checks/{check}/kot', [RestaurantPosController::class, 'sendKot'])->whereNumber('check')->name('checks.kot');
            Route::post('/checks/{check}/settle', [RestaurantPosController::class, 'settle'])->whereNumber('check')->name('checks.settle');
            Route::post('/checks/{check}/void', [RestaurantPosController::class, 'void'])->whereNumber('check')->name('checks.void');
        });

    Route::middleware('permission:fb.view')
        ->prefix('fb/outlets')
        ->name('fb.outlets.')
        ->group(function () {
            Route::get('/', [OutletController::class, 'index'])->name('index');
            Route::post('/', [OutletController::class, 'store'])->name('store');
            Route::patch('/{outlet}', [OutletController::class, 'update'])->whereNumber('outlet')->name('update');
        });

    Route::middleware('permission:fb.view')
        ->prefix('fb/menu')
        ->name('fb.menu.')
        ->group(function () {
            Route::get('/items', [MenuController::class, 'index'])->name('items.index');
            Route::post('/items', [MenuController::class, 'store'])->name('items.store');
            Route::patch('/items/{item}', [MenuController::class, 'update'])->whereNumber('item')->name('items.update');
        });

    Route::middleware('permission:fb.view')
        ->prefix('fb/ingredients')
        ->name('fb.ingredients.')
        ->group(function () {
            Route::get('/', [IngredientController::class, 'index'])->name('index');
            Route::post('/', [IngredientController::class, 'store'])->name('store');
            Route::patch('/{ingredient}', [IngredientController::class, 'update'])->whereNumber('ingredient')->name('update');
        });

    Route::middleware('permission:fb.view')
        ->prefix('fb/inventory')
        ->name('fb.inventory.')
        ->group(function () {
            Route::get('/stock', [KitchenInventoryController::class, 'index'])->name('stock.index');
            Route::post('/stock/{ingredient}/receive', [KitchenInventoryController::class, 'receive'])->whereNumber('ingredient')->name('stock.receive');
            Route::post('/stock/{ingredient}/wastage', [KitchenInventoryController::class, 'wastage'])->whereNumber('ingredient')->name('stock.wastage');
            Route::post('/stock/{ingredient}/count', [KitchenInventoryController::class, 'count'])->whereNumber('ingredient')->name('stock.count');
            Route::put('/stock/{ingredient}/par', [KitchenInventoryController::class, 'par'])->whereNumber('ingredient')->name('stock.par');
            Route::get('/stock/{ingredient}/ledger', [KitchenInventoryController::class, 'ledger'])->whereNumber('ingredient')->name('stock.ledger');
        });

    Route::middleware('permission:fb.view')
        ->prefix('fb/kitchen')
        ->name('fb.kitchen.')
        ->group(function () {
            Route::get('/tickets', [KitchenDisplayController::class, 'tickets'])->name('tickets.index');
            Route::post('/tickets/{check}/serve', [KitchenDisplayController::class, 'serve'])->whereNumber('check')->name('tickets.serve');
        });

    Route::middleware('permission:staff.view')->group(function () {
        Route::get('/staff', [StaffController::class, 'index'])->name('staff.index');
        Route::get('/assignable-roles', [StaffController::class, 'assignableRoles'])->name('staff.assignable-roles');
    });

    Route::middleware('permission:staff.manage')->group(function () {
        Route::post('/staff', [StaffController::class, 'store'])->name('staff.store');
        Route::patch('/staff/{user}', [StaffController::class, 'update'])->name('staff.update');
        Route::put('/staff/{user}/roles', [StaffController::class, 'syncRoles'])->name('staff.roles');
        Route::post('/staff/{user}/password', [StaffController::class, 'resetPassword'])->name('staff.password');
        Route::delete('/staff/{user}', [StaffController::class, 'destroy'])->name('staff.destroy');
    });
});
