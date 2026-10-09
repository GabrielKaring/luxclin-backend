<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Versão vigente dos termos de uso e da política de privacidade
    |--------------------------------------------------------------------------
    |
    | É esta versão que fica gravada no aceite do cadastro. Vem daqui, e nunca
    | do payload: versão informada pelo cliente não prova qual documento a
    | pessoa leu. Ao publicar documento novo, suba a versão aqui.
    |
    */
    'terms_version' => env('LEGAL_TERMS_VERSION', '2026-10-01'),

];
