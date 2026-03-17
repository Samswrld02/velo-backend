<?php

use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    // Public routes (BE-04: AuthController)
    // POST /login
    // POST /register

    // Public webhook — no Sanctum auth (BE-17: PostmarkInboundController)
    // POST /webhooks/postmark/inbound

    // Authenticated routes
    Route::middleware('auth:sanctum')->group(function () {
        // GET /me, POST /logout (BE-04)
        // GET /organizations (BE-12)

        // Org-scoped routes (BE-05: SetCurrentOrganization middleware)
        Route::middleware('org')->group(function () {
            // Tickets (BE-06, BE-07, BE-11)
            // Contacts (BE-08)
            // Inboxes (BE-09)
            // Notifications (BE-10)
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
