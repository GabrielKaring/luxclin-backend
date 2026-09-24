<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>@yield('title')</title>
    <style>
        @page { margin: 32px 36px 72px 36px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; line-height: 1.5; color: #5E5A55; margin: 0; }
        h1 { font-size: 18px; line-height: 1.25; color: #302D2A; margin: 0 0 4px 0; }
        h2 { font-size: 12px; color: #302D2A; margin: 18px 0 8px 0; padding: 5px 8px; background-color: #F0EEE9; border-left: 3px solid #A83A52; }
        h3 { font-size: 10.5px; color: #302D2A; margin: 0; }
        p { margin: 2px 0; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; padding: 2px 4px 2px 0; }
        strong { color: #302D2A; }

        .brand { background-color: #3A2E31; padding: 12px 16px; }
        .brand td { vertical-align: middle; padding: 0; }
        .brand-mark { width: 24px; height: 24px; line-height: 18px; background-color: #A83A52; border-radius: 5px; color: #FFFFFF; font-size: 14px; text-align: center; }
        .brand .brand-name { padding-left: 9px; color: #F5EFF0; font-size: 14px; font-weight: bold; }
        .brand-name-accent { color: #F4BAC5; }
        .brand-issuer { text-align: right; color: #F5EFF0; font-size: 9px; }
        .brand-issuer strong { color: #F5EFF0; }
        .brand-issuer p { color: #F4BAC5; }

        .document-title { padding: 16px 0 6px 0; border-bottom: 1px solid #DDD9D3; }

        .footer { position: fixed; left: 0; right: 0; bottom: -52px; height: 40px; padding-top: 6px; border-top: 1px solid #DDD9D3; color: #9E9A94; font-size: 7.5px; line-height: 1.5; }
        .footer td { padding: 0; vertical-align: top; }
        .footer p { margin: 0 0 2px 0; }
        .footer .page-number { width: 22%; text-align: right; white-space: nowrap; }
        .page-number:after { content: "Página " counter(page); }

        .muted { color: #9E9A94; }
        .label { width: 28%; color: #9E9A94; }
        .text { white-space: pre-wrap; }
        .badge { display: inline-block; padding: 1px 6px; border: 1px solid #A83A52; color: #A83A52; font-size: 8px; font-weight: bold; }
        .badge-done { border-color: #3F6B4E; color: #3F6B4E; }
        .badge-open { border-color: #D4900A; color: #7A4A00; }
        .panel { margin-bottom: 4px; padding: 5px 8px; border-left: 3px solid #D4900A; background-color: #FDF4E7; color: #7A4A00; }
        .panel-title { font-weight: bold; }
        .entry { margin-bottom: 10px; padding: 8px 10px; border: 1px solid #DDD9D3; page-break-inside: avoid; }
        .entry-head td { padding: 0; }
        .entry-head .status { text-align: right; }
        .addendum { margin-top: 6px; padding-left: 8px; border-left: 2px solid #F4BAC5; }
    </style>
</head>
<body>
    <div class="footer">
        <table>
            <tr>
                <td>
                    <p>{{ $issuer }} · Emitido em {{ $issuedAt }}</p>
                    @isset($notice)
                        <p>{{ $notice }}</p>
                    @endisset
                </td>
                <td class="page-number"></td>
            </tr>
        </table>
    </div>

    <div class="brand">
        <table>
            <tr>
                <td style="width: 24px;"><div class="brand-mark">&#10022;</div></td>
                <td class="brand-name">Lux<span class="brand-name-accent">clin</span></td>
                <td class="brand-issuer">
                    <strong>{{ $issuer }}</strong>
                    <p>Emitido em {{ $issuedAt }}</p>
                </td>
            </tr>
        </table>
    </div>

    <div class="document-title">
        <h1>@yield('title')</h1>
    </div>

    @yield('content')
</body>
</html>
