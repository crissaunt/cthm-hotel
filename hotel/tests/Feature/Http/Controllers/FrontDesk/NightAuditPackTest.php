<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->base = "/api/properties/{$this->hotel->id}/night-audit";

    $this->auditor = Access::userWith(['front_desk.view', 'night_audit.close']);
    $this->auditor->properties()->attach($this->hotel);
    $this->clerk = Access::userWith(['front_desk.view']);
    $this->clerk->properties()->attach($this->hotel);
    Sanctum::actingAs($this->auditor);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function packStay(array $attributes = []): int
{
    $type = RoomType::query()->firstWhere('property_id', test()->hotel->id)
        ?? RoomType::forceCreate(['property_id' => test()->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $code = 'RES-'.str()->random(8);
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Maria', 'full_name' => 'Maria Santos', 'created_at' => now(), 'updated_at' => now()]);
    $roomId = DB::table('rooms')->insertGetId([
        'property_id' => test()->hotel->id, 'room_number' => (string) (101 + DB::table('rooms')->count()), 'room_type_id' => $type->id,
        'housekeeping_status' => 'Clean', 'occupancy_status' => ($attributes['status'] ?? 'Checked In') === 'Checked In' ? 'Occupied' : 'Vacant',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return DB::table('reservations')->insertGetId(array_merge([
        'code' => $code, 'property_id' => test()->hotel->id, 'guest_id' => $guestId, 'guest_name' => 'Maria Santos', 'status' => 'Checked In',
        'source' => 'Manual', 'booking_type' => 'Individual', 'room_type_id' => $type->id, 'room_id' => $roomId,
        'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-13', 'nights' => 2, 'adults' => 1,
        'amount_before_tax' => 5000, 'tax_amount' => 600, 'amount_after_tax' => 5600, 'advance_paid' => 0, 'created_at' => now(), 'updated_at' => now(),
    ], $attributes));
}

function packClose(array $extra = [])
{
    return test()->postJson(test()->base.'/close', ['business_date' => '2026-12-11', ...$extra]);
}

it('saves the notes for the open day and shows them with the checks', function () {
    $this->getJson("{$this->base}/checks")->assertOk()->assertJsonPath('data.notes', '');

    $this->putJson("{$this->base}/notes", ['business_date' => '2026-12-11', 'notes' => 'Power cut at 9 PM.'])->assertOk()->assertJsonPath('data.notes', 'Power cut at 9 PM.');
    $this->putJson("{$this->base}/notes", ['business_date' => '2026-12-11', 'notes' => 'Power cut from 9 to 10 PM.'])->assertOk();

    $this->getJson("{$this->base}/checks")->assertJsonPath('data.notes', 'Power cut from 9 to 10 PM.');
    $this->assertDatabaseHas('audit_logs', ['event' => 'night_audit.notes_saved', 'property_id' => $this->hotel->id]);

    $this->putJson("{$this->base}/notes", ['business_date' => '2026-12-11', 'notes' => ''])->assertOk()->assertJsonPath('data.notes', '');
});

it('does not list a day that only has notes as closed', function () {
    $this->putJson("{$this->base}/notes", ['business_date' => '2026-12-11', 'notes' => 'Quiet night.'])->assertOk();

    $this->getJson("{$this->base}/history")->assertJsonCount(0, 'data.audits');
    $this->getJson("{$this->base}/packs/2026-12-11")->assertNotFound();
});

it('refuses notes for a day that is no longer open', function () {
    $this->putJson("{$this->base}/notes", ['business_date' => '2026-12-10', 'notes' => 'Late'])->assertConflict();

    expect(DB::table('night_audit_runs')->count())->toBe(0);
});

it('refuses notes from staff who cannot close the day', function () {
    Sanctum::actingAs($this->clerk);

    $this->putJson("{$this->base}/notes", ['business_date' => '2026-12-11', 'notes' => 'Hi'])->assertForbidden();
});

it('refuses notes that are too long', function () {
    $this->putJson("{$this->base}/notes", ['business_date' => '2026-12-11', 'notes' => str_repeat('a', 5001)])->assertUnprocessable()->assertJsonValidationErrors('notes');
});

it('keeps the saved notes when the day closes', function () {
    $this->putJson("{$this->base}/notes", ['business_date' => '2026-12-11', 'notes' => 'Power cut.'])->assertOk();

    packClose()->assertOk();

    expect(DB::table('night_audit_runs')->count())->toBe(1);
    $this->getJson("{$this->base}/packs/2026-12-11")->assertOk()->assertJsonPath('data.notes', 'Power cut.')->assertJsonPath('data.audit.status', 'Completed');
    $this->getJson("{$this->base}/checks")->assertJsonPath('data.notes', '');
});

it('takes notes typed but not saved along with the close', function () {
    $this->putJson("{$this->base}/notes", ['business_date' => '2026-12-11', 'notes' => 'Old'])->assertOk();

    packClose(['notes' => 'New'])->assertOk();

    $this->getJson("{$this->base}/packs/2026-12-11")->assertJsonPath('data.notes', 'New');
});

it('keeps the saved notes when the close is refused', function () {
    $this->putJson("{$this->base}/notes", ['business_date' => '2026-12-11', 'notes' => 'Power cut.'])->assertOk();
    packStay(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-11']);

    packClose()->assertUnprocessable();

    $this->getJson("{$this->base}/checks")->assertJsonPath('data.notes', 'Power cut.');
});

it('gives desk staff the pack of a closed day', function () {
    $stay = packStay();
    packStay(['status' => 'No Show', 'guest_name' => 'Leo Cruz']);
    packStay(['status' => 'Checked Out', 'guest_name' => 'Ana Lim', 'check_in_date' => '2026-12-09', 'check_out_date' => '2026-12-11']);
    packClose()->assertOk();
    $folioId = DB::table('folios')->where('reservation_id', $stay)->value('id');

    foreach ([['Cash', 1000], ['Cash', 500.5], ['GCash', 700]] as [$mode, $amount]) {
        DB::table('folio_payments')->insert(['folio_id' => $folioId, 'idx' => DB::table('folio_payments')->count() + 1, 'posting_date' => '2026-12-11', 'payment_kind' => 'Payment', 'mode' => $mode, 'amount' => $amount, 'created_at' => now(), 'updated_at' => now()]);
    }
    Sanctum::actingAs($this->clerk);

    $pack = $this->getJson("{$this->base}/packs/2026-12-11")
        ->assertOk()
        ->assertJsonPath('data.audit.business_date', '2026-12-11')
        ->assertJsonPath('data.audit.room_nights', 1)
        ->assertJsonPath('data.audit.no_shows', 1)
        ->assertJsonPath('data.audit.closed_by', $this->auditor->name)
        ->assertJsonPath('data.notes', '')
        ->assertJsonPath('data.journal.totals.debit', 2800)
        ->assertJsonPath('data.journal.totals.credit', 2200.5)
        ->assertJsonPath('data.payments', [
            ['kind' => 'Payment', 'mode' => 'Cash', 'count' => 2, 'amount' => 1500.5],
            ['kind' => 'Payment', 'mode' => 'GCash', 'count' => 1, 'amount' => 700],
        ])
        ->json('data');

    // Arrivals keep the no-show, with its status, as the arrivals report does.
    expect(array_column($pack['arrivals'], 'guest'))->toEqualCanonicalizing(['Maria Santos', 'Leo Cruz'])
        ->and(array_column($pack['departures'], 'guest'))->toBe(['Ana Lim'])
        ->and(array_column($pack['no_shows'], 'guest'))->toBe(['Leo Cruz'])
        ->and(array_column($pack['in_house'], 'guest'))->toBe(['Maria Santos'])
        ->and($pack['cancellations'])->toBe([]);
});

it('gives no pack for an open day, another hotel or a date that is not real', function () {
    $this->getJson("{$this->base}/packs/2026-12-11")->assertNotFound();
    $this->getJson("{$this->base}/packs/2026-13-45")->assertNotFound();

    $other = Property::create(Access::propertyPayload(['short_code' => 'OTH', 'property_name' => 'Other Hotel']));
    $this->getJson("/api/properties/{$other->id}/night-audit/packs/2026-12-11")->assertForbidden();
});
