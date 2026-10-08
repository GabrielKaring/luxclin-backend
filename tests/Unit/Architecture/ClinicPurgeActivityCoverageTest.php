<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Eloquent\ClinicPurgeRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Traits\LogsActivity;
use Symfony\Component\Finder\Finder;

uses(RefreshDatabase::class);

it('lista na eliminação da clínica todo model com clinic_id que grava histórico', function (): void {
    $logged = collect(Finder::create()->files()->in(app_path('Models'))->name('*.php'))
        ->map(fn ($file): string => 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()))
        ->filter(fn (string $class): bool => is_subclass_of($class, Model::class)
            && ! (new ReflectionClass($class))->isAbstract()
            && in_array(LogsActivity::class, class_uses_recursive($class), true)
            && ! in_array($class, [Clinic::class, User::class], true)
            && Schema::hasColumn((new $class)->getTable(), 'clinic_id'))
        ->values()
        ->all();

    $listed = (new ReflectionClassConstant(ClinicPurgeRepository::class, 'LOGGED_CLINIC_MODELS'))->getValue();

    expect($logged)->not->toBeEmpty()
        ->and(array_values(array_diff($logged, $listed)))->toBe([]);
});
