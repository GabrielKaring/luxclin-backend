<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta content="IE=edge,chrome=1" http-equiv="X-UA-Compatible">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
    <title>Luxclin API Documentation</title>

    <link href="https://fonts.googleapis.com/css?family=Open+Sans&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="{{ asset("/vendor/scribe/css/theme-default.style.css") }}" media="screen">
    <link rel="stylesheet" href="{{ asset("/vendor/scribe/css/theme-default.print.css") }}" media="print">

    <script src="https://cdn.jsdelivr.net/npm/lodash@4.17.10/lodash.min.js"></script>

    <link rel="stylesheet"
          href="https://unpkg.com/@highlightjs/cdn-assets@11.6.0/styles/obsidian.min.css">
    <script src="https://unpkg.com/@highlightjs/cdn-assets@11.6.0/highlight.min.js"></script>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/jets/0.14.1/jets.min.js"></script>

    <style id="language-style">
        /* starts out as display none and is replaced with js later  */
                    body .content .bash-example code { display: none; }
                    body .content .javascript-example code { display: none; }
            </style>

    <script>
        var tryItOutBaseUrl = "http://localhost";
        var useCsrf = Boolean();
        var csrfUrl = "/sanctum/csrf-cookie";
    </script>
    <script src="{{ asset("/vendor/scribe/js/tryitout-5.9.0.js") }}"></script>

    <script src="{{ asset("/vendor/scribe/js/theme-default-5.9.0.js") }}"></script>

</head>

<body data-languages="[&quot;bash&quot;,&quot;javascript&quot;]">

<a href="#" id="nav-button">
    <span>
        MENU
        <img src="{{ asset("/vendor/scribe/images/navbar.png") }}" alt="navbar-image"/>
    </span>
</a>
<div class="tocify-wrapper">
    
            <div class="lang-selector">
                                            <button type="button" class="lang-button" data-language-name="bash">bash</button>
                                            <button type="button" class="lang-button" data-language-name="javascript">javascript</button>
                    </div>
    
    <div class="search">
        <input type="text" class="search" id="input-search" placeholder="Search">
    </div>

    <div id="toc">
                    <ul id="tocify-header-introduction" class="tocify-header">
                <li class="tocify-item level-1" data-unique="introduction">
                    <a href="#introduction">Introduction</a>
                </li>
                            </ul>
                    <ul id="tocify-header-authenticating-requests" class="tocify-header">
                <li class="tocify-item level-1" data-unique="authenticating-requests">
                    <a href="#authenticating-requests">Authenticating requests</a>
                </li>
                            </ul>
                    <ul id="tocify-header-agendamentos" class="tocify-header">
                <li class="tocify-item level-1" data-unique="agendamentos">
                    <a href="#agendamentos">Agendamentos</a>
                </li>
                                    <ul id="tocify-subheader-agendamentos" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="agendamentos-GETapi-v1-appointments-availability">
                                <a href="#agendamentos-GETapi-v1-appointments-availability">Disponibilidade</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="agendamentos-GETapi-v1-procedures--procedure--professionals">
                                <a href="#agendamentos-GETapi-v1-procedures--procedure--professionals">Profissionais por procedimento</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="agendamentos-GETapi-v1-procedures--procedure--rooms">
                                <a href="#agendamentos-GETapi-v1-procedures--procedure--rooms">Salas compatíveis por procedimento</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="agendamentos-GETapi-v1-appointments">
                                <a href="#agendamentos-GETapi-v1-appointments">Listar agenda</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="agendamentos-POSTapi-v1-appointments">
                                <a href="#agendamentos-POSTapi-v1-appointments">Criar agendamento</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="agendamentos-PUTapi-v1-appointments--id-">
                                <a href="#agendamentos-PUTapi-v1-appointments--id-">Editar agendamento</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="agendamentos-PATCHapi-v1-appointments--id--confirm">
                                <a href="#agendamentos-PATCHapi-v1-appointments--id--confirm">Confirmar agendamento</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="agendamentos-PATCHapi-v1-appointments--id--cancel">
                                <a href="#agendamentos-PATCHapi-v1-appointments--id--cancel">Cancelar agendamento</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="agendamentos-PATCHapi-v1-appointments--id--no-show">
                                <a href="#agendamentos-PATCHapi-v1-appointments--id--no-show">Marcar falta</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="agendamentos-PATCHapi-v1-appointments--id--check-in">
                                <a href="#agendamentos-PATCHapi-v1-appointments--id--check-in">Iniciar atendimento</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-autenticacao" class="tocify-header">
                <li class="tocify-item level-1" data-unique="autenticacao">
                    <a href="#autenticacao">Autenticação</a>
                </li>
                                    <ul id="tocify-subheader-autenticacao" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="autenticacao-POSTapi-v1-auth-login">
                                <a href="#autenticacao-POSTapi-v1-auth-login">Login</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="autenticacao-POSTapi-v1-auth-refresh">
                                <a href="#autenticacao-POSTapi-v1-auth-refresh">Refresh Token</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="autenticacao-POSTapi-v1-auth-set-password">
                                <a href="#autenticacao-POSTapi-v1-auth-set-password">Definir senha</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="autenticacao-POSTapi-v1-auth-forgot-password">
                                <a href="#autenticacao-POSTapi-v1-auth-forgot-password">Solicitar redefinição de senha</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="autenticacao-POSTapi-v1-auth-reset-password">
                                <a href="#autenticacao-POSTapi-v1-auth-reset-password">Concluir redefinição de senha</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="autenticacao-POSTapi-v1-auth-logout">
                                <a href="#autenticacao-POSTapi-v1-auth-logout">Logout</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="autenticacao-POSTapi-v1-auth-change-password">
                                <a href="#autenticacao-POSTapi-v1-auth-change-password">Trocar a senha</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="autenticacao-GETapi-v1-me">
                                <a href="#autenticacao-GETapi-v1-me">Perfil Autenticado</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-clientes" class="tocify-header">
                <li class="tocify-item level-1" data-unique="clientes">
                    <a href="#clientes">Clientes</a>
                </li>
                                    <ul id="tocify-subheader-clientes" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="clientes-GETapi-v1-clients">
                                <a href="#clientes-GETapi-v1-clients">Listar clientes</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="clientes-POSTapi-v1-clients">
                                <a href="#clientes-POSTapi-v1-clients">Criar cliente</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="clientes-GETapi-v1-clients--client_id-">
                                <a href="#clientes-GETapi-v1-clients--client_id-">Detalhar cliente</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="clientes-GETapi-v1-clients--client_id--appointments">
                                <a href="#clientes-GETapi-v1-clients--client_id--appointments">Histórico de agendamentos</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="clientes-PUTapi-v1-clients--client_id-">
                                <a href="#clientes-PUTapi-v1-clients--client_id-">Atualizar cliente</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="clientes-DELETEapi-v1-clients--client_id-">
                                <a href="#clientes-DELETEapi-v1-clients--client_id-">Inativar cliente</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-configuracoes-da-clinica" class="tocify-header">
                <li class="tocify-item level-1" data-unique="configuracoes-da-clinica">
                    <a href="#configuracoes-da-clinica">Configurações da Clínica</a>
                </li>
                                    <ul id="tocify-subheader-configuracoes-da-clinica" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="configuracoes-da-clinica-GETapi-v1-clinic-settings">
                                <a href="#configuracoes-da-clinica-GETapi-v1-clinic-settings">Consultar configuração</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="configuracoes-da-clinica-PUTapi-v1-clinic-settings">
                                <a href="#configuracoes-da-clinica-PUTapi-v1-clinic-settings">Atualizar configuração</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-equipamentos" class="tocify-header">
                <li class="tocify-item level-1" data-unique="equipamentos">
                    <a href="#equipamentos">Equipamentos</a>
                </li>
                                    <ul id="tocify-subheader-equipamentos" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="equipamentos-GETapi-v1-equipment">
                                <a href="#equipamentos-GETapi-v1-equipment">Listar equipamentos</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="equipamentos-POSTapi-v1-equipment">
                                <a href="#equipamentos-POSTapi-v1-equipment">Criar equipamento</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="equipamentos-PUTapi-v1-equipment--equipment_id-">
                                <a href="#equipamentos-PUTapi-v1-equipment--equipment_id-">Atualizar equipamento</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="equipamentos-DELETEapi-v1-equipment--equipment_id-">
                                <a href="#equipamentos-DELETEapi-v1-equipment--equipment_id-">Inativar equipamento</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-financeiro" class="tocify-header">
                <li class="tocify-item level-1" data-unique="financeiro">
                    <a href="#financeiro">Financeiro</a>
                </li>
                                    <ul id="tocify-subheader-financeiro" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="financeiro-GETapi-v1-commissions">
                                <a href="#financeiro-GETapi-v1-commissions">Listar comissões</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="financeiro-GETapi-v1-financial-summary">
                                <a href="#financeiro-GETapi-v1-financial-summary">Resumo financeiro</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="financeiro-GETapi-v1-financial-revenue-daily">
                                <a href="#financeiro-GETapi-v1-financial-revenue-daily">Faturamento diário</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="financeiro-GETapi-v1-financial-revenue-by-procedure">
                                <a href="#financeiro-GETapi-v1-financial-revenue-by-procedure">Faturamento por procedimento</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="financeiro-GETapi-v1-financial-export">
                                <a href="#financeiro-GETapi-v1-financial-export">Exportar relatório financeiro</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="financeiro-POSTapi-v1-commissions-close">
                                <a href="#financeiro-POSTapi-v1-commissions-close">Fechar período</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-onboarding" class="tocify-header">
                <li class="tocify-item level-1" data-unique="onboarding">
                    <a href="#onboarding">Onboarding</a>
                </li>
                                    <ul id="tocify-subheader-onboarding" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="onboarding-POSTapi-v1-onboarding-session">
                                <a href="#onboarding-POSTapi-v1-onboarding-session">Abrir convite</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="onboarding-POSTapi-v1-onboarding-resend">
                                <a href="#onboarding-POSTapi-v1-onboarding-resend">Reenviar convite</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="onboarding-POSTapi-v1-onboarding-password">
                                <a href="#onboarding-POSTapi-v1-onboarding-password">Definir senha</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="onboarding-POSTapi-v1-onboarding-profile">
                                <a href="#onboarding-POSTapi-v1-onboarding-profile">Dados do owner</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="onboarding-POSTapi-v1-onboarding-clinic">
                                <a href="#onboarding-POSTapi-v1-onboarding-clinic">Dados da clínica</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="onboarding-POSTapi-v1-onboarding-preferences">
                                <a href="#onboarding-POSTapi-v1-onboarding-preferences">Preferências</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-painel" class="tocify-header">
                <li class="tocify-item level-1" data-unique="painel">
                    <a href="#painel">Painel</a>
                </li>
                                    <ul id="tocify-subheader-painel" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="painel-GETapi-v1-dashboard">
                                <a href="#painel-GETapi-v1-dashboard">Painel administrativo</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="painel-GETapi-v1-dashboard-professional">
                                <a href="#painel-GETapi-v1-dashboard-professional">Painel do profissional</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-portal-do-cliente" class="tocify-header">
                <li class="tocify-item level-1" data-unique="portal-do-cliente">
                    <a href="#portal-do-cliente">Portal do Cliente</a>
                </li>
                                    <ul id="tocify-subheader-portal-do-cliente" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="portal-do-cliente-POSTapi-v1-portal-register">
                                <a href="#portal-do-cliente-POSTapi-v1-portal-register">Registro do cliente</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="portal-do-cliente-GETapi-v1-portal-profile">
                                <a href="#portal-do-cliente-GETapi-v1-portal-profile">Ler meu cadastro</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="portal-do-cliente-PATCHapi-v1-portal-profile">
                                <a href="#portal-do-cliente-PATCHapi-v1-portal-profile">Atualizar meu cadastro</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="portal-do-cliente-GETapi-v1-portal-procedures">
                                <a href="#portal-do-cliente-GETapi-v1-portal-procedures">Procedimentos agendáveis</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="portal-do-cliente-GETapi-v1-portal-availability">
                                <a href="#portal-do-cliente-GETapi-v1-portal-availability">Horários disponíveis</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="portal-do-cliente-GETapi-v1-portal-appointments">
                                <a href="#portal-do-cliente-GETapi-v1-portal-appointments">Meus agendamentos</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="portal-do-cliente-POSTapi-v1-portal-appointments">
                                <a href="#portal-do-cliente-POSTapi-v1-portal-appointments">Agendar procedimento</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="portal-do-cliente-PATCHapi-v1-portal-appointments--id--cancel">
                                <a href="#portal-do-cliente-PATCHapi-v1-portal-appointments--id--cancel">Cancelar agendamento</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-privacidade-lgpd" class="tocify-header">
                <li class="tocify-item level-1" data-unique="privacidade-lgpd">
                    <a href="#privacidade-lgpd">Privacidade (LGPD)</a>
                </li>
                                    <ul id="tocify-subheader-privacidade-lgpd" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="privacidade-lgpd-GETapi-v1-privacy-requests">
                                <a href="#privacidade-lgpd-GETapi-v1-privacy-requests">Listar as próprias solicitações</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="privacidade-lgpd-POSTapi-v1-privacy-requests">
                                <a href="#privacidade-lgpd-POSTapi-v1-privacy-requests">Registrar solicitação</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="privacidade-lgpd-GETapi-v1-privacy-requests-clients--client_id-">
                                <a href="#privacidade-lgpd-GETapi-v1-privacy-requests-clients--client_id-">Listar solicitações de um titular</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="privacidade-lgpd-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export">
                                <a href="#privacidade-lgpd-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export">Executar exportação</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="privacidade-lgpd-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize">
                                <a href="#privacidade-lgpd-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize">Executar anonimização</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-procedimentos" class="tocify-header">
                <li class="tocify-item level-1" data-unique="procedimentos">
                    <a href="#procedimentos">Procedimentos</a>
                </li>
                                    <ul id="tocify-subheader-procedimentos" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="procedimentos-GETapi-v1-procedures">
                                <a href="#procedimentos-GETapi-v1-procedures">Listar procedimentos</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="procedimentos-POSTapi-v1-procedures">
                                <a href="#procedimentos-POSTapi-v1-procedures">Criar procedimento</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="procedimentos-PUTapi-v1-procedures--procedure_id-">
                                <a href="#procedimentos-PUTapi-v1-procedures--procedure_id-">Atualizar procedimento</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="procedimentos-DELETEapi-v1-procedures--procedure_id-">
                                <a href="#procedimentos-DELETEapi-v1-procedures--procedure_id-">Inativar procedimento</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-profissionais" class="tocify-header">
                <li class="tocify-item level-1" data-unique="profissionais">
                    <a href="#profissionais">Profissionais</a>
                </li>
                                    <ul id="tocify-subheader-profissionais" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="profissionais-GETapi-v1-professionals">
                                <a href="#profissionais-GETapi-v1-professionals">Listar profissionais</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-prontuario" class="tocify-header">
                <li class="tocify-item level-1" data-unique="prontuario">
                    <a href="#prontuario">Prontuário</a>
                </li>
                                    <ul id="tocify-subheader-prontuario" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="prontuario-GETapi-v1-clinical-photos--photo_id---variant-">
                                <a href="#prontuario-GETapi-v1-clinical-photos--photo_id---variant-">Servir foto clínica</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="prontuario-POSTapi-v1-appointments--appointment_id--records">
                                <a href="#prontuario-POSTapi-v1-appointments--appointment_id--records">Criar prontuário</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="prontuario-POSTapi-v1-appointments--appointment_id--records--record_id--photos">
                                <a href="#prontuario-POSTapi-v1-appointments--appointment_id--records--record_id--photos">Enviar fotos</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="prontuario-POSTapi-v1-records--record_id--finalize">
                                <a href="#prontuario-POSTapi-v1-records--record_id--finalize">Finalizar prontuário</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="prontuario-POSTapi-v1-records--record_id--addenda">
                                <a href="#prontuario-POSTapi-v1-records--record_id--addenda">Adicionar adendo</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="prontuario-PUTapi-v1-records--record_id-">
                                <a href="#prontuario-PUTapi-v1-records--record_id-">Atualizar prontuário</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="prontuario-GETapi-v1-clients--client_id--timeline">
                                <a href="#prontuario-GETapi-v1-clients--client_id--timeline">Linha do tempo do paciente</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="prontuario-GETapi-v1-clients--client_id--compare">
                                <a href="#prontuario-GETapi-v1-clients--client_id--compare">Comparação entre sessões</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="prontuario-GETapi-v1-clinical-applied-products">
                                <a href="#prontuario-GETapi-v1-clinical-applied-products">Vocabulário de produtos aplicados</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-salas" class="tocify-header">
                <li class="tocify-item level-1" data-unique="salas">
                    <a href="#salas">Salas</a>
                </li>
                                    <ul id="tocify-subheader-salas" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="salas-GETapi-v1-rooms">
                                <a href="#salas-GETapi-v1-rooms">Listar salas</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="salas-POSTapi-v1-rooms">
                                <a href="#salas-POSTapi-v1-rooms">Criar sala</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="salas-PUTapi-v1-rooms--room_id-">
                                <a href="#salas-PUTapi-v1-rooms--room_id-">Atualizar sala</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="salas-DELETEapi-v1-rooms--room_id-">
                                <a href="#salas-DELETEapi-v1-rooms--room_id-">Inativar sala</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-sistema" class="tocify-header">
                <li class="tocify-item level-1" data-unique="sistema">
                    <a href="#sistema">Sistema</a>
                </li>
                                    <ul id="tocify-subheader-sistema" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="sistema-GETapi-health">
                                <a href="#sistema-GETapi-health">Health Check</a>
                            </li>
                                                                        </ul>
                            </ul>
                    <ul id="tocify-header-usuarios" class="tocify-header">
                <li class="tocify-item level-1" data-unique="usuarios">
                    <a href="#usuarios">Usuários</a>
                </li>
                                    <ul id="tocify-subheader-usuarios" class="tocify-subheader">
                                                    <li class="tocify-item level-2" data-unique="usuarios-GETapi-v1-users">
                                <a href="#usuarios-GETapi-v1-users">Listar usuários</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="usuarios-POSTapi-v1-users">
                                <a href="#usuarios-POSTapi-v1-users">Criar usuário</a>
                            </li>
                                                                                <li class="tocify-item level-2" data-unique="usuarios-PUTapi-v1-users--user_id-">
                                <a href="#usuarios-PUTapi-v1-users--user_id-">Editar usuário</a>
                            </li>
                                                                        </ul>
                            </ul>
            </div>

    <ul class="toc-footer" id="toc-footer">
                    <li style="padding-bottom: 5px;"><a href="{{ route("scribe.postman") }}">View Postman collection</a></li>
                            <li style="padding-bottom: 5px;"><a href="{{ route("scribe.openapi") }}">View OpenAPI spec</a></li>
                <li><a href="http://github.com/knuckleswtf/scribe">Documentation powered by Scribe ✍</a></li>
    </ul>

    <ul class="toc-footer" id="last-updated">
        <li>Last updated: September 3, 2026</li>
    </ul>
</div>

<div class="page-wrapper">
    <div class="dark-box"></div>
    <div class="content">
        <h1 id="introduction">Introduction</h1>
<aside>
    <strong>Base URL</strong>: <code>http://localhost</code>
</aside>
<pre><code>This documentation aims to provide all the information you need to work with our API.

&lt;aside&gt;As you scroll, you'll see code examples for working with the API in different programming languages in the dark area to the right (or as part of the content on mobile).
You can switch the language used with the tabs at the top right (or from the nav menu at the top left on mobile).&lt;/aside&gt;</code></pre>

        <h1 id="authenticating-requests">Authenticating requests</h1>
<p>To authenticate requests, include an <strong><code>Authorization</code></strong> header with the value <strong><code>"Bearer {SEU_ACCESS_TOKEN}"</code></strong>.</p>
<p>All authenticated endpoints are marked with a <code>requires authentication</code> badge in the documentation below.</p>
<p>Faça login em <code>POST /api/v1/auth/login</code> para obter o token de acesso.</p>

        <h1 id="agendamentos">Agendamentos</h1>

    <p>Agendamento com validação simultânea de recursos (recepção/admin)</p>

                                <h2 id="agendamentos-GETapi-v1-appointments-availability">Disponibilidade</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna os slots livres do dia considerando os 3 recursos</p>

<span id="example-requests-GETapi-v1-appointments-availability">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/appointments/availability?professional_id=01900000-0000-7000-8000-000000000002&amp;procedure_id=01900000-0000-7000-8000-000000000003&amp;date=2026-07-10" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/appointments/availability"
);

const params = {
    "professional_id": "01900000-0000-7000-8000-000000000002",
    "procedure_id": "01900000-0000-7000-8000-000000000003",
    "date": "2026-07-10",
};
Object.keys(params)
    .forEach(key =&gt; url.searchParams.append(key, params[key]));

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-appointments-availability">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: [
        &quot;2026-07-10T14:00:00-03:00&quot;
    ]
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-appointments-availability" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-appointments-availability"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-appointments-availability"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-appointments-availability" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-appointments-availability">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-appointments-availability" data-method="GET"
      data-path="api/v1/appointments/availability"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-appointments-availability', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-appointments-availability"
                    onclick="tryItOut('GETapi-v1-appointments-availability');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-appointments-availability"
                    onclick="cancelTryOut('GETapi-v1-appointments-availability');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-appointments-availability"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/appointments/availability</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-appointments-availability"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-appointments-availability"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-appointments-availability"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Query Parameters</b></h4>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>professional_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="professional_id"                data-endpoint="GETapi-v1-appointments-availability"
               value="01900000-0000-7000-8000-000000000002"
               data-component="query">
    <br>
<p>UUID do profissional cuja disponibilidade será consultada. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000002</code></p>
            </div>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>procedure_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="procedure_id"                data-endpoint="GETapi-v1-appointments-availability"
               value="01900000-0000-7000-8000-000000000003"
               data-component="query">
    <br>
<p>UUID do procedimento (define duração e equipamento necessário). O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000003</code></p>
            </div>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>date</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="date"                data-endpoint="GETapi-v1-appointments-availability"
               value="2026-07-10"
               data-component="query">
    <br>
<p>Dia consultado (formato Y-m-d). Must be a valid date in the format <code>Y-m-d</code>. Example: <code>2026-07-10</code></p>
            </div>
                </form>

                    <h2 id="agendamentos-GETapi-v1-procedures--procedure--professionals">Profissionais por procedimento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Lista os profissionais ativos que executam o procedimento</p>

<span id="example-requests-GETapi-v1-procedures--procedure--professionals">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/procedures/01a043fa-d247-70b9-99f2-034c490efebf/professionals" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/procedures/01a043fa-d247-70b9-99f2-034c490efebf/professionals"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-procedures--procedure--professionals">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: [
        {
            &quot;id&quot;: &quot;uuid&quot;,
            &quot;name&quot;: &quot;Ana Lima&quot;
        }
    ]
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-procedures--procedure--professionals" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-procedures--procedure--professionals"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-procedures--procedure--professionals"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-procedures--procedure--professionals" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-procedures--procedure--professionals">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-procedures--procedure--professionals" data-method="GET"
      data-path="api/v1/procedures/{procedure}/professionals"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-procedures--procedure--professionals', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-procedures--procedure--professionals"
                    onclick="tryItOut('GETapi-v1-procedures--procedure--professionals');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-procedures--procedure--professionals"
                    onclick="cancelTryOut('GETapi-v1-procedures--procedure--professionals');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-procedures--procedure--professionals"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/procedures/{procedure}/professionals</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-procedures--procedure--professionals"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-procedures--procedure--professionals"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-procedures--procedure--professionals"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>procedure</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="procedure"                data-endpoint="GETapi-v1-procedures--procedure--professionals"
               value="01a043fa-d247-70b9-99f2-034c490efebf"
               data-component="url">
    <br>
<p>The procedure. Example: <code>01a043fa-d247-70b9-99f2-034c490efebf</code></p>
            </div>
                    </form>

                    <h2 id="agendamentos-GETapi-v1-procedures--procedure--rooms">Salas compatíveis por procedimento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Lista as salas ativas compatíveis com o procedimento (derivadas do equipamento exigido)</p>

