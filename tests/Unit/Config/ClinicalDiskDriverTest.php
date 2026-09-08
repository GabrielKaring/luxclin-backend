<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;

it('resolve o disco clinical para o adapter S3 real sem depender de Storage::fake', function (): void {
    $disk = Storage::disk('clinical');

    expect($disk->getAdapter())->toBeInstanceOf(AwsS3V3Adapter::class);
});
