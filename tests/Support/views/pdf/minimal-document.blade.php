@extends('pdf.layouts.document', ['issuer' => $issuer, 'issuedAt' => $issuedAt])

@section('title', 'Extrato de teste')

@section('content')
    <p>Conteúdo do documento de teste.</p>
@endsection