<span id="example-requests-GETapi-v1-procedures--procedure--rooms">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/procedures/01a043fa-d247-70b9-99f2-034c490efebf/rooms" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/procedures/01a043fa-d247-70b9-99f2-034c490efebf/rooms"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-procedures--procedure--rooms">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: [
        {
            &quot;id&quot;: &quot;uuid&quot;,
            &quot;name&quot;: &quot;Sala 1&quot;
        }
    ]
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-procedures--procedure--rooms" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-procedures--procedure--rooms"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-procedures--procedure--rooms"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-procedures--procedure--rooms" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-procedures--procedure--rooms">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-procedures--procedure--rooms" data-method="GET"
      data-path="api/v1/procedures/{procedure}/rooms"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-procedures--procedure--rooms', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-procedures--procedure--rooms"
                    onclick="tryItOut('GETapi-v1-procedures--procedure--rooms');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-procedures--procedure--rooms"
                    onclick="cancelTryOut('GETapi-v1-procedures--procedure--rooms');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-procedures--procedure--rooms"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/procedures/{procedure}/rooms</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-procedures--procedure--rooms"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-procedures--procedure--rooms"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-procedures--procedure--rooms"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>procedure</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="procedure"                data-endpoint="GETapi-v1-procedures--procedure--rooms"
               value="01a043fa-d247-70b9-99f2-034c490efebf"
               data-component="url">
    <br>
<p>The procedure. Example: <code>01a043fa-d247-70b9-99f2-034c490efebf</code></p>
            </div>
                    </form>

                    <h2 id="agendamentos-GETapi-v1-appointments">Listar agenda</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Lista os agendamentos de um dia (ou intervalo) para a grade de agenda</p>

<span id="example-requests-GETapi-v1-appointments">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/appointments?date=2026-07-10&amp;to=2026-07-16&amp;professional_id=01900000-0000-7000-8000-000000000002" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/appointments"
);

const params = {
    "date": "2026-07-10",
    "to": "2026-07-16",
    "professional_id": "01900000-0000-7000-8000-000000000002",
};
Object.keys(params)
    .forEach(key =&gt; url.searchParams.append(key, params[key]));

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-appointments">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-appointments" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-appointments"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-appointments"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-appointments" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-appointments">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-appointments" data-method="GET"
      data-path="api/v1/appointments"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-appointments', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-appointments"
                    onclick="tryItOut('GETapi-v1-appointments');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-appointments"
                    onclick="cancelTryOut('GETapi-v1-appointments');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-appointments"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/appointments</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-appointments"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-appointments"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-appointments"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Query Parameters</b></h4>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>date</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="date"                data-endpoint="GETapi-v1-appointments"
               value="2026-07-10"
               data-component="query">
    <br>
<p>Primeiro dia da agenda consultada (Y-m-d). Must be a valid date in the format <code>Y-m-d</code>. Example: <code>2026-07-10</code></p>
            </div>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>to</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="to"                data-endpoint="GETapi-v1-appointments"
               value="2026-07-16"
               data-component="query">
    <br>
<p>Último dia (opcional, para visão semanal). Padrão: igual a date. Must be a valid date in the format <code>Y-m-d</code>. O campo value deve ser uma data posterior ou igual a <code>date</code>. Example: <code>2026-07-16</code></p>
            </div>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>professional_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="professional_id"                data-endpoint="GETapi-v1-appointments"
               value="01900000-0000-7000-8000-000000000002"
               data-component="query">
    <br>
<p>Filtra a agenda por profissional (opcional). O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000002</code></p>
            </div>
                </form>

                    <h2 id="agendamentos-POSTapi-v1-appointments">Criar agendamento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Cria um agendamento validando profissional, sala e equipamento</p>

<span id="example-requests-POSTapi-v1-appointments">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/appointments" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"client_id\": \"01900000-0000-7000-8000-000000000001\",
    \"professional_id\": \"01900000-0000-7000-8000-000000000002\",
    \"procedure_id\": \"01900000-0000-7000-8000-000000000003\",
    \"room_id\": \"01900000-0000-7000-8000-000000000004\",
    \"starts_at\": \"2026-07-10T14:00:00\",
    \"notes\": \"Cliente prefere atendimento à tarde.\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/appointments"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "client_id": "01900000-0000-7000-8000-000000000001",
    "professional_id": "01900000-0000-7000-8000-000000000002",
    "procedure_id": "01900000-0000-7000-8000-000000000003",
    "room_id": "01900000-0000-7000-8000-000000000004",
    "starts_at": "2026-07-10T14:00:00",
    "notes": "Cliente prefere atendimento à tarde."
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-appointments">
            <blockquote>
            <p>Example response (201):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
            <blockquote>
            <p>Example response (409):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;RESOURCE_CONFLICT&quot;,
    &quot;conflict&quot;: &quot;room&quot;
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-appointments" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-appointments"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-appointments"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-appointments" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-appointments">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-appointments" data-method="POST"
      data-path="api/v1/appointments"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-appointments', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-appointments"
                    onclick="tryItOut('POSTapi-v1-appointments');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-appointments"
                    onclick="cancelTryOut('POSTapi-v1-appointments');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-appointments"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/appointments</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-appointments"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-appointments"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-appointments"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>client_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="client_id"                data-endpoint="POSTapi-v1-appointments"
               value="01900000-0000-7000-8000-000000000001"
               data-component="body">
    <br>
<p>UUID do cliente/paciente do agendamento. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000001</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>professional_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="professional_id"                data-endpoint="POSTapi-v1-appointments"
               value="01900000-0000-7000-8000-000000000002"
               data-component="body">
    <br>
<p>UUID do profissional que realizará o procedimento. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000002</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>procedure_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="procedure_id"                data-endpoint="POSTapi-v1-appointments"
               value="01900000-0000-7000-8000-000000000003"
               data-component="body">
    <br>
<p>UUID do procedimento (define duração, preço e equipamento necessário). O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000003</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>room_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="room_id"                data-endpoint="POSTapi-v1-appointments"
               value="01900000-0000-7000-8000-000000000004"
               data-component="body">
    <br>
<p>UUID da sala onde o atendimento ocorrerá. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000004</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>starts_at</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="starts_at"                data-endpoint="POSTapi-v1-appointments"
               value="2026-07-10T14:00:00"
               data-component="body">
    <br>
<p>Início do agendamento (ISO 8601, mínimo 1h de antecedência). Sem offset, vale o fuso da clínica; deve caber no horário de funcionamento. O campo value deve ser uma data válida. Example: <code>2026-07-10T14:00:00</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>notes</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="notes"                data-endpoint="POSTapi-v1-appointments"
               value="Cliente prefere atendimento à tarde."
               data-component="body">
    <br>
<p>Observações do agendamento (opcional, máx. 1000 caracteres). O campo value não pode ter mais de 1000 caracteres. Example: <code>Cliente prefere atendimento à tarde.</code></p>
        </div>
        </form>

                    <h2 id="agendamentos-PUTapi-v1-appointments--id-">Editar agendamento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Reagenda/edita um agendamento revalidando profissional, sala e equipamento</p>

<span id="example-requests-PUTapi-v1-appointments--id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PUT \
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"professional_id\": \"01900000-0000-7000-8000-000000000002\",
    \"procedure_id\": \"01900000-0000-7000-8000-000000000003\",
    \"room_id\": \"01900000-0000-7000-8000-000000000004\",
    \"starts_at\": \"2026-07-10T15:00:00\",
    \"notes\": \"Cliente remarcou por telefone.\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "professional_id": "01900000-0000-7000-8000-000000000002",
    "procedure_id": "01900000-0000-7000-8000-000000000003",
    "room_id": "01900000-0000-7000-8000-000000000004",
    "starts_at": "2026-07-10T15:00:00",
    "notes": "Cliente remarcou por telefone."
};

fetch(url, {
    method: "PUT",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PUTapi-v1-appointments--id-">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
            <blockquote>
            <p>Example response (409):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;RESOURCE_CONFLICT&quot;,
    &quot;conflict&quot;: &quot;room&quot;
}</code>
 </pre>
    </span>
<span id="execution-results-PUTapi-v1-appointments--id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PUTapi-v1-appointments--id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PUTapi-v1-appointments--id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PUTapi-v1-appointments--id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PUTapi-v1-appointments--id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PUTapi-v1-appointments--id-" data-method="PUT"
      data-path="api/v1/appointments/{id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PUTapi-v1-appointments--id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PUTapi-v1-appointments--id-"
                    onclick="tryItOut('PUTapi-v1-appointments--id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PUTapi-v1-appointments--id-"
                    onclick="cancelTryOut('PUTapi-v1-appointments--id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PUTapi-v1-appointments--id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-darkblue">PUT</small>
            <b><code>api/v1/appointments/{id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PUTapi-v1-appointments--id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PUTapi-v1-appointments--id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PUTapi-v1-appointments--id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="id"                data-endpoint="PUTapi-v1-appointments--id-"
               value="01a043fe-d396-7129-9f8c-e6c4c50363e6"
               data-component="url">
    <br>
<p>The ID of the appointment. Example: <code>01a043fe-d396-7129-9f8c-e6c4c50363e6</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>professional_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="professional_id"                data-endpoint="PUTapi-v1-appointments--id-"
               value="01900000-0000-7000-8000-000000000002"
               data-component="body">
    <br>
<p>UUID do profissional que realizará o procedimento. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000002</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>procedure_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="procedure_id"                data-endpoint="PUTapi-v1-appointments--id-"
               value="01900000-0000-7000-8000-000000000003"
               data-component="body">
    <br>
<p>UUID do procedimento (define duração, preço e equipamento necessário). O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000003</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>room_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="room_id"                data-endpoint="PUTapi-v1-appointments--id-"
               value="01900000-0000-7000-8000-000000000004"
               data-component="body">
    <br>
<p>UUID da sala onde o atendimento ocorrerá. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000004</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>starts_at</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="starts_at"                data-endpoint="PUTapi-v1-appointments--id-"
               value="2026-07-10T15:00:00"
               data-component="body">
    <br>
<p>Novo início do agendamento (ISO 8601). Sem offset, vale o fuso da clínica; deve caber no horário de funcionamento. Mudar o horário exige 1h de antecedência e devolve o agendamento para pendente; reenviar o horário atual permite editar os demais campos a qualquer momento. O campo value deve ser uma data válida. Example: <code>2026-07-10T15:00:00</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>notes</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="notes"                data-endpoint="PUTapi-v1-appointments--id-"
               value="Cliente remarcou por telefone."
               data-component="body">
    <br>
<p>Observações do agendamento (opcional, máx. 1000 caracteres). Omitir limpa o valor anterior. O campo value não pode ter mais de 1000 caracteres. Example: <code>Cliente remarcou por telefone.</code></p>
        </div>
        </form>

                    <h2 id="agendamentos-PATCHapi-v1-appointments--id--confirm">Confirmar agendamento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Move o agendamento pendente para confirmed</p>

<span id="example-requests-PATCHapi-v1-appointments--id--confirm">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PATCH \
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6/confirm" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6/confirm"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "PATCH",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PATCHapi-v1-appointments--id--confirm">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-PATCHapi-v1-appointments--id--confirm" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PATCHapi-v1-appointments--id--confirm"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PATCHapi-v1-appointments--id--confirm"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PATCHapi-v1-appointments--id--confirm" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PATCHapi-v1-appointments--id--confirm">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PATCHapi-v1-appointments--id--confirm" data-method="PATCH"
      data-path="api/v1/appointments/{id}/confirm"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PATCHapi-v1-appointments--id--confirm', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PATCHapi-v1-appointments--id--confirm"
                    onclick="tryItOut('PATCHapi-v1-appointments--id--confirm');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PATCHapi-v1-appointments--id--confirm"
                    onclick="cancelTryOut('PATCHapi-v1-appointments--id--confirm');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PATCHapi-v1-appointments--id--confirm"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-purple">PATCH</small>
            <b><code>api/v1/appointments/{id}/confirm</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PATCHapi-v1-appointments--id--confirm"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PATCHapi-v1-appointments--id--confirm"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PATCHapi-v1-appointments--id--confirm"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="id"                data-endpoint="PATCHapi-v1-appointments--id--confirm"
               value="01a043fe-d396-7129-9f8c-e6c4c50363e6"
               data-component="url">
    <br>
<p>The ID of the appointment. Example: <code>01a043fe-d396-7129-9f8c-e6c4c50363e6</code></p>
            </div>
                    </form>

                    <h2 id="agendamentos-PATCHapi-v1-appointments--id--cancel">Cancelar agendamento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Cancela um agendamento com motivo obrigatório</p>

<span id="example-requests-PATCHapi-v1-appointments--id--cancel">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PATCH \
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6/cancel" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"reason\": \"Cliente solicitou remarcação.\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6/cancel"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "reason": "Cliente solicitou remarcação."
};

fetch(url, {
    method: "PATCH",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PATCHapi-v1-appointments--id--cancel">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-PATCHapi-v1-appointments--id--cancel" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PATCHapi-v1-appointments--id--cancel"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PATCHapi-v1-appointments--id--cancel"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PATCHapi-v1-appointments--id--cancel" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PATCHapi-v1-appointments--id--cancel">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PATCHapi-v1-appointments--id--cancel" data-method="PATCH"
      data-path="api/v1/appointments/{id}/cancel"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PATCHapi-v1-appointments--id--cancel', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PATCHapi-v1-appointments--id--cancel"
                    onclick="tryItOut('PATCHapi-v1-appointments--id--cancel');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PATCHapi-v1-appointments--id--cancel"
                    onclick="cancelTryOut('PATCHapi-v1-appointments--id--cancel');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PATCHapi-v1-appointments--id--cancel"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-purple">PATCH</small>
            <b><code>api/v1/appointments/{id}/cancel</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PATCHapi-v1-appointments--id--cancel"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PATCHapi-v1-appointments--id--cancel"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PATCHapi-v1-appointments--id--cancel"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="id"                data-endpoint="PATCHapi-v1-appointments--id--cancel"
               value="01a043fe-d396-7129-9f8c-e6c4c50363e6"
               data-component="url">
    <br>
<p>The ID of the appointment. Example: <code>01a043fe-d396-7129-9f8c-e6c4c50363e6</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>reason</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="reason"                data-endpoint="PATCHapi-v1-appointments--id--cancel"
               value="Cliente solicitou remarcação."
               data-component="body">
    <br>
<p>Motivo do cancelamento (obrigatório). O campo value não pode ter mais de 1000 caracteres. Example: <code>Cliente solicitou remarcação.</code></p>
        </div>
        </form>

                    <h2 id="agendamentos-PATCHapi-v1-appointments--id--no-show">Marcar falta</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Move o agendamento que já começou para no_show. O intervalo deixa de bloquear a agenda, e o que dele ainda respeita a antecedência mínima volta a aceitar reserva</p>

<span id="example-requests-PATCHapi-v1-appointments--id--no-show">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PATCH \
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6/no-show" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6/no-show"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "PATCH",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PATCHapi-v1-appointments--id--no-show">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-PATCHapi-v1-appointments--id--no-show" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PATCHapi-v1-appointments--id--no-show"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PATCHapi-v1-appointments--id--no-show"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PATCHapi-v1-appointments--id--no-show" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PATCHapi-v1-appointments--id--no-show">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PATCHapi-v1-appointments--id--no-show" data-method="PATCH"
      data-path="api/v1/appointments/{id}/no-show"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PATCHapi-v1-appointments--id--no-show', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PATCHapi-v1-appointments--id--no-show"
                    onclick="tryItOut('PATCHapi-v1-appointments--id--no-show');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PATCHapi-v1-appointments--id--no-show"
                    onclick="cancelTryOut('PATCHapi-v1-appointments--id--no-show');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PATCHapi-v1-appointments--id--no-show"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-purple">PATCH</small>
            <b><code>api/v1/appointments/{id}/no-show</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PATCHapi-v1-appointments--id--no-show"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PATCHapi-v1-appointments--id--no-show"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PATCHapi-v1-appointments--id--no-show"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="id"                data-endpoint="PATCHapi-v1-appointments--id--no-show"
               value="01a043fe-d396-7129-9f8c-e6c4c50363e6"
               data-component="url">
    <br>
<p>The ID of the appointment. Example: <code>01a043fe-d396-7129-9f8c-e6c4c50363e6</code></p>
            </div>
                    </form>

                    <h2 id="agendamentos-PATCHapi-v1-appointments--id--check-in">Iniciar atendimento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Move o agendamento para in_progress (check-in)</p>

<span id="example-requests-PATCHapi-v1-appointments--id--check-in">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PATCH \
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6/check-in" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6/check-in"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "PATCH",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PATCHapi-v1-appointments--id--check-in">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-PATCHapi-v1-appointments--id--check-in" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PATCHapi-v1-appointments--id--check-in"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PATCHapi-v1-appointments--id--check-in"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PATCHapi-v1-appointments--id--check-in" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PATCHapi-v1-appointments--id--check-in">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PATCHapi-v1-appointments--id--check-in" data-method="PATCH"
      data-path="api/v1/appointments/{id}/check-in"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PATCHapi-v1-appointments--id--check-in', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PATCHapi-v1-appointments--id--check-in"
                    onclick="tryItOut('PATCHapi-v1-appointments--id--check-in');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PATCHapi-v1-appointments--id--check-in"
                    onclick="cancelTryOut('PATCHapi-v1-appointments--id--check-in');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PATCHapi-v1-appointments--id--check-in"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-purple">PATCH</small>
            <b><code>api/v1/appointments/{id}/check-in</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PATCHapi-v1-appointments--id--check-in"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PATCHapi-v1-appointments--id--check-in"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PATCHapi-v1-appointments--id--check-in"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="id"                data-endpoint="PATCHapi-v1-appointments--id--check-in"
               value="01a043fe-d396-7129-9f8c-e6c4c50363e6"
               data-component="url">
    <br>
<p>The ID of the appointment. Example: <code>01a043fe-d396-7129-9f8c-e6c4c50363e6</code></p>
            </div>
                    </form>

                <h1 id="autenticacao">Autenticação</h1>

    <p>Endpoints de autenticação via OAuth2 Proxy</p>

                                <h2 id="autenticacao-POSTapi-v1-auth-login">Login</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Autentica o usuário e retorna tokens OAuth2</p>

<span id="example-requests-POSTapi-v1-auth-login">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/auth/login" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"email\": \"admin@luxclin.app.br\",
    \"password\": \"senha@123\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/auth/login"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "email": "admin@luxclin.app.br",
    "password": "senha@123"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-auth-login">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;access_token&quot;: &quot;string&quot;,
    &quot;refresh_token&quot;: &quot;string&quot;,
    &quot;token_type&quot;: &quot;Bearer&quot;,
    &quot;expires_in&quot;: 900
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-auth-login" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-auth-login"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-auth-login"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-auth-login" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-auth-login">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-auth-login" data-method="POST"
      data-path="api/v1/auth/login"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-auth-login', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-auth-login"
                    onclick="tryItOut('POSTapi-v1-auth-login');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-auth-login"
                    onclick="cancelTryOut('POSTapi-v1-auth-login');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-auth-login"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/auth/login</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-auth-login"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-auth-login"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-auth-login"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>email</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="email"                data-endpoint="POSTapi-v1-auth-login"
               value="admin@luxclin.app.br"
               data-component="body">
    <br>
<p>E-mail do usuário cadastrado. O campo value deve ser um e-mail válido. Example: <code>admin@luxclin.app.br</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>password</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="password"                data-endpoint="POSTapi-v1-auth-login"
               value="senha@123"
               data-component="body">
    <br>
<p>Senha do usuário. Example: <code>senha@123</code></p>
        </div>
        </form>

                    <h2 id="autenticacao-POSTapi-v1-auth-refresh">Refresh Token</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Renova o access token usando o refresh token</p>

<span id="example-requests-POSTapi-v1-auth-refresh">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/auth/refresh" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"refresh_token\": \"def50200abc...\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/auth/refresh"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "refresh_token": "def50200abc..."
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-auth-refresh">
</span>
<span id="execution-results-POSTapi-v1-auth-refresh" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-auth-refresh"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-auth-refresh"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-auth-refresh" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-auth-refresh">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-auth-refresh" data-method="POST"
      data-path="api/v1/auth/refresh"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-auth-refresh', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-auth-refresh"
                    onclick="tryItOut('POSTapi-v1-auth-refresh');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-auth-refresh"
                    onclick="cancelTryOut('POSTapi-v1-auth-refresh');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-auth-refresh"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/auth/refresh</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-auth-refresh"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-auth-refresh"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-auth-refresh"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>refresh_token</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="refresh_token"                data-endpoint="POSTapi-v1-auth-refresh"
               value="def50200abc..."
               data-component="body">
    <br>
<p>Refresh token retornado no login ou no último refresh. Example: <code>def50200abc...</code></p>
        </div>
        </form>

                    <h2 id="autenticacao-POSTapi-v1-auth-set-password">Definir senha</h2>

<p>
</p>

<p>Define a senha no primeiro acesso, a partir do token do convite enviado por e-mail</p>

<span id="example-requests-POSTapi-v1-auth-set-password">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/auth/set-password" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"token\": \"Hn3kQ...\",
    \"email\": \"ana@luxclin.app.br\",
    \"password\": \"SenhaNova@123\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/auth/set-password"
);

const headers = {
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "token": "Hn3kQ...",
    "email": "ana@luxclin.app.br",
    "password": "SenhaNova@123"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-auth-set-password">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;message&quot;: &quot;Senha definida com sucesso.&quot;
}</code>
 </pre>
            <blockquote>
            <p>Example response (422, Token de convite já usado, expirado ou de outro e-mail.):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;VALIDATION_ERROR&quot;,
    &quot;message&quot;: &quot;Os dados fornecidos s&atilde;o inv&aacute;lidos.&quot;,
    &quot;details&quot;: {
        &quot;token&quot;: [
            &quot;Link inv&aacute;lido ou expirado. Solicite um novo convite.&quot;
        ]
    }
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-auth-set-password" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-auth-set-password"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-auth-set-password"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-auth-set-password" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-auth-set-password">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-auth-set-password" data-method="POST"
      data-path="api/v1/auth/set-password"
      data-authed="0"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-auth-set-password', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-auth-set-password"
                    onclick="tryItOut('POSTapi-v1-auth-set-password');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-auth-set-password"
                    onclick="cancelTryOut('POSTapi-v1-auth-set-password');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-auth-set-password"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/auth/set-password</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-auth-set-password"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-auth-set-password"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>token</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="token"                data-endpoint="POSTapi-v1-auth-set-password"
               value="Hn3kQ..."
               data-component="body">
    <br>
<p>Token recebido no link do convite. Example: <code>Hn3kQ...</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>email</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="email"                data-endpoint="POSTapi-v1-auth-set-password"
               value="ana@luxclin.app.br"
               data-component="body">
    <br>
<p>E-mail do convidado, como veio no link. O campo value deve ser um e-mail válido. Example: <code>ana@luxclin.app.br</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>password</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="password"                data-endpoint="POSTapi-v1-auth-set-password"
               value="SenhaNova@123"
               data-component="body">
    <br>
<p>Senha escolhida: mínimo 8 caracteres, com maiúscula, minúscula, número e símbolo. Example: <code>SenhaNova@123</code></p>
        </div>
        </form>

                    <h2 id="autenticacao-POSTapi-v1-auth-forgot-password">Solicitar redefinição de senha</h2>

<p>
</p>

<p>Envia o link de redefinição para a conta, quando ela existe e está fora do intervalo mínimo entre solicitações</p>

<span id="example-requests-POSTapi-v1-auth-forgot-password">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/auth/forgot-password" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"email\": \"recepcao@clinica.com.br\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/auth/forgot-password"
);

const headers = {
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "email": "recepcao@clinica.com.br"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-auth-forgot-password">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;message&quot;: &quot;Se houver uma conta para este e-mail, o link de redefini&ccedil;&atilde;o foi enviado.&quot;
    }
}</code>
 </pre>
            <blockquote>
            <p>Example response (429):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;TOO_MANY_REQUESTS&quot;,
    &quot;message&quot;: &quot;Muitas tentativas. Aguarde alguns instantes e tente de novo.&quot;
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-auth-forgot-password" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-auth-forgot-password"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-auth-forgot-password"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-auth-forgot-password" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-auth-forgot-password">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-auth-forgot-password" data-method="POST"
      data-path="api/v1/auth/forgot-password"
      data-authed="0"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-auth-forgot-password', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-auth-forgot-password"
                    onclick="tryItOut('POSTapi-v1-auth-forgot-password');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-auth-forgot-password"
                    onclick="cancelTryOut('POSTapi-v1-auth-forgot-password');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-auth-forgot-password"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/auth/forgot-password</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-auth-forgot-password"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-auth-forgot-password"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>email</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="email"                data-endpoint="POSTapi-v1-auth-forgot-password"
               value="recepcao@clinica.com.br"
               data-component="body">
    <br>
<p>E-mail da conta que perdeu a senha. O campo value deve ser um e-mail válido. O campo value não pode ter mais de 255 caracteres. Example: <code>recepcao@clinica.com.br</code></p>
        </div>
        </form>

                    <h2 id="autenticacao-POSTapi-v1-auth-reset-password">Concluir redefinição de senha</h2>

<p>
</p>

<p>Grava a nova senha a partir do token do e-mail e encerra as sessões ativas da conta</p>

