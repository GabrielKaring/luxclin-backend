@extends('pdf.layouts.document', [
    'issuer' => 'Luxclin',
    'issuedAt' => $issued_at,
    'notice' => 'Este documento não é nota fiscal.',
])

@section('title', 'Recibo de pagamento')

@push('styles')
    .amount { font-size: 16px; font-weight: bold; color: #302D2A; }
@endpush

@section('content')
    <h2>Recebedor</h2>
    <table>
        <tr><td class="label">Nome</td><td>Luxclin</td></tr>
        @if ($luxclin['legal_line'])
            <tr><td class="label">Dados</td><td>{{ $luxclin['legal_line'] }}</td></tr>
        @endif
        @if ($luxclin['support_address'])
            <tr><td class="label">Contato</td><td>{{ $luxclin['support_address'] }}</td></tr>
        @endif
    </table>

    <h2>Pagador</h2>
    <table>
        <tr><td class="label">Clínica</td><td>{{ $clinic['name'] }}</td></tr>
        @if ($clinic['trade_name'])
            <tr><td class="label">Nome fantasia</td><td>{{ $clinic['trade_name'] }}</td></tr>
        @endif
        <tr><td class="label">CNPJ</td><td>{{ $clinic['document'] ?? '—' }}</td></tr>
    </table>

    <h2>Pagamento</h2>
    <table>
        <tr><td class="label">Valor</td><td class="amount">{{ $payment['amount'] }}</td></tr>
        <tr><td class="label">Referente a</td><td>{{ $payment['description'] }}</td></tr>
        <tr><td class="label">Plano</td><td>{{ $payment['plan'] }}</td></tr>
        <tr><td class="label">Ciclo</td><td>{{ $payment['interval'] ?? '—' }}</td></tr>
        <tr><td class="label">Período</td><td>{{ $payment['period'] ?? '—' }}</td></tr>
        <tr><td class="label">Data do pagamento</td><td>{{ $payment['paid_at'] }}</td></tr>
        <tr><td class="label">Forma de pagamento</td><td>{{ $payment['method'] }}</td></tr>
        <tr><td class="label">Código do pagamento</td><td>{{ $payment['id'] }}</td></tr>
        @if ($payment['gateway_id'])
            <tr><td class="label">Código na operadora</td><td>{{ $payment['gateway_id'] }}</td></tr>
        @endif
    </table>

    <p class="muted" style="margin-top: 16px;">Este documento comprova o pagamento da assinatura do Luxclin e não é nota fiscal.</p>
@endsection
