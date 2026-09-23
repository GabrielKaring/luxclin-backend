<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\FeatureSnapshot;
use App\Models\User;
use App\Services\Ml\FeatureStoreQueryService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lança ModelNotFoundException quando o cliente não tem snapshot na clínica pedida', function (): void {
    $clinic = Clinic::factory()->create();
    $client = User::factory()->create(['clinic_id' => $clinic->id]);
    FeatureSnapshot::factory()->for($clinic)->create(['client_id' => $client->id]);

    app(FeatureStoreQueryService::class)->vigentSnapshot(Clinic::factory()->create()->id, $client->id);
})->throws(ModelNotFoundException::class);
