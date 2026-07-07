<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Disco de armazenamento dos prontuários
    |--------------------------------------------------------------------------
    |
    | Disco (config/filesystems.php) onde as fotos clínicas são gravadas.
    | Em produção aponta para object storage S3-compatible (Cloudflare R2);
    | em desenvolvimento/testes pode usar 'local'. As fotos NUNCA ficam em
    | disco público — o acesso é sempre por URL assinada com TTL curto.
    |
    */
    'disk' => env('CLINICAL_DISK', 'clinical'),

    /*
    |--------------------------------------------------------------------------
    | Validade das URLs assinadas (minutos)
    |--------------------------------------------------------------------------
    |
    | LGPD: as fotos são dados sensíveis de saúde. A API nunca expõe o arquivo
    | diretamente; retorna apenas URLs assinadas com validade curta.
    |
    */
    'photo_url_ttl' => (int) env('CLINICAL_PHOTO_URL_TTL', 60),

    /*
    |--------------------------------------------------------------------------
    | Limites de upload
    |--------------------------------------------------------------------------
    */
    'max_photos_per_request' => 10,
    'max_photo_size_kb' => 5120,      // 5 MB
    'max_photo_dimension' => 4000,    // largura/altura máx. em px (anti image bomb)
    'thumbnail_size' => 200,          // 200x200 px

];
