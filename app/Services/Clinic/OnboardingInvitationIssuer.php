<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\ClinicOnboardingNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Illuminate\Support\Str;

/**
 * Emite o convite de onboarding e devolve o link em claro.
 *
 * Vive fora do provisionamento porque dois caminhos precisam dele com guardas
 * diferentes: o comando de provisionamento, que reconvida por CNPJ, e o pedido
 * do próprio owner, por e-mail. A emissão é a mesma; quem decide se ela pode
 * acontecer é cada chamador.
 */
class OnboardingInvitationIssuer
{
    public function __construct(
        private readonly InvitationTokenRepositoryInterface $invitations,
    ) {}

    public function issueFor(Clinic $clinic, User $owner): string
    {
        $token = $this->issueUnsentFor($owner);

        $owner->notify(new ClinicOnboardingNotification($token, $clinic->name, $owner->email));

        return ClinicOnboardingNotification::urlFor($token);
    }

    /**
     * Emite o convite sem e-mail e devolve o token em claro, para quem vai
     * trocá-lo por sessão na mesma requisição: um e-mail com link já gasto só
     * confundiria o owner.
     */
    public function issueUnsentFor(User $owner): string
    {
        $token = Str::random(64);
        $context = InvitationContext::CLINIC_ONBOARDING;

        $this->invitations->discardPending($owner->id, $context);
        $this->invitations->store(
            $owner->id,
            $context,
            $token,
            now()->addMinutes($context->expiresInMinutes()),
        );

        return $token;
    }
}