<span id="example-requests-POSTapi-v1-auth-reset-password">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/auth/reset-password" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"token\": \"Hn3kQ...\",
    \"password\": \"SenhaNova@123\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/auth/reset-password"
);

const headers = {
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "token": "Hn3kQ...",
    "password": "SenhaNova@123"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-auth-reset-password">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;message&quot;: &quot;Senha redefinida com sucesso.&quot;
    }
}</code>
 </pre>
            <blockquote>
            <p>Example response (422):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;VALIDATION_ERROR&quot;,
    &quot;message&quot;: &quot;Os dados fornecidos s&atilde;o inv&aacute;lidos.&quot;,
    &quot;details&quot;: {
        &quot;token&quot;: [
            &quot;Link inv&aacute;lido ou expirado. Solicite uma nova redefini&ccedil;&atilde;o de senha.&quot;
        ]
    }
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-auth-reset-password" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-auth-reset-password"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-auth-reset-password"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-auth-reset-password" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-auth-reset-password">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-auth-reset-password" data-method="POST"
      data-path="api/v1/auth/reset-password"
      data-authed="0"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-auth-reset-password', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-auth-reset-password"
                    onclick="tryItOut('POSTapi-v1-auth-reset-password');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-auth-reset-password"
                    onclick="cancelTryOut('POSTapi-v1-auth-reset-password');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-auth-reset-password"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/auth/reset-password</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-auth-reset-password"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-auth-reset-password"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>token</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="token"                data-endpoint="POSTapi-v1-auth-reset-password"
               value="Hn3kQ..."
               data-component="body">
    <br>
<p>Token recebido no link do e-mail de redefinição. Example: <code>Hn3kQ...</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>password</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="password"                data-endpoint="POSTapi-v1-auth-reset-password"
               value="SenhaNova@123"
               data-component="body">
    <br>
<p>Nova senha: mínimo 8 caracteres, com maiúscula, minúscula, número e símbolo. Example: <code>SenhaNova@123</code></p>
        </div>
        </form>

                    <h2 id="autenticacao-POSTapi-v1-auth-logout">Logout</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Encerra a sessão atual, revogando o access token e o refresh token</p>

<span id="example-requests-POSTapi-v1-auth-logout">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/auth/logout" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/auth/logout"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "POST",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-auth-logout">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;message&quot;: &quot;Sess&atilde;o encerrada com sucesso.&quot;
    }
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-auth-logout" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-auth-logout"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-auth-logout"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-auth-logout" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-auth-logout">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-auth-logout" data-method="POST"
      data-path="api/v1/auth/logout"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-auth-logout', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-auth-logout"
                    onclick="tryItOut('POSTapi-v1-auth-logout');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-auth-logout"
                    onclick="cancelTryOut('POSTapi-v1-auth-logout');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-auth-logout"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/auth/logout</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-auth-logout"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-auth-logout"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-auth-logout"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                    <h2 id="autenticacao-POSTapi-v1-auth-change-password">Trocar a senha</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Troca a senha da conta autenticada e encerra todas as sessões, inclusive a atual</p>

<span id="example-requests-POSTapi-v1-auth-change-password">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/auth/change-password" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"current_password\": \"SenhaAtual@123\",
    \"password\": \"SenhaNova@123\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/auth/change-password"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "current_password": "SenhaAtual@123",
    "password": "SenhaNova@123"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-auth-change-password">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;message&quot;: &quot;Senha alterada com sucesso. Entre novamente com a nova senha.&quot;
    }
}</code>
 </pre>
            <blockquote>
            <p>Example response (422):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;VALIDATION_ERROR&quot;,
    &quot;message&quot;: &quot;Os dados fornecidos s&atilde;o inv&aacute;lidos.&quot;,
    &quot;details&quot;: {
        &quot;current_password&quot;: [
            &quot;A senha informada est&aacute; incorreta.&quot;
        ]
    }
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-auth-change-password" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-auth-change-password"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-auth-change-password"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-auth-change-password" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-auth-change-password">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-auth-change-password" data-method="POST"
      data-path="api/v1/auth/change-password"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-auth-change-password', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-auth-change-password"
                    onclick="tryItOut('POSTapi-v1-auth-change-password');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-auth-change-password"
                    onclick="cancelTryOut('POSTapi-v1-auth-change-password');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-auth-change-password"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/auth/change-password</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-auth-change-password"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-auth-change-password"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-auth-change-password"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>current_password</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="current_password"                data-endpoint="POSTapi-v1-auth-change-password"
               value="SenhaAtual@123"
               data-component="body">
    <br>
<p>Senha em uso, como prova de posse da conta. Example: <code>SenhaAtual@123</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>password</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="password"                data-endpoint="POSTapi-v1-auth-change-password"
               value="SenhaNova@123"
               data-component="body">
    <br>
<p>Nova senha: mínimo 8 caracteres, com maiúscula, minúscula, número e símbolo. The value and <code>current_password</code> must be different. Example: <code>SenhaNova@123</code></p>
        </div>
        </form>

                    <h2 id="autenticacao-GETapi-v1-me">Perfil Autenticado</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna os dados do usuário autenticado</p>

<span id="example-requests-GETapi-v1-me">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/me" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/me"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-me">
            <blockquote>
            <p>Example response (401):</p>
        </blockquote>
                <details class="annotation">
            <summary style="cursor: pointer;">
                <small onclick="textContent = parentElement.parentElement.open ? 'Show headers' : 'Hide headers'">Show headers</small>
            </summary>
            <pre><code class="language-http">cache-control: no-cache, private
content-type: application/json
access-control-allow-origin: *
 </code></pre></details>         <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;UNAUTHENTICATED&quot;,
    &quot;message&quot;: &quot;N&atilde;o autenticado.&quot;
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-me" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-me"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-me"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-me" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-me">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-me" data-method="GET"
      data-path="api/v1/me"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-me', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-me"
                    onclick="tryItOut('GETapi-v1-me');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-me"
                    onclick="cancelTryOut('GETapi-v1-me');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-me"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/me</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-me"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-me"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-me"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                <h1 id="clientes">Clientes</h1>

    <p>Cadastro e gestão de clientes/pacientes da clínica</p>

                                <h2 id="clientes-GETapi-v1-clients">Listar clientes</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna clientes da clínica com paginação, busca (nome, CPF, telefone) e filtro por ativo</p>

<span id="example-requests-GETapi-v1-clients">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/clients" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/clients"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-clients">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-clients" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-clients"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-clients"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-clients" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-clients">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-clients" data-method="GET"
      data-path="api/v1/clients"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-clients', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-clients"
                    onclick="tryItOut('GETapi-v1-clients');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-clients"
                    onclick="cancelTryOut('GETapi-v1-clients');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-clients"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/clients</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-clients"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-clients"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-clients"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                    <h2 id="clientes-POSTapi-v1-clients">Criar cliente</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Cadastra novo cliente/paciente na clínica</p>

<span id="example-requests-POSTapi-v1-clients">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/clients" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"full_name\": \"Maria Souza\",
    \"cpf\": \"123.456.789-09\",
    \"birth_date\": \"1990-05-20\",
    \"phone\": \"(48) 99999-9999\",
    \"email\": \"maria.souza@email.com\",
    \"gender\": \"female\",
    \"notes\": \"Alergia a dipirona.\",
    \"guardian_name\": \"João Souza\",
    \"guardian_cpf\": \"987.654.321-00\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/clients"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "full_name": "Maria Souza",
    "cpf": "123.456.789-09",
    "birth_date": "1990-05-20",
    "phone": "(48) 99999-9999",
    "email": "maria.souza@email.com",
    "gender": "female",
    "notes": "Alergia a dipirona.",
    "guardian_name": "João Souza",
    "guardian_cpf": "987.654.321-00"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-clients">
            <blockquote>
            <p>Example response (201):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-clients" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-clients"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-clients"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-clients" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-clients">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-clients" data-method="POST"
      data-path="api/v1/clients"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-clients', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-clients"
                    onclick="tryItOut('POSTapi-v1-clients');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-clients"
                    onclick="cancelTryOut('POSTapi-v1-clients');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-clients"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/clients</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-clients"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-clients"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-clients"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>full_name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="full_name"                data-endpoint="POSTapi-v1-clients"
               value="Maria Souza"
               data-component="body">
    <br>
<p>Nome completo do cliente/paciente. O campo value não pode ter mais de 255 caracteres. Example: <code>Maria Souza</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>cpf</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="cpf"                data-endpoint="POSTapi-v1-clients"
               value="123.456.789-09"
               data-component="body">
    <br>
<p>CPF do cliente (único por clínica). O campo value não pode ter mais de 14 caracteres. Example: <code>123.456.789-09</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>birth_date</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="birth_date"                data-endpoint="POSTapi-v1-clients"
               value="1990-05-20"
               data-component="body">
    <br>
<p>Data de nascimento (YYYY-MM-DD). O campo value deve ser uma data válida. O campo value deve ser uma data anterior a <code>today</code>. Example: <code>1990-05-20</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>phone</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="phone"                data-endpoint="POSTapi-v1-clients"
               value="(48) 99999-9999"
               data-component="body">
    <br>
<p>Telefone/WhatsApp do cliente. O campo value não pode ter mais de 20 caracteres. Example: <code>(48) 99999-9999</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>email</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="email"                data-endpoint="POSTapi-v1-clients"
               value="maria.souza@email.com"
               data-component="body">
    <br>
<p>E-mail do cliente (opcional). O campo value deve ser um e-mail válido. O campo value não pode ter mais de 255 caracteres. Example: <code>maria.souza@email.com</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>gender</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="gender"                data-endpoint="POSTapi-v1-clients"
               value="female"
               data-component="body">
    <br>
<p>Gênero: male, female ou other. Example: <code>female</code></p>
Must be one of:
<ul style="list-style-type: square;"><li><code>male</code></li> <li><code>female</code></li> <li><code>other</code></li></ul>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>notes</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="notes"                data-endpoint="POSTapi-v1-clients"
               value="Alergia a dipirona."
               data-component="body">
    <br>
<p>Observações gerais (opcional). O campo value não pode ter mais de 1000 caracteres. Example: <code>Alergia a dipirona.</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>guardian_name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="guardian_name"                data-endpoint="POSTapi-v1-clients"
               value="João Souza"
               data-component="body">
    <br>
<p>Nome do responsável (obrigatório para menores de 18 anos). O campo value não pode ter mais de 255 caracteres. Example: <code>João Souza</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>guardian_cpf</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="guardian_cpf"                data-endpoint="POSTapi-v1-clients"
               value="987.654.321-00"
               data-component="body">
    <br>
<p>CPF do responsável (obrigatório para menores de 18 anos). O campo value não pode ter mais de 14 caracteres. Example: <code>987.654.321-00</code></p>
        </div>
        </form>

                    <h2 id="clientes-GETapi-v1-clients--client_id-">Detalhar cliente</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna os dados cadastrais de um cliente</p>

<span id="example-requests-GETapi-v1-clients--client_id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-clients--client_id-">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-clients--client_id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-clients--client_id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-clients--client_id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-clients--client_id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-clients--client_id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-clients--client_id-" data-method="GET"
      data-path="api/v1/clients/{client_id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-clients--client_id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-clients--client_id-"
                    onclick="tryItOut('GETapi-v1-clients--client_id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-clients--client_id-"
                    onclick="cancelTryOut('GETapi-v1-clients--client_id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-clients--client_id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/clients/{client_id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-clients--client_id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-clients--client_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-clients--client_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>client_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="client_id"                data-endpoint="GETapi-v1-clients--client_id-"
               value="01a01a6c-abd9-708a-a5a7-c41115258e8a"
               data-component="url">
    <br>
<p>The ID of the client. Example: <code>01a01a6c-abd9-708a-a5a7-c41115258e8a</code></p>
            </div>
                    </form>

                    <h2 id="clientes-GETapi-v1-clients--client_id--appointments">Histórico de agendamentos</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna os agendamentos do cliente com paginação e filtro opcional por status</p>

<span id="example-requests-GETapi-v1-clients--client_id--appointments">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a/appointments?status=completed" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a/appointments"
);

const params = {
    "status": "completed",
};
Object.keys(params)
    .forEach(key =&gt; url.searchParams.append(key, params[key]));

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-clients--client_id--appointments">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-clients--client_id--appointments" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-clients--client_id--appointments"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-clients--client_id--appointments"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-clients--client_id--appointments" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-clients--client_id--appointments">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-clients--client_id--appointments" data-method="GET"
      data-path="api/v1/clients/{client_id}/appointments"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-clients--client_id--appointments', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-clients--client_id--appointments"
                    onclick="tryItOut('GETapi-v1-clients--client_id--appointments');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-clients--client_id--appointments"
                    onclick="cancelTryOut('GETapi-v1-clients--client_id--appointments');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-clients--client_id--appointments"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/clients/{client_id}/appointments</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-clients--client_id--appointments"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-clients--client_id--appointments"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-clients--client_id--appointments"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>client_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="client_id"                data-endpoint="GETapi-v1-clients--client_id--appointments"
               value="01a01a6c-abd9-708a-a5a7-c41115258e8a"
               data-component="url">
    <br>
<p>The ID of the client. Example: <code>01a01a6c-abd9-708a-a5a7-c41115258e8a</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>Query Parameters</b></h4>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>status</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="status"                data-endpoint="GETapi-v1-clients--client_id--appointments"
               value="completed"
               data-component="query">
    <br>
<p>Filtra os agendamentos por status (ex.: completed para o prontuário). Example: <code>completed</code></p>
Must be one of:
<ul style="list-style-type: square;"><li><code>pending</code></li> <li><code>confirmed</code></li> <li><code>in_progress</code></li> <li><code>completed</code></li> <li><code>cancelled</code></li> <li><code>no_show</code></li></ul>
            </div>
                </form>

                    <h2 id="clientes-PUTapi-v1-clients--client_id-">Atualizar cliente</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Atualiza os dados cadastrais do cliente</p>

<span id="example-requests-PUTapi-v1-clients--client_id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PUT \
    "http://localhost/api/v1/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"full_name\": \"Maria Souza\",
    \"cpf\": \"123.456.789-09\",
    \"birth_date\": \"1990-05-20\",
    \"phone\": \"(48) 99999-9999\",
    \"email\": \"maria.souza@email.com\",
    \"gender\": \"female\",
    \"notes\": \"Alergia a dipirona.\",
    \"guardian_name\": \"João Souza\",
    \"guardian_cpf\": \"987.654.321-00\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "full_name": "Maria Souza",
    "cpf": "123.456.789-09",
    "birth_date": "1990-05-20",
    "phone": "(48) 99999-9999",
    "email": "maria.souza@email.com",
    "gender": "female",
    "notes": "Alergia a dipirona.",
    "guardian_name": "João Souza",
    "guardian_cpf": "987.654.321-00"
};

