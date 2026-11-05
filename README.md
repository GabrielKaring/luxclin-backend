# Luxclin Backend

[![Quality Gate](https://sonarcloud.io/api/project_badges/measure?project=GabrielKaring_luxclin-backend&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=GabrielKaring_luxclin-backend) [![Reliability](https://sonarcloud.io/api/project_badges/measure?project=GabrielKaring_luxclin-backend&metric=reliability_rating)](https://sonarcloud.io/summary/new_code?id=GabrielKaring_luxclin-backend) [![Security](https://sonarcloud.io/api/project_badges/measure?project=GabrielKaring_luxclin-backend&metric=security_rating)](https://sonarcloud.io/summary/new_code?id=GabrielKaring_luxclin-backend) [![Coverage](https://sonarcloud.io/api/project_badges/measure?project=GabrielKaring_luxclin-backend&metric=coverage)](https://sonarcloud.io/summary/new_code?id=GabrielKaring_luxclin-backend)

API REST para gestão de clínicas de estética. Permite que múltiplas clínicas operem de forma isolada na mesma plataforma (multi-tenant), controlando agenda, pacientes, comissões de profissionais e portal de autoatendimento para clientes.

## O que faz

- **Autenticação** — login, refresh de token e logout via OAuth2 (Passport Password Grant). A conta de quem opera a clínica nasce por provisionamento (`clinic:provision`), pelo cadastro público da landing page, que cria a clínica em teste gratuito de 14 dias quando o owner confirma o e-mail, ou por convite do admin, entregue por e-mail com link de definição de senha.
- **Gestão de usuários** — quem tem `users.manage` (o admin, por padrão) cria e gerencia a equipe da clínica (profissionais, recepcionistas). Inativação de usuário bloqueia o login.
- **Agenda** — agendamentos vinculados a profissional, procedimento e cliente, com ciclo de status: `pending → confirmed → completed / cancelled / no_show`.
- **Financeiro** — cálculo e registro de comissões por atendimento concluído.
- **Portal do cliente** — registro próprio e agendamento sem intervenção da equipe.
- **Auditoria** — todas as mudanças relevantes nos models são registradas automaticamente via Spatie ActivityLog.

## Isolamento por clínica

Cada clínica é um tenant independente. Usuários, agendamentos, procedimentos e comissões são sempre filtrados pelo `clinic_id` do usuário autenticado — nenhum dado de uma clínica é acessível por outra.

## Papéis

O acesso é por permissão, e cada clínica redistribui as permissões entre os papéis de equipe; a tabela mostra o padrão. O `owner` tem sempre todas. O papel decide só o acesso: quem atende é quem tem perfil profissional na clínica, qualquer que seja o papel.

| Papel | Acesso principal |
|---|---|
| `owner` | Tudo, fixo; é quem conclui o onboarding da clínica |
| `admin` | Gestão completa da clínica e equipe |
| `professional` | Própria agenda, check-in, prontuário dos pacientes que atendeu e próprias comissões |
| `receptionist` | Agenda, check-in, pacientes e painel da clínica |
| `client` | Portal próprio (agendamento e histórico) |

## Setup

Consulte o [SETUP.md](SETUP.md) para instruções completas de instalação com Docker/Sail. A produção (VPS, publicação pelo GitHub Actions, backup e restore) está em [docs/deploy.md](docs/deploy.md), seção 14.

## Stack

- PHP 8.4 + Laravel 12
- PostgreSQL 17
- Laravel Passport (OAuth2)
- Spatie Permission (RBAC com teams)
- Pest 3 (testes)

## Autoria e metodologia

- [AUTORIA.md](AUTORIA.md): autor, contexto acadêmico, originalidade e o uso de assistente de IA.
- [LICENSE](LICENSE): licença proprietária, todos os direitos reservados; acesso só para leitura e avaliação.
- [LICENCAS-TERCEIROS.md](LICENCAS-TERCEIROS.md): as dependências, com versão e licença.
- [docs/metodologia.md](docs/metodologia.md): o processo de desenvolvimento, do card à produção, com evidências no histórico.
