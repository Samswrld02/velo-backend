<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\TicketController;
use App\Http\Controllers\Api\V1\TicketMessageController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    // Public auth routes (BE-04)
    Route::post('/login', [AuthController::class, 'login'])->name('auth.login');
    Route::post('/register', [AuthController::class, 'register'])->name('auth.register');

    // Public webhook — no Sanctum auth (BE-17: PostmarkInboundController)
    // POST /webhooks/postmark/inbound

    // Authenticated routes
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('auth.logout');

        // GET /organizations (BE-12)

        // Org-scoped routes (BE-05: SetCurrentOrganization middleware)
        Route::middleware('org')->group(function () {
            // Tickets (BE-06, BE-07, BE-11)
            Route::apiResource('tickets', TicketController::class);
            Route::get('tickets/{ticket}/messages', [TicketMessageController::class, 'index'])->name('tickets.messages.index');
            Route::post('tickets/{ticket}/messages', [TicketMessageController::class, 'store'])->name('tickets.messages.store');
            Route::post('tickets/{ticket}/reply', [TicketMessageController::class, 'reply'])->name('tickets.reply');
            // Contacts (BE-08)
            Route::apiResource('contacts', ContactController::class);
            // Inboxes (BE-09)
            // Notifications (BE-10)
            Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
            Route::patch('notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
            Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
            Route::delete('notifications/{notification}', [NotificationController::class, 'destroy'])->name('notifications.destroy');
            // Profiles & Organizations (BE-12)
            // Email Templates (BE-22)
            // Automation Rules (BE-23)
            // Discord (BE-24)
            // Trello (BE-25)
            // CRM (BE-19, BE-20)
            // Dashboard (BE-21)
            // Export (BE-28)

            // Admin-only routes (BE-05: RequireAdmin middleware)
            Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
                // User & Org Management (BE-26)
                // Cron Jobs & Monitoring (BE-27)
            });
        });
    });
});
