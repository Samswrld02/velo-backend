<?php

use App\Http\Controllers\Discord\DiscordConnectionController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// discord oath endpoints
Route::middleware('auth')->prefix('auth/discord')->name('auth.discord.')->group(function () {
    Route::get('redirect', [DiscordConnectionController::class, 'redirect'])->name('redirect');
    Route::get('callback', [DiscordConnectionController::class, 'callback'])->name('callback');
});
