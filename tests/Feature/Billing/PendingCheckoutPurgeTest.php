<?php

declare(strict_types=1);

use App\Enums\ClinicAccessStatus;
use App\Models\BillingCheckout;
use App\Models\BillingPayment;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use App\Services\Clinic\ClinicPurgeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\CheckoutSettledAfterRead;
use Tests\Support\FakeAbacatePay;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Notification::fake();
    Storage::fake(config('clinical.disk'));
    $this->gateway = FakeAbacatePay::install();
});

function purgeTrialExpiredClinic(int $daysSinceTrialEnded, ?int $daysSinceWarning): Clinic
{
    $clinic = Clinic::factory()->create([
        'access_status' => ClinicAccessStatus::TrialExpired,
        'trial_ends_at' => now()->subDays($daysSinceTrialEnded),
        'trial_deletion_warned_at' => $daysSinceWarning === null ? null : now()->subDays($daysSinceWarning),
    ]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
    User::factory()->create(['clinic_id' => $clinic->id])->assignRole('owner');

    return $clinic;
}

it('segura a eliminação da clínica em teste vencida enquanto ela tem checkout pendente, e a libera depois que a rotina da assinatura o descarta no gateway', function (): void {
    $due = purgeTrialExpiredClinic(90, 7);
    $duePending = BillingCheckout::factory()->create(['clinic_id' => $due->id]);
    $recent = purgeTrialExpiredClinic(10, null);
    $recentPending = BillingCheckout::factory()->create(['clinic_id' => $recent->id]);

    $this->artisan('clinic:process-trials')->assertSuccessful();

    expect(Clinic::query()->whereKey($due->id)->exists())->toBeTrue();

    $this->artisan('billing:process')->assertSuccessful();

    expect(array_column(array_column(FakeAbacatePay::calls(), 2), 'id'))->toBe([$duePending->gateway_checkout_id])
        ->and($recentPending->fresh()->status->value)->toBe('pending');

    $this->artisan('clinic:process-trials')->assertSuccessful();

    expect(Clinic::query()->whereKey($due->id)->exists())->toBeFalse()
        ->and(Clinic::query()->whereKey($recent->id)->exists())->toBeTrue();
});

it('mantém o checkout pendente e falha a rotina quando o gateway não confirma o descarte', function (): void {
    $due = purgeTrialExpiredClinic(90, 7);
    $pending = BillingCheckout::factory()->create(['clinic_id' => $due->id]);
    $this->gateway->failWith(500);

    $this->artisan('billing:process')->assertFailed();
    $this->artisan('clinic:process-trials')->assertSuccessful();

    expect($pending->fresh()->status->value)->toBe('pending')
        ->and(Clinic::query()->whereKey($due->id)->exists())->toBeTrue();
});

it('não apaga no gateway o checkout da clínica a eliminar que é pago entre a leitura e o descarte', function (): void {
    $due = purgeTrialExpiredClinic(90, 7);
    $pending = BillingCheckout::factory()->create(['clinic_id' => $due->id]);
    CheckoutSettledAfterRead::bind(['status' => 'paid']);

    $this->artisan('billing:process')->assertSuccessful();

    expect(FakeAbacatePay::calls())->toBe([])
        ->and($pending->fresh()->status->value)->toBe('paid');
});

it('segura a eliminação da clínica com checkout pendente mesmo com usuário de outra clínica autenticado', function (): void {
    $due = purgeTrialExpiredClinic(90, 7);
    BillingCheckout::factory()->create(['clinic_id' => $due->id]);
    Passport::actingAs(User::factory()->create(['clinic_id' => Clinic::factory()->create()->id]));

    expect(app(ClinicPurgeService::class)->purgeIfDue($due->id, now()))->toBeFalse()
        ->and(Clinic::query()->whereKey($due->id)->exists())->toBeTrue();
});

it('não elimina a clínica em teste vencida que já pagou, mesmo com usuário de outra clínica autenticado', function (): void {
    $due = purgeTrialExpiredClinic(90, 7);
    BillingPayment::factory()->create([
        'clinic_subscription_id' => ClinicSubscription::factory()->gateway()->ended()->create(['clinic_id' => $due->id])->id,
    ]);
    Passport::actingAs(User::factory()->create(['clinic_id' => Clinic::factory()->create()->id]));

    expect(app(ClinicPurgeService::class)->purgeIfDue($due->id, now()))->toBeFalse()
        ->and(Clinic::query()->withoutGlobalScopes()->whereKey($due->id)->exists())->toBeTrue();
});
