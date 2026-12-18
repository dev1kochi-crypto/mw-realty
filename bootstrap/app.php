<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('landing-pages:cleanup-temp-images')->daily();
        $schedule->command('portal:notify-expiring-documents')->daily();
        $schedule->command('facebook:check-page-tokens')->dailyAt('08:00')->withoutOverlapping();
        // Morning-before reminder for subscriptions that auto-renew tomorrow (UAE time).
        $schedule->command('portal:remind-subscription-renewals')->dailyAt('09:00')->timezone(\App\Console\Commands\RemindSubscriptionRenewals::TIMEZONE)->withoutOverlapping();
        $schedule->command('properties:expire-featured')->everyFifteenMinutes();
        // Lead follow-ups due in the next 15 minutes: bell + email to the responsible agent / agency.
        // The overlap lock expires after 10 minutes (default 24 h), so one crashed run can't silence reminders for a day.
        $schedule->command('leads:send-follow-up-reminders')->everyFiveMinutes()->withoutOverlapping(10);
        // Credits past their validity (balances also expire on the spot whenever a wallet is read or used).
        $schedule->command('credits:expire')->hourly()->withoutOverlapping();
        // Client ads still unreviewed when their booked time ended: closed and refunded.
        $schedule->command('ads:settle')->everyFifteenMinutes()->withoutOverlapping();
        // CRM › Ads (connected ad accounts): new Meta lead-form leads + retries, and account health / dashboard cache.
        $schedule->command('ad-manager:sync-leads')->everyTenMinutes()->withoutOverlapping();
        $schedule->command('ad-manager:sync')->hourly()->withoutOverlapping();
        $schedule->command('visitors:prune')->dailyAt('03:30')->withoutOverlapping();
        // Spam Enquiries older than 90 days (and their held uploads) — SpamSubmission::prunable().
        $schedule->command('model:prune', ['--model' => [\App\Models\Spam\SpamSubmission::class]])->dailyAt('03:40')->withoutOverlapping();
        // Anonymous marketplace demand (Buyer Demand on listings, CRM › Market Demand): today + yesterday,
        // so events are counted before visitors:prune drops anonymous ones.
        $schedule->command('market-demand:aggregate')->hourlyAt(10)->withoutOverlapping();
        // Live currency rates for the switcher and /compare — only when CURRENCY_RATES_AUTO_SYNC=true.
        $schedule->command('currencies:sync-rates')->hourly()->withoutOverlapping()->when(fn () => config('services.exchange_rates.auto_sync'));
        // DLD permits: unpublish listings whose permit expired, remind 7 days before (UAE midnight).
        $schedule->command('properties:expire-permits')->dailyAt('00:05')->timezone(\App\Console\Commands\RemindSubscriptionRenewals::TIMEZONE)->withoutOverlapping();
        $schedule->call(fn () => app(\App\Services\NewsletterCampaignService::class)->sendDueContent())->everyFifteenMinutes();
        // Every email (KYC, leads, enquiries…) is queued. On hosting without a supervisor-managed
        // `queue:work`, this drains the queue once a minute off the existing schedule:run cron.
        $schedule->command('queue:work --stop-when-empty --tries=3 --max-time=50')->everyMinute()->withoutOverlapping();
        // Long imports (Property Finder sync) on their own worker, so they never hold up the emails above.
        $schedule->command('queue:work imports --queue=imports --stop-when-empty --tries=1 --timeout=3600 --max-time=50')->everyMinute()->withoutOverlapping(90);
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // Only the portal routes use Laravel's built-in auth/guest middleware
        // (the CMS admin uses its own cms.auth/cms.permission middleware), so
        // these redirects only ever apply to /portal/* requests.
        $middleware->redirectGuestsTo(fn ($request) => route('portal.login'));
        $middleware->redirectUsersTo(fn ($request) => route('crm.app', 'dashboard'));

        // Every /api/* JSON reply is {success, message, data} (see App\Support\ApiEnvelope).
        $middleware->api(append: [\App\Http\Middleware\ApiEnvelopeResponse::class]);

        $middleware->web(append: [
            \App\Http\Middleware\EnforceAccountSecurity::class,
            \App\Http\Middleware\AuthorizeCmsAction::class,
            \App\Http\Middleware\ValidateAdminInput::class,
            \App\Http\Middleware\AtomicAdminChanges::class,
        ]);

        // The visitor-tracking cookie is a random id, not a secret — left unencrypted so the
        // stateless API forms (POST /api/contact) can read it too. The page tracker's beacons
        // (sent as the visitor leaves a page) can't carry the CSRF header.
        $middleware->encryptCookies(except: [\App\Services\Visitors\VisitorTracker::COOKIE]);
        $middleware->validateCsrfTokens(except: ['track/*']);

        $middleware->alias([
            'portal.or.cms' => \App\Http\Middleware\PortalOrCmsAuth::class,
            'customer.auth' => \App\Http\Middleware\EnsureCustomerAuthenticated::class,
            'portal.approved' => \App\Http\Middleware\EnsurePortalAccountApproved::class,
            'plan.feature' => \App\Http\Middleware\EnsurePlanIncludesFeature::class,
            'credits.enabled' => \App\Http\Middleware\EnsureCreditsEnabled::class,
            'portal.2fa' =>\App\Http\Middleware\EnsurePortalTwoFactor::class,
            'crm.auth' => \App\Http\Middleware\Crm\AuthenticateCrm::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // /api/* always answers in JSON (401/404/422/429…), even when the client — e.g. the mobile
        // app — doesn't send `Accept: application/json`; otherwise a validation error would
        // redirect and an unauthenticated request would bounce to the portal login page.
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->expectsJson());

        // Errors (validation, 401/403/404/429, 500…) use the same {success, message, data} envelope
        // as successful replies — including 404s for unknown routes, which no route middleware sees.
        $exceptions->respond(function ($response, \Throwable $e, $request) {
            if ($response instanceof \Illuminate\Http\JsonResponse && \App\Support\ApiEnvelope::applies($request)) {
                return \App\Support\ApiEnvelope::wrap($response, $request);
            }

            return $response;
        });
    })->create();
