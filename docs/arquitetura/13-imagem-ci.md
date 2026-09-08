# Imagem de CI da API

A imagem `ghcr.io/gabrielkaring/luxclin-api-ci` empacota a API inteira (PHP, extensões, migrations e
seeders) num container que sobe sozinho contra um PostgreSQL vazio. Ela existe para que **outro
repositório** possa testar contra a API de verdade sem clonar este projeto.

O consumidor é o harness de contrato do `luxclin-frontend`
(`.github/workflows/ci.yml`, job de contrato): ele sobe esta imagem, sobe o stub do próprio
frontend e compara as duas respostas. A alternativa seria manter só o stub, e stub é justamente
o que não pega divergência de contrato: ele responde o que o frontend espera, inclusive quando o
backend mudou.

## Onde vive

| Arquivo | Papel |
|---|---|
| `docker/ci/Dockerfile` | Build em dois estágios |
| `docker/ci/entrypoint.sh` | Prepara o ambiente e recusa configuração inviável antes de servir |
| `docker/ci/smoke.sh` | Prova que a imagem funciona antes de ela ser publicada |
| `.github/workflows/ci-image.yml` | Verifica em pull request, publica em push na `develop` |

## O build

O primeiro estágio (`composer:2`) instala as dependências com `--no-dev` **a partir do
`composer.lock`**, e só depois copia o resto do código para gerar o autoload otimizado. Copiar
`composer.json` e `composer.lock` antes do código é o que faz o cache do Docker sobreviver a
qualquer commit que não mexa em dependência.

A consequência prática é que **a imagem herda o `composer.lock` automaticamente**: pacote novo
declarado no lock entra na imagem sem nenhuma mudança no Dockerfile. Foi assim que o
`league/flysystem-aws-s3-v3` (exigido pelo disco `clinical`, que é driver `s3`) passou a existir na
imagem.

O segundo estágio (`php:8.4-cli`) instala as extensões (`pdo_pgsql`, `pgsql`, `sodium`, `zip`,
`intl`, `gd`, `redis`) e o `postgresql-client`. O cliente do Postgres não é opcional: o `migrate`
carrega `database/schema/pgsql-schema.sql` chamando `psql` por fora do PHP, e sem o binário a
subida falha já nesse carregamento, antes de chegar às migrations pendentes.

## O entrypoint

O `entrypoint.sh` roda antes do `php artisan serve` e faz, nesta ordem:

1. **Preenche defaults** para banco, `APP_ENV`, `APP_DEBUG`, `SEED_DATABASE`, `QUEUE_CONNECTION` e
   `CLINICAL_DISK`.
2. **Recusa ambiente não descartável.** `APP_ENV` fora de `local | testing | ci` aborta. Esta
   imagem migra e semeia contas de teste sem confirmação, contra o banco que lhe apontarem: a
   recusa é o que impede um `docker run` distraído de reescrever um banco real.
3. **Recusa disco clínico inviável** (ver a seção seguinte).
4. **Gera `APP_KEY` e as credenciais do Passport** quando não vierem prontas. O client do password
   grant vive só dentro deste container, então gerá-lo na subida evita exigir segredo do consumidor.
5. **Espera o banco** por até 60 tentativas, roda `migrate`, `passport:keys` e, se
   `SEED_DATABASE=true`, `db:seed`.

As validações vêm todas antes do trabalho caro. Falhar na subida custa segundos; falhar depois do
`migrate` custa o tempo do job inteiro e produz um erro que o consumidor não sabe diagnosticar.

### Por que o disco clínico é validado aqui

`config/clinical.php` usa `CLINICAL_DISK` com default `clinical`, e o disco `clinical`
(`config/filesystems.php`) é driver `s3` apontando para o Cloudflare R2. Esta imagem não tem
credencial de R2, e não deve ter: ela roda em pull request, com cache e logs do GitHub Actions, e a
chave daria acesso a um bucket com foto clínica, que é dado sensível de saúde.

Por isso o entrypoint assume `CLINICAL_DISK=local` e impõe duas regras:

- **Só `local` ou `clinical` são aceitos.** O disco `s3` genérico não declara `visibility`
  nenhuma, então a privacidade não fica presa ao disco e passa a depender de cada escrita. Ele
  ainda tem bucket, credencial e endpoint sem default e escapa da exigência abaixo, que cobre as
  `R2_*`. Disco público fica de fora pelo que declara, e qualquer outro valor porque a imagem não
  tem como saber o que ele é. A allow-list é curta de propósito.

  Vale registrar o que **não** é motivo, porque parece ser: o `Visibility::PUBLIC` que o
  `FilesystemManager::createS3Driver` passa ao `PortableVisibilityConverter` é o
  `$defaultForDirectories`, e vale para marcador de diretório. A ACL do arquivo sai de
  `AwsS3V3Adapter::determineAcl`, cujo default é `private`. Um arquivo escrito sem visibilidade
  explícita, como faz o `PhotoStorageService`, sai privado mesmo no disco `s3`.
