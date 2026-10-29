<?php

declare(strict_types=1);

namespace App\Notifications\Messages;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * Acrescenta ao e-mail os elementos de apresentação que o layout do produto
 * tem e o do framework não: o rótulo acima do título, o resumo que o cliente
 * de e-mail mostra ao lado do assunto, a caixa de destaque e o rodapé enviado
 * em nome de uma clínica.
 *
 * Nenhum deles muda o assunto, a URL de ação ou as linhas do corpo: entram
 * como dados de view e são lidos pela view de notificação.
 */
class LuxMailMessage extends MailMessage
{
    public function eyebrow(string $label): static
    {
        $this->viewData['eyebrow'] = $label;

        return $this;
    }

    public function preheader(string $summary): static
    {
        $this->viewData['preheader'] = $summary;

        return $this;
    }

    public function highlight(string $heading, ?string $body = null): static
    {
        $this->viewData['highlightHeading'] = $heading;
        $this->viewData['highlightBody'] = $body;

        return $this;
    }

    public function clinicFooter(string $clinicName): static
    {
        $this->viewData['clinicFooter'] = $clinicName;

        return $this;
    }
}
