<?php

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->property = Property::create(Access::propertyPayload());
    $this->base = "/api/properties/{$this->property->id}/config";
    Sanctum::actingAs(User::factory()->admin()->create());
});

/**
 * @param  array<string, mixed>  $attributes
 * @return array<string, mixed>
 */
function rrPayload(array $attributes = []): array
{
    return ['restriction_name' => 'New Year', 'start_date' => '2026-12-31', 'end_date' => '2026-12-31', ...$attributes];
}

it('adds a rate restriction and audits it', function () {
    $this->postJson("{$this->base}/rate_restrictions", rrPayload(['stop_sell' => true]))
        ->assertCreated()
        ->assertJsonPath('data.code', 'RR-00001')
        ->assertJsonPath('data.stop_sell', true)
        ->assertJsonPath('data.closed_to_arrival', false);

    expect(AuditLog::query()->where('event', 'config.created')->firstOrFail()->changes['resource'])->toBe('rate_restrictions');
});

it('needs a rate restriction to do something', function () {
    $this->postJson("{$this->base}/rate_restrictions", rrPayload())->assertJsonValidationErrors(['stop_sell']);

    expect(DB::table('rate_restrictions')->count())->toBe(0);
});

it('accepts each kind of rate restriction on its own', function (string $field, mixed $value) {
    $this->postJson("{$this->base}/rate_restrictions", rrPayload([$field => $value]))->assertCreated();
})->with([
    ['closed_to_arrival', true],
    ['closed_to_departure', true],
    ['min_nights', 2],
    ['max_nights', 5],
]);

it('refuses minimum nights above the maximum', function () {
    $this->postJson("{$this->base}/rate_restrictions", rrPayload(['min_nights' => 5, 'max_nights' => 3]))->assertJsonValidationErrors(['min_nights']);
    $this->postJson("{$this->base}/rate_restrictions", rrPayload(['min_nights' => 3, 'max_nights' => 3]))->assertCreated();
});

it('refuses weekdays it does not know', function () {
    foreach (['Fir,Sat', 'Fri Sat', 'Fri,', 'Money'] as $days) {
        $this->postJson("{$this->base}/rate_restrictions", rrPayload(['stop_sell' => true, 'days_of_week' => $days]))->assertJsonValidationErrors(['days_of_week']);
    }

    $this->postJson("{$this->base}/rate_restrictions", rrPayload(['stop_sell' => true, 'days_of_week' => 'Fri, sat']))->assertCreated();
});

it('checks a partial edit against the saved rate restriction', function () {
    $id = $this->postJson("{$this->base}/rate_restrictions", rrPayload(['stop_sell' => true]))->json('data.id');

    $this->patchJson("{$this->base}/rate_restrictions/{$id}", ['stop_sell' => false])->assertJsonValidationErrors(['stop_sell']);
    expect((bool) DB::table('rate_restrictions')->where('id', $id)->value('stop_sell'))->toBeTrue();

    $this->patchJson("{$this->base}/rate_restrictions/{$id}", ['stop_sell' => false, 'min_nights' => 2])->assertOk();
    $this->patchJson("{$this->base}/rate_restrictions/{$id}", ['max_nights' => 1])->assertJsonValidationErrors(['min_nights']);
});

it('refuses deleting a rate plan or room type a rate restriction uses', function () {
    $plan = $this->postJson("{$this->base}/rate_plans", ['rate_plan_name' => 'Best available', 'code' => 'BAR'])->json('data.id');
    $type = $this->postJson("{$this->base}/room_types", ['room_type_code' => 'STE', 'room_type_name' => 'Suite', 'base_price' => 8000])->json('data.id');
    $id = $this->postJson("{$this->base}/rate_restrictions", rrPayload(['stop_sell' => true, 'rate_plan_id' => $plan, 'room_type_id' => $type]))->json('data.id');

    $this->deleteJson("{$this->base}/rate_plans/{$plan}")->assertUnprocessable();
    $this->deleteJson("{$this->base}/room_types/{$type}")->assertUnprocessable();

    $rule = DB::table('rate_restrictions')->where('id', $id)->first();
    expect((int) $rule->rate_plan_id)->toBe($plan)->and((int) $rule->room_type_id)->toBe($type);
});
