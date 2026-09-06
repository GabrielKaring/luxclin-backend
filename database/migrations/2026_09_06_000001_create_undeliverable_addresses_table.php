<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Endereços que o provedor devolveu, e que por isso não recebem mais
     * despacho.
     *
     * A tabela é **global, sem `clinic_id`**, e isso é exceção consciente à
     * regra de isolamento do projeto: endereço que volta é fato do provedor de
     * e-mail, não da clínica, e o mesmo endereço pode aparecer em duas
     * clínicas. Escopar por tenant faria a segunda clínica continuar
     * despachando para uma caixa que já se sabe morta, que é justamente o que
     * queima a reputação do domínio.
     *
     * **Escrita nesta tabela é privilégio, não dado operacional.** Uma linha
     * aqui recusa convite para o endereço e impede que a conta dele seja
     * travada por tentativa em série, porque travar sem conseguir avisar o dono
     * deixaria a conta sem via de volta. Quem escrever o produtor (o webhook do
     * provedor) precisa autenticar a origem pela assinatura: um POST forjado
     * desligaria o travamento de conta de qualquer endereço.
     */
    public function up(): void
    {
        Schema::create('undeliverable_addresses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('address')->unique();
            $table->enum('classification', ['permanent', 'transient', 'undetermined']);
            // Nulo é bloqueio sem prazo. Data no futuro é bloqueio que expira.
            // Sem índice próprio: toda consulta entra pelo `address`, que é único.
            $table->timestamp('blocked_until')->nullable();
            $table->timestamp('reported_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('undeliverable_addresses');
    }
};
