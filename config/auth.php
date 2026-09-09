<?php

use App\Models\User;

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        'api' => [
            'driver' => 'passport',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => env('AUTH_PASSWORD_RESET_EXPIRE', 60),
            'throttle' => 60,
        ],
        // Broker dedicado para convites de novos usuários (expira em 48h = 2880 min)
        'invites' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 2880,
            'throttle' => 0,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    /*
    |--------------------------------------------------------------------------
    | Validade do convite de onboarding de clínica
    |--------------------------------------------------------------------------
    |
    | Horas que o link enviado ao owner recém-provisionado continua válido. Curto
    | de propósito: é a credencial que dá a primeira sessão da clínica. Quem
    | perder a janela precisa de um convite novo, emitido pelo provisionamento.
    |
    */

    'onboarding_invite_expire_hours' => (int) env('AUTH_ONBOARDING_INVITE_EXPIRE_HOURS', 24),

    'password_reset_expire_minutes' => (int) env('AUTH_PASSWORD_RESET_EXPIRE_MINUTES', 15),

    'password_reset_throttle_seconds' => (int) env('AUTH_PASSWORD_RESET_THROTTLE_SECONDS', 120),

    /*
    |--------------------------------------------------------------------------
    | Validade do link enviado ao travar a conta
    |--------------------------------------------------------------------------
    |
    | Mais longo que o link de redefinição comum: quem recebe este não pediu nada
    | e pode levar horas até abrir a caixa de entrada — e, enquanto não abrir, a
    | conta não entra. Curto demais transformaria o travamento em porta fechada.
    |
    */

    'login_lock_link_expire_minutes' => (int) env('AUTH_LOGIN_LOCK_LINK_EXPIRE_MINUTES', 60),

    /*
    |--------------------------------------------------------------------------
    | Janela de graça da rotação do refresh token
    |--------------------------------------------------------------------------
    |
    | O grant de refresh do Passport revoga o token apresentado e emite um par
    | novo, então duas renovações concorrentes com o mesmo token não empatam.
    | Dentro desta janela, reapresentar o token devolve o par já emitido em vez
    | de recusar — é o que impede que uma corrida derrube uma sessão viva.
    | Fora dela, a reapresentação é sinal de roubo e invalida a cadeia.
    |
    | O padrão de 10 segundos cobre uma navegação coincidindo com um refetch de
    | query sem manter um token roubado utilizável por tempo relevante.
    |
    */

    'refresh_grace_seconds' => (int) env('AUTH_REFRESH_GRACE_SECONDS', 10),

    /*
    |--------------------------------------------------------------------------
    | Expurgo dos tokens vencidos do OAuth
    |--------------------------------------------------------------------------
    |
    | O Passport grava uma linha a cada login e outra a cada renovação, e nunca
    | as remove. O corte é pelo vencimento, não pela revogação: o token revogado
    | na rotação ainda carrega o vencimento original, e é a linha dele que a
    | herança de família consulta para reconstruir a cadeia. Apagar por revogação
    | tiraria essa linha da frente no exato instante em que ela é lida.
    |
    | O padrão de 168 horas acompanha a validade do refresh token: passada ela,
    | nada mais no sistema tem o que perguntar àquela linha.
    |
    | O expurgo pega carona na renovação em vez de num scheduler, então
    | `min_interval_minutes` é o que impede a faxina de rodar a cada chamada.
    |
    | `failure_backoff_minutes` é a janela curta que substitui o intervalo quando a
    | faxina falha: sem ela, um erro transitório de banco custaria o intervalo inteiro
    | sem faxina nenhuma, porque a validade da trava é o próprio intervalo. É o único
    | dos três sem variável de ambiente — não há cenário em que um deploy precise de
    | backoff diferente sem também mexer no intervalo, que é quem o limita.
    |
    */

    'oauth_purge' => [
        'retention_hours' => (int) env('AUTH_OAUTH_PURGE_RETENTION_HOURS', 168),
        'min_interval_minutes' => (int) env('AUTH_OAUTH_PURGE_MIN_INTERVAL_MINUTES', 60),
        'failure_backoff_minutes' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Proteção do login contra tentativas em série
    |--------------------------------------------------------------------------
    |
    | Duas camadas. A espera resolve o ataque real, que é volume: passando de
    | `max_attempts` erros na janela, as tentativas são recusadas por um intervalo
    | que dobra a cada nova espera, até `max_backoff_seconds`. O usuário legítimo
    | volta sozinho depois de esperar.
    |
    | O travamento responde ao número de erros que já não parece esquecimento:
    | a conta deixa de autenticar e só volta definindo nova senha por e-mail. O
    | limiar é alto porque a camada é abusável — quem conhece um e-mail cadastrado
    | pode travar aquela conta errando a senha de propósito.
    |
    | `lock_enabled` existe porque o travamento depende de e-mail entregue: em
    | ambiente sem worker de fila o aviso não sai, e travar seria irreversível.
    |
    */

    'login_throttle' => [
        'max_attempts' => (int) env('AUTH_LOGIN_MAX_ATTEMPTS', 5),
        'attempt_window_seconds' => (int) env('AUTH_LOGIN_ATTEMPT_WINDOW_SECONDS', 900),
        'initial_backoff_seconds' => (int) env('AUTH_LOGIN_INITIAL_BACKOFF_SECONDS', 60),
        'max_backoff_seconds' => (int) env('AUTH_LOGIN_MAX_BACKOFF_SECONDS', 900),
        'lock_after_attempts' => (int) env('AUTH_LOGIN_LOCK_AFTER_ATTEMPTS', 20),
        'lock_enabled' => (bool) env('AUTH_LOGIN_LOCK_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Teto das rotas autenticadas
    |--------------------------------------------------------------------------
    |
    | O teto existe para barrar abuso e laço de retentativa, não para racionar
    | trabalho: ele é chaveado pelo usuário autenticado, nunca pelo IP, porque
    | atrás de NAT a clínica inteira compartilha o endereço e uma recepcionista
    | derrubaria a outra.
    |
    | Os números são estimativa declarada, não medição — não há produção ainda.
    |
    | Escrita e leitura têm teto só por minuto, porque nelas o que precisa ser
    | barrado é rajada: no pior horário da recepção uma pessoa faz cerca de 40
    | escritas por hora, menos de uma por minuto, então um teto por minuto folgado
    | nunca encosta em trabalho legítimo. Os 60 por minuto cobrem o pico instantâneo
    | — formulário que grava em várias chamadas, correção seguida, duplo clique — e
    | ainda assim cortam o script que martela o endpoint. A leitura é 5× isso porque
    | uma tela de agenda ou de dashboard dispara várias chamadas de uma vez, o
    | usuário navega entre telas, e o frontend ainda retenta o 429 uma vez.
    |
    | O upload de foto clínica tem teto próprio e menor porque cada chamada custa
    | banda e processamento de variante: 20 por minuto absorve o envio em lote das
    | fotos de uma sessão inteira sem deixar esse custo aberto.
    |
    | A exportação financeira é a única com teto de volume, e é de propósito: ela é
    | o que vale a pena varrer, e o dano não está na rajada e sim no total extraído.
    | Os 5 por minuto deixam refazer o relatório depois de corrigir o filtro; os 30
    | por hora, que mordem depois de uns seis minutos no ritmo máximo, é que barram
    | a varredura sistemática da base.
    |
    | Estes valores são revisados com dado real depois do go-live, pelo sinal que o
    | 429 registra no canal de log `throttle`, que a LUX-100 aponta ao APM.
    |
    */

    'route_throttle' => [
        'write_per_minute' => (int) env('AUTH_ROUTE_THROTTLE_WRITE_PER_MINUTE', 60),
        'upload_per_minute' => (int) env('AUTH_ROUTE_THROTTLE_UPLOAD_PER_MINUTE', 20),
        'export_per_minute' => (int) env('AUTH_ROUTE_THROTTLE_EXPORT_PER_MINUTE', 5),
        'export_per_hour' => (int) env('AUTH_ROUTE_THROTTLE_EXPORT_PER_HOUR', 30),
        'read_per_minute' => (int) env('AUTH_ROUTE_THROTTLE_READ_PER_MINUTE', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Teto das rotas que trocam credencial por sessão
    |--------------------------------------------------------------------------
    |
    | `refresh`, `set-password`, `reset-password` e `onboarding/session` são
    | públicas: quem autentica é o token que vem no corpo, não uma sessão. Sem
    | usuário para chavear, a chave principal é o resumo do próprio token — e não
    | o IP, que aqui mente. `refresh` e `onboarding/session` são chamadas pelo
    | servidor do frontend sem repassar o `X-Forwarded-For`, então nelas o IP que
    | chega é o do BFF, igual para toda a plataforma: teto por IP ali não separaria
    | clínica de clínica, derrubaria a sessão de um tenant por tráfego de outro.
    |
    | O resumo do token não tem esse problema. Ele identifica a sessão ou o convite,
    | atravessa NAT e proxy sem mentir, e nunca guarda o segredo — é o mesmo recurso
    | que o `login` já usa para e-mail.
    |
    | O teto por IP continua, como rede de baixo: token aleatório sempre abre balde
    | novo, então só o resumo não cobra o custo de quem manda lixo. Por isso ele é
    | folgado, dimensionado como piso contra carga e não como controle de acesso.
    |
    | Nenhum destes tetos existe para impedir adivinhação: os tokens são aleatórios
    | de 64 caracteres. O que se cobra é o custo de validar e emitir sessão.
    |
    | O teto por hora da troca conta também a tentativa recusada na validação, e a
    | política de senha do projeto é dura (`uncompromised()` em produção recusa senha
    | vazada sem dizer o porquê). Errar duas ou três vezes é o normal, não a exceção,
    | e uma clínica ativando quinze funcionários no mesmo turno soma tudo no mesmo IP —
    | daí o teto por IP ser alto e o aperto de verdade ficar por token. O teto por token
    | também tem folga pelo mesmo motivo: quem esbarrar nele fica com um convite válido
    | que não aceita mais nada, e o reenvio é apertado (3/h por e-mail).
    |
    | A renovação por sessão tem folga porque a janela de graça faz abas concorrentes
    | reapresentarem o mesmo token: dez abas reabrindo depois do access token vencer são
    | dez acertos no mesmo balde, e falha ali o frontend lê como sessão morta.
    |
    | Uma ressalva de operação: o piso por IP só separa cliente de cliente onde o
    | `X-Forwarded-For` chega. Se `TRUSTED_PROXIES` não listar o BFF em produção, tudo
    | colapsa no endereço dele e o piso vira teto global.
    |
    */

    'credential_throttle' => [
        'refresh_per_session_minute' => (int) env('AUTH_CREDENTIAL_THROTTLE_REFRESH_PER_SESSION_MINUTE', 30),
        'refresh_per_ip_minute' => (int) env('AUTH_CREDENTIAL_THROTTLE_REFRESH_PER_IP_MINUTE', 600),
        'exchange_per_token_hour' => (int) env('AUTH_CREDENTIAL_THROTTLE_EXCHANGE_PER_TOKEN_HOUR', 20),
        'exchange_per_ip_minute' => (int) env('AUTH_CREDENTIAL_THROTTLE_EXCHANGE_PER_IP_MINUTE', 30),
        'exchange_per_ip_hour' => (int) env('AUTH_CREDENTIAL_THROTTLE_EXCHANGE_PER_IP_HOUR', 200),
    ],

];
