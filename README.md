# Luxclin Backend

API REST para gestão de clínicas de estética. Permite que múltiplas clínicas operem de forma isolada na mesma plataforma (multi-tenant), controlando agenda, clientes, comissões de profissionais e portal de autoatendimento.

## O que faz

- **Autenticação** — login, registro, refresh de token e logout via OAuth2 (Passport Password Grant). Convite de novos colaboradores por e-mail com link de definição de senha.
- **Gestão de usuários** — admins criam e gerenciam a equipe da clínica (profissionais, recepcionistas). Inativação de usuário bloqueia o login.
- **Agenda** — agendamentos vinculados a profissional, procedimento e cliente, com ciclo de status: `pending → confirmed → completed / cancelled / no_show`.
- **Financeiro** — cálculo e registro de comissões por atendimento concluído.
- **Portal do cliente** — registro próprio e agendamento sem intervenção da equipe.
- **Auditoria** — todas as mudanças relevantes nos models são registradas automaticamente via Spatie ActivityLog.

## Status do projeto

O projeto está em desenvolvimento ativo, organizado em sprints. Esta seção reflete o estado real da API para evitar ambiguidade entre o que já está implementado e o que está planejado.

**Implementado**
- Autenticação OAuth2 e fluxo de convite por e-mail
- Gestão de usuários e controle de acesso por papéis (RBAC)
- Cadastro de clientes, procedimentos e recursos físicos (salas e equipamentos)
- Agenda com vínculo a profissional, procedimento e cliente
- Registro de comissões por atendimento concluído
- Auditoria de alterações via ActivityLog

**Em desenvolvimento / planejado**
- **Validação simultânea de recursos no agendamento** (profissional + sala + equipamento), com trava de concorrência para impedir reservas conflitantes — diferencial central do produto
- **Prontuário digital** com linha do tempo de atendimentos, fotos de evolução (antes/depois) e anotações por sessão
- Fechamento financeiro mensal e painel administrativo de repasses
- Análise preditiva cruzando serviços com o perfil etário do cliente

## Isolamento por clínica

Cada clínica é um tenant independente. Usuários, agendamentos, procedimentos e comissões são sempre filtrados pelo `clinic_id` do usuário autenticado — nenhum dado de uma clínica é acessível por outra.

## Papéis

| Papel | Acesso principal |
|---|---|
| `admin` | Gestão completa da clínica e equipe |
| `professional` | Própria agenda e comissões |
| `receptionist` | Agenda, clientes e caixa |
| `client` | Portal próprio (agendamento e histórico) |

## Setup

Consulte o [SETUP.md](SETUP.md) para instruções completas de instalação com Docker/Sail.

## Stack

- PHP 8.3 + Laravel 12
- PostgreSQL 17
- Laravel Passport (OAuth2)
- Spatie Permission (RBAC com teams)
- Spatie ActivityLog (auditoria)
- Pest 3 (testes)

> Confirme se as versões acima correspondem exatamente às instaladas no `composer.json` antes de publicar.
