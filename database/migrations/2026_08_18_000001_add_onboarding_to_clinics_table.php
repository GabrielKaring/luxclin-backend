<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $table->string('legal_name')->nullable();

            $table->string('zip_code', 9)->nullable();
            $table->string('street')->nullable();
            $table->string('number', 20)->nullable();
            $table->string('complement')->nullable();
            $table->string('district')->nullable();
            $table->string('city')->nullable();
            $table->string('state', 2)->nullable();

            $table->string('onboarding_step', 20)->default(OnboardingStep::Completed->value);
            $table->timestamp('onboarding_completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $table->dropColumn([
                'legal_name',
                'zip_code',
                'street',
                'number',
                'complement',
                'district',
                'city',
                'state',
                'onboarding_step',
                'onboarding_completed_at',
            ]);
        });
    }
};