fetch(url, {
    method: "PUT",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PUTapi-v1-clients--client_id-">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-PUTapi-v1-clients--client_id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PUTapi-v1-clients--client_id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PUTapi-v1-clients--client_id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PUTapi-v1-clients--client_id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PUTapi-v1-clients--client_id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PUTapi-v1-clients--client_id-" data-method="PUT"
      data-path="api/v1/clients/{client_id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PUTapi-v1-clients--client_id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PUTapi-v1-clients--client_id-"
                    onclick="tryItOut('PUTapi-v1-clients--client_id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PUTapi-v1-clients--client_id-"
                    onclick="cancelTryOut('PUTapi-v1-clients--client_id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PUTapi-v1-clients--client_id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-darkblue">PUT</small>
            <b><code>api/v1/clients/{client_id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PUTapi-v1-clients--client_id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PUTapi-v1-clients--client_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PUTapi-v1-clients--client_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>client_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="client_id"                data-endpoint="PUTapi-v1-clients--client_id-"
               value="01a01a6c-abd9-708a-a5a7-c41115258e8a"
               data-component="url">
    <br>
<p>The ID of the client. Example: <code>01a01a6c-abd9-708a-a5a7-c41115258e8a</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>full_name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="full_name"                data-endpoint="PUTapi-v1-clients--client_id-"
               value="Maria Souza"
               data-component="body">
    <br>
<p>Nome completo do cliente/paciente. O campo value não pode ter mais de 255 caracteres. Example: <code>Maria Souza</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>cpf</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="cpf"                data-endpoint="PUTapi-v1-clients--client_id-"
               value="123.456.789-09"
               data-component="body">
    <br>
<p>CPF do cliente (único por clínica). O campo value não pode ter mais de 14 caracteres. Example: <code>123.456.789-09</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>birth_date</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="birth_date"                data-endpoint="PUTapi-v1-clients--client_id-"
               value="1990-05-20"
               data-component="body">
    <br>
<p>Data de nascimento (YYYY-MM-DD). O campo value deve ser uma data válida. O campo value deve ser uma data anterior a <code>today</code>. Example: <code>1990-05-20</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>phone</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="phone"                data-endpoint="PUTapi-v1-clients--client_id-"
               value="(48) 99999-9999"
               data-component="body">
    <br>
<p>Telefone/WhatsApp do cliente. O campo value não pode ter mais de 20 caracteres. Example: <code>(48) 99999-9999</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>email</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="email"                data-endpoint="PUTapi-v1-clients--client_id-"
               value="maria.souza@email.com"
               data-component="body">
    <br>
<p>E-mail do cliente (opcional). O campo value deve ser um e-mail válido. O campo value não pode ter mais de 255 caracteres. Example: <code>maria.souza@email.com</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>gender</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="gender"                data-endpoint="PUTapi-v1-clients--client_id-"
               value="female"
               data-component="body">
    <br>
<p>Gênero: male, female ou other. Example: <code>female</code></p>
Must be one of:
<ul style="list-style-type: square;"><li><code>male</code></li> <li><code>female</code></li> <li><code>other</code></li></ul>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>notes</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="notes"                data-endpoint="PUTapi-v1-clients--client_id-"
               value="Alergia a dipirona."
               data-component="body">
    <br>
<p>Observações gerais (opcional). O campo value não pode ter mais de 1000 caracteres. Example: <code>Alergia a dipirona.</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>guardian_name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="guardian_name"                data-endpoint="PUTapi-v1-clients--client_id-"
               value="João Souza"
               data-component="body">
    <br>
<p>Nome do responsável (obrigatório para menores de 18 anos). O campo value não pode ter mais de 255 caracteres. Example: <code>João Souza</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>guardian_cpf</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="guardian_cpf"                data-endpoint="PUTapi-v1-clients--client_id-"
               value="987.654.321-00"
               data-component="body">
    <br>
<p>CPF do responsável (obrigatório para menores de 18 anos). O campo value não pode ter mais de 14 caracteres. Example: <code>987.654.321-00</code></p>
        </div>
        </form>

                    <h2 id="clientes-DELETEapi-v1-clients--client_id-">Inativar cliente</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Inativa o cliente (is_active=false); não há exclusão definitiva</p>

<span id="example-requests-DELETEapi-v1-clients--client_id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request DELETE \
    "http://localhost/api/v1/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "DELETE",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-DELETEapi-v1-clients--client_id-">
            <blockquote>
            <p>Example response (204):</p>
        </blockquote>
                <pre>
<code>Empty response</code>
 </pre>
    </span>
<span id="execution-results-DELETEapi-v1-clients--client_id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-DELETEapi-v1-clients--client_id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-DELETEapi-v1-clients--client_id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-DELETEapi-v1-clients--client_id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-DELETEapi-v1-clients--client_id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-DELETEapi-v1-clients--client_id-" data-method="DELETE"
      data-path="api/v1/clients/{client_id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('DELETEapi-v1-clients--client_id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-DELETEapi-v1-clients--client_id-"
                    onclick="tryItOut('DELETEapi-v1-clients--client_id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-DELETEapi-v1-clients--client_id-"
                    onclick="cancelTryOut('DELETEapi-v1-clients--client_id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-DELETEapi-v1-clients--client_id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-red">DELETE</small>
            <b><code>api/v1/clients/{client_id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="DELETEapi-v1-clients--client_id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="DELETEapi-v1-clients--client_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="DELETEapi-v1-clients--client_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>client_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="client_id"                data-endpoint="DELETEapi-v1-clients--client_id-"
               value="01a01a6c-abd9-708a-a5a7-c41115258e8a"
               data-component="url">
    <br>
<p>The ID of the client. Example: <code>01a01a6c-abd9-708a-a5a7-c41115258e8a</code></p>
            </div>
                    </form>

                <h1 id="configuracoes-da-clinica">Configurações da Clínica</h1>

    <p>Grade semanal de funcionamento, janela padrão, fuso e uso de comissão da própria clínica (admin/owner)</p>

                                <h2 id="configuracoes-da-clinica-GETapi-v1-clinic-settings">Consultar configuração</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna o fuso, a janela padrão, a grade semanal e se a clínica remunera por comissão</p>

<span id="example-requests-GETapi-v1-clinic-settings">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/clinic/settings" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/clinic/settings"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-clinic-settings">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;id&quot;: &quot;uuid&quot;,
        &quot;timezone&quot;: &quot;America/Sao_Paulo&quot;,
        &quot;opening_time&quot;: &quot;08:00&quot;,
        &quot;closing_time&quot;: &quot;18:00&quot;,
        &quot;uses_commission&quot;: true,
        &quot;business_hours&quot;: [
            {
                &quot;weekday&quot;: 0,
                &quot;is_open&quot;: false,
                &quot;opening_time&quot;: null,
                &quot;closing_time&quot;: null
            },
            {
                &quot;weekday&quot;: 1,
                &quot;is_open&quot;: true,
                &quot;opening_time&quot;: &quot;08:00&quot;,
                &quot;closing_time&quot;: &quot;18:00&quot;
            },
            {
                &quot;weekday&quot;: 2,
                &quot;is_open&quot;: true,
                &quot;opening_time&quot;: &quot;08:00&quot;,
                &quot;closing_time&quot;: &quot;18:00&quot;
            },
            {
                &quot;weekday&quot;: 3,
                &quot;is_open&quot;: true,
                &quot;opening_time&quot;: &quot;08:00&quot;,
                &quot;closing_time&quot;: &quot;18:00&quot;
            },
            {
                &quot;weekday&quot;: 4,
                &quot;is_open&quot;: true,
                &quot;opening_time&quot;: &quot;08:00&quot;,
                &quot;closing_time&quot;: &quot;18:00&quot;
            },
            {
                &quot;weekday&quot;: 5,
                &quot;is_open&quot;: true,
                &quot;opening_time&quot;: &quot;08:00&quot;,
                &quot;closing_time&quot;: &quot;18:00&quot;
            },
            {
                &quot;weekday&quot;: 6,
                &quot;is_open&quot;: true,
                &quot;opening_time&quot;: &quot;08:00&quot;,
                &quot;closing_time&quot;: &quot;12:00&quot;
            }
        ]
    }
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-clinic-settings" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-clinic-settings"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-clinic-settings"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-clinic-settings" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-clinic-settings">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-clinic-settings" data-method="GET"
      data-path="api/v1/clinic/settings"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-clinic-settings', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-clinic-settings"
                    onclick="tryItOut('GETapi-v1-clinic-settings');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-clinic-settings"
                    onclick="cancelTryOut('GETapi-v1-clinic-settings');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-clinic-settings"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/clinic/settings</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-clinic-settings"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-clinic-settings"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-clinic-settings"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                    <h2 id="configuracoes-da-clinica-PUTapi-v1-clinic-settings">Atualizar configuração</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Atualiza a grade semanal, ou a janela padrão, e opcionalmente o fuso e o uso de comissão da clínica. Com o uso de comissão desligado, atendimento concluído deixa de gerar comissão. Agendamento futuro em aberto que cabia no funcionamento anterior e não cabe no novo — dia fechado ou janela encurtada — é marcado para revisão, e <code>flagged_for_review</code> diz quantos foram, por dia.</p>

<span id="example-requests-PUTapi-v1-clinic-settings">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PUT \
    "http://localhost/api/v1/clinic/settings" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"timezone\": \"America\\/Sao_Paulo\",
    \"uses_commission\": true,
    \"opening_time\": \"08:00\",
    \"closing_time\": \"18:00\",
    \"business_hours\": [
        {
            \"weekday\": 1,
            \"is_open\": true,
            \"opening_time\": null,
            \"closing_time\": null
        },
        {
            \"weekday\": 1,
            \"is_open\": true,
            \"opening_time\": \"08:00\",
            \"closing_time\": \"18:00\"
        },
        {
            \"weekday\": 2,
            \"is_open\": true,
            \"opening_time\": \"08:00\",
            \"closing_time\": \"18:00\"
        },
        {
            \"weekday\": 3,
            \"is_open\": true,
            \"opening_time\": \"08:00\",
            \"closing_time\": \"18:00\"
        },
        {
            \"weekday\": 4,
            \"is_open\": true,
            \"opening_time\": \"08:00\",
            \"closing_time\": \"18:00\"
        },
        {
            \"weekday\": 5,
            \"is_open\": true,
            \"opening_time\": \"08:00\",
            \"closing_time\": \"18:00\"
        },
        {
            \"weekday\": 6,
            \"is_open\": true,
            \"opening_time\": \"08:00\",
            \"closing_time\": \"12:00\"
        }
    ]
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/clinic/settings"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "timezone": "America\/Sao_Paulo",
    "uses_commission": true,
    "opening_time": "08:00",
    "closing_time": "18:00",
    "business_hours": [
        {
            "weekday": 1,
            "is_open": true,
            "opening_time": null,
            "closing_time": null
        },
        {
            "weekday": 1,
            "is_open": true,
            "opening_time": "08:00",
            "closing_time": "18:00"
        },
        {
            "weekday": 2,
            "is_open": true,
            "opening_time": "08:00",
            "closing_time": "18:00"
        },
        {
            "weekday": 3,
            "is_open": true,
            "opening_time": "08:00",
            "closing_time": "18:00"
        },
        {
            "weekday": 4,
            "is_open": true,
            "opening_time": "08:00",
            "closing_time": "18:00"
        },
        {
            "weekday": 5,
            "is_open": true,
            "opening_time": "08:00",
            "closing_time": "18:00"
        },
        {
            "weekday": 6,
            "is_open": true,
            "opening_time": "08:00",
            "closing_time": "12:00"
        }
    ]
};

fetch(url, {
    method: "PUT",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PUTapi-v1-clinic-settings">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;id&quot;: &quot;uuid&quot;,
        &quot;timezone&quot;: &quot;America/Sao_Paulo&quot;,
        &quot;opening_time&quot;: &quot;09:00&quot;,
        &quot;closing_time&quot;: &quot;19:00&quot;,
        &quot;uses_commission&quot;: true,
        &quot;business_hours&quot;: [
            {
                &quot;weekday&quot;: 0,
                &quot;is_open&quot;: false,
                &quot;opening_time&quot;: null,
                &quot;closing_time&quot;: null
            },
            {
                &quot;weekday&quot;: 1,
                &quot;is_open&quot;: true,
                &quot;opening_time&quot;: &quot;08:00&quot;,
                &quot;closing_time&quot;: &quot;18:00&quot;
            },
            {
                &quot;weekday&quot;: 2,
                &quot;is_open&quot;: true,
                &quot;opening_time&quot;: &quot;08:00&quot;,
                &quot;closing_time&quot;: &quot;18:00&quot;
            },
            {
                &quot;weekday&quot;: 3,
                &quot;is_open&quot;: true,
                &quot;opening_time&quot;: &quot;08:00&quot;,
                &quot;closing_time&quot;: &quot;18:00&quot;
            },
            {
                &quot;weekday&quot;: 4,
                &quot;is_open&quot;: true,
                &quot;opening_time&quot;: &quot;08:00&quot;,
                &quot;closing_time&quot;: &quot;18:00&quot;
            },
            {
                &quot;weekday&quot;: 5,
                &quot;is_open&quot;: true,
                &quot;opening_time&quot;: &quot;08:00&quot;,
                &quot;closing_time&quot;: &quot;18:00&quot;
            },
            {
                &quot;weekday&quot;: 6,
                &quot;is_open&quot;: true,
                &quot;opening_time&quot;: &quot;08:00&quot;,
                &quot;closing_time&quot;: &quot;12:00&quot;
            }
        ],
        &quot;flagged_for_review&quot;: [
            {
                &quot;weekday&quot;: 0,
                &quot;count&quot;: 3
            }
        ]
    }
}</code>
 </pre>
    </span>
<span id="execution-results-PUTapi-v1-clinic-settings" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PUTapi-v1-clinic-settings"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PUTapi-v1-clinic-settings"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PUTapi-v1-clinic-settings" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PUTapi-v1-clinic-settings">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PUTapi-v1-clinic-settings" data-method="PUT"
      data-path="api/v1/clinic/settings"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PUTapi-v1-clinic-settings', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PUTapi-v1-clinic-settings"
                    onclick="tryItOut('PUTapi-v1-clinic-settings');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PUTapi-v1-clinic-settings"
                    onclick="cancelTryOut('PUTapi-v1-clinic-settings');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PUTapi-v1-clinic-settings"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-darkblue">PUT</small>
            <b><code>api/v1/clinic/settings</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PUTapi-v1-clinic-settings"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PUTapi-v1-clinic-settings"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PUTapi-v1-clinic-settings"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>timezone</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="timezone"                data-endpoint="PUTapi-v1-clinic-settings"
               value="America/Sao_Paulo"
               data-component="body">
    <br>
<p>Fuso horário IANA da clínica (ex.: America/Sao_Paulo). Opcional. Must be a valid time zone, such as <code>Africa/Accra</code>. Example: <code>America/Sao_Paulo</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>uses_commission</code></b>&nbsp;&nbsp;
<small>boolean</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <label data-endpoint="PUTapi-v1-clinic-settings" style="display: none">
            <input type="radio" name="uses_commission"
                   value="true"
                   data-endpoint="PUTapi-v1-clinic-settings"
                   data-component="body"             >
            <code>true</code>
        </label>
        <label data-endpoint="PUTapi-v1-clinic-settings" style="display: none">
            <input type="radio" name="uses_commission"
                   value="false"
                   data-endpoint="PUTapi-v1-clinic-settings"
                   data-component="body"             >
            <code>false</code>
        </label>
    <br>
<p>Se a clínica remunera o profissional por comissão. Desligada, o atendimento concluído não gera comissão. Example: <code>true</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>opening_time</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="opening_time"                data-endpoint="PUTapi-v1-clinic-settings"
               value="08:00"
               data-component="body">
    <br>
<p>Horário de abertura no formato H:i, em intervalos de 30 minutos. This field is required when <code>business_hours</code> is not present. This field is required when <code>closing_time</code> is present. Must be a valid date in the format <code>H:i</code>. Example: <code>08:00</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>closing_time</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="closing_time"                data-endpoint="PUTapi-v1-clinic-settings"
               value="18:00"
               data-component="body">
    <br>
<p>Horário de fechamento no formato H:i, posterior à abertura. This field is required when <code>business_hours</code> is not present. This field is required when <code>opening_time</code> is present. Must be a valid date in the format <code>H:i</code>. Example: <code>18:00</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
        <details>
            <summary style="padding-bottom: 10px;">
                <b style="line-height: 2;"><code>business_hours</code></b>&nbsp;&nbsp;
<small>object[]</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
<br>
<p>Grade semanal completa: exatamente sete objetos, um por dia da semana (0 é domingo). Ao menos um dia precisa ser atendido. O campo value deve conter 7 itens.</p>
            </summary>
                                                <div style="margin-left: 14px; clear: unset;">
                        <b style="line-height: 2;"><code>weekday</code></b>&nbsp;&nbsp;
<small>integer</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="number" style="display: none"
               step="any"               name="business_hours.0.weekday"                data-endpoint="PUTapi-v1-clinic-settings"
               value="1"
               data-component="body">
    <br>
<p>Dia da semana, de 0 (domingo) a 6 (sábado), sem repetir. O campo value deve estar entre 0 e 6. Example: <code>1</code></p>
                    </div>
                                                                <div style="margin-left: 14px; clear: unset;">
                        <b style="line-height: 2;"><code>is_open</code></b>&nbsp;&nbsp;
<small>boolean</small>&nbsp;
 &nbsp;
 &nbsp;
                <label data-endpoint="PUTapi-v1-clinic-settings" style="display: none">
            <input type="radio" name="business_hours.0.is_open"
                   value="true"
                   data-endpoint="PUTapi-v1-clinic-settings"
                   data-component="body"             >
            <code>true</code>
        </label>
        <label data-endpoint="PUTapi-v1-clinic-settings" style="display: none">
            <input type="radio" name="business_hours.0.is_open"
                   value="false"
                   data-endpoint="PUTapi-v1-clinic-settings"
                   data-component="body"             >
            <code>false</code>
        </label>
    <br>
<p>Se a clínica atende nesse dia. Example: <code>true</code></p>
                    </div>
                                                                <div style="margin-left: 14px; clear: unset;">
                        <b style="line-height: 2;"><code>opening_time</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="business_hours.0.opening_time"                data-endpoint="PUTapi-v1-clinic-settings"
               value="08:00"
               data-component="body">
    <br>
<p>Abertura do dia no formato H:i, em intervalos de 30 minutos. Nulo em dia não atendido. This field is required when <code>business_hours.*.is_open</code> is <code>true</code>. Must be a valid date in the format <code>H:i</code>. Example: <code>08:00</code></p>
                    </div>
                                                                <div style="margin-left: 14px; clear: unset;">
                        <b style="line-height: 2;"><code>closing_time</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="business_hours.0.closing_time"                data-endpoint="PUTapi-v1-clinic-settings"
               value="18:00"
               data-component="body">
    <br>
<p>Fechamento do dia no formato H:i, posterior à abertura. Nulo em dia não atendido. This field is required when <code>business_hours.*.is_open</code> is <code>true</code>. Must be a valid date in the format <code>H:i</code>. Example: <code>18:00</code></p>
                    </div>
                                    </details>
        </div>
        </form>

                <h1 id="equipamentos">Equipamentos</h1>

    <p>Gestão de equipamentos da clínica</p>

                                <h2 id="equipamentos-GETapi-v1-equipment">Listar equipamentos</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna equipamentos da clínica com paginação e busca opcional</p>

<span id="example-requests-GETapi-v1-equipment">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/equipment" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/equipment"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-equipment">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-equipment" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-equipment"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-equipment"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-equipment" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-equipment">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-equipment" data-method="GET"
      data-path="api/v1/equipment"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-equipment', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-equipment"
                    onclick="tryItOut('GETapi-v1-equipment');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-equipment"
                    onclick="cancelTryOut('GETapi-v1-equipment');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-equipment"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/equipment</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-equipment"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-equipment"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-equipment"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                    <h2 id="equipamentos-POSTapi-v1-equipment">Criar equipamento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Cria novo equipamento na clínica</p>

<span id="example-requests-POSTapi-v1-equipment">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/equipment" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"name\": \"Laser CO2\",
    \"model\": \"FraxPro 2000\",
    \"serial_number\": \"SN-123456\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/equipment"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "name": "Laser CO2",
    "model": "FraxPro 2000",
    "serial_number": "SN-123456"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-equipment">
            <blockquote>
            <p>Example response (201):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-equipment" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-equipment"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-equipment"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-equipment" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-equipment">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-equipment" data-method="POST"
      data-path="api/v1/equipment"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-equipment', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-equipment"
                    onclick="tryItOut('POSTapi-v1-equipment');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-equipment"
                    onclick="cancelTryOut('POSTapi-v1-equipment');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-equipment"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/equipment</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-equipment"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-equipment"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-equipment"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="name"                data-endpoint="POSTapi-v1-equipment"
               value="Laser CO2"
               data-component="body">
    <br>
<p>Nome do equipamento (único por clínica). O campo value não pode ter mais de 255 caracteres. Example: <code>Laser CO2</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>model</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="model"                data-endpoint="POSTapi-v1-equipment"
               value="FraxPro 2000"
               data-component="body">
    <br>
<p>Modelo do equipamento. O campo value não pode ter mais de 255 caracteres. Example: <code>FraxPro 2000</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>serial_number</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="serial_number"                data-endpoint="POSTapi-v1-equipment"
               value="SN-123456"
               data-component="body">
    <br>
<p>Número de série do equipamento. O campo value não pode ter mais de 255 caracteres. Example: <code>SN-123456</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>room_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="room_id"                data-endpoint="POSTapi-v1-equipment"
               value=""
               data-component="body">
    <br>
<p>ID da sala onde o equipamento está alocado. O campo value deve ser um UUID válido.</p>
        </div>
        </form>

                    <h2 id="equipamentos-PUTapi-v1-equipment--equipment_id-">Atualizar equipamento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Atualiza dados do equipamento</p>

<span id="example-requests-PUTapi-v1-equipment--equipment_id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PUT \
    "http://localhost/api/v1/equipment/architecto" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"name\": \"Laser CO2\",
    \"model\": \"FraxPro 2000\",
    \"serial_number\": \"SN-123456\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/equipment/architecto"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "name": "Laser CO2",
    "model": "FraxPro 2000",
    "serial_number": "SN-123456"
};

fetch(url, {
    method: "PUT",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PUTapi-v1-equipment--equipment_id-">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-PUTapi-v1-equipment--equipment_id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PUTapi-v1-equipment--equipment_id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PUTapi-v1-equipment--equipment_id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PUTapi-v1-equipment--equipment_id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PUTapi-v1-equipment--equipment_id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PUTapi-v1-equipment--equipment_id-" data-method="PUT"
      data-path="api/v1/equipment/{equipment_id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PUTapi-v1-equipment--equipment_id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PUTapi-v1-equipment--equipment_id-"
                    onclick="tryItOut('PUTapi-v1-equipment--equipment_id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PUTapi-v1-equipment--equipment_id-"
                    onclick="cancelTryOut('PUTapi-v1-equipment--equipment_id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PUTapi-v1-equipment--equipment_id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-darkblue">PUT</small>
            <b><code>api/v1/equipment/{equipment_id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PUTapi-v1-equipment--equipment_id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PUTapi-v1-equipment--equipment_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PUTapi-v1-equipment--equipment_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>equipment_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="equipment_id"                data-endpoint="PUTapi-v1-equipment--equipment_id-"
               value="architecto"
               data-component="url">
    <br>
<p>The ID of the equipment. Example: <code>architecto</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="name"                data-endpoint="PUTapi-v1-equipment--equipment_id-"
               value="Laser CO2"
               data-component="body">
    <br>
<p>Nome do equipamento (único por clínica). O campo value não pode ter mais de 255 caracteres. Example: <code>Laser CO2</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>model</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="model"                data-endpoint="PUTapi-v1-equipment--equipment_id-"
               value="FraxPro 2000"
               data-component="body">
    <br>
<p>Modelo do equipamento. O campo value não pode ter mais de 255 caracteres. Example: <code>FraxPro 2000</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>serial_number</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="serial_number"                data-endpoint="PUTapi-v1-equipment--equipment_id-"
               value="SN-123456"
               data-component="body">
    <br>
<p>Número de série do equipamento. O campo value não pode ter mais de 255 caracteres. Example: <code>SN-123456</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>room_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="room_id"                data-endpoint="PUTapi-v1-equipment--equipment_id-"
               value=""
               data-component="body">
    <br>
<p>ID da sala onde o equipamento está alocado. O campo value deve ser um UUID válido.</p>
        </div>
        </form>

                    <h2 id="equipamentos-DELETEapi-v1-equipment--equipment_id-">Inativar equipamento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Inativa o equipamento (marca is_active=false)</p>

<span id="example-requests-DELETEapi-v1-equipment--equipment_id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request DELETE \
    "http://localhost/api/v1/equipment/architecto" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/equipment/architecto"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "DELETE",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-DELETEapi-v1-equipment--equipment_id-">
            <blockquote>
            <p>Example response (204):</p>
        </blockquote>
                <pre>
<code>Empty response</code>
 </pre>
    </span>
<span id="execution-results-DELETEapi-v1-equipment--equipment_id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-DELETEapi-v1-equipment--equipment_id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-DELETEapi-v1-equipment--equipment_id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-DELETEapi-v1-equipment--equipment_id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-DELETEapi-v1-equipment--equipment_id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-DELETEapi-v1-equipment--equipment_id-" data-method="DELETE"
      data-path="api/v1/equipment/{equipment_id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('DELETEapi-v1-equipment--equipment_id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-DELETEapi-v1-equipment--equipment_id-"
                    onclick="tryItOut('DELETEapi-v1-equipment--equipment_id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-DELETEapi-v1-equipment--equipment_id-"
                    onclick="cancelTryOut('DELETEapi-v1-equipment--equipment_id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-DELETEapi-v1-equipment--equipment_id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-red">DELETE</small>
            <b><code>api/v1/equipment/{equipment_id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="DELETEapi-v1-equipment--equipment_id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="DELETEapi-v1-equipment--equipment_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="DELETEapi-v1-equipment--equipment_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>equipment_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="equipment_id"                data-endpoint="DELETEapi-v1-equipment--equipment_id-"
               value="architecto"
               data-component="url">
    <br>
<p>The ID of the equipment. Example: <code>architecto</code></p>
            </div>
                    </form>

                <h1 id="financeiro">Financeiro</h1>

    <p>Endpoints do módulo financeiro</p>

                                <h2 id="financeiro-GETapi-v1-commissions">Listar comissões</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Lista comissões com filtro por profissional e período (mês corrente por padrão). O profissional recebe sempre apenas as próprias comissões</p>

<span id="example-requests-GETapi-v1-commissions">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/commissions?period=2026-05&amp;professional_id=01900000-0000-7000-8000-000000000002" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/commissions"
);

const params = {
    "period": "2026-05",
    "professional_id": "01900000-0000-7000-8000-000000000002",
};
Object.keys(params)
    .forEach(key =&gt; url.searchParams.append(key, params[key]));

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-commissions">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: [],
    &quot;meta&quot;: {
        &quot;period&quot;: &quot;YYYY-MM&quot;,
        &quot;total_amount&quot;: 0,
        &quot;commissions_count&quot;: 0,
        &quot;period_status&quot;: &quot;open&quot;,
        &quot;paid_at&quot;: null,
        &quot;uses_commission&quot;: true
    }
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-commissions" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-commissions"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-commissions"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-commissions" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-commissions">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-commissions" data-method="GET"
      data-path="api/v1/commissions"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-commissions', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-commissions"
                    onclick="tryItOut('GETapi-v1-commissions');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-commissions"
                    onclick="cancelTryOut('GETapi-v1-commissions');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-commissions"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/commissions</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-commissions"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-commissions"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-commissions"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Query Parameters</b></h4>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>period</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="period"                data-endpoint="GETapi-v1-commissions"
               value="2026-05"
               data-component="query">
    <br>
<p>Filtra as comissões pelo período de competência (YYYY-MM). Example: <code>2026-05</code></p>
            </div>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>professional_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="professional_id"                data-endpoint="GETapi-v1-commissions"
               value="01900000-0000-7000-8000-000000000002"
               data-component="query">
    <br>
<p>Filtra por profissional. Ignorado para o papel professional, que recebe sempre apenas as próprias comissões. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000002</code></p>
            </div>
                </form>

                    <h2 id="financeiro-GETapi-v1-financial-summary">Resumo financeiro</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna faturamento bruto, comissões (total, pagas e em aberto) e lucro líquido do período. Com professional_id, o resumo inteiro descreve apenas aquele profissional</p>

<span id="example-requests-GETapi-v1-financial-summary">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/financial/summary?period=2026-05&amp;professional_id=01900000-0000-7000-8000-000000000002" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/financial/summary"
);

const params = {
    "period": "2026-05",
    "professional_id": "01900000-0000-7000-8000-000000000002",
};
Object.keys(params)
    .forEach(key =&gt; url.searchParams.append(key, params[key]));

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-financial-summary">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;period&quot;: &quot;YYYY-MM&quot;,
        &quot;gross_revenue&quot;: 0,
        &quot;total_commissions&quot;: 0,
        &quot;paid_commissions&quot;: 0,
        &quot;open_commissions&quot;: 0,
        &quot;net_profit&quot;: 0,
        &quot;uses_commission&quot;: true
    }
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-financial-summary" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-financial-summary"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-financial-summary"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-financial-summary" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-financial-summary">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-financial-summary" data-method="GET"
      data-path="api/v1/financial/summary"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-financial-summary', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-financial-summary"
                    onclick="tryItOut('GETapi-v1-financial-summary');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-financial-summary"
                    onclick="cancelTryOut('GETapi-v1-financial-summary');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-financial-summary"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/financial/summary</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-financial-summary"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-financial-summary"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-financial-summary"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Query Parameters</b></h4>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>period</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="period"                data-endpoint="GETapi-v1-financial-summary"
               value="2026-05"
               data-component="query">
    <br>
<p>Período de competência do resumo (YYYY-MM). Assume o mês corrente quando ausente. Example: <code>2026-05</code></p>
            </div>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>professional_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="professional_id"                data-endpoint="GETapi-v1-financial-summary"
               value="01900000-0000-7000-8000-000000000002"
               data-component="query">
    <br>
<p>Restringe o resumo inteiro a um profissional. Ausente, o resumo é o da clínica toda. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000002</code></p>
            </div>
                </form>

                    <h2 id="financeiro-GETapi-v1-financial-revenue-daily">Faturamento diário</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Faturamento por dia do período, com um item por dia do mês: dia sem atendimento concluído vem com valor zero</p>

<span id="example-requests-GETapi-v1-financial-revenue-daily">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/financial/revenue-daily?period=2026-05&amp;professional_id=01900000-0000-7000-8000-000000000002" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/financial/revenue-daily"
);

const params = {
    "period": "2026-05",
    "professional_id": "01900000-0000-7000-8000-000000000002",
};
Object.keys(params)
    .forEach(key =&gt; url.searchParams.append(key, params[key]));

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-financial-revenue-daily">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: [
        {
            &quot;date&quot;: &quot;2026-05-01&quot;,
            &quot;revenue&quot;: 0
        }
    ]
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-financial-revenue-daily" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-financial-revenue-daily"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-financial-revenue-daily"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-financial-revenue-daily" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-financial-revenue-daily">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-financial-revenue-daily" data-method="GET"
      data-path="api/v1/financial/revenue-daily"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-financial-revenue-daily', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-financial-revenue-daily"
                    onclick="tryItOut('GETapi-v1-financial-revenue-daily');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-financial-revenue-daily"
                    onclick="cancelTryOut('GETapi-v1-financial-revenue-daily');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-financial-revenue-daily"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/financial/revenue-daily</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-financial-revenue-daily"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-financial-revenue-daily"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-financial-revenue-daily"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Query Parameters</b></h4>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>period</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="period"                data-endpoint="GETapi-v1-financial-revenue-daily"
               value="2026-05"
               data-component="query">
    <br>
<p>Período de competência (YYYY-MM). Assume o mês corrente quando ausente. Example: <code>2026-05</code></p>
            </div>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>professional_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="professional_id"                data-endpoint="GETapi-v1-financial-revenue-daily"
               value="01900000-0000-7000-8000-000000000002"
               data-component="query">
    <br>
<p>Restringe o relatório a um profissional. Ausente, descreve a clínica toda. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000002</code></p>
            </div>
                </form>

                    <h2 id="financeiro-GETapi-v1-financial-revenue-by-procedure">Faturamento por procedimento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Faturamento agrupado por procedimento no período, com nome, valor e quantidade de atendimentos, do maior valor para o menor. is_deleted marca o procedimento já excluído do catálogo, que continua no relatório para o total fechar com o faturamento bruto</p>

<span id="example-requests-GETapi-v1-financial-revenue-by-procedure">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/financial/revenue-by-procedure?period=2026-05&amp;professional_id=01900000-0000-7000-8000-000000000002" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/financial/revenue-by-procedure"
);

const params = {
    "period": "2026-05",
    "professional_id": "01900000-0000-7000-8000-000000000002",
};
Object.keys(params)
    .forEach(key =&gt; url.searchParams.append(key, params[key]));

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-financial-revenue-by-procedure">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: [
        {
            &quot;procedure_id&quot;: &quot;01900000-0000-7000-8000-000000000003&quot;,
            &quot;name&quot;: &quot;Limpeza de pele&quot;,
            &quot;is_deleted&quot;: false,
            &quot;revenue&quot;: 1200,
            &quot;appointments_count&quot;: 4
        }
    ]
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-financial-revenue-by-procedure" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-financial-revenue-by-procedure"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-financial-revenue-by-procedure"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-financial-revenue-by-procedure" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-financial-revenue-by-procedure">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-financial-revenue-by-procedure" data-method="GET"
      data-path="api/v1/financial/revenue-by-procedure"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-financial-revenue-by-procedure', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-financial-revenue-by-procedure"
                    onclick="tryItOut('GETapi-v1-financial-revenue-by-procedure');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-financial-revenue-by-procedure"
                    onclick="cancelTryOut('GETapi-v1-financial-revenue-by-procedure');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-financial-revenue-by-procedure"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/financial/revenue-by-procedure</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-financial-revenue-by-procedure"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-financial-revenue-by-procedure"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-financial-revenue-by-procedure"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Query Parameters</b></h4>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>period</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="period"                data-endpoint="GETapi-v1-financial-revenue-by-procedure"
               value="2026-05"
               data-component="query">
    <br>
<p>Período de competência (YYYY-MM). Assume o mês corrente quando ausente. Example: <code>2026-05</code></p>
            </div>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>professional_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="professional_id"                data-endpoint="GETapi-v1-financial-revenue-by-procedure"
               value="01900000-0000-7000-8000-000000000002"
               data-component="query">
    <br>
