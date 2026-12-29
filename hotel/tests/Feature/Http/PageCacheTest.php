<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Folio\Folios;
use App\Support\PropertyReads;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    config(['cache.page_seconds' => 60]);
    Cache::flush();

    $this->hotel = Property::create(Access::propertyPayload());
    $this->otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->manager = Access::userWith(['front_desk.view', 'config.view', 'config.manage']);
    $this->manager->properties()->attach([$this->hotel->id, $this->otherHotel->id]);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    Sanctum::actingAs($this->manager);
});

function pcStay(string $status = 'Confirmed'): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Guest', 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('reservations')->insertGetId([
        'code' => 'RES-'.str()->random(8), 'property_id' => test()->hotel->id, 'guest_id' => $guestId, 'guest_name' => 'Ananya Das',
        'status' => $status, 'source' => 'Manual', 'booking_type' => 'Individual', 'room_type_id' => test()->type->id,
        'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-12', 'adults' => 1, 'amount_after_tax' => 2835, 'advance_paid' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('answers a repeat visit from the cache with the same data', function () {
    $url = "/api/properties/{$this->hotel->id}/in-house";

    $first = $this->getJson($url)->assertOk()->assertHeader('X-Page-Cache', 'miss');
    $again = $this->getJson($url)->assertOk()->assertHeader('X-Page-Cache', 'hit');

    expect($again->getContent())->toBe($first->getContent());
});

it('shows a change on the next read', function () {
    $url = "/api/properties/{$this->hotel->id}/config/room_types";
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.room_type_name', 'Standard');

    $this->patchJson("{$url}/{$this->type->id}", ['room_type_name' => 'Garden'])->assertOk();

    $this->getJson($url)->assertOk()->assertHeader('X-Page-Cache', 'miss')->assertJsonPath('data.0.room_type_name', 'Garden');
});

it('keeps the answers of another property when this one changes', function () {
    $other = "/api/properties/{$this->otherHotel->id}/in-house";
    $this->getJson($other)->assertHeader('X-Page-Cache', 'miss');

    $this->patchJson("/api/properties/{$this->hotel->id}/config/room_types/{$this->type->id}", ['room_type_name' => 'Garden'])->assertOk();

    $this->getJson($other)->assertHeader('X-Page-Cache', 'hit');
});

it('keeps separate answers per query', function () {
    $url = "/api/properties/{$this->hotel->id}/in-house";
    $this->getJson("{$url}?date=2026-12-10")->assertJsonPath('data.date', '2026-12-10');

    $this->getJson("{$url}?date=2026-12-11")->assertHeader('X-Page-Cache', 'miss')->assertJsonPath('data.date', '2026-12-11');
});

it('never serves a kept answer to someone who may not see it', function () {
    $url = "/api/properties/{$this->hotel->id}/in-house";
    $this->getJson($url)->assertOk();

    // The same user, no longer assigned to the hotel.
    $this->manager->properties()->detach($this->hotel);
    $this->getJson($url)->assertForbidden();

    // Another user of the hotel, without front desk access.
    $other = Access::userWith(['config.view']);
    $other->properties()->attach($this->hotel);
    Sanctum::actingAs($other);
    $this->getJson($url)->assertForbidden();
});

it('does not keep an answer built while a change was being saved', function () {
    $url = "/api/properties/{$this->hotel->id}/config/room_types";

    // The change lands after the page has read the version and before it is stored.
    $changed = false;
    DB::listen(function ($query) use (&$changed) {
        if (! $changed && str_contains($query->sql, 'from "room_types"')) {
            $changed = true;
            PropertyReads::forget($this->hotel->id);
        }
    });

    $this->getJson($url)->assertOk();
    expect($changed)->toBeTrue();
    $this->getJson($url)->assertHeader('X-Page-Cache', 'miss');
});

it('is off when no time is set', function () {
    config(['cache.page_seconds' => 0]);

    $this->getJson("/api/properties/{$this->hotel->id}/in-house")->assertOk()->assertHeaderMissing('X-Page-Cache');
});

it('reads the front desk pages in a small, fixed number of queries', function (string $path, int $most) {
    config(['cache.page_seconds' => 0]);
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    foreach (['DLX', 'STE', 'FAM'] as $code) {
        RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => $code, 'room_type_name' => $code, 'base_price' => 3000]);
        DB::table('rate_plans')->insert(['property_id' => $this->hotel->id, 'rate_plan_name' => $code, 'code' => $code, 'disabled' => false, 'created_at' => now(), 'updated_at' => now()]);
    }
    foreach (range(1, 5) as $i) {
        pcStay($i % 2 ? 'Confirmed' : 'Checked In');
    }

    DB::enableQueryLog();
    $this->getJson("/api/properties/{$this->hotel->id}/{$path}")->assertOk();

    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual($most);
})->with([
    'today' => ['in-house', 9],
    'dashboard' => ['summary', 6],
    'room plan' => ['inventory?days=15', 10],
    'bills, opening five folios' => ['folios', 12],
]);

it('opens one folio per booking, numbered from its id, with nothing on it', function () {
    $ids = [pcStay(), pcStay(), pcStay()];
    pcStay('Cancelled');

    app(Folios::class)->openMissing($this->hotel);
    app(Folios::class)->openMissing($this->hotel);

    $folios = DB::table('folios')->orderBy('id')->get();
    expect($folios->pluck('reservation_id')->map(fn ($id) => (int) $id)->all())->toBe($ids);

    foreach ($folios as $folio) {
        expect($folio->code)->toBe('FOLIO-'.now()->format('Y').'-'.str_pad((string) $folio->id, 5, '0', STR_PAD_LEFT))
            ->and((float) $folio->balance)->toBe(0.0)
            ->and((float) $folio->grand_total)->toBe(0.0);
    }
});
