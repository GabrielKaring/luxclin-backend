# Arquitetura do Luxclin Backend

Documentação dos padrões arquiteturais do projeto: **por que** cada decisão foi tomada e **como**
ela funciona por dentro, sempre apontando para os arquivos reais do código.

## Documentos

| # | Documento | Tema central |
|---|-----------|--------------|
| 0 | [Arquitetura e fluxos em diagramas](00-diagramas.md) | Camada visual: estrutura, fluxos de negócio e processo de desenvolvimento |
| 1 | [Camadas: Controller → Service → Repository](01-camadas.md) | Onde cada tipo de código vive e por quê |
| 2 | [Multi-tenancy com HasTenantScope](02-multi-tenancy.md) | Isolamento por `clinic_id` e riscos de vazamento |
| 3 | [Autenticação: Passport proxy](03-autenticacao-passport.md) | OAuth2 Password Grant sem requisição HTTP interna |
| 4 | [Autorização: Spatie Permission com teams](04-autorizacao-spatie-teams.md) | Papéis por clínica, catálogo de permissões, matriz editável, trilha e o middleware `SetPermissionTeamId` |
| 5 | [Estratégia de testes (Pest)](05-testes-pest.md) | Como o projeto testa e as armadilhas comuns |
| 6 | [Concorrência e lock pessimista](06-concorrencia-lock.md) | Transações, race conditions e a base da LUX-108 |
| 7 | [Privacidade e LGPD: anonimização do titular](07-lgpd-privacidade.md) | Por que anonimizar em vez de apagar o prontuário |
| 8 | [Provisionamento de clínica e convite](08-provisionamento-clinica.md) | Como um tenant nasce e como o dono recebe acesso |
| 9 | [Fila e worker na VPS](09-fila-e-worker.md) | Como o consumidor da fila roda e quem garante que continua rodando, e por que o scheduler roda pelo cron do host |
| 10 | [C4 nível 1 — Contexto](10-c4-contexto.md) | Quem usa o sistema e com que sistemas externos ele conversa |
| 11 | [C4 nível 2 — Container](11-c4-container.md) | As unidades executáveis, suas tecnologias e como se falam |
| 12 | [E-mail transacional e entregabilidade](12-email-transacional.md) | Como o e-mail se parece e o que impede o sistema de insistir com caixa devolvida |
| 14 | [Documentação da API: a spec versionada](14-documentacao-da-api.md) | Por que o repositório versiona o `openapi.yaml` e não a página, e o que mantém a spec igual em toda máquina |
| 15 | [Observabilidade: APM, log estruturado e o que fica para o painel](15-observabilidade.md) | Por que Sentry, onde o log JSON vai parar com retenção e o que impede dado pessoal de sair da aplicação |
| 16 | [Feature store de ML: materialização, rotas internas e dicionário](16-feature-store-ml.md) | Como a API calcula e serve as features e os agregados que o serviço de ML consome, e o que o snapshot de uma data realmente descreve. Também mostra como a API consulta a recomendação de volta |
| 17 | [CI do backend: lint, fatias de teste e pisos de cobertura](17-ci-testes.md) | Por que o CI roda cada teste uma vez, em fatias paralelas, com os três pisos medidos no clover juntado e a spec dentro do lint, os tempos de cada desenho e o que pesa em cada teste |
| 18 | [Teste gratuito: ciclo de vida da clínica em teste](18-teste-gratuito-ciclo-de-vida.md) | Estados de acesso, o bloqueio de escrita `TRIAL_EXPIRED`, a rotina que lembra, vence, avisa e elimina, e o que a eliminação apaga e deixa para trás |
| 19 | [Assinatura e cobrança: planos, régua de acesso e o gateway](19-assinatura-e-cobranca.md) | Planos e módulos pagos, a régua `past_due` → `suspended` → `blocked`, checkout e webhook da AbacatePay, renovação, troca de plano, cancelamento, e-mails da cobrança e os riscos aceitos |
| 20 | [Tempo real: Reverb e o WebSocket](20-tempo-real-websocket.md) | O servidor de WebSocket, por onde o navegador entra no host da API, quem assina qual canal e o que limita essa exposição |
| 21 | [Lembrete e confirmação de presença por e-mail](21-lembrete-e-confirmacao-por-email.md) | A rotina da véspera, quem recebe, a marca `reminder` na agenda e os motivos, o orçamento sobre o contador de e-mails enviados, o link de confirmação pública com os seus códigos e o rodapé da clínica |
| 22 | [Importação de pacientes por CSV](22-importacao-de-pacientes.md) | O pedido e os estados, a análise e a importação em lotes na fila, a idempotência, o modelo, a expiração do pedido vencido ou parado, o expurgo e o dado de paciente guardado por até 24 horas |

Os requisitos funcionais, as user stories, os requisitos não funcionais e a matriz de rastreabilidade
estão em [`docs/requisitos/`](../requisitos/README.md).

Os documentos citam caminhos reais (ex.: `app/Models/Concerns/HasTenantScope.php`) — em caso de
divergência entre a documentação e o código, o código na `develop` é a fonte da verdade e a
documentação deve ser atualizada.

## Convenções que valem para tudo

- Código, nomes e mensagens internas em inglês; documentação e respostas JSON em pt-BR.
- `declare(strict_types=1)` e type hints em todo arquivo PHP.
- Respostas de sucesso: `{"data": ...}`. Erros padronizados (handlers em `bootstrap/app.php`):
  `{"error": true, "code": "...", "message": "...", "details": {...}}` com os códigos
  `VALIDATION_ERROR` (422), `RESOURCE_CONFLICT` (409), `NOT_FOUND` (404), `UNAUTHENTICATED` (401),
  `INVALID_SIGNATURE` (401), `FORBIDDEN` (403), `ONBOARDING_INCOMPLETE` (403), `TRIAL_EXPIRED` (403),
  `SUBSCRIPTION_INACTIVE` (403), `CLINIC_ACCESS_BLOCKED` (403), `PLAN_UPGRADE_REQUIRED` (403),
  `TOO_MANY_REQUESTS` (429), `MAIL_CONFIGURATION_ERROR` (500) e `SERVICE_UNAVAILABLE` (503). Os 403 que
  valem para quase toda rota estão juntos no [documento 14](14-documentacao-da-api.md), "Os 403
  transversais".
- Ambiente via Laravel Sail (Docker): `sail up -d` antes de qualquer comando.
