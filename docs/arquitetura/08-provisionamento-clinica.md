# 8. Provisionamento de clínica e convite de onboarding

## O problema

Até o provisionamento existir, não havia caminho de código que criasse uma clínica. Ela nascia pelo
`TestUsersSeeder` ou por `INSERT` manual — não havia endpoint, comando nem serviço. Um SaaS que não
sabe criar o próprio tenant não tem como receber cliente.

A decisão de produto é onboarding **depois da compra**: o cliente fecha o negócio e recebe um e-mail
com link para completar o cadastro. O provisionamento cria o tenant e emite o convite; a conclusão
pelo link é outro assunto, e ganha documento próprio quando for entregue.

## O gatilho é adaptador, o serviço é o que fica

`ClinicProvisioningService` (`app/Services/Clinic/`) não conhece requisição HTTP nem payload de
gateway. Hoje quem o chama é o comando `clinic:provision`; quando o checkout existir, quem chama é o
webhook de pagamento aprovado. Os dois são adaptadores finos sobre o mesmo serviço — é o que impede
que a integração de pagamento vire reescrita.

O gatilho manual não é paliativo. Mesmo com checkout no ar, sobra caso para ele: cliente vendido por
fora, conta de cortesia, clínica de teste em staging, recuperação de suporte.

## A transação, e o que ela precisa lembrar

Clínica, usuário owner e o vínculo de papel nascem juntos ou não nascem:

```php
DB::transaction(function () {
    $clinic = $this->clinics->create([...]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $owner = $this->users->create([... 'clinic_id' => $clinic->id ...]);
    $owner->assignRole('owner');
});
```

A chamada a `setPermissionsTeamId` é o detalhe que não pode faltar. O Spatie está configurado com
teams e `clinic_id` como chave (documento 4), e quem resolve o team numa requisição é o middleware
`SetPermissionTeamId` — que **não roda em comando artisan**. Sem a chamada explícita, o vínculo em
`model_has_roles` nasce com clínica nula, o provisionamento "passa", e o defeito só aparece semanas
depois, quando a dona da clínica loga e toma 403 em tudo. É falha silenciosa e tardia, o pior par
possível; por isso existe teste que verifica a coluna `clinic_id` do pivot.

O papel `owner` é global (`clinic_id` nulo em `roles`), produzido pelo `RolesAndPermissionsSeeder` —
o provisionamento apenas atribui. Se o papel não existir no ambiente, o `RoleDoesNotExist` do Spatie
é convertido em mensagem própria, dentro da transação, e nada é gravado.

## O convite

O owner nasce **sem senha utilizável**: a coluna é `NOT NULL`, então grava-se um valor aleatório,
mesmo precedente do convite de usuário interno. Ele não consegue logar até concluir o cadastro.

O convite vive em `invitation_tokens`:

- **Só o hash é guardado.** O valor em claro existe entre a geração e o e-mail, e nunca volta ao banco.
- **O contexto fica na própria linha.** Um convite emitido para um fim não é aceito no outro, e a
  garantia está na consulta (`where context = ?`), não na lembrança de quem escreve o endpoint.
- **A validade vem de configuração** (`auth.onboarding_invite_expire_hours`, padrão 24 horas), e o
  prazo exibido no e-mail deriva dela — nunca literal no texto.

O convite de **usuário interno** continua no broker `invites` sobre `password_reset_tokens`. Não foi
migrado de propósito: dois armazenamentos separados já garantem, por construção, que um token não
abre a porta do outro, e unificar arrastaria o `SetPasswordController` e a tela `/set-password` do
frontend junto.

### O literal da rota é contrato

`ClinicOnboardingNotification::urlFor()` é o único lugar que monta `/onboarding?token=`. O serviço
precisa da URL para devolvê-la ao comando, e a notificação precisa dela para o botão do e-mail —
duplicar o literal significaria quebrar e-mail já enviado ao mudar um dos dois.

A URL leva **só o token**, sem o e-mail. O `/set-password` carrega o e-mail porque o broker do
Laravel indexa por ele; aqui a tabela é indexada por hash, então o parâmetro extra só vazaria dado.

## Reemissão

`resendInvitation` descarta o convite pendente e emite outro, para nunca haver dois links válidos.

Ele recusa quando o owner **já usou** o convite. É uma aproximação: usado significa que o link virou
sessão, não que o cadastro terminou. Enquanto o onboarding não tiver estado próprio, esse é o único
sinal disponível, e ele é mais restritivo do que deveria — quem abandona antes de definir a senha
fica sem senha e sem link. O card do onboarding registra que o guard deve passar a olhar a conclusão
assim que ela existir.

## Por que o comando imprime a URL

A notificação é `ShouldQueue` e a fila é `database`. Sem worker, o e-mail fica na tabela `jobs` e
dizer "enviado" seria mentira — por isso o comando diz **enfileirado** e imprime o link. É o único
caminho de recuperação quando o e-mail não chega, e o cenário que ele evita é o mais caro do fluxo:
cliente pago sem acesso, sem ninguém saber.

## CNPJ

`App\Support\Cnpj` normaliza (remove máscara, aplica caixa alta) e valida pelos dígitos
verificadores, espelhando o par `Cpf`/`ValidCpf`.

Desde julho de 2026 as doze primeiras posições podem conter letras; só os dois verificadores
continuam numéricos. No cálculo, cada caractere entra como código ASCII menos 48 — o que dá 0-9 para
dígitos e 17-42 para letras. Por isso a normalização **preserva letras**: descartá-las, como se faz
com CPF, reprovaria todo CNPJ novo.

A unicidade de `clinics.document` é comparada sobre o valor normalizado. Gravar às vezes com máscara
e às vezes sem faria o mesmo CNPJ entrar duas vezes sem o índice único perceber — foi o que motivou
alinhar o seeder e a factory ao formato sem máscara.
