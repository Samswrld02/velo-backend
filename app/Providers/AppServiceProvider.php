<?php

namespace App\Providers;

use App\Enums\ErrorCode;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\CrmActivity;
use App\Models\CrmDeal;
use App\Models\CrmPipeline;
use App\Models\EmailBlockPattern;
use App\Models\EmailTemplate;
use App\Models\Inbox;
use App\Models\InboxAutomationRule;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\SavedView;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketTag;
use App\Models\User;
use App\Observers\ActivityLogObserver;
use App\Observers\OrganizationObserver;
use App\Observers\TicketNumberObserver;
use App\Policies\AutomationRulePolicy;
use App\Policies\ContactPolicy;
use App\Policies\CrmActivityPolicy;
use App\Policies\CrmDealPolicy;
use App\Policies\CrmPipelinePolicy;
use App\Policies\EmailBlockPatternPolicy;
use App\Policies\EmailTemplatePolicy;
use App\Policies\InboxPolicy;
use App\Policies\NotificationPolicy;
use App\Policies\OrganizationPolicy;
use App\Policies\SavedViewPolicy;
use App\Policies\SlaPolicyPolicy;
use App\Policies\TicketPolicy;
use App\Policies\TicketTagPolicy;
use App\Services\HtmlSanitizerService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use SocialiteProviders\Discord\DiscordExtendSocialite;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(HtmlSanitizerService::class, fn (): HtmlSanitizerService => new HtmlSanitizerService(
            disableCache: $this->app->environment('testing'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        JsonResource::withoutWrapping();

        ActivityLog::observe(ActivityLogObserver::class);
        Organization::observe(OrganizationObserver::class);
        Ticket::observe(TicketNumberObserver::class);

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('forgot-password', function (Request $request) {
            return Limit::perMinute(5)
                ->by(Str::lower($request->input('email', '')).'|'.$request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json([
                        'message' => 'Te veel verzoeken. Probeer het over een minuut opnieuw.',
                        'code' => ErrorCode::RateLimitExceeded->value,
                    ], 429, $headers);
                });
        });

        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)
                ->by(Str::lower($request->input('email', '')).'|'.$request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json([
                        'message' => 'Te veel inlogpogingen. Probeer het over een minuut opnieuw.',
                        'code' => ErrorCode::RateLimitExceeded->value,
                    ], 429, $headers);
                });
        });

        // The reset form lives in the SPA, so the mail links to the frontend page
        // instead of Laravel's default (non-existent) password.reset route.
        ResetPassword::createUrlUsing(function (User $notifiable, string $token): string {
            return config('app.frontend_url').'/reset-password?token='.$token
                .'&email='.urlencode($notifiable->getEmailForPasswordReset());
        });

        Gate::before(function (User $user, string $ability): ?bool {
            return $user->isAdmin() ? true : null;
        });

        Gate::policy(Ticket::class, TicketPolicy::class);
        Gate::policy(Contact::class, ContactPolicy::class);
        Gate::policy(Inbox::class, InboxPolicy::class);
        Gate::policy(Organization::class, OrganizationPolicy::class);
        Gate::policy(Notification::class, NotificationPolicy::class);
        Gate::policy(TicketTag::class, TicketTagPolicy::class);
        Gate::policy(CrmPipeline::class, CrmPipelinePolicy::class);
        Gate::policy(CrmDeal::class, CrmDealPolicy::class);
        Gate::policy(CrmActivity::class, CrmActivityPolicy::class);
        Gate::policy(EmailBlockPattern::class, EmailBlockPatternPolicy::class);
        Gate::policy(EmailTemplate::class, EmailTemplatePolicy::class);
        Gate::policy(InboxAutomationRule::class, AutomationRulePolicy::class);
        Gate::policy(SavedView::class, SavedViewPolicy::class);
        Gate::policy(SlaPolicy::class, SlaPolicyPolicy::class);

        // Register the community Discord provider for Socialite
        Event::listen(
            SocialiteWasCalled::class,
            [DiscordExtendSocialite::class, 'handle']
        );
    }
}
