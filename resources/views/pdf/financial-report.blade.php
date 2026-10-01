@extends('pdf.layouts.document', [
    'issuer' => $clinic['name'] ?? 'Clínica',
    'issuedAt' => $issued_at,
])

@section('title', 'Relatório financeiro')

@push('styles')
    .report th { padding: 4px 6px 4px 0; border-bottom: 1px solid #DDD9D3; color: #302D2A; font-size: 9px; text-align: left; }
    .report td { padding: 4px 6px 4px 0; border-bottom: 1px solid #F0EEE9; }
    .report tr { page-break-inside: avoid; }
    .amount { text-align: right; white-space: nowrap; }
    .report th.amount { text-align: right; }
    .summary td { padding: 3px 0; }
    .summary .amount { width: 30%; }
    .summary .grand td { border-top: 1px solid #DDD9D3; font-weight: bold; color: #302D2A; }
@endpush

@section('content')
    <h2>Identificação</h2>
    <table>
        <tr><td class="label">Clínica</td><td>{{ $clinic['name'] ?? '—' }}</td></tr>
        <tr><td class="label">Profissional</td><td>{{ $professional }}</td></tr>
        <tr><td class="label">Competência</td><td>{{ $period }}</td></tr>
    </table>

    @if ($notice !== null)
        <div class="panel">{{ $notice }}</div>
    @endif

    <h2>Resumo</h2>
    <table class="summary">
        <tr><td>Faturamento bruto</td><td class="amount">{{ $summary['gross_revenue'] }}</td></tr>
        <tr class="grand"><td>Resultado líquido</td><td class="amount">{{ $summary['net_profit'] }}</td></tr>
    </table>

    <h2>Atendimentos do período</h2>
    <table class="report">
        <thead>
            <tr>
                <th>Data</th>
                <th>Procedimento</th>
                <th>Profissional</th>
                <th class="amount">Valor cobrado</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($appointments as $appointment)
                <tr>
                    <td>{{ $appointment['date'] ?? '—' }}</td>
                    <td>{{ $appointment['procedure'] ?? 'Procedimento não informado' }}</td>
                    <td>{{ $appointment['professional'] ?? '—' }}</td>
                    <td class="amount">{{ $appointment['price'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>Faturamento por dia</h2>
    <table class="report">
        <thead>
            <tr>
                <th>Data</th>
                <th class="amount">Faturamento</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($daily_revenue as $day)
                <tr>
                    <td>{{ $day['date'] }}</td>
                    <td class="amount">{{ $day['revenue'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>Faturamento por procedimento</h2>
    <table class="report">
        <thead>
            <tr>
                <th>Procedimento</th>
                <th class="amount">Faturamento</th>
                <th class="amount">Atendimentos</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($procedures as $procedure)
                <tr>
                    <td>{{ $procedure['name'] ?? 'Procedimento não informado' }}</td>
                    <td class="amount">{{ $procedure['revenue'] }}</td>
                    <td class="amount">{{ $procedure['appointments_count'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endsection
