<?php

declare(strict_types=1);

use App\Http\Resources\ProcedureResource;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

it('omite a chave professionals quando a relação não está carregada', function (): void {
    $procedure = new Procedure(['name' => 'Limpeza de Pele']);

    $payload = (new ProcedureResource($procedure))->resolve(Request::create('/'));

    expect($payload)->not->toHaveKey('professionals');
});

it('não dispara consulta ao serializar procedimento sem a relação carregada', function (): void {
    $procedure = new Procedure(['name' => 'Limpeza de Pele']);

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    (new ProcedureResource($procedure))->resolve(Request::create('/'));

    expect($queries)->toBe(0);
});

it('expõe id e nome dos profissionais quando a relação está carregada', function (): void {
    $professional = new User(['name' => 'Alice']);
    $professional->id = '11111111-1111-4111-8111-111111111111';

    $procedure = new Procedure(['name' => 'Limpeza de Pele']);
    $procedure->setRelation('professionals', new Collection([$professional]));

    $payload = (new ProcedureResource($procedure))->resolve(Request::create('/'));

    expect($payload)->toHaveKey('professionals')
        ->and($payload['professionals']->resolve(Request::create('/')))->toBe([
            ['id' => '11111111-1111-4111-8111-111111111111', 'name' => 'Alice'],
        ]);
});
