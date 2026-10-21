@extends('pdf.layouts.document', [
    'issuer' => $clinic['name'] ?? 'Clínica',
    'issuedAt' => $issued_at,
    'notice' => 'Documento com dados de saúde, de uso restrito ao atendimento do paciente.',
])

@section('title', 'Prontuário do paciente')

@push('styles')
    .badge-done { border-color: #3F6B4E; color: #3F6B4E; }
    .badge-open { border-color: #D4900A; color: #7A4A00; }
    .entry { margin-bottom: 10px; padding: 8px 10px; border: 1px solid #DDD9D3; page-break-inside: avoid; }
    .entry-head td { padding: 0; }
    .entry-head .status { text-align: right; }
    .addendum { margin-top: 6px; padding-left: 8px; border-left: 2px solid #F4BAC5; }
@endpush

@section('content')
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
        @if ($summary['total_investment'] !== null)
            <tr><td class="label">Investimento total</td><td>{{ $summary['total_investment'] }}</td></tr>
        @endif
    </table>

    <h2>Alertas</h2>
    @forelse ($alerts as $alert)
        <p class="panel"><span class="panel-title">{{ $alert['type'] }}:</span> <span class="text">{{ $alert['description'] }}</span></p>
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
                    <td class="status"><span class="badge {{ $session['finalized'] ? 'badge-done' : 'badge-open' }}">{{ $session['status'] }}</span></td>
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
@endsection
