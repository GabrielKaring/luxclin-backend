<?php

declare(strict_types=1);

use App\Models\ClinicalRecordPhoto;
use App\Support\ClinicalPhotoUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->disk = 'clinical_served';

    Storage::fake($this->disk);

    config([
        "filesystems.disks.{$this->disk}" => [
            'driver' => 'local',
            'root' => Storage::disk($this->disk)->path(''),
            'throw' => true,
        ],
    ]);

    Storage::forgetDisk($this->disk);

    $this->photo = ClinicalRecordPhoto::factory()->create(['disk' => $this->disk]);

    Storage::disk($this->disk)->put($this->photo->path, 'CONTEUDO-ORIGINAL');
});

it('serve a miniatura pela URL assinada de thumbnail', function (): void {
    Storage::disk($this->disk)->put($this->photo->thumbnail_path, 'CONTEUDO-MINIATURA');

    $content = $this->get(ClinicalPhotoUrl::thumbnail($this->photo))->assertOk()->streamedContent();

    expect($content)->toBe('CONTEUDO-MINIATURA');
});

it('serve o original pela URL de thumbnail quando a foto não tem miniatura', function (): void {
    $this->photo->update(['thumbnail_path' => null]);

    $content = $this->get(ClinicalPhotoUrl::thumbnail($this->photo->fresh()))->assertOk()->streamedContent();

    expect($content)->toBe('CONTEUDO-ORIGINAL');
});

it('responde 404 a variante fora de full e thumb mesmo com assinatura válida', function (string $variant): void {
    $url = URL::temporarySignedRoute(
        'clinical.photos.serve',
        now()->addHour(),
        ['photo' => $this->photo->id, 'variant' => $variant],
    );

    $this->getJson($url)
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
})->with(['xpto', 'FULL']);

it('gera a URL assinada com a variante em minúsculas no caminho', function (string $method, string $variant): void {
    $this->freezeTime();

    $expected = URL::temporarySignedRoute(
        'clinical.photos.serve',
        now()->addMinutes((int) config('clinical.photo_url_ttl', 60)),
        ['photo' => $this->photo->id, 'variant' => $variant],
    );

    expect(ClinicalPhotoUrl::{$method}($this->photo))->toBe($expected);
})->with([
    'original' => ['full', 'full'],
    'miniatura' => ['thumbnail', 'thumb'],
]);