- **`CLINICAL_DISK=clinical` exige `R2_ENDPOINT`, `R2_BUCKET`, `R2_ACCESS_KEY_ID` e
  `R2_SECRET_ACCESS_KEY`** (as duas chaves aceitam o fallback `AWS_*`, como o config faz). O
  `R2_BUCKET` é exigido mesmo tendo default no config, porque esse nome está **reservado ao bucket
  de produção**: sem a exigência, uma imagem descartável apontada para o R2 real gravaria fotos de
  teste junto com os dados reais.

Sem essas guardas o container sobe verde e só quebra no primeiro upload de foto, com um 500 que
não diz nada a quem consome a imagem de outro repositório.

## Variáveis aceitas

| Variável | Default | Observação |
|---|---|---|
| `APP_ENV` | `local` | Só `local`, `testing` ou `ci`; qualquer outro valor aborta |
| `APP_DEBUG` | `true` | |
| `DB_CONNECTION` | `pgsql` | |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | `postgres`, `5432`, `luxclin`, `sail`, `secret` | Apontam para o service do workflow |
| `QUEUE_CONNECTION` | `sync` | Não há Redis nesta imagem, e o default do projeto é `redis`: sem isto toda rota que notifica responde 500 |
| `CLINICAL_DISK` | `local` | Só `local` ou `clinical` |
| `R2_ENDPOINT`, `R2_BUCKET`, `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY` | vazias | Obrigatórias quando `CLINICAL_DISK=clinical` |
| `SEED_DATABASE` | `true` | `false` sobe sem as contas de teste |
| `APP_KEY`, `PASSPORT_PROXY_CLIENT_ID`, `PASSPORT_PROXY_CLIENT_SECRET` | geradas na subida | Só passe se precisar de valor estável entre execuções |

## Healthcheck

A imagem traz `HEALTHCHECK` próprio batendo em `GET /api/health`, com `start-period` de 90
segundos. O período longo é intencional: o consumidor sobe a imagem como service e bate na porta
enquanto `migrate` e `db:seed` ainda rodam. Sem o healthcheck embutido, cada consumidor teria que
repetir o próprio `--health-cmd`, e cada um erraria o tempo de um jeito diferente.

## O smoke test

`docker/ci/smoke.sh` sobe a imagem e verifica, em ordem: que o container fica `healthy`, que
`GET /api/health` responde, que o login devolve `access_token` e que a fila processou de verdade.

A última verificação é a menos óbvia. Health e login não tocam a fila, então uma imagem sem driver
de fila alcançável passaria verde e só quebraria no consumidor. O smoke chama
`POST /api/v1/auth/forgot-password`, que responde 200 mesmo sem notificar (é assim que a rota evita
enumeração de contas), e então procura o rastro da notificação em `storage/logs/laravel.log`. O
que prova a fila é o rastro, não o status.

## Publicação

O workflow `ci-image.yml` tem dois jobs:

- **`verify`**, em pull request: builda e roda o smoke, sem publicar.
- **`publish`**, em push na `develop` (ou `workflow_dispatch`): builda, roda o smoke e **só então**
  empurra para o `ghcr.io`.

O smoke antes do push não é zelo excessivo: quem consome a imagem é outro repositório, e a tag
móvel `develop` não tem rollback. Publicar uma imagem quebrada significa quebrar o CI de lá com um
erro que ninguém de lá consegue diagnosticar.

As tags saem do ref (`type=ref,event=branch` e `type=sha,format=long,prefix=sha-`), nunca de um
literal. Um `workflow_dispatch` numa branch qualquer publica o nome dela, jamais `develop`. A tag
`sha-<commit>` é o que permite reproduzir uma divergência de contrato antiga: o consumidor troca
`develop` por ela e volta ao estado exato.

A concorrência do workflow serializa em vez de cancelar. Cancelar deixaria commits da `develop` sem
a tag `sha-`, e é ela que sustenta a reprodução acima.

## O que esta imagem não é

Não é imagem de produção. Ela sobe com `php artisan serve`, `APP_DEBUG=true`, sem cache de config
ou rota, e semeia contas de teste com senha conhecida. A imagem de produção é parte da
[LUX-99](https://gabhenkar.atlassian.net/browse/LUX-99), ainda pendente. Ver
[`../deploy.md`](../deploy.md).
