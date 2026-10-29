@use('App\Support\MailMarkdown')
@props(['preheader' => null, 'clinicFooter' => null])
<x-mail::layout :preheader="$preheader">
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="config('app.frontend_url')" />
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@if (isset($subcopy) || ! $clinicFooter)
<x-slot:subcopy>
<x-mail::subcopy>
@isset($subcopy)
{!! $subcopy !!}

@endisset
@unless ($clinicFooter)
Precisa de ajuda? Responda este e-mail ou escreva para [{{ config('mail.brand.support_address') }}](mailto:{{ config('mail.brand.support_address') }}).
@endunless
</x-mail::subcopy>
</x-slot:subcopy>
@endif

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
Luxclin · Gestão para clínicas de estética
@if (config('mail.brand.legal_line'))

{{ config('mail.brand.legal_line') }}
@endif

@if ($clinicFooter)
E-mail automático enviado pela Luxclin em nome da {{ MailMarkdown::escape($clinicFooter) }}.

Não quer receber? Fale com a clínica.
@else
E-mail transacional enviado porque existe uma conta associada a este endereço.
@endif
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
