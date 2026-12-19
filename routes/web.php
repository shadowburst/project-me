<?php

use App\Http\Controllers\PreferenceController;
use App\Http\Controllers\ProjectController;
use Illuminate\Support\Facades\Route;

require __DIR__.'/access.php';

Route::get('/', [ProjectController::class, 'show'])->name('home');
Route::post('/preferences/palette', [PreferenceController::class, 'palette'])
    ->middleware(['auth', 'throttle:60,1'])
    ->name('preferences.palette');
Route::middleware('auth')->controller(ProjectController::class)->group(function (): void {
    Route::get('/projects/{project}', 'show')->name('projects.show');
    Route::get('/projects/{project}/map', 'map')->name('projects.map');
    Route::get('/projects/{project}/items/{item}/versions', 'versions')->whereNumber('item')->name('projects.versions');
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::post('/projects', 'store')->name('projects.store');
        Route::post('/projects/{project}/chat', 'update')->name('projects.chat');
        Route::post('/projects/{project}/actions', 'update')->name('projects.actions');
    });
});