<p>Restringe o relatório a um profissional. Ausente, descreve a clínica toda. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000002</code></p>
            </div>
                </form>

                    <h2 id="financeiro-GETapi-v1-financial-export">Exportar relatório financeiro</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Baixa o relatório do período em CSV, com o resumo, o extrato de comissões e o faturamento por dia e por procedimento. Respeita o filtro de profissional e exige a mesma permissão da visão de gestão</p>

<span id="example-requests-GETapi-v1-financial-export">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/financial/export?period=2026-05&amp;professional_id=01900000-0000-7000-8000-000000000002" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/financial/export"
);

const params = {
    "period": "2026-05",
    "professional_id": "01900000-0000-7000-8000-000000000002",
};
Object.keys(params)
    .forEach(key =&gt; url.searchParams.append(key, params[key]));

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-financial-export">
            <blockquote>
            <p>Example response (200, text/csv; charset=utf-8, com BOM UTF-8 e ponto e vírgula como separador, entregue como anexo em relatorio-financeiro-AAAA-MM.csv):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">Relat&oacute;rio financeiro
Compet&ecirc;ncia;05/2026
Profissional;Todos
</code>
 </pre>
            <blockquote>
            <p>Example response (403):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;FORBIDDEN&quot;,
    &quot;message&quot;: &quot;Acesso negado.&quot;
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-financial-export" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-financial-export"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-financial-export"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-financial-export" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-financial-export">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-financial-export" data-method="GET"
      data-path="api/v1/financial/export"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-financial-export', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-financial-export"
                    onclick="tryItOut('GETapi-v1-financial-export');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-financial-export"
                    onclick="cancelTryOut('GETapi-v1-financial-export');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-financial-export"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/financial/export</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-financial-export"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-financial-export"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-financial-export"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Query Parameters</b></h4>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>period</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="period"                data-endpoint="GETapi-v1-financial-export"
               value="2026-05"
               data-component="query">
    <br>
<p>Período de competência (YYYY-MM). Assume o mês corrente quando ausente. Example: <code>2026-05</code></p>
            </div>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>professional_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="professional_id"                data-endpoint="GETapi-v1-financial-export"
               value="01900000-0000-7000-8000-000000000002"
               data-component="query">
    <br>
<p>Restringe o relatório a um profissional. Ausente, descreve a clínica toda. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000002</code></p>
            </div>
                </form>

                    <h2 id="financeiro-POSTapi-v1-commissions-close">Fechar período</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Marca como pagas apenas as comissões ainda em aberto do período, de forma irreversível; as já pagas não são alteradas, então um período pode ser fechado mais de uma vez conforme recebe novos lançamentos. Recusa com 422 quando a clínica não trabalha com comissão ou quando o período não tem nenhuma comissão em aberto.</p>

<span id="example-requests-POSTapi-v1-commissions-close">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/commissions/close" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"period\": \"2026-05\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/commissions/close"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "period": "2026-05"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-commissions-close">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;total_commissions&quot;: 0,
        &quot;total_amount&quot;: 0,
        &quot;professionals_count&quot;: 0
    }
}</code>
 </pre>
            <blockquote>
            <p>Example response (422):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;VALIDATION_ERROR&quot;,
    &quot;message&quot;: &quot;Os dados fornecidos s&atilde;o inv&aacute;lidos.&quot;,
    &quot;details&quot;: {
        &quot;period&quot;: [
            &quot;Esta cl&iacute;nica n&atilde;o trabalha com comiss&atilde;o.&quot;
        ]
    }
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-commissions-close" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-commissions-close"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-commissions-close"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-commissions-close" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-commissions-close">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-commissions-close" data-method="POST"
      data-path="api/v1/commissions/close"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-commissions-close', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-commissions-close"
                    onclick="tryItOut('POSTapi-v1-commissions-close');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-commissions-close"
                    onclick="cancelTryOut('POSTapi-v1-commissions-close');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-commissions-close"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/commissions/close</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-commissions-close"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-commissions-close"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-commissions-close"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>period</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="period"                data-endpoint="POSTapi-v1-commissions-close"
               value="2026-05"
               data-component="body">
    <br>
<p>Período no formato YYYY-MM a ser fechado. Example: <code>2026-05</code></p>
        </div>
        </form>

                <h1 id="onboarding">Onboarding</h1>

    <p>Cadastro da clínica a partir do link do convite</p>

                                <h2 id="onboarding-POSTapi-v1-onboarding-session">Abrir convite</h2>

<p>
</p>

<p>Troca o link do convite por uma sessão e informa o passo atual do cadastro</p>

<span id="example-requests-POSTapi-v1-onboarding-session">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/onboarding/session" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"token\": \"architecto\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/onboarding/session"
);

const headers = {
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "token": "architecto"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-onboarding-session">
</span>
<span id="execution-results-POSTapi-v1-onboarding-session" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-onboarding-session"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-onboarding-session"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-onboarding-session" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-onboarding-session">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-onboarding-session" data-method="POST"
      data-path="api/v1/onboarding/session"
      data-authed="0"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-onboarding-session', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-onboarding-session"
                    onclick="tryItOut('POSTapi-v1-onboarding-session');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-onboarding-session"
                    onclick="cancelTryOut('POSTapi-v1-onboarding-session');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-onboarding-session"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/onboarding/session</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-onboarding-session"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-onboarding-session"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>token</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="token"                data-endpoint="POSTapi-v1-onboarding-session"
               value="architecto"
               data-component="body">
    <br>
<p>Example: <code>architecto</code></p>
        </div>
        </form>

                    <h2 id="onboarding-POSTapi-v1-onboarding-resend">Reenviar convite</h2>

<p>
</p>

<p>Emite um link novo para o owner cujo cadastro não foi concluído</p>

<span id="example-requests-POSTapi-v1-onboarding-resend">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/onboarding/resend" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"email\": \"dono@clinica.com.br\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/onboarding/resend"
);

const headers = {
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "email": "dono@clinica.com.br"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-onboarding-resend">
</span>
<span id="execution-results-POSTapi-v1-onboarding-resend" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-onboarding-resend"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-onboarding-resend"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-onboarding-resend" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-onboarding-resend">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-onboarding-resend" data-method="POST"
      data-path="api/v1/onboarding/resend"
      data-authed="0"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-onboarding-resend', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-onboarding-resend"
                    onclick="tryItOut('POSTapi-v1-onboarding-resend');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-onboarding-resend"
                    onclick="cancelTryOut('POSTapi-v1-onboarding-resend');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-onboarding-resend"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/onboarding/resend</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-onboarding-resend"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-onboarding-resend"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>email</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="email"                data-endpoint="POSTapi-v1-onboarding-resend"
               value="dono@clinica.com.br"
               data-component="body">
    <br>
<p>E-mail do owner que pediu um link novo. O campo value deve ser um e-mail válido. O campo value não pode ter mais de 255 caracteres. Example: <code>dono@clinica.com.br</code></p>
        </div>
        </form>

                    <h2 id="onboarding-POSTapi-v1-onboarding-password">Definir senha</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Primeiro passo do cadastro: a senha do owner</p>

<span id="example-requests-POSTapi-v1-onboarding-password">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/onboarding/password" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"password\": \"SenhaForte@123\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/onboarding/password"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "password": "SenhaForte@123"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-onboarding-password">
</span>
<span id="execution-results-POSTapi-v1-onboarding-password" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-onboarding-password"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-onboarding-password"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-onboarding-password" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-onboarding-password">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-onboarding-password" data-method="POST"
      data-path="api/v1/onboarding/password"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-onboarding-password', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-onboarding-password"
                    onclick="tryItOut('POSTapi-v1-onboarding-password');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-onboarding-password"
                    onclick="cancelTryOut('POSTapi-v1-onboarding-password');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-onboarding-password"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/onboarding/password</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-onboarding-password"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-onboarding-password"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-onboarding-password"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>password</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="password"                data-endpoint="POSTapi-v1-onboarding-password"
               value="SenhaForte@123"
               data-component="body">
    <br>
<p>Senha do owner: mínimo 8 caracteres, com maiúscula, minúscula, número e símbolo. Example: <code>SenhaForte@123</code></p>
        </div>
        </form>

                    <h2 id="onboarding-POSTapi-v1-onboarding-profile">Dados do owner</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Segundo passo: nome, CPF e telefone de quem opera a clínica</p>

<span id="example-requests-POSTapi-v1-onboarding-profile">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/onboarding/profile" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"name\": \"Ana Ribeiro\",
    \"cpf\": \"529.982.247-25\",
    \"phone\": \"(11) 98888-7777\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/onboarding/profile"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "name": "Ana Ribeiro",
    "cpf": "529.982.247-25",
    "phone": "(11) 98888-7777"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-onboarding-profile">
</span>
<span id="execution-results-POSTapi-v1-onboarding-profile" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-onboarding-profile"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-onboarding-profile"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-onboarding-profile" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-onboarding-profile">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-onboarding-profile" data-method="POST"
      data-path="api/v1/onboarding/profile"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-onboarding-profile', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-onboarding-profile"
                    onclick="tryItOut('POSTapi-v1-onboarding-profile');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-onboarding-profile"
                    onclick="cancelTryOut('POSTapi-v1-onboarding-profile');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-onboarding-profile"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/onboarding/profile</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-onboarding-profile"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-onboarding-profile"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-onboarding-profile"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="name"                data-endpoint="POSTapi-v1-onboarding-profile"
               value="Ana Ribeiro"
               data-component="body">
    <br>
<p>Nome completo do owner. O campo value não pode ter mais de 255 caracteres. Example: <code>Ana Ribeiro</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>cpf</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="cpf"                data-endpoint="POSTapi-v1-onboarding-profile"
               value="529.982.247-25"
               data-component="body">
    <br>
<p>CPF do owner, com ou sem máscara. O campo value não pode ter mais de 14 caracteres. Example: <code>529.982.247-25</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>phone</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="phone"                data-endpoint="POSTapi-v1-onboarding-profile"
               value="(11) 98888-7777"
               data-component="body">
    <br>
<p>Telefone de contato do owner. O campo value não pode ter mais de 20 caracteres. Example: <code>(11) 98888-7777</code></p>
        </div>
        </form>

                    <h2 id="onboarding-POSTapi-v1-onboarding-clinic">Dados da clínica</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Terceiro passo: razão social, telefone e endereço</p>

<span id="example-requests-POSTapi-v1-onboarding-clinic">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/onboarding/clinic" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"legal_name\": \"Luxclin Estética Ltda\",
    \"phone\": \"(11) 3333-4444\",
    \"zip_code\": \"01310-100\",
    \"street\": \"Avenida Paulista\",
    \"number\": \"1000\",
    \"complement\": \"Sala 42\",
    \"district\": \"Bela Vista\",
    \"city\": \"São Paulo\",
    \"state\": \"SP\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/onboarding/clinic"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "legal_name": "Luxclin Estética Ltda",
    "phone": "(11) 3333-4444",
    "zip_code": "01310-100",
    "street": "Avenida Paulista",
    "number": "1000",
    "complement": "Sala 42",
    "district": "Bela Vista",
    "city": "São Paulo",
    "state": "SP"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-onboarding-clinic">
</span>
<span id="execution-results-POSTapi-v1-onboarding-clinic" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-onboarding-clinic"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-onboarding-clinic"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-onboarding-clinic" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-onboarding-clinic">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-onboarding-clinic" data-method="POST"
      data-path="api/v1/onboarding/clinic"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-onboarding-clinic', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-onboarding-clinic"
                    onclick="tryItOut('POSTapi-v1-onboarding-clinic');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-onboarding-clinic"
                    onclick="cancelTryOut('POSTapi-v1-onboarding-clinic');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-onboarding-clinic"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/onboarding/clinic</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-onboarding-clinic"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-onboarding-clinic"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-onboarding-clinic"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>legal_name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="legal_name"                data-endpoint="POSTapi-v1-onboarding-clinic"
               value="Luxclin Estética Ltda"
               data-component="body">
    <br>
<p>Razão social da clínica. O campo value não pode ter mais de 255 caracteres. Example: <code>Luxclin Estética Ltda</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>phone</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="phone"                data-endpoint="POSTapi-v1-onboarding-clinic"
               value="(11) 3333-4444"
               data-component="body">
    <br>
<p>Telefone da clínica. O campo value não pode ter mais de 20 caracteres. Example: <code>(11) 3333-4444</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>zip_code</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="zip_code"                data-endpoint="POSTapi-v1-onboarding-clinic"
               value="01310-100"
               data-component="body">
    <br>
<p>CEP, com ou sem hífen. Must match the regex /^\d{5}-?\d{3}$/. Example: <code>01310-100</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>street</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="street"                data-endpoint="POSTapi-v1-onboarding-clinic"
               value="Avenida Paulista"
               data-component="body">
    <br>
<p>Logradouro. O campo value não pode ter mais de 255 caracteres. Example: <code>Avenida Paulista</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>number</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="number"                data-endpoint="POSTapi-v1-onboarding-clinic"
               value="1000"
               data-component="body">
    <br>
<p>Número. O campo value não pode ter mais de 20 caracteres. Example: <code>1000</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>complement</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="complement"                data-endpoint="POSTapi-v1-onboarding-clinic"
               value="Sala 42"
               data-component="body">
    <br>
<p>Complemento. Opcional. O campo value não pode ter mais de 255 caracteres. Example: <code>Sala 42</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>district</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="district"                data-endpoint="POSTapi-v1-onboarding-clinic"
               value="Bela Vista"
               data-component="body">
    <br>
<p>Bairro. O campo value não pode ter mais de 255 caracteres. Example: <code>Bela Vista</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>city</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="city"                data-endpoint="POSTapi-v1-onboarding-clinic"
               value="São Paulo"
               data-component="body">
    <br>
<p>Cidade. O campo value não pode ter mais de 255 caracteres. Example: <code>São Paulo</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>state</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="state"                data-endpoint="POSTapi-v1-onboarding-clinic"
               value="SP"
               data-component="body">
    <br>
<p>UF, com duas letras. Example: <code>SP</code></p>
        </div>
        </form>

                    <h2 id="onboarding-POSTapi-v1-onboarding-preferences">Preferências</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Último passo: fuso, janela de funcionamento e remuneração por comissão</p>

<span id="example-requests-POSTapi-v1-onboarding-preferences">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/onboarding/preferences" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"timezone\": \"America\\/Sao_Paulo\",
    \"opening_time\": \"08:00\",
    \"closing_time\": \"18:00\",
    \"uses_commission\": true
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/onboarding/preferences"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "timezone": "America\/Sao_Paulo",
    "opening_time": "08:00",
    "closing_time": "18:00",
    "uses_commission": true
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-onboarding-preferences">
</span>
<span id="execution-results-POSTapi-v1-onboarding-preferences" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-onboarding-preferences"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-onboarding-preferences"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-onboarding-preferences" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-onboarding-preferences">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-onboarding-preferences" data-method="POST"
      data-path="api/v1/onboarding/preferences"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-onboarding-preferences', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-onboarding-preferences"
                    onclick="tryItOut('POSTapi-v1-onboarding-preferences');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-onboarding-preferences"
                    onclick="cancelTryOut('POSTapi-v1-onboarding-preferences');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-onboarding-preferences"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/onboarding/preferences</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-onboarding-preferences"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-onboarding-preferences"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-onboarding-preferences"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>timezone</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="timezone"                data-endpoint="POSTapi-v1-onboarding-preferences"
               value="America/Sao_Paulo"
               data-component="body">
    <br>
<p>Fuso horário IANA da clínica. Must be a valid time zone, such as <code>Africa/Accra</code>. Example: <code>America/Sao_Paulo</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>opening_time</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="opening_time"                data-endpoint="POSTapi-v1-onboarding-preferences"
               value="08:00"
               data-component="body">
    <br>
<p>Horário de abertura no formato H:i, em intervalos de 30 minutos. Must be a valid date in the format <code>H:i</code>. Example: <code>08:00</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>closing_time</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="closing_time"                data-endpoint="POSTapi-v1-onboarding-preferences"
               value="18:00"
               data-component="body">
    <br>
<p>Horário de fechamento no formato H:i, posterior à abertura. Must be a valid date in the format <code>H:i</code>. Example: <code>18:00</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>uses_commission</code></b>&nbsp;&nbsp;
<small>boolean</small>&nbsp;
 &nbsp;
 &nbsp;
                <label data-endpoint="POSTapi-v1-onboarding-preferences" style="display: none">
            <input type="radio" name="uses_commission"
                   value="true"
                   data-endpoint="POSTapi-v1-onboarding-preferences"
                   data-component="body"             >
            <code>true</code>
        </label>
        <label data-endpoint="POSTapi-v1-onboarding-preferences" style="display: none">
            <input type="radio" name="uses_commission"
                   value="false"
                   data-endpoint="POSTapi-v1-onboarding-preferences"
                   data-component="body"             >
            <code>false</code>
        </label>
    <br>
<p>Se a clínica remunera o profissional por comissão. Example: <code>true</code></p>
        </div>
        </form>

                <h1 id="painel">Painel</h1>

    <p>Indicadores consolidados da operação da clínica</p>

                                <h2 id="painel-GETapi-v1-dashboard">Painel administrativo</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Indicadores operacionais da clínica autenticada, com dia e mês no fuso da própria clínica. O total do dia soma todos os status, inclusive cancelados e faltas, e by_status traz todos os casos, zerados quando não houve ocorrência. inactive_resources lista sala, equipamento ou procedimento desativado que ainda tem atendimento marcado. Faturamento não vem por aqui: sai dos endpoints do módulo financeiro, que têm gate de permissão próprio</p>

<span id="example-requests-GETapi-v1-dashboard">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/dashboard" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/dashboard"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-dashboard">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;today&quot;: {
            &quot;date&quot;: &quot;2026-08-28&quot;,
            &quot;total&quot;: 7,
            &quot;by_status&quot;: {
                &quot;pending&quot;: 1,
                &quot;confirmed&quot;: 3,
                &quot;in_progress&quot;: 0,
                &quot;completed&quot;: 2,
                &quot;cancelled&quot;: 1,
                &quot;no_show&quot;: 0
            }
        },
        &quot;month&quot;: {
            &quot;period&quot;: &quot;2026-08&quot;,
            &quot;procedures_completed&quot;: 34
        },
        &quot;inactive_resources&quot;: [
            {
                &quot;type&quot;: &quot;room&quot;,
                &quot;id&quot;: &quot;01900000-0000-7000-8000-000000000003&quot;,
                &quot;name&quot;: &quot;Sala 2&quot;
            }
        ]
    }
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-dashboard" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-dashboard"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-dashboard"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-dashboard" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-dashboard">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-dashboard" data-method="GET"
      data-path="api/v1/dashboard"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-dashboard', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-dashboard"
                    onclick="tryItOut('GETapi-v1-dashboard');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-dashboard"
                    onclick="cancelTryOut('GETapi-v1-dashboard');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-dashboard"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/dashboard</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-dashboard"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-dashboard"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-dashboard"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                    <h2 id="painel-GETapi-v1-dashboard-professional">Painel do profissional</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Indicadores do próprio profissional autenticado, com dia e mês no fuso da clínica. Não recebe parâmetro: os números são sempre de quem chama, nunca de um colega. O total do dia soma todos os status, inclusive cancelados e faltas, e by_status traz todos os casos, zerados quando não houve ocorrência. upcoming lista os próximos cinco atendimentos ainda em aberto a partir de agora, sem se limitar ao dia de hoje, e cliente ou procedimento removido depois do agendamento vem nulo. Faturamento não vem por aqui: sai dos endpoints do módulo financeiro, que têm gate de permissão próprio</p>

<span id="example-requests-GETapi-v1-dashboard-professional">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/dashboard/professional" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/dashboard/professional"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-dashboard-professional">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;today&quot;: {
            &quot;date&quot;: &quot;2026-08-31&quot;,
            &quot;total&quot;: 6,
            &quot;by_status&quot;: {
                &quot;pending&quot;: 1,
                &quot;confirmed&quot;: 3,
                &quot;in_progress&quot;: 1,
                &quot;completed&quot;: 1,
                &quot;cancelled&quot;: 0,
                &quot;no_show&quot;: 0
            }
        },
        &quot;upcoming&quot;: [
            {
                &quot;id&quot;: &quot;01900000-0000-7000-8000-000000000010&quot;,
                &quot;starts_at&quot;: &quot;2026-08-31T17:00:00.000000Z&quot;,
                &quot;ends_at&quot;: &quot;2026-08-31T18:00:00.000000Z&quot;,
                &quot;status&quot;: &quot;confirmed&quot;,
                &quot;client&quot;: {
                    &quot;id&quot;: &quot;01900000-0000-7000-8000-000000000020&quot;,
                    &quot;name&quot;: &quot;Maria Silva&quot;
                },
                &quot;procedure&quot;: {
                    &quot;id&quot;: &quot;01900000-0000-7000-8000-000000000030&quot;,
                    &quot;name&quot;: &quot;Limpeza de pele&quot;
                }
            }
        ],
        &quot;month&quot;: {
            &quot;period&quot;: &quot;2026-08&quot;,
            &quot;procedures_completed&quot;: 42
        }
    }
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-dashboard-professional" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-dashboard-professional"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-dashboard-professional"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-dashboard-professional" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-dashboard-professional">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-dashboard-professional" data-method="GET"
      data-path="api/v1/dashboard/professional"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-dashboard-professional', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-dashboard-professional"
                    onclick="tryItOut('GETapi-v1-dashboard-professional');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-dashboard-professional"
                    onclick="cancelTryOut('GETapi-v1-dashboard-professional');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-dashboard-professional"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/dashboard/professional</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-dashboard-professional"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-dashboard-professional"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-dashboard-professional"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                <h1 id="portal-do-cliente">Portal do Cliente</h1>

    <p>Endpoints do portal self-service do paciente</p>

                                <h2 id="portal-do-cliente-POSTapi-v1-portal-register">Registro do cliente</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Cria conta do paciente no portal, vinculando ao CPF existente ou criando novo cadastro</p>

<span id="example-requests-POSTapi-v1-portal-register">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/portal/register" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"name\": \"Maria Souza\",
    \"email\": \"maria.souza@email.com\",
    \"password\": \"Senha@2026\",
    \"cpf\": \"123.456.789-00\",
    \"phone\": \"(48) 99999-9999\",
    \"clinic_id\": \"01900000-0000-7000-8000-000000000001\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/portal/register"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "name": "Maria Souza",
    "email": "maria.souza@email.com",
    "password": "Senha@2026",
    "cpf": "123.456.789-00",
    "phone": "(48) 99999-9999",
    "clinic_id": "01900000-0000-7000-8000-000000000001"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-portal-register">
            <blockquote>
            <p>Example response (201):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;access_token&quot;: &quot;string&quot;,
        &quot;refresh_token&quot;: &quot;string&quot;
    }
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-portal-register" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-portal-register"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-portal-register"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-portal-register" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-portal-register">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-portal-register" data-method="POST"
      data-path="api/v1/portal/register"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-portal-register', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-portal-register"
                    onclick="tryItOut('POSTapi-v1-portal-register');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-portal-register"
                    onclick="cancelTryOut('POSTapi-v1-portal-register');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-portal-register"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/portal/register</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-portal-register"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-portal-register"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-portal-register"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="name"                data-endpoint="POSTapi-v1-portal-register"
               value="Maria Souza"
               data-component="body">
    <br>
<p>Nome completo do cliente/paciente. O campo value não pode ter mais de 255 caracteres. Example: <code>Maria Souza</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>email</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="email"                data-endpoint="POSTapi-v1-portal-register"
               value="maria.souza@email.com"
               data-component="body">
    <br>
<p>E-mail único do cliente para acesso ao portal. O campo value deve ser um e-mail válido. O campo value não pode ter mais de 255 caracteres. Example: <code>maria.souza@email.com</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>password</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="password"                data-endpoint="POSTapi-v1-portal-register"
               value="Senha@2026"
               data-component="body">
    <br>
<p>Senha: mínimo 8 caracteres, com maiúscula, minúscula, número e símbolo. Example: <code>Senha@2026</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>cpf</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="cpf"                data-endpoint="POSTapi-v1-portal-register"
               value="123.456.789-00"
               data-component="body">
    <br>
<p>CPF do cliente (formato 000.000.000-00). Se já houver cadastro com este CPF na clínica, a conta será vinculada. O campo value não pode ter mais de 14 caracteres. Example: <code>123.456.789-00</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>phone</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="phone"                data-endpoint="POSTapi-v1-portal-register"
               value="(48) 99999-9999"
               data-component="body">
    <br>
<p>Telefone/WhatsApp do cliente (opcional). O campo value não pode ter mais de 20 caracteres. Example: <code>(48) 99999-9999</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>clinic_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="clinic_id"                data-endpoint="POSTapi-v1-portal-register"
               value="01900000-0000-7000-8000-000000000001"
               data-component="body">
    <br>
