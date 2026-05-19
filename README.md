# Luxclin Backend

API REST para gestão de clínicas de estética. Permite que múltiplas clínicas operem de forma isolada na mesma plataforma (multi-tenant), controlando agenda, pacientes, comissões de profissionais e portal de autoatendimento para clientes.

## O que faz

- **Autenticação** — login, registro, refresh de token e logout via OAuth2 (Passport Password Grant). Convite de novos colaboradores por e-mail com link de definição de senha.
- **Gestão de usuários** — admins criam e gerenciam a equipe da clínica (profissionais, recepcionistas). Inativação de usuário bloqueia o login.
- **Agenda** — agendamentos vinculados a profissional, procedimento e cliente, com ciclo de status: `pending → confirmed → completed / cancelled / no_show`.
- **Financeiro** — cálculo e registro de comissões por atendimento concluído.
- **Portal do cliente** — registro próprio e agendamento sem intervenção da equipe.
- **Auditoria** — todas as mudanças relevantes nos models são registradas automaticamente via Spatie ActivityLog.

## Isolamento por clínica

Cada clínica é um tenant independente. Usuários, agendamentos, procedimentos e comissões são sempre filtrados pelo `clinic_id` do usuário autenticado — nenhum dado de uma clínica é acessível por outra.

## Papéis

| Papel | Acesso principal |
|---|---|
| `admin` | Gestão completa da clínica e equipe |
| `professional` | Própria agenda e comissões |
| `receptionist` | Agenda, pacientes e caixa |
| `client` | Portal próprio (agendamento e histórico) |

## Setup

Consulte o [SETUP.md](SETUP.md) para instruções completas de instalação com Docker/Sail.

## Stack

- PHP 8.3 + Laravel 12
- PostgreSQL 17
- Laravel Passport (OAuth2)
- Spatie Permission (RBAC com teams)
- Pest 3 (testes)
