@extends('pdf.layouts.document', [
    'issuer' => $clinic['name'] ?? 'Clínica',
    'issuedAt' => $issued_at,
])

@section('title', 'Extrato de comissões')

@push('styles')
    .statement th { padding: 4px 6px 4px 0; border-bottom: 1px solid #DDD9D3; color: #302D2A; font-size: 9px; text-align: left; }
    .statement td { padding: 4px 6px 4px 0; border-bottom: 1px solid #F0EEE9; }
    .statement tr { page-break-inside: avoid; }
    .amount { text-align: right; white-space: nowrap; }
    .statement th.amount { text-align: right; }
    .totals td { padding: 3px 0; }
    .totals .amount { width: 30%; }
    .totals .grand td { border-top: 1px solid #DDD9D3; font-weight: bold; color: #302D2A; }
@endpush

@section('content')
    <h2>Identificação</h2>
    <table>
        <tr><td class="label">Clínica</td><td>{{ $clinic['name'] ?? '—' }}</td></tr>
        <tr><td class="label">Profissional</td><td>{{ $professional['name'] }}</td></tr>
        <tr><td class="label">Competência</td><td>{{ $period }}</td></tr>
    </table>

    <h2>Comissões</h2>
    @if ($commissions === [])
        <p class="muted">Nenhuma comissão neste período.</p>
    @else
        <table class="statement">
            <thead>
                <tr>
                    <th>Data</th>
                    <th>Procedimento</th>
                    <th class="amount">Valor cobrado</th>
                    <th class="amount">Comissão combinada</th>
                    <th class="amount">Valor creditado</th>
                    <th>Situação</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($commissions as $commission)
                    <tr>
                        <td>{{ $commission['date'] ?? '—' }}</td>
                        <td>{{ $commission['procedure'] ?? 'Procedimento não informado' }}</td>
                        <td class="amount">{{ $commission['price'] }}</td>
                        <td class="amount">{{ $commission['agreed_commission'] }}</td>
                        <td class="amount">{{ $commission['amount'] }}</td>
                        <td>{{ $commission['status'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>Totais</h2>
    <table class="totals">
        <tr><td>Pago</td><td class="amount">{{ $totals['paid'] }}</td></tr>
        <tr><td>Em aberto</td><td class="amount">{{ $totals['open'] }}</td></tr>
        <tr class="grand"><td>Total do período</td><td class="amount">{{ $totals['total'] }}</td></tr>
    </table>
@endsection