<p>UUID da clínica à qual o cliente pertence. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000001</code></p>
        </div>
        </form>

                    <h2 id="portal-do-cliente-GETapi-v1-portal-profile">Ler meu cadastro</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Devolve o cadastro do próprio cliente para preencher a tela de perfil. O alvo é sempre o usuário autenticado — não há id na entrada, então não existe caminho para ler o cadastro de outra pessoa.</p>

<span id="example-requests-GETapi-v1-portal-profile">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/portal/profile" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/portal/profile"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-portal-profile">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;id&quot;: &quot;uuid&quot;,
        &quot;name&quot;: &quot;Carla Nunes&quot;,
        &quot;email&quot;: &quot;carla@exemplo.com&quot;,
        &quot;phone&quot;: &quot;(11) 98888-7777&quot;
    }
}</code>
 </pre>
            <blockquote>
            <p>Example response (403):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;FORBIDDEN&quot;,
    &quot;message&quot;: &quot;Acesso negado.&quot;
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-portal-profile" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-portal-profile"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-portal-profile"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-portal-profile" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-portal-profile">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-portal-profile" data-method="GET"
      data-path="api/v1/portal/profile"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-portal-profile', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-portal-profile"
                    onclick="tryItOut('GETapi-v1-portal-profile');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-portal-profile"
                    onclick="cancelTryOut('GETapi-v1-portal-profile');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-portal-profile"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/portal/profile</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-portal-profile"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-portal-profile"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-portal-profile"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                    <h2 id="portal-do-cliente-PATCHapi-v1-portal-profile">Atualizar meu cadastro</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Atualiza os dados de contato do próprio cliente. O alvo é sempre o usuário autenticado — não há id na entrada. E-mail e senha não passam por aqui: dependem, respectivamente, da confirmação do endereço novo e da prova de posse da senha atual.</p>

<span id="example-requests-PATCHapi-v1-portal-profile">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PATCH \
    "http://localhost/api/v1/portal/profile" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"phone\": \"(11) 98888-7777\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/portal/profile"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "phone": "(11) 98888-7777"
};

fetch(url, {
    method: "PATCH",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PATCHapi-v1-portal-profile">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;id&quot;: &quot;uuid&quot;,
        &quot;name&quot;: &quot;Carla Nunes&quot;,
        &quot;email&quot;: &quot;carla@exemplo.com&quot;,
        &quot;phone&quot;: &quot;(11) 98888-7777&quot;
    }
}</code>
 </pre>
    </span>
<span id="execution-results-PATCHapi-v1-portal-profile" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PATCHapi-v1-portal-profile"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PATCHapi-v1-portal-profile"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PATCHapi-v1-portal-profile" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PATCHapi-v1-portal-profile">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PATCHapi-v1-portal-profile" data-method="PATCH"
      data-path="api/v1/portal/profile"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PATCHapi-v1-portal-profile', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PATCHapi-v1-portal-profile"
                    onclick="tryItOut('PATCHapi-v1-portal-profile');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PATCHapi-v1-portal-profile"
                    onclick="cancelTryOut('PATCHapi-v1-portal-profile');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PATCHapi-v1-portal-profile"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-purple">PATCH</small>
            <b><code>api/v1/portal/profile</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PATCHapi-v1-portal-profile"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PATCHapi-v1-portal-profile"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PATCHapi-v1-portal-profile"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>phone</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="phone"                data-endpoint="PATCHapi-v1-portal-profile"
               value="(11) 98888-7777"
               data-component="body">
    <br>
<p>Telefone de contato do cliente. O campo value não pode ter mais de 20 caracteres. Example: <code>(11) 98888-7777</code></p>
        </div>
        </form>

                    <h2 id="portal-do-cliente-GETapi-v1-portal-procedures">Procedimentos agendáveis</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Lista os procedimentos que o cliente pode agendar pelo portal: ativos e liberados para agendamento online. Clínica sem nenhum devolve lista vazia.</p>

<span id="example-requests-GETapi-v1-portal-procedures">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/portal/procedures" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/portal/procedures"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-portal-procedures">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: [
        {
            &quot;id&quot;: &quot;uuid&quot;,
            &quot;name&quot;: &quot;Limpeza de Pele&quot;,
            &quot;description&quot;: null,
            &quot;duration_minutes&quot;: 60,
            &quot;price&quot;: &quot;180.00&quot;
        }
    ]
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-portal-procedures" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-portal-procedures"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-portal-procedures"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-portal-procedures" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-portal-procedures">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-portal-procedures" data-method="GET"
      data-path="api/v1/portal/procedures"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-portal-procedures', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-portal-procedures"
                    onclick="tryItOut('GETapi-v1-portal-procedures');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-portal-procedures"
                    onclick="cancelTryOut('GETapi-v1-portal-procedures');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-portal-procedures"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/portal/procedures</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-portal-procedures"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-portal-procedures"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-portal-procedures"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                    <h2 id="portal-do-cliente-GETapi-v1-portal-availability">Horários disponíveis</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Lista os horários livres do dia para o procedimento escolhido. O profissional devolvido é quem atenderia o horário; a tela o apresenta como informação, não como escolha, e o devolve ao agendar. Dia fechado na grade da clínica devolve lista vazia.</p>

<span id="example-requests-GETapi-v1-portal-availability">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/portal/availability?procedure_id=01900000-0000-7000-8000-000000000003&amp;date=2026-09-10" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/portal/availability"
);

const params = {
    "procedure_id": "01900000-0000-7000-8000-000000000003",
    "date": "2026-09-10",
};
Object.keys(params)
    .forEach(key =&gt; url.searchParams.append(key, params[key]));

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-portal-availability">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: [
        {
            &quot;starts_at&quot;: &quot;2026-09-10T09:00:00-03:00&quot;,
            &quot;professional&quot;: {
                &quot;id&quot;: &quot;uuid&quot;,
                &quot;name&quot;: &quot;Ana Lima&quot;
            }
        }
    ]
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-portal-availability" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-portal-availability"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-portal-availability"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-portal-availability" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-portal-availability">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-portal-availability" data-method="GET"
      data-path="api/v1/portal/availability"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-portal-availability', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-portal-availability"
                    onclick="tryItOut('GETapi-v1-portal-availability');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-portal-availability"
                    onclick="cancelTryOut('GETapi-v1-portal-availability');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-portal-availability"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/portal/availability</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-portal-availability"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-portal-availability"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-portal-availability"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Query Parameters</b></h4>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>procedure_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="procedure_id"                data-endpoint="GETapi-v1-portal-availability"
               value="01900000-0000-7000-8000-000000000003"
               data-component="query">
    <br>
<p>UUID do procedimento desejado (define duração e equipamento necessário). O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000003</code></p>
            </div>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>date</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="date"                data-endpoint="GETapi-v1-portal-availability"
               value="2026-09-10"
               data-component="query">
    <br>
<p>Dia consultado, no fuso da clínica (formato Y-m-d). Must be a valid date in the format <code>Y-m-d</code>. Example: <code>2026-09-10</code></p>
            </div>
                </form>

                    <h2 id="portal-do-cliente-GETapi-v1-portal-appointments">Meus agendamentos</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Lista os agendamentos do cliente autenticado</p>

<span id="example-requests-GETapi-v1-portal-appointments">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/portal/appointments" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/portal/appointments"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-portal-appointments">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-portal-appointments" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-portal-appointments"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-portal-appointments"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-portal-appointments" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-portal-appointments">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-portal-appointments" data-method="GET"
      data-path="api/v1/portal/appointments"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-portal-appointments', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-portal-appointments"
                    onclick="tryItOut('GETapi-v1-portal-appointments');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-portal-appointments"
                    onclick="cancelTryOut('GETapi-v1-portal-appointments');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-portal-appointments"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/portal/appointments</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-portal-appointments"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-portal-appointments"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-portal-appointments"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                    <h2 id="portal-do-cliente-POSTapi-v1-portal-appointments">Agendar procedimento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Cria um agendamento online. Só aceita procedimentos com available_online = true; os demais são recusados com 422 em procedure_id.</p>

<span id="example-requests-POSTapi-v1-portal-appointments">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/portal/appointments" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"professional_id\": \"01900000-0000-7000-8000-000000000002\",
    \"procedure_id\": \"01900000-0000-7000-8000-000000000003\",
    \"starts_at\": \"2026-05-15T14:00:00\",
    \"notes\": \"Tenho alergia a produtos com parabenos.\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/portal/appointments"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "professional_id": "01900000-0000-7000-8000-000000000002",
    "procedure_id": "01900000-0000-7000-8000-000000000003",
    "starts_at": "2026-05-15T14:00:00",
    "notes": "Tenho alergia a produtos com parabenos."
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-portal-appointments">
            <blockquote>
            <p>Example response (201):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
            <blockquote>
            <p>Example response (422):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;VALIDATION_ERROR&quot;,
    &quot;message&quot;: &quot;Os dados fornecidos s&atilde;o inv&aacute;lidos.&quot;,
    &quot;details&quot;: {
        &quot;procedure_id&quot;: [
            &quot;Este procedimento n&atilde;o est&aacute; dispon&iacute;vel para agendamento online.&quot;
        ]
    }
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-portal-appointments" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-portal-appointments"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-portal-appointments"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-portal-appointments" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-portal-appointments">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-portal-appointments" data-method="POST"
      data-path="api/v1/portal/appointments"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-portal-appointments', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-portal-appointments"
                    onclick="tryItOut('POSTapi-v1-portal-appointments');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-portal-appointments"
                    onclick="cancelTryOut('POSTapi-v1-portal-appointments');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-portal-appointments"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/portal/appointments</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-portal-appointments"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-portal-appointments"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-portal-appointments"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>professional_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="professional_id"                data-endpoint="POSTapi-v1-portal-appointments"
               value="01900000-0000-7000-8000-000000000002"
               data-component="body">
    <br>
<p>UUID do profissional que realizará o procedimento. O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000002</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>procedure_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="procedure_id"                data-endpoint="POSTapi-v1-portal-appointments"
               value="01900000-0000-7000-8000-000000000003"
               data-component="body">
    <br>
<p>UUID do procedimento desejado (deve ter available_online = true). O campo value deve ser um UUID válido. Example: <code>01900000-0000-7000-8000-000000000003</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>starts_at</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="starts_at"                data-endpoint="POSTapi-v1-portal-appointments"
               value="2026-05-15T14:00:00"
               data-component="body">
    <br>
<p>Início do agendamento (ISO 8601, mínimo 1h de antecedência). Sem offset, vale o fuso da clínica; deve caber no horário de funcionamento. O campo value deve ser uma data válida. Example: <code>2026-05-15T14:00:00</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>notes</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="notes"                data-endpoint="POSTapi-v1-portal-appointments"
               value="Tenho alergia a produtos com parabenos."
               data-component="body">
    <br>
<p>Observações adicionais do cliente (opcional, máx. 1000 caracteres). O campo value não pode ter mais de 1000 caracteres. Example: <code>Tenho alergia a produtos com parabenos.</code></p>
        </div>
        </form>

                    <h2 id="portal-do-cliente-PATCHapi-v1-portal-appointments--id--cancel">Cancelar agendamento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Cancela um agendamento com validação de 24h de antecedência</p>

<span id="example-requests-PATCHapi-v1-portal-appointments--id--cancel">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PATCH \
    "http://localhost/api/v1/portal/appointments/architecto/cancel" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/portal/appointments/architecto/cancel"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "PATCH",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PATCHapi-v1-portal-appointments--id--cancel">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-PATCHapi-v1-portal-appointments--id--cancel" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PATCHapi-v1-portal-appointments--id--cancel"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PATCHapi-v1-portal-appointments--id--cancel"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PATCHapi-v1-portal-appointments--id--cancel" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PATCHapi-v1-portal-appointments--id--cancel">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PATCHapi-v1-portal-appointments--id--cancel" data-method="PATCH"
      data-path="api/v1/portal/appointments/{id}/cancel"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PATCHapi-v1-portal-appointments--id--cancel', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PATCHapi-v1-portal-appointments--id--cancel"
                    onclick="tryItOut('PATCHapi-v1-portal-appointments--id--cancel');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PATCHapi-v1-portal-appointments--id--cancel"
                    onclick="cancelTryOut('PATCHapi-v1-portal-appointments--id--cancel');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PATCHapi-v1-portal-appointments--id--cancel"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-purple">PATCH</small>
            <b><code>api/v1/portal/appointments/{id}/cancel</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PATCHapi-v1-portal-appointments--id--cancel"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PATCHapi-v1-portal-appointments--id--cancel"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PATCHapi-v1-portal-appointments--id--cancel"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="id"                data-endpoint="PATCHapi-v1-portal-appointments--id--cancel"
               value="architecto"
               data-component="url">
    <br>
<p>The ID of the appointment. Example: <code>architecto</code></p>
            </div>
                    </form>

                <h1 id="privacidade-lgpd">Privacidade (LGPD)</h1>

    <p>Solicitações do titular sobre os próprios prontuários</p>

                                <h2 id="privacidade-lgpd-GETapi-v1-privacy-requests">Listar as próprias solicitações</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>O cliente lista as solicitações de privacidade que registrou</p>

<span id="example-requests-GETapi-v1-privacy-requests">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/privacy/requests" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/privacy/requests"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-privacy-requests">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-privacy-requests" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-privacy-requests"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-privacy-requests"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-privacy-requests" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-privacy-requests">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-privacy-requests" data-method="GET"
      data-path="api/v1/privacy/requests"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-privacy-requests', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-privacy-requests"
                    onclick="tryItOut('GETapi-v1-privacy-requests');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-privacy-requests"
                    onclick="cancelTryOut('GETapi-v1-privacy-requests');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-privacy-requests"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/privacy/requests</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-privacy-requests"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-privacy-requests"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-privacy-requests"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                    <h2 id="privacidade-lgpd-POSTapi-v1-privacy-requests">Registrar solicitação</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>O cliente solicita exportação (portabilidade) ou exclusão dos seus prontuários</p>

<span id="example-requests-POSTapi-v1-privacy-requests">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/privacy/requests" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"type\": \"export\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/privacy/requests"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "type": "export"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-privacy-requests">
            <blockquote>
            <p>Example response (201):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-privacy-requests" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-privacy-requests"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-privacy-requests"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-privacy-requests" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-privacy-requests">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-privacy-requests" data-method="POST"
      data-path="api/v1/privacy/requests"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-privacy-requests', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-privacy-requests"
                    onclick="tryItOut('POSTapi-v1-privacy-requests');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-privacy-requests"
                    onclick="cancelTryOut('POSTapi-v1-privacy-requests');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-privacy-requests"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/privacy/requests</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-privacy-requests"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-privacy-requests"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-privacy-requests"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>type</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="type"                data-endpoint="POSTapi-v1-privacy-requests"
               value="export"
               data-component="body">
    <br>
<p>Tipo de solicitação: export (portabilidade) ou deletion (exclusão). Example: <code>export</code></p>
Must be one of:
<ul style="list-style-type: square;"><li><code>export</code></li> <li><code>deletion</code></li></ul>
        </div>
        </form>

                    <h2 id="privacidade-lgpd-GETapi-v1-privacy-requests-clients--client_id-">Listar solicitações de um titular</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Admin/owner lista as solicitações de privacidade de um titular específico</p>

<span id="example-requests-GETapi-v1-privacy-requests-clients--client_id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/privacy/requests/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/privacy/requests/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-privacy-requests-clients--client_id-">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-privacy-requests-clients--client_id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-privacy-requests-clients--client_id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-privacy-requests-clients--client_id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-privacy-requests-clients--client_id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-privacy-requests-clients--client_id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-privacy-requests-clients--client_id-" data-method="GET"
      data-path="api/v1/privacy/requests/clients/{client_id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-privacy-requests-clients--client_id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-privacy-requests-clients--client_id-"
                    onclick="tryItOut('GETapi-v1-privacy-requests-clients--client_id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-privacy-requests-clients--client_id-"
                    onclick="cancelTryOut('GETapi-v1-privacy-requests-clients--client_id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-privacy-requests-clients--client_id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/privacy/requests/clients/{client_id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-privacy-requests-clients--client_id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-privacy-requests-clients--client_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-privacy-requests-clients--client_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>client_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="client_id"                data-endpoint="GETapi-v1-privacy-requests-clients--client_id-"
               value="01a01a6c-abd9-708a-a5a7-c41115258e8a"
               data-component="url">
    <br>
<p>The ID of the client. Example: <code>01a01a6c-abd9-708a-a5a7-c41115258e8a</code></p>
            </div>
                    </form>

                    <h2 id="privacidade-lgpd-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export">Executar exportação</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Admin/owner executa uma solicitação de exportação e recebe os prontuários do titular</p>

<span id="example-requests-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/privacy/requests/architecto/export" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/privacy/requests/architecto/export"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "POST",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;client&quot;: [],
        &quot;records&quot;: []
    }
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export" data-method="POST"
      data-path="api/v1/privacy/requests/{dataSubjectRequest_id}/export"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-privacy-requests--dataSubjectRequest_id--export', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export"
                    onclick="tryItOut('POSTapi-v1-privacy-requests--dataSubjectRequest_id--export');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export"
                    onclick="cancelTryOut('POSTapi-v1-privacy-requests--dataSubjectRequest_id--export');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-privacy-requests--dataSubjectRequest_id--export"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/privacy/requests/{dataSubjectRequest_id}/export</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-privacy-requests--dataSubjectRequest_id--export"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-privacy-requests--dataSubjectRequest_id--export"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-privacy-requests--dataSubjectRequest_id--export"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>dataSubjectRequest_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="dataSubjectRequest_id"                data-endpoint="POSTapi-v1-privacy-requests--dataSubjectRequest_id--export"
               value="architecto"
               data-component="url">
    <br>
<p>The ID of the dataSubjectRequest. Example: <code>architecto</code></p>
            </div>
                    </form>

                    <h2 id="privacidade-lgpd-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize">Executar anonimização</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Admin/owner executa a exclusão anonimizando o titular e removendo as fotos, preservando os registros clínicos</p>

<span id="example-requests-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/privacy/requests/architecto/anonymize" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/privacy/requests/architecto/anonymize"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "POST",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize" data-method="POST"
      data-path="api/v1/privacy/requests/{dataSubjectRequest_id}/anonymize"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize"
                    onclick="tryItOut('POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize"
                    onclick="cancelTryOut('POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/privacy/requests/{dataSubjectRequest_id}/anonymize</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>dataSubjectRequest_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="dataSubjectRequest_id"                data-endpoint="POSTapi-v1-privacy-requests--dataSubjectRequest_id--anonymize"
               value="architecto"
               data-component="url">
    <br>
<p>The ID of the dataSubjectRequest. Example: <code>architecto</code></p>
            </div>
                    </form>

                <h1 id="procedimentos">Procedimentos</h1>

    <p>Gestão de procedimentos da clínica</p>

                                <h2 id="procedimentos-GETapi-v1-procedures">Listar procedimentos</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna procedimentos da clínica com paginação, busca e filtro por ativo</p>

<span id="example-requests-GETapi-v1-procedures">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/procedures" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"search\": \"b\",
    \"active\": \"false\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/procedures"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "search": "b",
    "active": "false"
};

fetch(url, {
    method: "GET",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-procedures">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-procedures" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-procedures"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-procedures"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-procedures" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-procedures">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-procedures" data-method="GET"
      data-path="api/v1/procedures"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-procedures', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-procedures"
                    onclick="tryItOut('GETapi-v1-procedures');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-procedures"
                    onclick="cancelTryOut('GETapi-v1-procedures');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-procedures"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/procedures</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-procedures"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-procedures"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-procedures"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>search</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="search"                data-endpoint="GETapi-v1-procedures"
               value="b"
               data-component="body">
    <br>
<p>O campo value não pode ter mais de 255 caracteres. Example: <code>b</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>active</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="active"                data-endpoint="GETapi-v1-procedures"
               value="false"
               data-component="body">
    <br>
<p>Example: <code>false</code></p>
Must be one of:
<ul style="list-style-type: square;"><li><code>true</code></li> <li><code>false</code></li> <li><code>1</code></li> <li><code>0</code></li></ul>
        </div>
        </form>

                    <h2 id="procedimentos-POSTapi-v1-procedures">Criar procedimento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Cria novo procedimento na clínica</p>

<span id="example-requests-POSTapi-v1-procedures">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/procedures" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"name\": \"Limpeza de Pele\",
    \"description\": \"Limpeza profunda com extração.\",
    \"duration_minutes\": 60,
    \"price\": 150,
    \"commission_type\": \"percentage\",
    \"commission_value\": 20,
    \"room_required\": false,
    \"available_online\": true,
    \"equipment_ids\": [
        \"6ff8f7f6-1eb3-3525-be4a-3932c805afed\"
    ],
    \"professional_ids\": [
        \"6b72fe4a-5b40-307c-bc24-f79acf9a1bb9\"
    ]
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/procedures"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "name": "Limpeza de Pele",
    "description": "Limpeza profunda com extração.",
    "duration_minutes": 60,
    "price": 150,
    "commission_type": "percentage",
    "commission_value": 20,
    "room_required": false,
    "available_online": true,
    "equipment_ids": [
        "6ff8f7f6-1eb3-3525-be4a-3932c805afed"
    ],
    "professional_ids": [
        "6b72fe4a-5b40-307c-bc24-f79acf9a1bb9"
    ]
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-procedures">
            <blockquote>
            <p>Example response (201):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-procedures" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-procedures"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-procedures"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-procedures" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-procedures">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-procedures" data-method="POST"
      data-path="api/v1/procedures"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-procedures', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-procedures"
                    onclick="tryItOut('POSTapi-v1-procedures');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-procedures"
                    onclick="cancelTryOut('POSTapi-v1-procedures');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-procedures"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/procedures</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-procedures"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-procedures"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-procedures"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="name"                data-endpoint="POSTapi-v1-procedures"
               value="Limpeza de Pele"
               data-component="body">
    <br>
<p>Nome do procedimento (único por clínica). O campo value não pode ter mais de 255 caracteres. Example: <code>Limpeza de Pele</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>description</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="description"                data-endpoint="POSTapi-v1-procedures"
               value="Limpeza profunda com extração."
               data-component="body">
    <br>
<p>Descrição opcional do procedimento. O campo value não pode ter mais de 1000 caracteres. Example: <code>Limpeza profunda com extração.</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>duration_minutes</code></b>&nbsp;&nbsp;
<small>integer</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="number" style="display: none"
               step="any"               name="duration_minutes"                data-endpoint="POSTapi-v1-procedures"
               value="60"
               data-component="body">
    <br>
<p>Duração em minutos (mín 15, máx 480). O campo value deve ser no mínimo 15. O campo value não pode ser maior que 480. Example: <code>60</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>price</code></b>&nbsp;&nbsp;
<small>number</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="number" style="display: none"
               step="any"               name="price"                data-endpoint="POSTapi-v1-procedures"
               value="150"
               data-component="body">
    <br>
<p>Preço do procedimento em reais. Example: <code>150</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>commission_type</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="commission_type"                data-endpoint="POSTapi-v1-procedures"
               value="percentage"
               data-component="body">
    <br>
<p>Tipo de comissão: percentage ou fixed. Example: <code>percentage</code></p>
Must be one of:
<ul style="list-style-type: square;"><li><code>percentage</code></li> <li><code>fixed</code></li></ul>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>commission_value</code></b>&nbsp;&nbsp;
<small>number</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="number" style="display: none"
               step="any"               name="commission_value"                data-endpoint="POSTapi-v1-procedures"
               value="20"
               data-component="body">
    <br>
<p>Valor da comissão (% ou fixo em reais). O campo value deve ser no mínimo 0. Example: <code>20</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>room_required</code></b>&nbsp;&nbsp;
<small>boolean</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <label data-endpoint="POSTapi-v1-procedures" style="display: none">
            <input type="radio" name="room_required"
                   value="true"
                   data-endpoint="POSTapi-v1-procedures"
                   data-component="body"             >
            <code>true</code>
        </label>
        <label data-endpoint="POSTapi-v1-procedures" style="display: none">
            <input type="radio" name="room_required"
                   value="false"
                   data-endpoint="POSTapi-v1-procedures"
                   data-component="body"             >
            <code>false</code>
        </label>
    <br>
<p>Indica se o procedimento requer sala dedicada. Example: <code>false</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>available_online</code></b>&nbsp;&nbsp;
<small>boolean</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <label data-endpoint="POSTapi-v1-procedures" style="display: none">
            <input type="radio" name="available_online"
                   value="true"
                   data-endpoint="POSTapi-v1-procedures"
                   data-component="body"             >
            <code>true</code>
        </label>
        <label data-endpoint="POSTapi-v1-procedures" style="display: none">
            <input type="radio" name="available_online"
                   value="false"
                   data-endpoint="POSTapi-v1-procedures"
                   data-component="body"             >
            <code>false</code>
        </label>
    <br>
