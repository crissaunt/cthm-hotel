<?php

use App\Models\Property;
use App\Models\Role;
use App\Models\RoomType;
use App\Models\User;
use App\Support\Access\RoleDefinitions;
use App\Support\Housekeeping;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-12']);
    $this->otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->attendant = Access::userWith(['housekeeping.view', 'housekeeping.update']);
    $this->attendant->properties()->attach($this->hotel);

    $this->supervisor = Access::userWith(['housekeeping.view', 'housekeeping.update', 'housekeeping.supervise']);
    $this->supervisor->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $this->room = hkRoom('101', 'Dirty');
    $this->base = "/api/properties/{$this->hotel->id}/housekeeping";
});

function hkRoom(string $number, string $status, ?int $propertyId = null): int
{
    return DB::table('rooms')->insertGetId([
        'property_id' => $propertyId ?? test()->hotel->id,
        'room_number' => $number,
        'room_type_id' => test()->type->id,
        'floor' => '1',
        'housekeeping_status' => $status,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function hkGuestIn(int $roomId): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Maria', 'full_name' => 'Maria Santos', 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('reservations')->insertGetId([
        'code' => 'RES-'.str()->random(8),
        'property_id' => test()->hotel->id,
        'guest_id' => $guestId,
        'guest_name' => 'Maria Santos',
        'status' => 'Checked In',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => test()->type->id,
        'room_id' => $roomId,
        'check_in_date' => '2026-12-10',
        'check_out_date' => '2026-12-12',
        'nights' => 2,
        'adults' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

describe('access', function () {
    it('refuses every housekeeping endpoint to a user without housekeeping.view', function () {
        $desk = Access::userWith(['front_desk.view']);
        $desk->properties()->attach($this->hotel);
        Sanctum::actingAs($desk);

        foreach (['board', 'summary', 'tasks', 'housekeepers', 'lost-and-found', 'maintenance'] as $path) {
            $this->getJson("{$this->base}/{$path}")->assertForbidden();
        }
        $this->patchJson("{$this->base}/rooms/{$this->room}/status", ['housekeeping_status' => 'Clean'])->assertForbidden();
    });

    it('lets a view-only user read the board but change nothing', function () {
        $viewer = Access::userWith(['housekeeping.view']);
        $viewer->properties()->attach($this->hotel);
        Sanctum::actingAs($viewer);

        $this->getJson("{$this->base}/board")->assertOk();
        $this->patchJson("{$this->base}/rooms/{$this->room}/status", ['housekeeping_status' => 'Clean'])->assertForbidden();
        $this->postJson("{$this->base}/lost-and-found", ['item_description' => 'Phone', 'condition' => 'Found'])->assertForbidden();
    });

    it('refuses a hotel the user is not assigned to', function () {
        Sanctum::actingAs($this->attendant);

        $this->getJson("/api/properties/{$this->otherHotel->id}/housekeeping/board")->assertForbidden();
    });

    it('seeds the housekeeping roles with the housekeeping permissions', function () {
        (new RbacSeeder)->run();

        $keys = fn (string $role) => Role::where('name', $role)->first()->permissions->pluck('key')->all();

        expect($keys('Housekeeping'))->toContain('housekeeping.view', 'housekeeping.update', 'properties.view')->not->toContain('housekeeping.supervise')
            ->and($keys('Housekeeping Supervisor'))->toContain('housekeeping.supervise')
            ->and($keys('Hotel Admin'))->toContain('housekeeping.view', 'housekeeping.update', 'housekeeping.supervise')
            ->and($keys('Front Desk'))->not->toContain('housekeeping.view')
            ->and($keys(RoleDefinitions::SYSTEM_ROLE))->toContain('housekeeping.supervise');
    });
});

describe('room board', function () {
    it('lists rooms with the guest in house, departures and the open task', function () {
        $occupied = hkRoom('102', 'Clean');
        hkGuestIn($occupied);
        Housekeeping::createTask($this->hotel->id, $this->room, 'Checkout Clean', 'High', ['assigned_to_user_id' => $this->attendant->id]);
        hkRoom('901', 'Dirty', $this->otherHotel->id);
        Sanctum::actingAs($this->attendant);

        $response = $this->getJson("{$this->base}/board")->assertOk()->assertJsonCount(2, 'data');

        expect($response->json('data.0'))
            ->room_number->toBe('101')
            ->housekeeping_status->toBe('Dirty')
            ->and($response->json('data.0.task'))->task_type->toBe('Checkout Clean')->assignee->toBe($this->attendant->name)
            ->and($response->json('data.1'))->occupied->toBeTrue()->guest->toBe('Maria Santos')->due_out->toBeTrue();
    });

    it('lets an attendant mark a room clean and records it', function () {
        Sanctum::actingAs($this->attendant);

        $this->patchJson("{$this->base}/rooms/{$this->room}/status", ['housekeeping_status' => 'Clean'])
            ->assertOk()->assertJsonPath('data.housekeeping_status', 'Clean');

        expect(DB::table('rooms')->where('id', $this->room)->value('housekeeping_status'))->toBe('Clean');
        $this->assertDatabaseHas('audit_logs', ['event' => 'room.housekeeping_changed', 'property_id' => $this->hotel->id]);
    });

    it('keeps Inspected and Out of Order for supervisors', function () {
        DB::table('rooms')->where('id', $this->room)->update(['housekeeping_status' => 'Clean']);
        Sanctum::actingAs($this->attendant);

        $this->patchJson("{$this->base}/rooms/{$this->room}/status", ['housekeeping_status' => 'Inspected'])
            ->assertForbidden()->assertJsonPath('message', 'Only a housekeeping supervisor can set a room to Inspected.');
        $this->patchJson("{$this->base}/rooms/{$this->room}/status", ['housekeeping_status' => 'Out of Order'])->assertForbidden();

        Sanctum::actingAs($this->supervisor);
        $this->patchJson("{$this->base}/rooms/{$this->room}/status", ['housekeeping_status' => 'Inspected'])->assertOk();
    });

    it('refuses a room of another hotel and an unknown status', function () {
        $otherRoom = hkRoom('901', 'Dirty', $this->otherHotel->id);
        Sanctum::actingAs($this->supervisor);

        $this->patchJson("{$this->base}/rooms/{$otherRoom}/status", ['housekeeping_status' => 'Clean'])->assertNotFound();
        $this->patchJson("{$this->base}/rooms/{$this->room}/status", ['housekeeping_status' => 'Burnt'])
            ->assertUnprocessable()->assertJsonValidationErrors('housekeeping_status');
    });

    it('only inspects a clean room and never takes an occupied room out of order', function () {
        $occupied = hkRoom('102', 'Clean');
        hkGuestIn($occupied);
        Sanctum::actingAs($this->supervisor);

        $this->patchJson("{$this->base}/rooms/{$this->room}/status", ['housekeeping_status' => 'Inspected'])
            ->assertUnprocessable()->assertJsonValidationErrors('housekeeping_status');
        $this->patchJson("{$this->base}/rooms/{$occupied}/status", ['housekeeping_status' => 'Out of Order'])
            ->assertUnprocessable()->assertJsonValidationErrors('housekeeping_status');
    });
});

describe('tasks', function () {
    it('takes a room from the pool, starts it and finishes it, leaving the room clean', function () {
        $task = Housekeeping::createTask($this->hotel->id, $this->room, 'Checkout Clean', 'High');
        Sanctum::actingAs($this->attendant);

        $this->getJson("{$this->base}/tasks?scope=available")->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("{$this->base}/tasks/{$task}/take")->assertOk()->assertJsonPath('data.assignee', $this->attendant->name);
        $this->getJson("{$this->base}/tasks?scope=mine")->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("{$this->base}/tasks/{$task}/start")->assertOk()->assertJsonPath('data.status', 'In Progress');
        $this->postJson("{$this->base}/tasks/{$task}/complete")->assertOk()->assertJsonPath('data.status', 'Done');

        expect(DB::table('rooms')->where('id', $this->room)->value('housekeeping_status'))->toBe('Clean');
        $this->assertDatabaseHas('audit_logs', ['event' => 'housekeeping.task_done']);
    });

    it('refuses a room someone else already took', function () {
        $task = Housekeeping::createTask($this->hotel->id, $this->room, 'Checkout Clean', 'High', ['assigned_to_user_id' => $this->supervisor->id]);
        Sanctum::actingAs($this->attendant);

        $this->postJson("{$this->base}/tasks/{$task}/take")
            ->assertUnprocessable()->assertJsonPath('errors.task.0', "Already taken by {$this->supervisor->name}.");
        $this->postJson("{$this->base}/tasks/{$task}/complete")->assertUnprocessable();
    });

    it('sends a declined room back to the pool with the reason', function () {
        $task = Housekeeping::createTask($this->hotel->id, $this->room, 'Stayover Clean', 'Medium', ['assigned_to_user_id' => $this->attendant->id]);
        Sanctum::actingAs($this->attendant);

        $this->postJson("{$this->base}/tasks/{$task}/decline", ['reason' => 'On break'])
            ->assertOk()->assertJsonPath('data.assigned_to_user_id', null)->assertJsonPath('data.reject_reason', 'On break');
    });

    it('lets only a supervisor create and assign tasks, and only to housekeeping staff here', function () {
        $desk = Access::userWith(['front_desk.view']);
        $desk->properties()->attach($this->hotel);
        Sanctum::actingAs($this->attendant);

        $this->postJson("{$this->base}/tasks", ['room_id' => $this->room, 'task_type' => 'Deep Clean', 'priority' => 'Low'])->assertForbidden();

        Sanctum::actingAs($this->supervisor);
        $id = $this->postJson("{$this->base}/tasks", ['room_id' => $this->room, 'task_type' => 'Deep Clean', 'priority' => 'Low', 'assigned_to_user_id' => $this->attendant->id])
            ->assertCreated()->assertJsonPath('data.assignment_status', 'Assigned')->json('data.id');

        expect(DB::table('housekeeping_tasks')->where('id', $id)->value('code'))->toBe('HK-'.str_pad((string) $id, 5, '0', STR_PAD_LEFT));

        $this->patchJson("{$this->base}/tasks/{$id}/assign", ['assigned_to_user_id' => $desk->id])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_to_user_id');
        $this->patchJson("{$this->base}/tasks/{$id}/assign", ['assigned_to_user_id' => $this->supervisor->id])
            ->assertOk()->assertJsonPath('data.assignee', $this->supervisor->name);

        Sanctum::actingAs($this->attendant);
        $this->patchJson("{$this->base}/tasks/{$id}/assign", ['assigned_to_user_id' => $this->attendant->id])->assertForbidden();
    });

    it('passes an inspection only for a supervisor and marks the room Inspected', function () {
        DB::table('rooms')->where('id', $this->room)->update(['housekeeping_status' => 'Clean']);
        $task = Housekeeping::createTask($this->hotel->id, $this->room, 'Inspection', 'High', ['assigned_to_user_id' => $this->attendant->id]);

        Sanctum::actingAs($this->attendant);
        $this->postJson("{$this->base}/tasks/{$task}/complete")->assertForbidden();

        Sanctum::actingAs($this->supervisor);
        $this->postJson("{$this->base}/tasks/{$task}/complete")->assertOk()->assertJsonPath('data.status', 'Verified');

        expect(DB::table('rooms')->where('id', $this->room)->value('housekeeping_status'))->toBe('Inspected');
    });

    it('fails an inspection: room back to Dirty and a re-clean for the housekeeper who cleaned it', function () {
        $clean = Housekeeping::createTask($this->hotel->id, $this->room, 'Checkout Clean', 'High', ['assigned_to_user_id' => $this->attendant->id, 'status' => 'Done']);
        $inspection = Housekeeping::createTask($this->hotel->id, $this->room, 'Inspection', 'High', ['clean_task_id' => $clean]);
        Sanctum::actingAs($this->supervisor);

        $this->postJson("{$this->base}/tasks/{$inspection}/fail", ['reason' => 'Hair in the shower'])
            ->assertOk()
            ->assertJsonPath('data.task.inspection_result', 'Failed')
            ->assertJsonPath('data.reclean.assigned_to_user_id', $this->attendant->id)
            ->assertJsonPath('data.reclean.notes', 'Re-clean: Hair in the shower');

        expect(DB::table('rooms')->where('id', $this->room)->value('housekeeping_status'))->toBe('Dirty');
    });

    it('links an inspection created on the board to the last clean, so a failed one goes back to that housekeeper', function () {
        Housekeeping::createTask($this->hotel->id, $this->room, 'Checkout Clean', 'High', ['assigned_to_user_id' => $this->attendant->id, 'status' => 'Done', 'completed_on' => now()]);
        Sanctum::actingAs($this->supervisor);

        $inspection = $this->postJson("{$this->base}/tasks", ['room_id' => $this->room, 'task_type' => 'Inspection', 'priority' => 'Medium'])
            ->assertCreated()
            ->json('data.id');

        $this->postJson("{$this->base}/tasks/{$inspection}/fail", ['reason' => 'Dust under the bed'])
            ->assertOk()
            ->assertJsonPath('data.reclean.assigned_to_user_id', $this->attendant->id);
    });

    it('queues a stayover clean for every occupied room without an open task', function () {
        $occupied = hkRoom('102', 'Clean');
        hkGuestIn($occupied);
        hkGuestIn($occupied); // an overdue stay still checked in alongside the new one
        $busy = hkRoom('103', 'Clean');
        hkGuestIn($busy);
        Housekeeping::createTask($this->hotel->id, $busy, 'Maintenance', 'Low');
        Sanctum::actingAs($this->supervisor);

        $this->postJson("{$this->base}/tasks/stayovers")->assertOk()->assertJsonPath('data.created', 1);
        $this->assertDatabaseHas('housekeeping_tasks', ['room_id' => $occupied, 'task_type' => 'Stayover Clean']);
    });

    it('lists only housekeeping staff of this hotel as housekeepers', function () {
        $desk = Access::userWith(['front_desk.view']);
        $desk->properties()->attach($this->hotel);
        $elsewhere = Access::userWith(['housekeeping.update']);
        $elsewhere->properties()->attach($this->otherHotel);
        Sanctum::actingAs($this->supervisor);

        $ids = collect($this->getJson("{$this->base}/housekeepers")->assertOk()->json('data'))->pluck('id')->all();

        expect($ids)->toEqualCanonicalizing([$this->attendant->id, $this->supervisor->id]);
    });

    it('queues a checkout clean when the front desk checks a guest out', function () {
        $occupied = hkRoom('102', 'Clean');
        $stay = hkGuestIn($occupied);
        $desk = Access::userWith(['front_desk.view']);
        $desk->properties()->attach($this->hotel);
        Sanctum::actingAs($desk);

        $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$stay}/check-out")->assertOk();

        $this->assertDatabaseHas('housekeeping_tasks', ['room_id' => $occupied, 'task_type' => 'Checkout Clean', 'priority' => 'High', 'status' => 'Pending', 'reservation_id' => $stay]);
    });
});

describe('lost and found', function () {
    it('logs an item in storage and records its return', function () {
        Sanctum::actingAs($this->attendant);

        $id = $this->postJson("{$this->base}/lost-and-found", ['item_description' => 'Grey hoodie', 'condition' => 'Found', 'found_in_room_id' => $this->room])
            ->assertCreated()
            ->assertJsonPath('data.status', 'In Storage')
            ->assertJsonPath('data.found_on', '2026-12-12')
            ->assertJsonPath('data.found_by', $this->attendant->name)
            ->assertJsonPath('data.room_number', '101')
            ->json('data.id');

        $this->patchJson("{$this->base}/lost-and-found/{$id}", ['status' => 'Returned'])
            ->assertUnprocessable()->assertJsonValidationErrors('returned_to');
        $this->patchJson("{$this->base}/lost-and-found/{$id}", ['status' => 'Returned', 'returned_to' => 'Maria Santos'])
            ->assertOk()->assertJsonPath('data.returned_on', '2026-12-12');

        $this->getJson("{$this->base}/lost-and-found?status=Returned")->assertOk()->assertJsonCount(1, 'data');
    });

    it('refuses a room from another hotel', function () {
        $foreign = hkRoom('901', 'Clean', $this->otherHotel->id);
        Sanctum::actingAs($this->attendant);

        $this->postJson("{$this->base}/lost-and-found", ['item_description' => 'Ring', 'condition' => 'Found', 'found_in_room_id' => $foreign])
            ->assertUnprocessable()->assertJsonValidationErrors('found_in_room_id');
    });
});

describe('maintenance', function () {
    it('raises a request, and only a supervisor can take the room out of order with it', function () {
        Sanctum::actingAs($this->attendant);

        $this->postJson("{$this->base}/maintenance", ['subject' => 'AC leaking', 'room_id' => $this->room, 'priority' => 'High'])
            ->assertCreated()->assertJsonPath('data.status', 'Open')->assertJsonPath('data.reported_by', $this->attendant->name);
        $this->postJson("{$this->base}/maintenance", ['subject' => 'Broken bed', 'room_id' => $this->room, 'priority' => 'High', 'out_of_order' => true])
            ->assertForbidden();

        Sanctum::actingAs($this->supervisor);
        $id = $this->postJson("{$this->base}/maintenance", ['subject' => 'Broken bed', 'room_id' => $this->room, 'priority' => 'Urgent', 'out_of_order' => true])
            ->assertCreated()->assertJsonPath('data.room_status', 'Out of Order')->json('data.id');

        $this->patchJson("{$this->base}/maintenance/{$id}", ['status' => 'Resolved'])->assertUnprocessable();
        $this->patchJson("{$this->base}/maintenance/{$id}", ['status' => 'Resolved', 'resolution_note' => 'Frame replaced'])
            ->assertOk()->assertJsonPath('data.status', 'Resolved');

        $this->getJson("{$this->base}/maintenance")->assertOk()->assertJsonCount(1, 'data');
        $this->assertDatabaseHas('service_tickets', ['id' => $id, 'category' => 'Maintenance', 'resolved_by_id' => $this->supervisor->id]);
    });
});

describe('daily summary', function () {
    it('counts the day: rooms, tasks per housekeeper, inspections, maintenance and lost property', function () {
        $this->travelTo('2026-12-12 15:00:00');
        hkRoom('102', 'Clean');
        Housekeeping::createTask($this->hotel->id, $this->room, 'Checkout Clean', 'High', ['assigned_to_user_id' => $this->attendant->id, 'status' => 'Done', 'completed_on' => now()]);
        Housekeeping::createTask($this->hotel->id, $this->room, 'Inspection', 'High', ['status' => 'Verified', 'inspection_result' => 'Passed', 'completed_on' => now()]);
        Housekeeping::createTask($this->hotel->id, $this->room, 'Inspection', 'High', ['status' => 'Done', 'inspection_result' => 'Failed', 'completed_on' => now()]);
        Housekeeping::createTask($this->hotel->id, $this->room, 'Stayover Clean', 'Low');
        Sanctum::actingAs($this->attendant);
        $this->postJson("{$this->base}/lost-and-found", ['item_description' => 'Watch', 'condition' => 'Found'])->assertCreated();
        $this->postJson("{$this->base}/maintenance", ['subject' => 'Lamp', 'priority' => 'Low'])->assertCreated();

        $this->getJson("{$this->base}/summary")
            ->assertOk()
            ->assertJsonPath('data.date', '2026-12-12')
            ->assertJsonPath('data.rooms.Dirty', 1)
            ->assertJsonPath('data.rooms.Clean', 1)
            ->assertJsonPath('data.tasks.done', 1)
            ->assertJsonPath('data.tasks.open', 1)
            ->assertJsonPath('data.tasks.unassigned', 1)
            ->assertJsonPath('data.inspections.passed', 1)
            ->assertJsonPath('data.inspections.failed', 1)
            ->assertJsonPath('data.by_housekeeper.0.name', $this->attendant->name)
            ->assertJsonPath('data.by_housekeeper.0.done', 1)
            ->assertJsonPath('data.maintenance_open', 1)
            ->assertJsonPath('data.lost_and_found_logged', 1);
    });
});

it('is reachable by users who hold the seeded Housekeeping role', function () {
    (new RbacSeeder)->run();
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('name', 'Housekeeping')->first());
    $user->properties()->attach($this->hotel);
    Sanctum::actingAs($user);

    $this->getJson("{$this->base}/board")->assertOk();
    $this->getJson('/api/properties')->assertOk();
});
