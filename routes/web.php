<?php

use App\Http\Controllers\DiscordConnectionController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware('auth')->prefix('auth/discord')->name('auth.discord.')->group(function () {
    Route::get('redirect', [DiscordConnectionController::class, 'redirect'])->name('redirect');
    Route::get('callback', [DiscordConnectionController::class, 'callback'])->name('callback');
});