<p>Indica se o procedimento é exibido no portal do cliente. Example: <code>true</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>equipment_ids</code></b>&nbsp;&nbsp;
<small>string[]</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="equipment_ids[0]"                data-endpoint="POSTapi-v1-procedures"
               data-component="body">
        <input type="text" style="display: none"
               name="equipment_ids[1]"                data-endpoint="POSTapi-v1-procedures"
               data-component="body">
    <br>
<p>O campo value deve ser um UUID válido.</p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>professional_ids</code></b>&nbsp;&nbsp;
<small>string[]</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="professional_ids[0]"                data-endpoint="POSTapi-v1-procedures"
               data-component="body">
        <input type="text" style="display: none"
               name="professional_ids[1]"                data-endpoint="POSTapi-v1-procedures"
               data-component="body">
    <br>
<p>O campo value deve ser um UUID válido.</p>
        </div>
        </form>

                    <h2 id="procedimentos-PUTapi-v1-procedures--procedure_id-">Atualizar procedimento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Atualiza dados do procedimento</p>

<span id="example-requests-PUTapi-v1-procedures--procedure_id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PUT \
    "http://localhost/api/v1/procedures/01a043fa-d247-70b9-99f2-034c490efebf" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"name\": \"Limpeza de Pele\",
    \"description\": \"Limpeza profunda com extração.\",
    \"duration_minutes\": 60,
    \"price\": 150,
    \"commission_type\": \"percentage\",
    \"commission_value\": 20,
    \"room_required\": false,
    \"available_online\": true,
    \"equipment_ids\": [
        \"6ff8f7f6-1eb3-3525-be4a-3932c805afed\"
    ],
    \"professional_ids\": [
        \"6b72fe4a-5b40-307c-bc24-f79acf9a1bb9\"
    ]
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/procedures/01a043fa-d247-70b9-99f2-034c490efebf"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "name": "Limpeza de Pele",
    "description": "Limpeza profunda com extração.",
    "duration_minutes": 60,
    "price": 150,
    "commission_type": "percentage",
    "commission_value": 20,
    "room_required": false,
    "available_online": true,
    "equipment_ids": [
        "6ff8f7f6-1eb3-3525-be4a-3932c805afed"
    ],
    "professional_ids": [
        "6b72fe4a-5b40-307c-bc24-f79acf9a1bb9"
    ]
};

fetch(url, {
    method: "PUT",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PUTapi-v1-procedures--procedure_id-">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-PUTapi-v1-procedures--procedure_id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PUTapi-v1-procedures--procedure_id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PUTapi-v1-procedures--procedure_id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PUTapi-v1-procedures--procedure_id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PUTapi-v1-procedures--procedure_id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PUTapi-v1-procedures--procedure_id-" data-method="PUT"
      data-path="api/v1/procedures/{procedure_id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PUTapi-v1-procedures--procedure_id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PUTapi-v1-procedures--procedure_id-"
                    onclick="tryItOut('PUTapi-v1-procedures--procedure_id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PUTapi-v1-procedures--procedure_id-"
                    onclick="cancelTryOut('PUTapi-v1-procedures--procedure_id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PUTapi-v1-procedures--procedure_id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-darkblue">PUT</small>
            <b><code>api/v1/procedures/{procedure_id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PUTapi-v1-procedures--procedure_id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>procedure_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="procedure_id"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               value="01a043fa-d247-70b9-99f2-034c490efebf"
               data-component="url">
    <br>
<p>The ID of the procedure. Example: <code>01a043fa-d247-70b9-99f2-034c490efebf</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="name"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               value="Limpeza de Pele"
               data-component="body">
    <br>
<p>Nome do procedimento (único por clínica). O campo value não pode ter mais de 255 caracteres. Example: <code>Limpeza de Pele</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>description</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="description"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               value="Limpeza profunda com extração."
               data-component="body">
    <br>
<p>Descrição opcional do procedimento. O campo value não pode ter mais de 1000 caracteres. Example: <code>Limpeza profunda com extração.</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>duration_minutes</code></b>&nbsp;&nbsp;
<small>integer</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="number" style="display: none"
               step="any"               name="duration_minutes"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               value="60"
               data-component="body">
    <br>
<p>Duração em minutos (mín 15, máx 480). O campo value deve ser no mínimo 15. O campo value não pode ser maior que 480. Example: <code>60</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>price</code></b>&nbsp;&nbsp;
<small>number</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="number" style="display: none"
               step="any"               name="price"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               value="150"
               data-component="body">
    <br>
<p>Preço do procedimento em reais. Example: <code>150</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>commission_type</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="commission_type"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               value="percentage"
               data-component="body">
    <br>
<p>Tipo de comissão: percentage ou fixed. Example: <code>percentage</code></p>
Must be one of:
<ul style="list-style-type: square;"><li><code>percentage</code></li> <li><code>fixed</code></li></ul>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>commission_value</code></b>&nbsp;&nbsp;
<small>number</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="number" style="display: none"
               step="any"               name="commission_value"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               value="20"
               data-component="body">
    <br>
<p>Valor da comissão (% ou fixo em reais). O campo value deve ser no mínimo 0. Example: <code>20</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>room_required</code></b>&nbsp;&nbsp;
<small>boolean</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <label data-endpoint="PUTapi-v1-procedures--procedure_id-" style="display: none">
            <input type="radio" name="room_required"
                   value="true"
                   data-endpoint="PUTapi-v1-procedures--procedure_id-"
                   data-component="body"             >
            <code>true</code>
        </label>
        <label data-endpoint="PUTapi-v1-procedures--procedure_id-" style="display: none">
            <input type="radio" name="room_required"
                   value="false"
                   data-endpoint="PUTapi-v1-procedures--procedure_id-"
                   data-component="body"             >
            <code>false</code>
        </label>
    <br>
<p>Indica se o procedimento requer sala dedicada. Example: <code>false</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>available_online</code></b>&nbsp;&nbsp;
<small>boolean</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <label data-endpoint="PUTapi-v1-procedures--procedure_id-" style="display: none">
            <input type="radio" name="available_online"
                   value="true"
                   data-endpoint="PUTapi-v1-procedures--procedure_id-"
                   data-component="body"             >
            <code>true</code>
        </label>
        <label data-endpoint="PUTapi-v1-procedures--procedure_id-" style="display: none">
            <input type="radio" name="available_online"
                   value="false"
                   data-endpoint="PUTapi-v1-procedures--procedure_id-"
                   data-component="body"             >
            <code>false</code>
        </label>
    <br>
<p>Indica se o procedimento é exibido no portal do cliente. Example: <code>true</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>equipment_ids</code></b>&nbsp;&nbsp;
<small>string[]</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="equipment_ids[0]"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               data-component="body">
        <input type="text" style="display: none"
               name="equipment_ids[1]"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               data-component="body">
    <br>
<p>O campo value deve ser um UUID válido.</p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>professional_ids</code></b>&nbsp;&nbsp;
<small>string[]</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="professional_ids[0]"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               data-component="body">
        <input type="text" style="display: none"
               name="professional_ids[1]"                data-endpoint="PUTapi-v1-procedures--procedure_id-"
               data-component="body">
    <br>
<p>O campo value deve ser um UUID válido.</p>
        </div>
        </form>

                    <h2 id="procedimentos-DELETEapi-v1-procedures--procedure_id-">Inativar procedimento</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Inativa o procedimento (marca is_active=false)</p>

<span id="example-requests-DELETEapi-v1-procedures--procedure_id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request DELETE \
    "http://localhost/api/v1/procedures/01a043fa-d247-70b9-99f2-034c490efebf" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/procedures/01a043fa-d247-70b9-99f2-034c490efebf"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "DELETE",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-DELETEapi-v1-procedures--procedure_id-">
            <blockquote>
            <p>Example response (204):</p>
        </blockquote>
                <pre>
<code>Empty response</code>
 </pre>
    </span>
<span id="execution-results-DELETEapi-v1-procedures--procedure_id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-DELETEapi-v1-procedures--procedure_id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-DELETEapi-v1-procedures--procedure_id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-DELETEapi-v1-procedures--procedure_id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-DELETEapi-v1-procedures--procedure_id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-DELETEapi-v1-procedures--procedure_id-" data-method="DELETE"
      data-path="api/v1/procedures/{procedure_id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('DELETEapi-v1-procedures--procedure_id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-DELETEapi-v1-procedures--procedure_id-"
                    onclick="tryItOut('DELETEapi-v1-procedures--procedure_id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-DELETEapi-v1-procedures--procedure_id-"
                    onclick="cancelTryOut('DELETEapi-v1-procedures--procedure_id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-DELETEapi-v1-procedures--procedure_id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-red">DELETE</small>
            <b><code>api/v1/procedures/{procedure_id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="DELETEapi-v1-procedures--procedure_id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="DELETEapi-v1-procedures--procedure_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="DELETEapi-v1-procedures--procedure_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>procedure_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="procedure_id"                data-endpoint="DELETEapi-v1-procedures--procedure_id-"
               value="01a043fa-d247-70b9-99f2-034c490efebf"
               data-component="url">
    <br>
<p>The ID of the procedure. Example: <code>01a043fa-d247-70b9-99f2-034c490efebf</code></p>
            </div>
                    </form>

                <h1 id="profissionais">Profissionais</h1>

    <p>Listagem dos profissionais da clínica para filtros de agenda e financeiro</p>

                                <h2 id="profissionais-GETapi-v1-professionals">Listar profissionais</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Lista os profissionais da clínica autenticada, ordenados por nome</p>

<span id="example-requests-GETapi-v1-professionals">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/professionals" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/professionals"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-professionals">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: [
        {
            &quot;id&quot;: &quot;uuid&quot;,
            &quot;name&quot;: &quot;Ana Lima&quot;
        }
    ]
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-professionals" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-professionals"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-professionals"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-professionals" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-professionals">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-professionals" data-method="GET"
      data-path="api/v1/professionals"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-professionals', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-professionals"
                    onclick="tryItOut('GETapi-v1-professionals');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-professionals"
                    onclick="cancelTryOut('GETapi-v1-professionals');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-professionals"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/professionals</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-professionals"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-professionals"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-professionals"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                <h1 id="prontuario">Prontuário</h1>

    <p>Registro da evolução clínica do paciente</p>

                                <h2 id="prontuario-GETapi-v1-clinical-photos--photo_id---variant-">Servir foto clínica</h2>

<p>
</p>

<p>Entrega o binário da foto (original ou thumbnail). Autorizado apenas pela assinatura da URL, com TTL curto — não aceita Bearer e não lista nada.</p>

<span id="example-requests-GETapi-v1-clinical-photos--photo_id---variant-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/clinical/photos/architecto/full|thumb" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/clinical/photos/architecto/full|thumb"
);

const headers = {
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-clinical-photos--photo_id---variant-">
            <blockquote>
            <p>Example response (404):</p>
        </blockquote>
                <details class="annotation">
            <summary style="cursor: pointer;">
                <small onclick="textContent = parentElement.parentElement.open ? 'Show headers' : 'Hide headers'">Show headers</small>
            </summary>
            <pre><code class="language-http">cache-control: no-cache, private
content-type: application/json
access-control-allow-origin: *
 </code></pre></details>         <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;NOT_FOUND&quot;,
    &quot;message&quot;: &quot;Recurso n&atilde;o encontrado.&quot;
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-clinical-photos--photo_id---variant-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-clinical-photos--photo_id---variant-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-clinical-photos--photo_id---variant-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-clinical-photos--photo_id---variant-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-clinical-photos--photo_id---variant-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-clinical-photos--photo_id---variant-" data-method="GET"
      data-path="api/v1/clinical/photos/{photo_id}/{variant}"
      data-authed="0"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-clinical-photos--photo_id---variant-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-clinical-photos--photo_id---variant-"
                    onclick="tryItOut('GETapi-v1-clinical-photos--photo_id---variant-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-clinical-photos--photo_id---variant-"
                    onclick="cancelTryOut('GETapi-v1-clinical-photos--photo_id---variant-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-clinical-photos--photo_id---variant-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/clinical/photos/{photo_id}/{variant}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-clinical-photos--photo_id---variant-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-clinical-photos--photo_id---variant-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>photo_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="photo_id"                data-endpoint="GETapi-v1-clinical-photos--photo_id---variant-"
               value="architecto"
               data-component="url">
    <br>
<p>The ID of the photo. Example: <code>architecto</code></p>
            </div>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>variant</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="variant"                data-endpoint="GETapi-v1-clinical-photos--photo_id---variant-"
               value="full|thumb"
               data-component="url">
    <br>
<p>Example: <code>full|thumb</code></p>
            </div>
                    </form>

                    <h2 id="prontuario-POSTapi-v1-appointments--appointment_id--records">Criar prontuário</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Registra a evolução clínica de um atendimento (in_progress ou completed)</p>

<span id="example-requests-POSTapi-v1-appointments--appointment_id--records">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6/records" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"notes\": \"Paciente evoluiu bem, sem intercorrências.\",
    \"skin_observations\": [
        \"b\"
    ],
    \"applied_products\": [
        \"n\"
    ]
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6/records"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "notes": "Paciente evoluiu bem, sem intercorrências.",
    "skin_observations": [
        "b"
    ],
    "applied_products": [
        "n"
    ]
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-appointments--appointment_id--records">
            <blockquote>
            <p>Example response (201):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
            <blockquote>
            <p>Example response (409):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;error&quot;: true,
    &quot;code&quot;: &quot;RESOURCE_CONFLICT&quot;
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-appointments--appointment_id--records" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-appointments--appointment_id--records"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-appointments--appointment_id--records"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-appointments--appointment_id--records" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-appointments--appointment_id--records">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-appointments--appointment_id--records" data-method="POST"
      data-path="api/v1/appointments/{appointment_id}/records"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-appointments--appointment_id--records', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-appointments--appointment_id--records"
                    onclick="tryItOut('POSTapi-v1-appointments--appointment_id--records');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-appointments--appointment_id--records"
                    onclick="cancelTryOut('POSTapi-v1-appointments--appointment_id--records');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-appointments--appointment_id--records"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/appointments/{appointment_id}/records</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-appointments--appointment_id--records"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-appointments--appointment_id--records"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-appointments--appointment_id--records"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>appointment_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="appointment_id"                data-endpoint="POSTapi-v1-appointments--appointment_id--records"
               value="01a043fe-d396-7129-9f8c-e6c4c50363e6"
               data-component="url">
    <br>
<p>The ID of the appointment. Example: <code>01a043fe-d396-7129-9f8c-e6c4c50363e6</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>notes</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="notes"                data-endpoint="POSTapi-v1-appointments--appointment_id--records"
               value="Paciente evoluiu bem, sem intercorrências."
               data-component="body">
    <br>
<p>Evolução clínica da sessão (texto livre). O campo value não pode ter mais de 10000 caracteres. Example: <code>Paciente evoluiu bem, sem intercorrências.</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>skin_observations</code></b>&nbsp;&nbsp;
<small>string[]</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="skin_observations[0]"                data-endpoint="POSTapi-v1-appointments--appointment_id--records"
               data-component="body">
        <input type="text" style="display: none"
               name="skin_observations[1]"                data-endpoint="POSTapi-v1-appointments--appointment_id--records"
               data-component="body">
    <br>
<p>O campo value não pode ter mais de 255 caracteres.</p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>applied_products</code></b>&nbsp;&nbsp;
<small>string[]</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="applied_products[0]"                data-endpoint="POSTapi-v1-appointments--appointment_id--records"
               data-component="body">
        <input type="text" style="display: none"
               name="applied_products[1]"                data-endpoint="POSTapi-v1-appointments--appointment_id--records"
               data-component="body">
    <br>
<p>O campo value não pode ter mais de 255 caracteres.</p>
        </div>
        </form>

                    <h2 id="prontuario-POSTapi-v1-appointments--appointment_id--records--record_id--photos">Enviar fotos</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Anexa fotos before/after ao prontuário (até 10 imagens, JPEG/PNG, 5MB cada)</p>

<span id="example-requests-POSTapi-v1-appointments--appointment_id--records--record_id--photos">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6/records/architecto/photos" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: multipart/form-data" \
    --header "Accept: application/json" \
    --form "type=before"\
    --form "photos[]=@/tmp/php7u3cqav7ku4n8USMUN2" </code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/appointments/01a043fe-d396-7129-9f8c-e6c4c50363e6/records/architecto/photos"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "multipart/form-data",
    "Accept": "application/json",
};

const body = new FormData();
body.append('type', 'before');
body.append('photos[]', document.querySelector('input[name="photos[]"]').files[0]);

fetch(url, {
    method: "POST",
    headers,
    body,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-appointments--appointment_id--records--record_id--photos">
            <blockquote>
            <p>Example response (201):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-appointments--appointment_id--records--record_id--photos" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-appointments--appointment_id--records--record_id--photos"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-appointments--appointment_id--records--record_id--photos"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-appointments--appointment_id--records--record_id--photos" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-appointments--appointment_id--records--record_id--photos">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-appointments--appointment_id--records--record_id--photos" data-method="POST"
      data-path="api/v1/appointments/{appointment_id}/records/{record_id}/photos"
      data-authed="1"
      data-hasfiles="1"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-appointments--appointment_id--records--record_id--photos', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-appointments--appointment_id--records--record_id--photos"
                    onclick="tryItOut('POSTapi-v1-appointments--appointment_id--records--record_id--photos');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-appointments--appointment_id--records--record_id--photos"
                    onclick="cancelTryOut('POSTapi-v1-appointments--appointment_id--records--record_id--photos');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-appointments--appointment_id--records--record_id--photos"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/appointments/{appointment_id}/records/{record_id}/photos</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-appointments--appointment_id--records--record_id--photos"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-appointments--appointment_id--records--record_id--photos"
               value="multipart/form-data"
               data-component="header">
    <br>
<p>Example: <code>multipart/form-data</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-appointments--appointment_id--records--record_id--photos"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>appointment_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="appointment_id"                data-endpoint="POSTapi-v1-appointments--appointment_id--records--record_id--photos"
               value="01a043fe-d396-7129-9f8c-e6c4c50363e6"
               data-component="url">
    <br>
<p>The ID of the appointment. Example: <code>01a043fe-d396-7129-9f8c-e6c4c50363e6</code></p>
            </div>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>record_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="record_id"                data-endpoint="POSTapi-v1-appointments--appointment_id--records--record_id--photos"
               value="architecto"
               data-component="url">
    <br>
<p>The ID of the record. Example: <code>architecto</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>type</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="type"                data-endpoint="POSTapi-v1-appointments--appointment_id--records--record_id--photos"
               value="before"
               data-component="body">
    <br>
<p>Momento da foto: before ou after. Example: <code>before</code></p>
Must be one of:
<ul style="list-style-type: square;"><li><code>before</code></li> <li><code>after</code></li></ul>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>photos</code></b>&nbsp;&nbsp;
<small>file[]</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="file" style="display: none"
                              name="photos[0]"                data-endpoint="POSTapi-v1-appointments--appointment_id--records--record_id--photos"
               data-component="body">
        <input type="file" style="display: none"
               name="photos[1]"                data-endpoint="POSTapi-v1-appointments--appointment_id--records--record_id--photos"
               data-component="body">
    <br>
<p>Must be a file. O campo value deve ser uma imagem. O arquivo value não pode ter mais de 5120 kilobytes.</p>
        </div>
        </form>

                    <h2 id="prontuario-POSTapi-v1-records--record_id--finalize">Finalizar prontuário</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Torna o prontuário imutável e conclui o atendimento</p>

<span id="example-requests-POSTapi-v1-records--record_id--finalize">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/records/architecto/finalize" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/records/architecto/finalize"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "POST",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-records--record_id--finalize">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-records--record_id--finalize" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-records--record_id--finalize"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-records--record_id--finalize"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-records--record_id--finalize" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-records--record_id--finalize">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-records--record_id--finalize" data-method="POST"
      data-path="api/v1/records/{record_id}/finalize"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-records--record_id--finalize', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-records--record_id--finalize"
                    onclick="tryItOut('POSTapi-v1-records--record_id--finalize');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-records--record_id--finalize"
                    onclick="cancelTryOut('POSTapi-v1-records--record_id--finalize');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-records--record_id--finalize"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/records/{record_id}/finalize</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-records--record_id--finalize"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-records--record_id--finalize"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-records--record_id--finalize"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>record_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="record_id"                data-endpoint="POSTapi-v1-records--record_id--finalize"
               value="architecto"
               data-component="url">
    <br>
<p>The ID of the record. Example: <code>architecto</code></p>
            </div>
                    </form>

                    <h2 id="prontuario-POSTapi-v1-records--record_id--addenda">Adicionar adendo</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Complementa um prontuário finalizado sem alterar o registro original</p>

<span id="example-requests-POSTapi-v1-records--record_id--addenda">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/records/architecto/addenda" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"notes\": \"Complemento: paciente relatou leve vermelhidão após 24h.\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/records/architecto/addenda"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "notes": "Complemento: paciente relatou leve vermelhidão após 24h."
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-records--record_id--addenda">
            <blockquote>
            <p>Example response (201):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-records--record_id--addenda" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-records--record_id--addenda"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-records--record_id--addenda"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-records--record_id--addenda" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-records--record_id--addenda">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-records--record_id--addenda" data-method="POST"
      data-path="api/v1/records/{record_id}/addenda"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-records--record_id--addenda', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-records--record_id--addenda"
                    onclick="tryItOut('POSTapi-v1-records--record_id--addenda');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-records--record_id--addenda"
                    onclick="cancelTryOut('POSTapi-v1-records--record_id--addenda');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-records--record_id--addenda"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/records/{record_id}/addenda</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-records--record_id--addenda"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-records--record_id--addenda"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-records--record_id--addenda"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>record_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="record_id"                data-endpoint="POSTapi-v1-records--record_id--addenda"
               value="architecto"
               data-component="url">
    <br>
<p>The ID of the record. Example: <code>architecto</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>notes</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="notes"                data-endpoint="POSTapi-v1-records--record_id--addenda"
               value="Complemento: paciente relatou leve vermelhidão após 24h."
               data-component="body">
    <br>
<p>Texto do adendo ao prontuário finalizado. O campo value não pode ter mais de 10000 caracteres. Example: <code>Complemento: paciente relatou leve vermelhidão após 24h.</code></p>
        </div>
        </form>

                    <h2 id="prontuario-PUTapi-v1-records--record_id-">Atualizar prontuário</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Atualiza a evolução clínica de um prontuário em rascunho (finalizado é imutável)</p>

<span id="example-requests-PUTapi-v1-records--record_id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PUT \
    "http://localhost/api/v1/records/architecto" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"notes\": \"Paciente evoluiu bem, sem intercorrências.\",
    \"skin_observations\": [
        \"b\"
    ],
    \"applied_products\": [
        \"n\"
    ]
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/records/architecto"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "notes": "Paciente evoluiu bem, sem intercorrências.",
    "skin_observations": [
        "b"
    ],
    "applied_products": [
        "n"
    ]
};

