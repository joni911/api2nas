<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ApiController;
use App\Http\Controllers\ApiManagementController;
use App\Http\Controllers\DataApiController;
use App\Http\Controllers\S3BackupController;
use App\Http\Controllers\UserManagementController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::view('/', 'welcome');

// Health check endpoint
Route::get('/health', [ApiController::class, 'health']);

// Rute untuk manajemen user
Route::middleware(['auth'])->resource('user-management', UserManagementController::class)->names([
    'index' => 'user-management.index',
    'create' => 'user-management.create',
    'store' => 'user-management.store',
    'edit' => 'user-management.edit',
    'update' => 'user-management.update',
    'destroy' => 'user-management.destroy'
]);

// Rute untuk manajemen API key
Route::middleware(['auth'])->resource('api-management', ApiManagementController::class)->names([
    'index' => 'api-management.index',
    'create' => 'api-management.create',
    'store' => 'api-management.store',
    'show' => 'api-management.show',
    'edit' => 'api-management.edit',
    'update' => 'api-management.update',
    'destroy' => 'api-management.destroy'
]);

// Rute untuk manajemen data upload
Route::middleware(['auth'])->resource('data-api', DataApiController::class)->names([
    'index' => 'data-api.index',
    'show' => 'data-api.show',
    'destroy' => 'data-api.destroy'
]);

// Rute untuk backup manual file ke S3
Route::middleware(['auth'])->prefix('s3-backup')->name('s3-backup.')->group(function () {
    Route::get('/', [S3BackupController::class, 'index'])->name('index');
    Route::post('/preview', [S3BackupController::class, 'preview'])->name('preview');
    Route::post('/run', [S3BackupController::class, 'run'])->name('run');
    Route::post('/bulk/active-url', [S3BackupController::class, 'bulkActiveUrl'])->name('bulk-active-url');
    Route::post('/{id}/retry', [S3BackupController::class, 'retry'])->name('retry')->whereNumber('id');
    Route::post('/{id}/verify', [S3BackupController::class, 'verify'])->name('verify')->whereNumber('id');
    Route::post('/{id}/active-url', [S3BackupController::class, 'setActiveUrl'])->name('active-url')->whereNumber('id');
});

// Registrasi publik dimatikan. Akun hanya bisa dibuat oleh admin melalui User Management.
Auth::routes(['register' => false]);

Route::get('/home', [App\Http\Controllers\HomeController::class, 'index'])->name('home');
