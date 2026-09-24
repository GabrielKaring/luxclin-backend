<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>Prontuário</title>
    <style>
        @page { margin: 28px 32px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #222; line-height: 1.4; }
        h1 { font-size: 16px; margin: 0 0 2px 0; }
        h2 { font-size: 12px; margin: 18px 0 6px 0; padding-bottom: 3px; border-bottom: 1px solid #999; }
        h3 { font-size: 11px; margin: 0; }
        p { margin: 2px 0; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; padding: 2px 4px 2px 0; }
        .muted { color: #666; }
        .label { width: 28%; color: #666; }
        .header td { vertical-align: bottom; }
        .header .issued { text-align: right; }
        .badge { display: inline-block; padding: 1px 6px; border: 1px solid #555; border-radius: 3px; font-size: 9px; }
        .badge-open { border-color: #b26a00; color: #b26a00; }
        .alert { margin-bottom: 4px; }
        .alert-type { font-weight: bold; }
        .entry { margin-bottom: 10px; padding: 6px 8px; border: 1px solid #ddd; page-break-inside: avoid; }
        .entry-head td { padding: 0; }
        .entry-head .status { text-align: right; }
        .text { white-space: pre-wrap; }
        .addendum { margin-top: 6px; padding-left: 8px; border-left: 2px solid #ccc; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td>
                <h1>{{ $clinic['name'] ?? 'Clínica' }}</h1>
                <p class="muted">Prontuário do paciente</p>
            </td>
            <td class="issued muted">Emitido em {{ $issued_at }}</td>
        </tr>
    </table>

    <h2>Identificação</h2>
    <table>
        <tr><td class="label">Nome</td><td>{{ $patient['name'] }}@if ($patient['is_vip']) <span class="badge">VIP</span>@endif</td></tr>
        @if ($patient['birth_date'] !== null)
            <tr><td class="label">Data de nascimento</td><td>{{ $patient['birth_date'] }}</td></tr>
        @endif
        <tr><td class="label">Idade</td><td>{{ $patient['age'] !== null ? $patient['age'].' anos' : '—' }}</td></tr>
        <tr><td class="label">Sexo</td><td>{{ $patient['gender'] ?? '—' }}</td></tr>
        <tr><td class="label">CPF</td><td>{{ $patient['cpf'] ?? '—' }}</td></tr>
        <tr><td class="label">Telefone</td><td>{{ $patient['phone'] ?? '—' }}</td></tr>
        <tr><td class="label">E-mail</td><td>{{ $patient['email'] ?? '—' }}</td></tr>
    </table>

    <h2>Resumo</h2>
    <table>
        <tr><td class="label">Sessões concluídas</td><td>{{ $summary['completed_sessions'] }}</td></tr>
        <tr><td class="label">Paciente desde</td><td>{{ $summary['first_visit'] ?? '—' }}</td></tr>
        <tr><td class="label">Última visita</td><td>{{ $summary['last_visit'] ?? '—' }}</td></tr>
        <tr><td class="label">Próximo agendamento</td><td>{{ $summary['next_appointment'] ?? '—' }}</td></tr>
        <tr><td class="label">Investimento total</td><td>{{ $summary['total_investment'] }}</td></tr>
    </table>

    <h2>Alertas</h2>
    @forelse ($alerts as $alert)
        <p class="alert"><span class="alert-type">{{ $alert['type'] }}:</span> <span class="text">{{ $alert['description'] }}</span></p>
    @empty
        <p class="muted">Nenhum alerta registrado.</p>
    @endforelse

    <h2>Sessões</h2>
    @forelse ($sessions as $session)
        <div class="entry">
            <table class="entry-head">
                <tr>
                    <td>
                        <h3>{{ $session['date'] }} · {{ $session['procedure'] ?? 'Procedimento não informado' }}</h3>
                        <p class="muted">{{ $session['professional'] ?? 'Profissional não informado' }}</p>
                    </td>
                    <td class="status"><span class="badge{{ $session['finalized'] ? '' : ' badge-open' }}">{{ $session['status'] }}</span></td>
                </tr>
            </table>

            @if (filled($session['notes']))
                <p><strong>Nota clínica</strong></p>
                <p class="text">{{ $session['notes'] }}</p>
            @endif

            @if ($session['skin_observations'] !== [])
                <p><strong>Observações de pele:</strong> {{ implode(', ', $session['skin_observations']) }}</p>
            @endif

            @if ($session['applied_products'] !== [])
                <p><strong>Produtos aplicados:</strong> {{ implode(', ', $session['applied_products']) }}</p>
            @endif

            @foreach ($session['addenda'] as $addendum)
                <div class="addendum">
                    <p class="muted">Adendo · {{ $addendum['author'] ?? 'Autor não informado' }} · {{ $addendum['date'] }}</p>
                    <p class="text">{{ $addendum['notes'] }}</p>
                </div>
            @endforeach
        </div>
    @empty
        <p class="muted">Nenhuma sessão com prontuário.</p>
    @endforelse

    <h2>Anotações</h2>
    @forelse ($notes as $note)
        <div class="entry">
            <p class="muted">{{ $note['author'] ?? 'Autor não informado' }} · {{ $note['date'] }}</p>
            <p class="text">{{ $note['content'] }}</p>
        </div>
    @empty
        <p class="muted">Nenhuma anotação registrada.</p>
    @endforelse
</body>
</html>
