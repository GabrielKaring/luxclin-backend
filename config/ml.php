<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Versão do conjunto de features
    |--------------------------------------------------------------------------
    |
    | Identifica a definição de feature vigente num snapshot. Muda sempre que o
    | significado de uma chave muda — janela de agregação, fórmula ou unidade —
    | ainda que o nome continue igual. É o único sinal que o serviço de ML tem
    | para saber que dois vetores com as mesmas chaves não são comparáveis.
    |
    | Não é configurável por ambiente, e é o mesmo motivo pelo qual a janela de
    | agregação vive no enum: a definição está no código, então o rótulo dela
    | sobe junto com o deploy. Por env, um ambiente poderia rotular como `v9` o
    | snapshot que o código gerou como `v2`, e o consumidor não teria como
    | perceber.
    |
    | v1 → v2: a `age_band_years` deixou de ser o decênio (`floor(idade/10)*10`)
    | e passou a ser o limite inferior das faixas da US-ML-006 — 18-24, 25-34,
    | 35-44, 45-54, 55-64 e 65+, com 0 para menor de idade. Mesma chave, outro
    | significado: snapshot v1 e v2 não são comparáveis, e o histórico servido
    | precisa ser rematerializado.
    |
    | v2 → v3: as sequências de procedimento (`ml_procedure_sequences`) deixaram
    | de contar o que veio nos 180 dias depois da primeira X e passaram a contar
    | a transição de um dia de atendimento para o seguinte, com âncora em toda
    | X (ADR 0024 do serviço de ML). O vetor não mudou de significado, mas a
    | versão é uma só para toda a materialização: a rota do paciente no ML
    | recusa sequência com versão diferente da do snapshot. O deploy do backend
    | rematerializa a data vigente que ainda estiver na versão anterior
    | (`ml:build-features --stale-only`).
    |
    */
    'feature_version' => 'v3',

    /*
    |--------------------------------------------------------------------------
    | Completude mínima da materialização
    |--------------------------------------------------------------------------
    |
    | Fração mínima de features preenchidas (não nulas) que o job aceita antes
    | de considerar a materialização quebrada. Vale sobre o conjunto de nome
    | fixo: as chaves por procedimento são esparsas por decisão de modelagem —
    | só existem para o que a cliente de fato realizou — e contá-las faria a
    | completude medir o tamanho do catálogo da clínica, não a saúde do job.
    |
    */
    'min_completeness' => (float) env('ML_MIN_COMPLETENESS', 0.8),

    /*
    |--------------------------------------------------------------------------
    | Histórico mínimo para cobrar completude
    |--------------------------------------------------------------------------
    |
    | Dias de histórico que um cliente precisa ter para entrar na medida de
    | completude. Abaixo disso, vetor cheio de nulo é a descrição correta de
    | quem acabou de chegar, e não sintoma de job quebrado — cobrar os dois
    | casos com o mesmo número faz o job falhar por causa de cliente novo.
    |
    | O padrão acompanha o `ML_FEATURE_MIN_HISTORY_DAYS` do serviço de ML, que
    | usa a mesma janela para decidir `insufficient_data`. As duas pontas
    | medindo janelas diferentes fariam o serviço descartar como insuficiente
    | um vetor que o job cobrou como completo.
    |
    */
    'min_history_days' => (int) env('ML_MIN_HISTORY_DAYS', 90),

    /*
    |--------------------------------------------------------------------------
    | Token da rota interna da feature store
    |--------------------------------------------------------------------------
    |
    | Credencial que o serviço de ML apresenta como `Authorization: Bearer` ao
    | ler um snapshot. É o mesmo valor do `ML_FEATURE_STORE_TOKEN` daquele
    | serviço, que é quem emite a chamada — as duas pontas leem a mesma
    | variável justamente para que rotacionar o segredo seja uma decisão só.
    |
    | Sem valor configurado a rota recusa tudo com 401. Falhar fechado é
    | deliberado: um default vazio que casasse com header ausente abriria o
    | vetor de features de qualquer cliente para quem alcançasse a porta.
    |
    */
    'internal_token' => env('ML_FEATURE_STORE_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Teto de leituras na rota interna
    |--------------------------------------------------------------------------
    |
    | Requisições por minuto que um tenant pode fazer à rota interna. Folgado
    | de propósito: o serviço de ML pontua clínica inteira em rajada, e um teto
    | apertado transformaria carga normal em incidente. Existe como contenção
    | de laço infinito no consumidor, não como controle de abuso — a porta já
    | é fechada pelo token de serviço.
    |
    */
    'internal_rate_limit_per_minute' => (int) env('ML_INTERNAL_RATE_LIMIT_PER_MINUTE', 600),

    /*
    |--------------------------------------------------------------------------
    | Piso de unidades de avaliação
    |--------------------------------------------------------------------------
    |
    | Mínimo de unidades que a rota de unidades de avaliação precisa reunir numa
    | clínica antes de devolvê-las. Abaixo dele a resposta sai vazia e marcada
    | como suprimida: poucas unidades, mesmo pseudonimizadas, ficam perto demais
    | de pacientes identificáveis. O padrão é o mesmo do
    | `ML_PROPENSITY_MIN_DISCLOSURE_SAMPLE` do serviço de ML, que é quem consome.
    |
    */
    'evaluation_min_units' => (int) env('ML_EVALUATION_MIN_UNITS', 10),

];
