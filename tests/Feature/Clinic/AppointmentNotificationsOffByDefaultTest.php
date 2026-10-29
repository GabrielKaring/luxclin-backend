<?php

declare(strict_types=1);

use App\Models\Clinic;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('cria a clínica nova com lembrete e confirmação desligados e a revisão de agenda ligada', function (): void {
    $clinic = Clinic::factory()->create()->fresh();

    expect($clinic->notify_appointment_reminder)->toBeFalse()
        ->and($clinic->notify_appointment_confirmation)->toBeFalse()
        ->and($clinic->notify_schedule_review)->toBeTrue();
});

it('desliga lembrete e confirmação das clínicas existentes sem tocar a revisão de agenda', function (): void {
    $withReview = Clinic::factory()->create();
    $withoutReview = Clinic::factory()->create();
    DB::table('clinics')->where('id', $withReview->id)->update([
        'notify_appointment_reminder' => true,
        'notify_appointment_confirmation' => true,
        'notify_schedule_review' => true,
    ]);
    DB::table('clinics')->where('id', $withoutReview->id)->update([
        'notify_appointment_reminder' => true,
        'notify_appointment_confirmation' => true,
        'notify_schedule_review' => false,
    ]);

    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_10_29_000001_turn_off_appointment_notifications_by_default.php');
    $migration->up();

    expect(DB::table('clinics')->whereIn('id', [$withReview->id, $withoutReview->id])
        ->where(fn ($query) => $query->where('notify_appointment_reminder', true)->orWhere('notify_appointment_confirmation', true))
        ->count())->toBe(0)
        ->and((bool) DB::table('clinics')->where('id', $withReview->id)->value('notify_schedule_review'))->toBeTrue()
        ->and((bool) DB::table('clinics')->where('id', $withoutReview->id)->value('notify_schedule_review'))->toBeFalse();
});
