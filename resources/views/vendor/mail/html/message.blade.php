@props(['preheader' => null])
<x-mail::layout :preheader="$preheader">
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="config('app.frontend_url')" />
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
<x-slot:subcopy>
<x-mail::subcopy>
@isset($subcopy)
{!! $subcopy !!}

@endisset
Precisa de ajuda? Responda este e-mail ou escreva para [{{ config('mail.brand.support_address') }}](mailto:{{ config('mail.brand.support_address') }}).
</x-mail::subcopy>
</x-slot:subcopy>

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
Luxclin · Gestão para clínicas de estética
@if (config('mail.brand.legal_line'))

{{ config('mail.brand.legal_line') }}
@endif

E-mail transacional enviado porque existe uma conta associada a este endereço.
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
