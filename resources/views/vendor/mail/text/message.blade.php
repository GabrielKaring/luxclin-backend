@props(['clinicFooter' => null])
<x-mail::layout>
{{-- Body --}}
{{ $slot }}

{{-- Subcopy --}}
<x-slot:subcopy>
<x-mail::subcopy>
@isset($subcopy)
{{ $subcopy }}

@endisset
Precisa de ajuda? Responda este e-mail ou escreva para {{ config('mail.brand.support_address') }}.
</x-mail::subcopy>
</x-slot:subcopy>

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
Luxclin - Gestão para clínicas de estética
@if (config('mail.brand.legal_line'))
{{ config('mail.brand.legal_line') }}
@endif
@if ($clinicFooter)
E-mail automático enviado pela Luxclin em nome da {{ $clinicFooter }}.
Não quer receber? Fale com a clínica.
@else
E-mail transacional enviado porque existe uma conta associada a este endereço.
@endif
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
