<?php

use App\Http\Controllers\AccessController;
use Illuminate\Support\Facades\Route;

// Guests that reach an authenticated page go to the sign-in form on the home page.
Route::get('/login', fn () => redirect('/'))->name('login');

Route::post('/login', [AccessController::class, 'requestLink'])->name('login.request');
Route::get('/login/{token}', [AccessController::class, 'showConfirm'])->name('login.confirm');
Route::post('/login/{token}', [AccessController::class, 'confirm'])->name('login.consume');

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AccessController::class, 'logout'])->name('logout');
    Route::post('/projects/{project}/invite', [AccessController::class, 'invite'])->name('projects.invite');
    Route::post('/projects/{project}/remove', [AccessController::class, 'remove'])->name('projects.remove');
});