fetch(url, {
    method: "PUT",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PUTapi-v1-records--record_id-">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-PUTapi-v1-records--record_id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PUTapi-v1-records--record_id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PUTapi-v1-records--record_id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PUTapi-v1-records--record_id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PUTapi-v1-records--record_id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PUTapi-v1-records--record_id-" data-method="PUT"
      data-path="api/v1/records/{record_id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PUTapi-v1-records--record_id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PUTapi-v1-records--record_id-"
                    onclick="tryItOut('PUTapi-v1-records--record_id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PUTapi-v1-records--record_id-"
                    onclick="cancelTryOut('PUTapi-v1-records--record_id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PUTapi-v1-records--record_id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-darkblue">PUT</small>
            <b><code>api/v1/records/{record_id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PUTapi-v1-records--record_id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PUTapi-v1-records--record_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PUTapi-v1-records--record_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>record_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="record_id"                data-endpoint="PUTapi-v1-records--record_id-"
               value="architecto"
               data-component="url">
    <br>
<p>The ID of the record. Example: <code>architecto</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>notes</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="notes"                data-endpoint="PUTapi-v1-records--record_id-"
               value="Paciente evoluiu bem, sem intercorrências."
               data-component="body">
    <br>
<p>Evolução clínica da sessão (texto livre). O campo value não pode ter mais de 10000 caracteres. Example: <code>Paciente evoluiu bem, sem intercorrências.</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>skin_observations</code></b>&nbsp;&nbsp;
<small>string[]</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="skin_observations[0]"                data-endpoint="PUTapi-v1-records--record_id-"
               data-component="body">
        <input type="text" style="display: none"
               name="skin_observations[1]"                data-endpoint="PUTapi-v1-records--record_id-"
               data-component="body">
    <br>
<p>O campo value não pode ter mais de 255 caracteres.</p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>applied_products</code></b>&nbsp;&nbsp;
<small>string[]</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="applied_products[0]"                data-endpoint="PUTapi-v1-records--record_id-"
               data-component="body">
        <input type="text" style="display: none"
               name="applied_products[1]"                data-endpoint="PUTapi-v1-records--record_id-"
               data-component="body">
    <br>
<p>O campo value não pode ter mais de 255 caracteres.</p>
        </div>
        </form>

                    <h2 id="prontuario-GETapi-v1-clients--client_id--timeline">Linha do tempo do paciente</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna os prontuários do paciente do mais recente ao mais antigo, com thumbnails. Com appointment_id, devolve apenas o prontuário daquele atendimento</p>

<span id="example-requests-GETapi-v1-clients--client_id--timeline">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a/timeline?appointment_id=9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a/timeline"
);

const params = {
    "appointment_id": "9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f",
};
Object.keys(params)
    .forEach(key =&gt; url.searchParams.append(key, params[key]));

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-clients--client_id--timeline">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-clients--client_id--timeline" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-clients--client_id--timeline"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-clients--client_id--timeline"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-clients--client_id--timeline" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-clients--client_id--timeline">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-clients--client_id--timeline" data-method="GET"
      data-path="api/v1/clients/{client_id}/timeline"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-clients--client_id--timeline', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-clients--client_id--timeline"
                    onclick="tryItOut('GETapi-v1-clients--client_id--timeline');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-clients--client_id--timeline"
                    onclick="cancelTryOut('GETapi-v1-clients--client_id--timeline');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-clients--client_id--timeline"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/clients/{client_id}/timeline</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-clients--client_id--timeline"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-clients--client_id--timeline"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-clients--client_id--timeline"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>client_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="client_id"                data-endpoint="GETapi-v1-clients--client_id--timeline"
               value="01a01a6c-abd9-708a-a5a7-c41115258e8a"
               data-component="url">
    <br>
<p>The ID of the client. Example: <code>01a01a6c-abd9-708a-a5a7-c41115258e8a</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>Query Parameters</b></h4>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>appointment_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
<i>optional</i> &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="appointment_id"                data-endpoint="GETapi-v1-clients--client_id--timeline"
               value="9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f"
               data-component="query">
    <br>
<p>Restringe a linha do tempo ao prontuário deste atendimento. O campo value deve ser um UUID válido. Example: <code>9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f</code></p>
            </div>
                </form>

                    <h2 id="prontuario-GETapi-v1-clients--client_id--compare">Comparação entre sessões</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna duas sessões do paciente lado a lado, com as fotos before e after em resolução completa</p>

<span id="example-requests-GETapi-v1-clients--client_id--compare">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a/compare?session_a=9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f&amp;session_b=7c2e9d4f-5b6a-4d7c-9f8e-2b3c4d5e6f7a" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/clients/01a01a6c-abd9-708a-a5a7-c41115258e8a/compare"
);

const params = {
    "session_a": "9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f",
    "session_b": "7c2e9d4f-5b6a-4d7c-9f8e-2b3c4d5e6f7a",
};
Object.keys(params)
    .forEach(key =&gt; url.searchParams.append(key, params[key]));

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-clients--client_id--compare">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: {
        &quot;session_a&quot;: {
            &quot;id&quot;: &quot;9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f&quot;,
            &quot;date&quot;: &quot;2026-05-02T14:00:00.000000Z&quot;,
            &quot;procedure_name&quot;: &quot;Limpeza de pele&quot;,
            &quot;professional_name&quot;: &quot;Dra. Helena Prado&quot;,
            &quot;before_photos&quot;: [],
            &quot;after_photos&quot;: []
        },
        &quot;session_b&quot;: {
            &quot;id&quot;: &quot;7c2e9d4f-5b6a-4d7c-9f8e-2b3c4d5e6f7a&quot;,
            &quot;date&quot;: &quot;2026-06-13T09:30:00.000000Z&quot;,
            &quot;procedure_name&quot;: &quot;Limpeza de pele&quot;,
            &quot;professional_name&quot;: &quot;Dra. Helena Prado&quot;,
            &quot;before_photos&quot;: [],
            &quot;after_photos&quot;: []
        }
    }
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-clients--client_id--compare" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-clients--client_id--compare"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-clients--client_id--compare"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-clients--client_id--compare" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-clients--client_id--compare">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-clients--client_id--compare" data-method="GET"
      data-path="api/v1/clients/{client_id}/compare"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-clients--client_id--compare', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-clients--client_id--compare"
                    onclick="tryItOut('GETapi-v1-clients--client_id--compare');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-clients--client_id--compare"
                    onclick="cancelTryOut('GETapi-v1-clients--client_id--compare');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-clients--client_id--compare"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/clients/{client_id}/compare</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-clients--client_id--compare"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-clients--client_id--compare"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-clients--client_id--compare"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>client_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="client_id"                data-endpoint="GETapi-v1-clients--client_id--compare"
               value="01a01a6c-abd9-708a-a5a7-c41115258e8a"
               data-component="url">
    <br>
<p>The ID of the client. Example: <code>01a01a6c-abd9-708a-a5a7-c41115258e8a</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>Query Parameters</b></h4>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>session_a</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="session_a"                data-endpoint="GETapi-v1-clients--client_id--compare"
               value="9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f"
               data-component="query">
    <br>
<p>Prontuário exibido do lado esquerdo da comparação. O campo value deve ser um UUID válido. Example: <code>9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f</code></p>
            </div>
                                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>session_b</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="session_b"                data-endpoint="GETapi-v1-clients--client_id--compare"
               value="7c2e9d4f-5b6a-4d7c-9f8e-2b3c4d5e6f7a"
               data-component="query">
    <br>
<p>Prontuário exibido do lado direito da comparação. The value and <code>session_a</code> must be different. O campo value deve ser um UUID válido. Example: <code>7c2e9d4f-5b6a-4d7c-9f8e-2b3c4d5e6f7a</code></p>
            </div>
                </form>

                    <h2 id="prontuario-GETapi-v1-clinical-applied-products">Vocabulário de produtos aplicados</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna os nomes de produto já registrados em prontuários da clínica, sem repetição e do mais usado ao menos usado. Alimenta o autocomplete do prontuário quando o paciente ainda não tem histórico</p>

<span id="example-requests-GETapi-v1-clinical-applied-products">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/clinical/applied-products" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/clinical/applied-products"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-clinical-applied-products">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: [
        {
            &quot;name&quot;: &quot;&Aacute;cido hialur&ocirc;nico&quot;,
            &quot;uses&quot;: 12
        },
        {
            &quot;name&quot;: &quot;Vitamina C&quot;,
            &quot;uses&quot;: 7
        }
    ]
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-clinical-applied-products" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-clinical-applied-products"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-clinical-applied-products"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-clinical-applied-products" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-clinical-applied-products">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-clinical-applied-products" data-method="GET"
      data-path="api/v1/clinical/applied-products"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-clinical-applied-products', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-clinical-applied-products"
                    onclick="tryItOut('GETapi-v1-clinical-applied-products');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-clinical-applied-products"
                    onclick="cancelTryOut('GETapi-v1-clinical-applied-products');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-clinical-applied-products"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/clinical/applied-products</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-clinical-applied-products"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-clinical-applied-products"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-clinical-applied-products"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                <h1 id="salas">Salas</h1>

    <p>Gestão de salas da clínica</p>

                                <h2 id="salas-GETapi-v1-rooms">Listar salas</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Retorna salas da clínica com paginação e busca opcional</p>

<span id="example-requests-GETapi-v1-rooms">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/rooms" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/rooms"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-rooms">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-rooms" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-rooms"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-rooms"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-rooms" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-rooms">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-rooms" data-method="GET"
      data-path="api/v1/rooms"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-rooms', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-rooms"
                    onclick="tryItOut('GETapi-v1-rooms');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-rooms"
                    onclick="cancelTryOut('GETapi-v1-rooms');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-rooms"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/rooms</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-rooms"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-rooms"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-rooms"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                    <h2 id="salas-POSTapi-v1-rooms">Criar sala</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Cria nova sala na clínica</p>

<span id="example-requests-POSTapi-v1-rooms">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/rooms" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"name\": \"Sala 1\",
    \"capacity\": 4
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/rooms"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "name": "Sala 1",
    "capacity": 4
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-rooms">
            <blockquote>
            <p>Example response (201):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-rooms" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-rooms"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-rooms"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-rooms" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-rooms">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-rooms" data-method="POST"
      data-path="api/v1/rooms"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-rooms', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-rooms"
                    onclick="tryItOut('POSTapi-v1-rooms');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-rooms"
                    onclick="cancelTryOut('POSTapi-v1-rooms');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-rooms"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/rooms</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-rooms"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-rooms"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-rooms"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="name"                data-endpoint="POSTapi-v1-rooms"
               value="Sala 1"
               data-component="body">
    <br>
<p>Nome da sala (único por clínica). O campo value não pode ter mais de 255 caracteres. Example: <code>Sala 1</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>capacity</code></b>&nbsp;&nbsp;
<small>integer</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="number" style="display: none"
               step="any"               name="capacity"                data-endpoint="POSTapi-v1-rooms"
               value="4"
               data-component="body">
    <br>
<p>Capacidade máxima de pessoas na sala. O campo value deve ser no mínimo 1. Example: <code>4</code></p>
        </div>
        </form>

                    <h2 id="salas-PUTapi-v1-rooms--room_id-">Atualizar sala</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Atualiza nome e capacidade da sala</p>

<span id="example-requests-PUTapi-v1-rooms--room_id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PUT \
    "http://localhost/api/v1/rooms/01a043fa-d181-73ff-ae26-cca30a8eaf4d" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"name\": \"Sala 1\",
    \"capacity\": 4
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/rooms/01a043fa-d181-73ff-ae26-cca30a8eaf4d"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "name": "Sala 1",
    "capacity": 4
};

fetch(url, {
    method: "PUT",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PUTapi-v1-rooms--room_id-">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-PUTapi-v1-rooms--room_id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PUTapi-v1-rooms--room_id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PUTapi-v1-rooms--room_id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PUTapi-v1-rooms--room_id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PUTapi-v1-rooms--room_id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PUTapi-v1-rooms--room_id-" data-method="PUT"
      data-path="api/v1/rooms/{room_id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PUTapi-v1-rooms--room_id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PUTapi-v1-rooms--room_id-"
                    onclick="tryItOut('PUTapi-v1-rooms--room_id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PUTapi-v1-rooms--room_id-"
                    onclick="cancelTryOut('PUTapi-v1-rooms--room_id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PUTapi-v1-rooms--room_id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-darkblue">PUT</small>
            <b><code>api/v1/rooms/{room_id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PUTapi-v1-rooms--room_id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PUTapi-v1-rooms--room_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PUTapi-v1-rooms--room_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>room_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="room_id"                data-endpoint="PUTapi-v1-rooms--room_id-"
               value="01a043fa-d181-73ff-ae26-cca30a8eaf4d"
               data-component="url">
    <br>
<p>The ID of the room. Example: <code>01a043fa-d181-73ff-ae26-cca30a8eaf4d</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="name"                data-endpoint="PUTapi-v1-rooms--room_id-"
               value="Sala 1"
               data-component="body">
    <br>
<p>Nome da sala (único por clínica). O campo value não pode ter mais de 255 caracteres. Example: <code>Sala 1</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>capacity</code></b>&nbsp;&nbsp;
<small>integer</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="number" style="display: none"
               step="any"               name="capacity"                data-endpoint="PUTapi-v1-rooms--room_id-"
               value="4"
               data-component="body">
    <br>
<p>Capacidade máxima de pessoas na sala. O campo value deve ser no mínimo 1. Example: <code>4</code></p>
        </div>
        </form>

                    <h2 id="salas-DELETEapi-v1-rooms--room_id-">Inativar sala</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Inativa a sala (marca is_active=false)</p>

<span id="example-requests-DELETEapi-v1-rooms--room_id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request DELETE \
    "http://localhost/api/v1/rooms/01a043fa-d181-73ff-ae26-cca30a8eaf4d" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/rooms/01a043fa-d181-73ff-ae26-cca30a8eaf4d"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "DELETE",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-DELETEapi-v1-rooms--room_id-">
            <blockquote>
            <p>Example response (204):</p>
        </blockquote>
                <pre>
<code>Empty response</code>
 </pre>
    </span>
<span id="execution-results-DELETEapi-v1-rooms--room_id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-DELETEapi-v1-rooms--room_id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-DELETEapi-v1-rooms--room_id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-DELETEapi-v1-rooms--room_id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-DELETEapi-v1-rooms--room_id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-DELETEapi-v1-rooms--room_id-" data-method="DELETE"
      data-path="api/v1/rooms/{room_id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('DELETEapi-v1-rooms--room_id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-DELETEapi-v1-rooms--room_id-"
                    onclick="tryItOut('DELETEapi-v1-rooms--room_id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-DELETEapi-v1-rooms--room_id-"
                    onclick="cancelTryOut('DELETEapi-v1-rooms--room_id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-DELETEapi-v1-rooms--room_id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-red">DELETE</small>
            <b><code>api/v1/rooms/{room_id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="DELETEapi-v1-rooms--room_id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="DELETEapi-v1-rooms--room_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="DELETEapi-v1-rooms--room_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>room_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="room_id"                data-endpoint="DELETEapi-v1-rooms--room_id-"
               value="01a043fa-d181-73ff-ae26-cca30a8eaf4d"
               data-component="url">
    <br>
<p>The ID of the room. Example: <code>01a043fa-d181-73ff-ae26-cca30a8eaf4d</code></p>
            </div>
                    </form>

                <h1 id="sistema">Sistema</h1>

    <p>Endpoints de sistema e monitoramento</p>

                                <h2 id="sistema-GETapi-health">Health Check</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Verifica a saúde dos serviços do sistema</p>

<span id="example-requests-GETapi-health">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/health" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/health"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-health">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;status&quot;: &quot;ok&quot;,
    &quot;services&quot;: {
        &quot;database&quot;: &quot;ok&quot;
    },
    &quot;queue&quot;: {
        &quot;worker&quot;: &quot;ok&quot;,
        &quot;workers_alive&quot;: 1,
        &quot;last_heartbeat_at&quot;: &quot;2026-09-03T10:00:00-03:00&quot;
    },
    &quot;oauth_cleanup&quot;: {
        &quot;consecutive_failures&quot;: 0,
        &quot;failing_since&quot;: null
    }
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-health" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-health"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-health"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-health" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-health">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-health" data-method="GET"
      data-path="api/health"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-health', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-health"
                    onclick="tryItOut('GETapi-health');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-health"
                    onclick="cancelTryOut('GETapi-health');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-health"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/health</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-health"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-health"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-health"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                <h1 id="usuarios">Usuários</h1>

    <p>Gestão de usuários da clínica (RBAC)</p>

                                <h2 id="usuarios-GETapi-v1-users">Listar usuários</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Lista usuários da clínica com paginação (15/pág) e busca opcional</p>

<span id="example-requests-GETapi-v1-users">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request GET \
    --get "http://localhost/api/v1/users" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json"</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/users"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};


fetch(url, {
    method: "GET",
    headers,
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-GETapi-v1-users">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-GETapi-v1-users" hidden>
    <blockquote>Received response<span
                id="execution-response-status-GETapi-v1-users"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-GETapi-v1-users"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-GETapi-v1-users" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-GETapi-v1-users">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-GETapi-v1-users" data-method="GET"
      data-path="api/v1/users"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('GETapi-v1-users', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-GETapi-v1-users"
                    onclick="tryItOut('GETapi-v1-users');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-GETapi-v1-users"
                    onclick="cancelTryOut('GETapi-v1-users');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-GETapi-v1-users"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-green">GET</small>
            <b><code>api/v1/users</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="GETapi-v1-users"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="GETapi-v1-users"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="GETapi-v1-users"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        </form>

                    <h2 id="usuarios-POSTapi-v1-users">Criar usuário</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Cria usuário e envia e-mail de convite para definição de senha</p>

<span id="example-requests-POSTapi-v1-users">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request POST \
    "http://localhost/api/v1/users" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"name\": \"Ana Lima\",
    \"email\": \"ana@luxclin.app.br\",
    \"role\": \"professional\"
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/users"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "name": "Ana Lima",
    "email": "ana@luxclin.app.br",
    "role": "professional"
};

fetch(url, {
    method: "POST",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-POSTapi-v1-users">
            <blockquote>
            <p>Example response (201):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-POSTapi-v1-users" hidden>
    <blockquote>Received response<span
                id="execution-response-status-POSTapi-v1-users"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-POSTapi-v1-users"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-POSTapi-v1-users" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-POSTapi-v1-users">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-POSTapi-v1-users" data-method="POST"
      data-path="api/v1/users"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('POSTapi-v1-users', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-POSTapi-v1-users"
                    onclick="tryItOut('POSTapi-v1-users');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-POSTapi-v1-users"
                    onclick="cancelTryOut('POSTapi-v1-users');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-POSTapi-v1-users"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-black">POST</small>
            <b><code>api/v1/users</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="POSTapi-v1-users"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="POSTapi-v1-users"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="POSTapi-v1-users"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="name"                data-endpoint="POSTapi-v1-users"
               value="Ana Lima"
               data-component="body">
    <br>
<p>Nome completo do usuário. validation.min validation.max. Example: <code>Ana Lima</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>email</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="email"                data-endpoint="POSTapi-v1-users"
               value="ana@luxclin.app.br"
               data-component="body">
    <br>
<p>E-mail do usuário (único no sistema). validation.email validation.max. Example: <code>ana@luxclin.app.br</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>role</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="role"                data-endpoint="POSTapi-v1-users"
               value="professional"
               data-component="body">
    <br>
<p>Papel: admin, professional ou receptionist. Example: <code>professional</code></p>
Must be one of:
<ul style="list-style-type: square;"><li><code>admin</code></li> <li><code>professional</code></li> <li><code>receptionist</code></li></ul>
        </div>
        </form>

                    <h2 id="usuarios-PUTapi-v1-users--user_id-">Editar usuário</h2>

<p>
<small class="badge badge-darkred">requires authentication</small>
</p>

<p>Atualiza nome, papel e/ou status (ativo/inativo) do usuário</p>

<span id="example-requests-PUTapi-v1-users--user_id-">
<blockquote>Example request:</blockquote>


<div class="bash-example">
    <pre><code class="language-bash">curl --request PUT \
    "http://localhost/api/v1/users/019e4264-cf12-72b1-8132-140929e29300" \
    --header "Authorization: Bearer {SEU_ACCESS_TOKEN}" \
    --header "Content-Type: application/json" \
    --header "Accept: application/json" \
    --data "{
    \"name\": \"b\",
    \"role\": \"receptionist\",
    \"is_active\": true
}"
</code></pre></div>


<div class="javascript-example">
    <pre><code class="language-javascript">const url = new URL(
    "http://localhost/api/v1/users/019e4264-cf12-72b1-8132-140929e29300"
);

const headers = {
    "Authorization": "Bearer {SEU_ACCESS_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
};

let body = {
    "name": "b",
    "role": "receptionist",
    "is_active": true
};

fetch(url, {
    method: "PUT",
    headers,
    body: JSON.stringify(body),
}).then(response =&gt; response.json());</code></pre></div>

</span>

<span id="example-responses-PUTapi-v1-users--user_id-">
            <blockquote>
            <p>Example response (200):</p>
        </blockquote>
                <pre>

<code class="language-json" style="max-height: 300px;">{
    &quot;data&quot;: []
}</code>
 </pre>
    </span>
<span id="execution-results-PUTapi-v1-users--user_id-" hidden>
    <blockquote>Received response<span
                id="execution-response-status-PUTapi-v1-users--user_id-"></span>:
    </blockquote>
    <pre class="json"><code id="execution-response-content-PUTapi-v1-users--user_id-"
      data-empty-response-text="<Empty response>" style="max-height: 400px;"></code></pre>
</span>
<span id="execution-error-PUTapi-v1-users--user_id-" hidden>
    <blockquote>Request failed with error:</blockquote>
    <pre><code id="execution-error-message-PUTapi-v1-users--user_id-">

Tip: Check that you&#039;re properly connected to the network.
If you&#039;re a maintainer of ths API, verify that your API is running and you&#039;ve enabled CORS.
You can check the Dev Tools console for debugging information.</code></pre>
</span>
<form id="form-PUTapi-v1-users--user_id-" data-method="PUT"
      data-path="api/v1/users/{user_id}"
      data-authed="1"
      data-hasfiles="0"
      data-isarraybody="0"
      autocomplete="off"
      onsubmit="event.preventDefault(); executeTryOut('PUTapi-v1-users--user_id-', this);">
    <h3>
        Request&nbsp;&nbsp;&nbsp;
                    <button type="button"
                    style="background-color: #8fbcd4; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-tryout-PUTapi-v1-users--user_id-"
                    onclick="tryItOut('PUTapi-v1-users--user_id-');">Try it out ⚡
            </button>
            <button type="button"
                    style="background-color: #c97a7e; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-canceltryout-PUTapi-v1-users--user_id-"
                    onclick="cancelTryOut('PUTapi-v1-users--user_id-');" hidden>Cancel 🛑
            </button>&nbsp;&nbsp;
            <button type="submit"
                    style="background-color: #6ac174; padding: 5px 10px; border-radius: 5px; border-width: thin;"
                    id="btn-executetryout-PUTapi-v1-users--user_id-"
                    data-initial-text="Send Request 💥"
                    data-loading-text="⏱ Sending..."
                    hidden>Send Request 💥
            </button>
            </h3>
            <p>
            <small class="badge badge-darkblue">PUT</small>
            <b><code>api/v1/users/{user_id}</code></b>
        </p>
                <h4 class="fancy-heading-panel"><b>Headers</b></h4>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Authorization</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Authorization" class="auth-value"               data-endpoint="PUTapi-v1-users--user_id-"
               value="Bearer {SEU_ACCESS_TOKEN}"
               data-component="header">
    <br>
<p>Example: <code>Bearer {SEU_ACCESS_TOKEN}</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Content-Type</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Content-Type"                data-endpoint="PUTapi-v1-users--user_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                                <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>Accept</code></b>&nbsp;&nbsp;
&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="Accept"                data-endpoint="PUTapi-v1-users--user_id-"
               value="application/json"
               data-component="header">
    <br>
<p>Example: <code>application/json</code></p>
            </div>
                        <h4 class="fancy-heading-panel"><b>URL Parameters</b></h4>
                    <div style="padding-left: 28px; clear: unset;">
                <b style="line-height: 2;"><code>user_id</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="user_id"                data-endpoint="PUTapi-v1-users--user_id-"
               value="019e4264-cf12-72b1-8132-140929e29300"
               data-component="url">
    <br>
<p>The ID of the user. Example: <code>019e4264-cf12-72b1-8132-140929e29300</code></p>
            </div>
                            <h4 class="fancy-heading-panel"><b>Body Parameters</b></h4>
        <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>name</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="name"                data-endpoint="PUTapi-v1-users--user_id-"
               value="b"
               data-component="body">
    <br>
<p>validation.min validation.max. Example: <code>b</code></p>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>role</code></b>&nbsp;&nbsp;
<small>string</small>&nbsp;
 &nbsp;
 &nbsp;
                <input type="text" style="display: none"
                              name="role"                data-endpoint="PUTapi-v1-users--user_id-"
               value="receptionist"
               data-component="body">
    <br>
<p>Example: <code>receptionist</code></p>
Must be one of:
<ul style="list-style-type: square;"><li><code>admin</code></li> <li><code>professional</code></li> <li><code>receptionist</code></li></ul>
        </div>
                <div style=" padding-left: 28px;  clear: unset;">
            <b style="line-height: 2;"><code>is_active</code></b>&nbsp;&nbsp;
<small>boolean</small>&nbsp;
 &nbsp;
 &nbsp;
                <label data-endpoint="PUTapi-v1-users--user_id-" style="display: none">
            <input type="radio" name="is_active"
                   value="true"
                   data-endpoint="PUTapi-v1-users--user_id-"
                   data-component="body"             >
            <code>true</code>
        </label>
        <label data-endpoint="PUTapi-v1-users--user_id-" style="display: none">
            <input type="radio" name="is_active"
                   value="false"
                   data-endpoint="PUTapi-v1-users--user_id-"
                   data-component="body"             >
            <code>false</code>
        </label>
    <br>
<p>Example: <code>true</code></p>
        </div>
        </form>

            

        
    </div>
    <div class="dark-box">
                    <div class="lang-selector">
                                                        <button type="button" class="lang-button" data-language-name="bash">bash</button>
                                                        <button type="button" class="lang-button" data-language-name="javascript">javascript</button>
                            </div>
            </div>
</div>
</body>
</html>
