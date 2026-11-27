<?php

use App\Http\Controllers\Api\V1\Admin\OrganizationController as AdminOrganizationController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AutomationActionController;
use App\Http\Controllers\Api\V1\AutomationLogController;
use App\Http\Controllers\Api\V1\AutomationRuleController;
use App\Http\Controllers\Api\V1\BulkOperationController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\CrmActivityController;
use App\Http\Controllers\Api\V1\CrmAnalyticsController;
use App\Http\Controllers\Api\V1\CrmDealController;
use App\Http\Controllers\Api\V1\CrmPipelineController;
use App\Http\Controllers\Api\V1\CrmPipelineStageController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DiscordHookController;
use App\Http\Controllers\Api\V1\EmailBlockPatternController;
use App\Http\Controllers\Api\V1\EmailTemplateController;
use App\Http\Controllers\Api\V1\ExportController;
use App\Http\Controllers\Api\V1\GmailOAuthController;
use App\Http\Controllers\Api\V1\InboxController;
use App\Http\Controllers\Api\V1\InboxUserController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\PostmarkInboundController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\SavedViewController;
use App\Http\Controllers\Api\V1\SlaPolicyController;
use App\Http\Controllers\Api\V1\TicketActivityController;
use App\Http\Controllers\Api\V1\TicketAssigneeController;
use App\Http\Controllers\Api\V1\TicketBulkController;
use App\Http\Controllers\Api\V1\TicketController;
use App\Http\Controllers\Api\V1\TicketCountController;
use App\Http\Controllers\Api\V1\TicketEditorSnapshotController;
use App\Http\Controllers\Api\V1\TicketMentionableUserController;
use App\Http\Controllers\Api\V1\TicketMessageController;
use App\Http\Controllers\Api\V1\TicketNotepadController;
use App\Http\Controllers\Api\V1\TicketSuggestionController;
use App\Http\Controllers\Api\V1\TicketTagController;
use App\Http\Controllers\Api\V1\TrelloCommandController;
use App\Http\Controllers\Api\V1\TrelloController;
use App\Http\Controllers\Api\V1\UserRoleController;
use App\Http\Controllers\Discord\DiscordConnectionController;
use App\Http\Controllers\Discord\DiscordGuildController;
use App\Http\Middleware\VerifyDiscordBotToken;
use App\Http\Middleware\VerifyPostmarkWebhookSignature;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    // Public auth routes (BE-04)
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:login')
        ->name('auth.login');

    // Password reset
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:forgot-password')
        ->name('auth.forgot-password');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])
        ->name('auth.reset-password');

    // Public webhook — no Sanctum auth, verified by Postmark webhook token (BE-17)
    Route::post('/webhooks/postmark/inbound', [PostmarkInboundController::class, 'handle'])
        ->middleware([VerifyPostmarkWebhookSignature::class, 'throttle:60,1'])
        ->name('webhooks.postmark.inbound');

    // Called by the Velo Discord bot (/kanaal) — no Sanctum auth, verified by the shared bot token
    Route::post('/discord/guilds', [DiscordGuildController::class, 'store'])
        ->middleware([VerifyDiscordBotToken::class, 'throttle:30,1'])
        ->name('discord.guilds.store');

    // Authenticated routes
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('auth.logout');

        // Discord account link of the logged-in user — outside org middleware, it's per user
        Route::get('/discord/status', [DiscordConnectionController::class, 'status'])->name('discord.status');

        // Organizations — outside org middleware (no X-Organization-Id needed)
        Route::get('/organizations', [OrganizationController::class, 'index'])->name('organizations.index');

        // Admin-only routes — outside org middleware so orgs can be created without X-Organization-Id
        Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
            // User & Org Management (BE-26)
            Route::apiResource('users', UserRoleController::class)->except(['show']);
            // POST is correct per RFC 9110 §9.3.3: restore is a non-idempotent action on a
            // soft-deleted resource (uses {id} string, not route-model-binding with withTrashed).
            Route::post('users/{id}/restore', [UserRoleController::class, 'restore'])->name('users.restore');
            Route::apiResource('organizations', AdminOrganizationController::class);
            Route::get('organizations/{organization}/users', [AdminOrganizationController::class, 'listUsers'])
                ->name('organizations.users.index');
            Route::post('organizations/{organization}/users', [AdminOrganizationController::class, 'addUser'])
                ->name('organizations.users.store');
            Route::delete('organizations/{organization}/users/{user}', [AdminOrganizationController::class, 'removeUser'])
                ->name('organizations.users.destroy');
            Route::post('organizations/{organization}/logo', [AdminOrganizationController::class, 'uploadLogo'])
                ->name('organizations.logo');
            // Trello Commands (BE-25)
            Route::apiResource('trello-commands', TrelloCommandController::class)->middleware('org');
        });

        // Org-scoped routes (BE-05: SetCurrentOrganization middleware)
        Route::middleware('org')->group(function () {
            // Ticket Bulk Operations — registered before apiResource to prevent wildcard matching
            // POST is correct per RFC 9110 §9.3.3: these are non-idempotent actions that create
            // side-effect BulkOperation records for tracking, not simple state updates.
            Route::post('tickets/bulk', [TicketBulkController::class, 'update'])->name('tickets.bulk');
            Route::post('tickets/merge', [TicketBulkController::class, 'merge'])->name('tickets.merge');
            Route::get('tickets/counts', TicketCountController::class)->name('tickets.counts');
            Route::get('bulk-operations', [BulkOperationController::class, 'index'])->name('bulk-operations.index');
            Route::delete('bulk-operations/{bulkOperation}', [BulkOperationController::class, 'destroy'])->name('bulk-operations.destroy');

            // Tickets (BE-06, BE-07, BE-11)
            Route::apiResource('tickets', TicketController::class);
            // POST is correct per RFC 9110 §9.3.3: restore is a non-idempotent action on a
            // soft-deleted resource (uses {id} string, not route-model-binding with withTrashed).
            Route::post('tickets/{id}/restore', [TicketController::class, 'restore'])->name('tickets.restore');
            Route::get('tickets/{ticket}/messages', [TicketMessageController::class, 'index'])->name('tickets.messages.index');
            Route::post('tickets/{ticket}/messages', [TicketMessageController::class, 'store'])->name('tickets.messages.store');
            Route::post('tickets/{ticket}/reply', [TicketMessageController::class, 'reply'])->name('tickets.reply');
            Route::post('tickets/{ticket}/suggest-replies', TicketSuggestionController::class)
                ->middleware('throttle:30,1')
                ->name('tickets.suggest-replies');

            // Ticket Assignees (BE-11)
            // Ticket activity (timeline)
            Route::get('tickets/{ticket}/activity', [TicketActivityController::class, 'index'])->name('tickets.activity.index');
            Route::get('tickets/{ticket}/mentionable-users', TicketMentionableUserController::class)->name('tickets.mentionable-users');

            Route::get('tickets/{ticket}/assignees', [TicketAssigneeController::class, 'index'])->name('tickets.assignees.index');
            Route::post('tickets/{ticket}/assignees', [TicketAssigneeController::class, 'store'])->name('tickets.assignees.store');
            Route::delete('tickets/{ticket}/assignees/{assignee}', [TicketAssigneeController::class, 'destroy'])->name('tickets.assignees.destroy');

            // Tags — org-scoped definitions (BE-11)
            Route::apiResource('tags', TicketTagController::class);

            // Ticket Notepad (BE-11)
            Route::get('tickets/{ticket}/notepad', [TicketNotepadController::class, 'index'])->name('tickets.notepad.index');
            Route::post('tickets/{ticket}/notepad', [TicketNotepadController::class, 'store'])->name('tickets.notepad.store');
            Route::patch('tickets/{ticket}/notepad/reorder', [TicketNotepadController::class, 'reorder'])->name('tickets.notepad.reorder');
            Route::patch('tickets/{ticket}/notepad/{entry}', [TicketNotepadController::class, 'update'])->name('tickets.notepad.update');
            Route::delete('tickets/{ticket}/notepad/{entry}', [TicketNotepadController::class, 'destroy'])->name('tickets.notepad.destroy');

            // Editor Snapshots — collaborative editing state (BE-34)
            Route::get('tickets/{ticket}/editor-state/{type}', [TicketEditorSnapshotController::class, 'show'])->name('tickets.editor-state.show');
            Route::patch('tickets/{ticket}/editor-state/{type}', [TicketEditorSnapshotController::class, 'update'])->name('tickets.editor-state.update');
            Route::delete('tickets/{ticket}/editor-state/{type}', [TicketEditorSnapshotController::class, 'destroy'])->name('tickets.editor-state.destroy');

            // Automation Logs (OE-02a)
            Route::get('tickets/{ticket}/automation-logs', [AutomationLogController::class, 'index'])
                ->name('tickets.automation-logs.index');

            // Contacts (BE-08)
            Route::apiResource('contacts', ContactController::class);
            // POST is correct per RFC 9110 §9.3.3: restore is a non-idempotent action on a
            // soft-deleted resource (uses {id} string, not route-model-binding with withTrashed).
            Route::post('contacts/{id}/restore', [ContactController::class, 'restore'])->name('contacts.restore');
            // Inboxes (BE-09)
            Route::apiResource('inboxes', InboxController::class);
            Route::post('inboxes/{inbox}/sync-gmail', [InboxController::class, 'syncGmail'])->name('inboxes.sync-gmail');
            Route::get('inboxes/{inbox}/users', [InboxUserController::class, 'index'])->name('inboxes.users.index');
            Route::post('inboxes/{inbox}/users', [InboxUserController::class, 'store'])->name('inboxes.users.store');
            Route::delete('inboxes/{inbox}/users/{user}', [InboxUserController::class, 'destroy'])->name('inboxes.users.destroy');
            // Notifications (BE-10)
            Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
            Route::patch('notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
            Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
            Route::delete('notifications/{notification}', [NotificationController::class, 'destroy'])->name('notifications.destroy');
            // Profiles & Organizations (BE-12)
            Route::patch('/organizations/{organization}', [OrganizationController::class, 'update'])->name('organizations.update');
            Route::post('/organizations/{organization}/logo', [OrganizationController::class, 'uploadLogo'])->name('organizations.logo');
            Route::get('/profiles', [ProfileController::class, 'index'])->name('profiles.index');
            Route::patch('/profiles/{user}', [ProfileController::class, 'update'])->name('profiles.update');
            // Gmail OAuth (BE-14)
            Route::post('gmail/oauth/exchange', [GmailOAuthController::class, 'exchange'])->name('gmail.oauth.exchange');
            // Email Block Patterns (BE-18)
            Route::apiResource('email-block-patterns', EmailBlockPatternController::class);
            // Email Templates (BE-22)
            Route::apiResource('email-templates', EmailTemplateController::class);
            // SLA Policies (BE-29)
            Route::apiResource('sla-policies', SlaPolicyController::class);
            // Automation Rules (BE-23)
            Route::apiResource('automation-rules', AutomationRuleController::class);
            Route::apiResource('automation-rules/{rule}/actions', AutomationActionController::class)->except(['show']);
            // Discord (BE-24)
            Route::patch('inboxes/{inbox}/discord', [DiscordHookController::class, 'update'])->name('inboxes.discord');
            Route::get('discord/guilds', [DiscordGuildController::class, 'index'])->name('discord.guilds.index');
            // Trello (BE-25)
            Route::get('trello/oauth-url', [TrelloController::class, 'oauthUrl'])->name('trello.oauth-url');
            Route::get('trello/boards', [TrelloController::class, 'boards'])->name('trello.boards');
            Route::get('trello/boards/{boardId}/lists', [TrelloController::class, 'boardLists'])->name('trello.boards.lists');
            Route::post('trello/cards', [TrelloController::class, 'createCard'])->name('trello.cards.store');
            Route::get('tickets/{ticket}/trello', [TrelloController::class, 'showConnection'])->name('tickets.trello.show');
            Route::post('tickets/{ticket}/trello', [TrelloController::class, 'storeConnection'])->name('tickets.trello.store');
            Route::delete('tickets/{ticket}/trello', [TrelloController::class, 'destroyConnection'])->name('tickets.trello.destroy');
            // CRM Analytics (BE-36)
            Route::get('crm/analytics', [CrmAnalyticsController::class, 'index'])->name('crm.analytics');
            // CRM Pipelines & Deals (BE-19)
            Route::apiResource('crm/pipelines', CrmPipelineController::class);
            Route::apiResource('crm/pipelines/{pipeline}/stages', CrmPipelineStageController::class);
            Route::patch('crm/deals/{deal}/move', [CrmDealController::class, 'move'])->name('crm.deals.move');
            Route::apiResource('crm/deals', CrmDealController::class);
            // CRM Activities (BE-20)
            Route::apiResource('crm/activities', CrmActivityController::class);
            // Dashboard (BE-21)
            Route::get('dashboard/stats', [DashboardController::class, 'stats'])->name('dashboard.stats');
            Route::get('dashboard/trend', [DashboardController::class, 'trend'])->name('dashboard.trend');
            Route::get('dashboard/agent-stats', [DashboardController::class, 'agentStats'])->name('dashboard.agent-stats');
            Route::get('dashboard/activity-feed', [DashboardController::class, 'activityFeed'])->name('dashboard.activity-feed');
            Route::get('dashboard/my-stats', [DashboardController::class, 'myStats'])->name('dashboard.my-stats');
            // Saved Views
            Route::apiResource('saved-views', SavedViewController::class);
            Route::post('saved-views/{savedView}/share', [SavedViewController::class, 'share'])->name('saved-views.share');
            Route::delete('saved-views/{savedView}/share', [SavedViewController::class, 'unshare'])->name('saved-views.unshare');
            Route::get('shared-views', [SavedViewController::class, 'sharedIndex'])->name('shared-views.index');
            // Ticket Export (BE-28)
            Route::get('export/tickets', [ExportController::class, 'tickets'])->name('export.tickets');

        });
    });
});
