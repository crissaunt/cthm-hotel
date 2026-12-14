<?php

use App\Models\Property;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

it('refuses a removed property assignment on the very next request, with the same session', function () {
    $property = Property::create(Access::propertyPayload());

    $user = Access::userWith(['properties.view']);
    $user->properties()->attach($property);
    Sanctum::actingAs($user);

    $this->getJson("/api/properties/{$property->id}")->assertOk();

    $user->properties()->detach($property);

    $this->getJson("/api/properties/{$property->id}")->assertForbidden();
});
