<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

it('publica as portas do ambiente de desenvolvimento só no loopback do host, fora do alcance da rede local', function (): void {
    $services = Yaml::parseFile(base_path('docker-compose.yml'))['services'];

    $published = [];
    foreach ($services as $name => $service) {
        foreach ($service['ports'] ?? [] as $port) {
            $published[] = "{$name} {$port}";
        }
    }

    expect($published)->not->toBeEmpty()
        ->each->toMatch('/^\S+ 127\.0\.0\.1:/');
});
