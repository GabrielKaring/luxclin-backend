# Licenças de terceiros

O código deste repositório é proprietário ([LICENSE](LICENSE)). As dependências abaixo não são: cada uma segue a própria licença. Elas são instaladas pelo Composer a partir das versões publicadas e não são versionadas aqui (`vendor/` fica fora do git). O código delas não é alterado. A única intervenção é no `aws/aws-sdk-php` (Apache-2.0): o script `Aws\Script\Composer\Composer::removeUnusedServices`, chamado no `pre-autoload-dump` com `extra.aws/aws-sdk-php: ["S3"]`, apaga os serviços que o projeto não usa e mantém o S3 e o que ele usa. Isso reduz o pacote sem mudar o código que fica; os arquivos `LICENSE` e `NOTICE` do pacote continuam lá, como a Apache-2.0 pede.

## Dependências diretas

As declaradas em `require` (produção) e `require-dev` (desenvolvimento e testes) do [composer.json](composer.json), com a versão instalada pelo `composer.lock`.

| Pacote | Uso | Versão | Licença |
|---|---|---|---|
| `barryvdh/laravel-dompdf` | produção | v3.1.2 | MIT |
| `laravel/framework` | produção | v12.56.0 | MIT |
| `laravel/passport` | produção | v13.7.3 | MIT |
| `laravel/reverb` | produção | v1.10.0 | MIT |
| `laravel/tinker` | produção | v3.0.0 | MIT |
| `league/flysystem-aws-s3-v3` | produção | 3.35.3 | MIT |
| `resend/resend-php` | produção | v1.9.0 | MIT |
| `sentry/sentry-laravel` | produção | 4.27.0 | MIT |
| `spatie/laravel-activitylog` | produção | 4.12.3 | MIT |
| `spatie/laravel-permission` | produção | 6.25.0 | MIT |
| `fakerphp/faker` | desenvolvimento | v1.24.1 | MIT |
| `knuckleswtf/scribe` | desenvolvimento | 5.9.0 | MIT |
| `laravel/pail` | desenvolvimento | v1.2.6 | MIT |
| `laravel/pint` | desenvolvimento | v1.29.0 | MIT |
| `laravel/sail` | desenvolvimento | v1.56.0 | MIT |
| `mockery/mockery` | desenvolvimento | 1.6.12 | BSD-3-Clause |
| `nunomaduro/collision` | desenvolvimento | v8.9.3 | MIT |
| `pestphp/pest` | desenvolvimento | v3.8.6 | MIT |
| `pestphp/pest-plugin-laravel` | desenvolvimento | v3.2.0 | MIT |
| `phpunit/phpcov` | desenvolvimento | 10.0.1 | BSD-3-Clause |
| `phpunit/phpunit` | desenvolvimento | 11.5.50 | BSD-3-Clause |

O repositório nasceu do esqueleto de aplicação do Laravel (`laravel/laravel`), também sob licença MIT.

## Dependências indiretas

Com as indiretas, o Composer instala 179 pacotes. Por licença:

| Licença | Pacotes |
|---|---|
| MIT | 136 |
| BSD-3-Clause | 34 |
| Apache-2.0 | 3 |
| BSD-3-Clause ou GPL-2.0-only ou GPL-3.0-only (à escolha) | 2 |
| LGPL-2.1, LGPL-2.1-or-later, LGPL-3.0-or-later | 3 |
| ISC | 1 |

## Compatibilidade com a licença do projeto

MIT, BSD-3-Clause, ISC e Apache-2.0 são permissivas: permitem o uso num projeto proprietário, desde que o aviso de copyright e a licença de cada pacote sejam mantidos, o que acontece porque cada pacote é instalado com o próprio arquivo de licença. Os casos que pedem registro são estes:

| Pacote | Licença | Vem de | Situação |
|---|---|---|---|
| `dompdf/dompdf` v3.1.6 | LGPL-2.1 | `barryvdh/laravel-dompdf` (geração de PDF, produção) | usado como biblioteca, sem alteração; a LGPL permite esse uso por um projeto sob outra licença, e a biblioteca continua sob a LGPL |
| `dompdf/php-font-lib` 1.0.2 | LGPL-2.1-or-later | `dompdf/dompdf` | idem |
| `dompdf/php-svg-lib` 1.0.2 | LGPL-3.0-or-later | `dompdf/dompdf` | idem |
| `nette/schema` v1.3.5, `nette/utils` v4.1.3 | BSD-3-Clause ou GPL-2.0-only ou GPL-3.0-only | `league/config`, dependência do framework | licença dupla; o projeto usa a opção BSD-3-Clause, permissiva |

Nenhuma dependência impõe a licença dela ao código deste repositório. Alterar o código de uma biblioteca LGPL obrigaria a publicar a alteração sob a LGPL; por isso nenhuma delas é alterada.

## Como regenerar

Dentro do ambiente Sail, com as dependências instaladas:

```bash
# tabela das dependências diretas
sail composer licenses --format=json \
  | jq -r --argjson diretas "$(jq '(.require + ."require-dev") | keys - ["php"]' composer.json)" \
    '.dependencies | to_entries[] | select(.key as $k | $diretas | index($k)) | "| `\(.key)` | \(.value.version) | \(.value.license | join(" ou ")) |"'

# contagem por licença, com as indiretas
sail composer licenses --format=json \
  | jq -r '.dependencies[] | .license | join(" ou ")' | sort | uniq -c | sort -rn

# quem puxa um pacote indireto
sail composer why dompdf/dompdf
```

A coluna "Uso" sai de `require` ou `require-dev` no `composer.json`. As versões e contagens acima são de 05/11/2026; depois de uma mudança no `composer.lock`, os mesmos comandos dão a lista atual.
