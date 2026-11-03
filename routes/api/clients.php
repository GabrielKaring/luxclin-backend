<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Client\ClientAlertController;
use App\Http\Controllers\Api\V1\Client\ClientController;
use App\Http\Controllers\Api\V1\Client\ClientDocumentController;
use App\Http\Controllers\Api\V1\Client\ClientExportController;
use App\Http\Controllers\Api\V1\Client\ClientImportController;
use App\Http\Controllers\Api\V1\Client\ClientNoteController;
use App\Http\Controllers\Api\V1\Client\MedicalRecordExportController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rotas do Módulo de Clientes/Pacientes
|--------------------------------------------------------------------------
|
| Acesso governado pelas permissões patients.*.
| A listagem, a leitura de um cliente, a dos seus atendimentos e a do resumo
| aceitam também medical-records.view, que é como o profissional chega ao
| paciente pelo prontuário; nesse caminho, sem medical-records.full-access, o
| ClientService só entrega quem ele atendeu.
| Clientes são usuários com o papel 'client'.
| Com a clínica bloqueada, a listagem e o PDF do prontuário continuam
| abertos: são o caminho para levar os prontuários embora. A exportação da
| lista de pacientes fica fora do clinic.readable e do clinic.writable pelo
| mesmo motivo, e só mostra a cada um os pedidos que ele mesmo fez.
|
*/

Route::get('/clients', [ClientController::class, 'index'])->middleware('permission:patients.view|medical-records.view')->withoutMiddleware('clinic.readable');
Route::post('/clients', [ClientController::class, 'store'])->middleware('permission:patients.create');
Route::withoutMiddleware(['clinic.readable', 'clinic.writable'])->middleware('permission:patients.export')->group(function (): void {
    Route::post('/clients/export', [ClientExportController::class, 'store'])->middleware('throttle:clients-export');
    Route::get('/clients/exports/latest', [ClientExportController::class, 'latest']);
    Route::get('/clients/exports/{id}', [ClientExportController::class, 'show'])->whereUuid('id');
});
Route::middleware(['permission:settings.manage-clinic', 'permission:patients.create'])->group(function (): void {
    Route::get('/clients/import/template', [ClientImportController::class, 'template']);
    Route::post('/clients/imports', [ClientImportController::class, 'store'])->middleware('throttle:clients-import');
    Route::get('/clients/imports/latest', [ClientImportController::class, 'latest']);
    Route::get('/clients/imports/{id}', [ClientImportController::class, 'show'])->whereUuid('id');
    Route::get('/clients/imports/{id}/rows', [ClientImportController::class, 'rows'])->whereUuid('id');
    Route::post('/clients/imports/{id}/preview', [ClientImportController::class, 'preview'])->middleware('throttle:clients-import')->whereUuid('id');
    Route::post('/clients/imports/{id}/confirm', [ClientImportController::class, 'confirm'])->middleware('throttle:clients-import')->whereUuid('id');
});
Route::get('/clients/{client}', [ClientController::class, 'show'])->middleware('permission:patients.view|medical-records.view');
Route::get('/clients/{client}/appointments', [ClientController::class, 'appointments'])->middleware('permission:patients.view|medical-records.view');
Route::get('/clients/{client}/summary', [ClientController::class, 'summary'])->middleware('permission:patients.view|medical-records.view');
Route::get('/clients/{client}/alerts', [ClientAlertController::class, 'index'])->middleware('permission:patients.view|medical-records.view');
Route::post('/clients/{client}/alerts', [ClientAlertController::class, 'store'])->middleware('permission:patients.edit|medical-records.create');
Route::put('/clients/{client}/alerts/{id}', [ClientAlertController::class, 'update'])->middleware('permission:patients.edit|medical-records.update')->whereUuid('id');
Route::delete('/clients/{client}/alerts/{id}', [ClientAlertController::class, 'destroy'])->middleware('permission:patients.edit|medical-records.update')->whereUuid('id');
Route::get('/clients/{client}/notes', [ClientNoteController::class, 'index'])->middleware('permission:medical-records.view');
Route::post('/clients/{client}/notes', [ClientNoteController::class, 'store'])->middleware('permission:medical-records.create');
Route::put('/clients/{client}/notes/{id}', [ClientNoteController::class, 'update'])->middleware('permission:medical-records.update')->whereUuid('id');
Route::delete('/clients/{client}/notes/{id}', [ClientNoteController::class, 'destroy'])->middleware('permission:medical-records.update')->whereUuid('id');
Route::get('/clients/{client}/medical-record.pdf', MedicalRecordExportController::class)->middleware(['permission:medical-records.view', 'throttle:medical-record-export'])->withoutMiddleware('clinic.readable');
Route::get('/clients/{client}/documents', [ClientDocumentController::class, 'index'])->middleware('permission:medical-records.view');
Route::post('/clients/{client}/documents', [ClientDocumentController::class, 'store'])->middleware(['permission:medical-records.create', 'throttle:clinical-upload']);
Route::delete('/clients/{client}/documents/{id}', [ClientDocumentController::class, 'destroy'])->middleware('permission:medical-records.update')->whereUuid('id');
Route::put('/clients/{client}', [ClientController::class, 'update'])->middleware('permission:patients.edit');
Route::delete('/clients/{client}', [ClientController::class, 'destroy'])->middleware('permission:patients.delete');
Route::delete('/clients/{client}/account', [ClientController::class, 'destroyAccount'])->middleware('permission:patients.delete');
