<?php

declare(strict_types=1);

use App\Enums\PlanCode;
use App\Enums\PlanModule;

it('aponta como plano exigido o menor plano cujo catálogo inclui o módulo', function (PlanModule $module): void {
    $plansFromSmallest = [PlanCode::Essencial, PlanCode::Profissional, PlanCode::Premium];
    $smallestWithModule = collect($plansFromSmallest)->first(fn (PlanCode $plan): bool => in_array($module, $plan->modules(), true));

    expect($module->requiredPlan())->toBe($smallestWithModule);
})->with(PlanModule::cases());
