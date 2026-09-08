<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Como o provedor classificou a devolução do e-mail. Os valores são os mesmos
 * persistidos em `undeliverable_addresses.classification`.
 *
 * A distinção existe porque tratamento igual para as três seria destrutivo:
 * caixa inexistente não volta a existir, mas caixa cheia volta a receber, e
 * silenciar o endereço para sempre por causa dela perde cliente por acidente.
 */
enum BounceClassification: string
{
    case Permanent = 'permanent';

    case Transient = 'transient';

    case Undetermined = 'undetermined';
}
