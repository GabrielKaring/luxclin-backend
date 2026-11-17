<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

const CLIENT_CPF_UNIQUE_INDEX = 'users_clinic_id_cpf_unique';

const CLIENT_CPF_SHARED = '52998224725';

function clientCpfUniquenessMigration(): Migration
{
    return require database_path('migrations/2026_11_16_000002_ignore_soft_deleted_in_client_cpf_uniqueness.php');
}

function clientCpfRecord(Clinic $clinic): User
{
    return User::factory()->create(['clinic_id' => $clinic->id, 'cpf' => CLIENT_CPF_SHARED]);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
});

describe('índice único de CPF por clínica', function (): void {
    it('aceita uma ficha nova com o CPF de uma ficha excluída da mesma clínica', function (): void {
        clientCpfRecord($this->clinic)->delete();

        $novo = clientCpfRecord($this->clinic);

        expect(User::query()->where('clinic_id', $this->clinic->id)->where('cpf', CLIENT_CPF_SHARED)->sole()->id)->toBe($novo->id);
    });

    it('recusa no banco a segunda ficha não excluída com o mesmo CPF na mesma clínica', function (): void {
        clientCpfRecord($this->clinic)->delete();
        clientCpfRecord($this->clinic);

        expect(fn () => clientCpfRecord($this->clinic))
            ->toThrow(UniqueConstraintViolationException::class, CLIENT_CPF_UNIQUE_INDEX);
    });

    it('o down volta a contar as fichas excluídas e o up as libera de novo', function (): void {
        $migration = clientCpfUniquenessMigration();

        $migration->down();

        clientCpfRecord($this->clinic)->delete();

        expect(fn () => DB::transaction(fn (): User => clientCpfRecord($this->clinic)))
            ->toThrow(UniqueConstraintViolationException::class, CLIENT_CPF_UNIQUE_INDEX);

        $migration->up();

        clientCpfRecord($this->clinic);

        expect(User::query()->withTrashed()->where('cpf', CLIENT_CPF_SHARED)->count())->toBe(2);
    });
});
