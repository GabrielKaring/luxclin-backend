<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('clinic_id')->index();
            $table->uuid('appointment_id')->unique()->comment('Uma comissão por agendamento');
            $table->uuid('professional_id')->index();
            $table->uuid('procedure_id')->index();
            $table->enum('commission_type', ['percentage', 'fixed'])->comment('Snapshot do tipo no momento do atendimento');
            $table->decimal('commission_value', 10, 2)->comment('Snapshot do valor/percentual no momento do atendimento');
            $table->decimal('price', 10, 2)->comment('Snapshot do preço do agendamento');
            $table->decimal('amount', 10, 2)->comment('Valor calculado da comissão');
            $table->string('period', 7)->index()->comment('Período no formato YYYY-MM');
            $table->enum('status', ['open', 'paid'])->default('open')->index();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->foreign('clinic_id')->references('id')->on('clinics')->cascadeOnDelete();
            $table->foreign('appointment_id')->references('id')->on('appointments')->cascadeOnDelete();
            $table->foreign('professional_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('procedure_id')->references('id')->on('procedures')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commissions');
    }
};
