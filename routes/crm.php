<?php

use App\Http\Controllers\Crm\Account\NotificationController;
use App\Http\Controllers\Crm\Account\PlanController;
use App\Http\Controllers\Crm\Account\ProfileController;
use App\Http\Controllers\Crm\Account\TwoFactorController;
use App\Http\Controllers\Crm\Ads\AdController as CrmAdController;
use App\Http\Controllers\Crm\Ads\ManageAdController;
use App\Http\Controllers\Crm\Agents\AgentController;
use App\Http\Controllers\Crm\Agents\AgentInsightsController;
use App\Http\Controllers\Crm\Auth\AuthController;
use App\Http\Controllers\Crm\Credits\CreditController;
use App\Http\Controllers\Crm\Dashboard\DashboardController;
use App\Http\Controllers\Crm\HelpController;
use App\Http\Controllers\Crm\Integrations\FacebookController;
use App\Http\Controllers\Crm\Integrations\IntegrationController;
use App\Http\Controllers\Crm\Integrations\PropertyFinderController;
use App\Http\Controllers\Crm\Leads\LeadController;
use App\Http\Controllers\Crm\Leads\LeadFollowUpController;
use App\Http\Controllers\Crm\Leads\LeadImportController;
use App\Http\Controllers\Crm\Leads\LeadInsightsController;
use App\Http\Controllers\Crm\Leads\LeadNoteController;
use App\Http\Controllers\Crm\ListingSettings\WatermarkController;
use App\Http\Controllers\Crm\Marketing\MarketingPropertyController;
use App\Http\Controllers\Crm\Masters\LinkedLeadsController;
use App\Http\Controllers\Crm\Masters\PropertyOptionController;
use App\Http\Controllers\Crm\Masters\SourceController;
use App\Http\Controllers\Crm\Masters\StageController;
use App\Http\Controllers\Crm\Masters\TagController;
use App\Http\Controllers\Crm\NavigationController;
use App\Http\Controllers\Crm\NearbyPlaces\NearbyPlaceController;
use App\Http\Controllers\Crm\Properties\ListingPermitController;
use App\Http\Controllers\Crm\Properties\ListingReviewController;
use App\Http\Controllers\Crm\Properties\PremiumController;
use App\Http\Controllers\Crm\Properties\PropertyController;
use App\Http\Controllers\Crm\Properties\SoldListingController;
use App\Http\Controllers\Crm\Properties\PropertyFeatureController;
use App\Http\Controllers\Crm\Properties\PropertyFormController;
use App\Http\Controllers\Crm\Properties\PropertyGalleryController;
use App\Http\Controllers\Crm\Properties\PropertyImportController;
use App\Http\Controllers\Crm\Properties\PropertyInsightsController;
use App\Http\Controllers\Crm\Properties\PropertyInsightsIndexController;
use App\Http\Controllers\Crm\Properties\PropertySaleController;
use App\Http\Controllers\Crm\Reports\ReportController;
use App\Http\Controllers\Crm\Support\TicketController;
use App\Http\Controllers\Crm\WebsiteLeads\WebsiteLeadController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Agent / Company CRM API — /api/crm/*, route names crm.api.*
|--------------------------------------------------------------------------
| Used by the CRM mobile app (Bearer token from POST /api/crm/auth/login) and the /crm web
| app (the browser's portal session, or a Super Admin's CMS session for the global view).
| Mounted from routes/api.php. Modules move here from routes/web.php's /portal group one at a
| time — once a module's Vue screens are done, its old Portal controller, Blade views and
| /portal routes are deleted.
*/

Route::prefix('auth')->name('auth.')->controller(AuthController::class)->group(function () {
    Route::post('/login', 'login')->name('login')->middleware('throttle:admin-login');
    Route::post('/login/verify-email', 'verifyEmail')->name('login.verify-email')->middleware('throttle:otp-verify');
    Route::post('/login/resend-email', 'resendEmail')->name('login.resend-email')->middleware('throttle:otp-verify');
    Route::post('/login/two-factor', 'verifyTwoFactor')->name('login.two-factor')->middleware('throttle:otp-verify');
});

Route::middleware('crm.auth')->group(function () {
    // Reachable before 2FA set-up / KYC approval, so the app can tell the user what's missing.
    Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::get('/navigation', NavigationController::class)->name('navigation');
    Route::get('/help', [HelpController::class, 'index'])->name('help.index');
    Route::post('/assistant', \App\Http\Controllers\Crm\AssistantController::class)->name('assistant')->middleware('throttle:20,1');
    Route::post('/help/seen', [HelpController::class, 'seen'])->name('help.seen');
    Route::get('/help/{topic}', HelpController::class)->name('help')->where('topic', '[a-z0-9-]+');

    // Bell icon.
    Route::prefix('notifications')->name('notifications.')->controller(NotificationController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/read-all', 'markAllRead')->name('read-all');
        Route::post('/{id}/read', 'markRead')->name('read');
    });

    // Two-factor set-up has to be reachable while portal.2fa is still holding the account back.
    Route::prefix('account/two-factor')->name('account.two-factor.')->controller(TwoFactorController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('/setup', 'setup')->name('setup')->middleware('throttle:otp-verify');
        Route::post('/confirm', 'confirm')->name('confirm')->middleware('throttle:otp-verify');
        Route::post('/skip', 'skip')->name('skip');
        Route::post('/recovery-codes', 'regenerateRecoveryCodes')->name('recovery-codes')->middleware('throttle:otp-verify');
        Route::post('/forget-devices', 'forgetDevices')->name('forget-devices');
    });

    Route::middleware('portal.2fa')->group(function () {
        // My Profile — reachable before KYC approval: completing / fixing it is what unblocks approval.
        Route::prefix('profile')->name('profile.')->controller(ProfileController::class)->group(function () {
            Route::get('/', 'show')->name('show');
            Route::post('/', 'update')->name('update');
            Route::post('/avatar', 'uploadAvatar')->name('avatar.upload');
            Route::delete('/avatar', 'removeAvatar')->name('avatar.remove');
            Route::get('/brokerages', 'brokerages')->name('brokerages')->middleware('throttle:120,1');
            Route::get('/documents/{field}', 'document')->name('document');
            Route::post('/documents/{field}', 'uploadDocument')->name('document.upload');
            Route::delete('/documents/{field}', 'removeDocument')->name('document.remove');
            Route::post('/submit', 'submitForApproval')->name('submit');
            Route::post('/email/request', 'requestEmailChange')->name('email.request')->middleware('throttle:otp-verify');
            Route::post('/email/verify', 'verifyEmailChange')->name('email.verify')->middleware('throttle:otp-verify');
        });

        // Plans & billing. Choosing / buying a plan unlocks with KYC approval; payment history,
        // invoices and managing an existing subscription stay reachable regardless.
        Route::prefix('plans')->name('plans.')->controller(PlanController::class)->group(function () {
            Route::middleware('portal.approved')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::post('/coupon-check', 'checkCoupon')->name('coupon-check')->middleware('throttle:20,1');
                Route::post('/change-preview', 'previewChange')->name('change-preview');
                Route::post('/subscription/keep-plan', 'keepCurrentPlan')->name('subscription.keep-plan');
                Route::get('/checkout', 'checkout')->name('checkout');
                Route::post('/checkout/intent', 'checkoutIntent')->name('checkout.intent')->middleware('throttle:10,1');
                Route::post('/checkout/complete', 'checkoutComplete')->name('checkout.complete');
            });
            Route::post('/checkout/session', 'checkoutSession')->name('checkout.session');
            Route::post('/subscription/cancel', 'cancelSubscription')->name('subscription.cancel');
            Route::post('/subscription/resume', 'resumeSubscription')->name('subscription.resume');
            Route::post('/billing-portal', 'billingPortal')->name('billing-portal');
            Route::get('/payments', 'payments')->name('payments');
            Route::get('/payments/{id}/invoice', 'invoice')->name('invoice')->whereNumber('id');
            Route::get('/payments/{id}/invoice.pdf', 'invoicePdf')->name('invoice.pdf')->whereNumber('id');
        });

        // Dashboard — reachable before KYC approval, like the portal's.
        Route::get('/dashboard', DashboardController::class)->name('dashboard');

        // Leads — approved accounts only, like the portal's CRM menu.
        Route::prefix('leads')->name('leads.')->middleware('portal.approved')->group(function () {
            Route::controller(LeadController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::get('/meta', 'meta')->name('meta');
                Route::put('/table-columns', 'updateTableColumns')->name('table-columns');
                Route::get('/options/{type}', 'masterOptions')->name('options')->whereIn('type', ['stages', 'sources', 'tags']);
                Route::get('/owner-options', 'ownerOptions')->name('owner-options');
                Route::get('/facebook-page-options', 'facebookPageOptions')->name('facebook-page-options');
                Route::post('/bulk/stage', 'bulkStage')->name('bulk.stage');
                Route::post('/bulk/tags', 'bulkTags')->name('bulk.tags');
                Route::post('/bulk/delete', 'bulkDestroy')->name('bulk.delete');
                Route::post('/export', 'export')->name('export');
                Route::post('/distribute', 'distributeUnassigned')->name('distribute');
                Route::get('/assignment-settings', 'assignmentSettings')->name('assignment-settings');
                Route::put('/assignment-settings', 'updateAssignmentSettings')->name('assignment-settings.update');
                Route::get('/trashed', 'trashed')->name('trashed');
                Route::post('/trashed/bulk', 'bulkTrashed')->name('trashed.bulk');
                Route::post('/trashed/{id}/restore', 'restore')->name('restore')->whereNumber('id');
                Route::delete('/trashed/{id}', 'forceDestroy')->name('force-delete')->whereNumber('id');

                Route::get('/{id}', 'show')->name('show')->whereNumber('id');
                Route::put('/{id}', 'update')->name('update')->whereNumber('id');
                Route::patch('/{id}', 'updateFields')->name('fields')->whereNumber('id');
                Route::delete('/{id}', 'destroy')->name('destroy')->whereNumber('id');
                Route::put('/{id}/stage', 'updateStage')->name('stage')->whereNumber('id');
                Route::put('/{id}/tags', 'syncTags')->name('tags')->whereNumber('id');
                Route::post('/{id}/assign', 'assign')->name('assign')->whereNumber('id');
                Route::get('/{id}/insights/summary', 'insightsSummary')->name('insights.summary')->whereNumber('id');
                Route::get('/{id}/insights', 'insights')->name('insights')->whereNumber('id')->middleware('throttle:120,1');
                Route::post('/{id}/contacts', 'addContact')->name('contacts.store')->whereNumber('id');
                Route::put('/{id}/contacts/{contactId}/primary', 'setPrimaryContact')->name('contacts.primary')->whereNumber(['id', 'contactId']);
                Route::delete('/{id}/contacts/{contactId}', 'removeContact')->name('contacts.destroy')->whereNumber(['id', 'contactId']);
            });
            Route::post('/{id}/notes', [LeadNoteController::class, 'store'])->name('notes.store')->whereNumber('id');

            // Follow-ups (Call / WhatsApp / Email reminders) — on one lead, and the Follow-ups screen across leads.
            Route::controller(LeadFollowUpController::class)->group(function () {
                Route::get('/{id}/follow-ups', 'forLead')->name('follow-ups.lead')->whereNumber('id');
                Route::post('/{id}/follow-ups', 'store')->name('follow-ups.store')->whereNumber('id');
                Route::get('/follow-ups', 'index')->name('follow-ups.index');
                Route::put('/follow-ups/{id}', 'update')->name('follow-ups.update')->whereNumber('id');
                Route::post('/follow-ups/{id}/complete', 'complete')->name('follow-ups.complete')->whereNumber('id');
                Route::post('/follow-ups/{id}/cancel', 'cancel')->name('follow-ups.cancel')->whereNumber('id');
            });

            Route::controller(LeadImportController::class)->prefix('imports')->name('imports.')->group(function () {
                Route::post('/', 'store')->name('store');
                Route::get('/template', 'template')->name('template');
                Route::get('/facebook-sample', 'facebookSample')->name('facebook-sample');
                Route::get('/{leadImport}', 'status')->name('status')->middleware('throttle:120,1');
                Route::get('/{leadImport}/result', 'result')->name('result');
            });
        });

        Route::get('/lead-insights', [LeadInsightsController::class, 'index'])->name('lead-insights.index')->middleware(['portal.approved', 'plan.feature:lead_insights']);
        Route::get('/property-insights', PropertyInsightsIndexController::class)->name('property-insights.index')->middleware(['portal.approved', 'plan.feature:property_insights']);
        // Market Demand — anonymised, marketplace-wide demand by area (any area, not only the account's listings).
        Route::middleware(['portal.approved', 'plan.feature:market_demand'])->group(function () {
            Route::get('/market-demand', [\App\Http\Controllers\Crm\Insights\MarketDemandController::class, 'index'])->name('market-demand.index');
            Route::get('/market-demand/areas', [\App\Http\Controllers\Crm\Insights\MarketDemandController::class, 'areas'])->name('market-demand.areas');
        });

        // Website Leads — AI chat / form / customer-account visitors and the pool not routed to an
        // agency / agent yet. Super Admin only (checked in the controller).
        // Its "Spam" tab: website forms the spam checks held back (App\Services\Spam\SpamGuard).
        Route::prefix('website-leads/spam')->name('website-leads.spam.')->controller(\App\Http\Controllers\Crm\WebsiteLeads\SpamEnquiryController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/bulk', 'bulk')->name('bulk');
            Route::post('/{submission}/release', 'release')->name('release')->whereNumber('submission');
            Route::post('/{submission}/block', 'block')->name('block')->whereNumber('submission');
            Route::delete('/{submission}', 'destroy')->name('destroy')->whereNumber('submission');
        });
        Route::prefix('website-leads')->name('website-leads.')->controller(WebsiteLeadController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/transfer-targets', 'targets')->name('targets')->middleware('throttle:120,1');
            Route::post('/transfer', 'transfer')->name('transfer');
            Route::get('/{websiteLead}', 'show')->name('show')->whereNumber('websiteLead');
            Route::get('/{websiteLead}/insights/summary', 'insightsSummary')->name('insights.summary')->whereNumber('websiteLead');
            Route::get('/{websiteLead}/insights', 'insights')->name('insights')->whereNumber('websiteLead')->middleware('throttle:120,1');
        });

        // Properties + Commercial — one set of endpoints; index / create / store / reorder take
        // `segment` (residential | commercial), every per-listing action works on either.
        Route::prefix('properties')->name('properties.')->middleware('portal.approved')->group(function () {
            Route::controller(PropertyController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/create', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::post('/bulk-action', 'bulkAction')->name('bulk-action');
                Route::post('/reorder', 'reorder')->name('reorder');
                Route::get('/{id}', 'show')->name('show')->whereNumber('id');
                Route::get('/{id}/edit', 'edit')->name('edit')->whereNumber('id');
                Route::put('/{id}', 'update')->name('update')->whereNumber('id');
                Route::delete('/{id}', 'destroy')->name('destroy')->whereNumber('id');
                Route::post('/{id}/toggle-status', 'toggleStatus')->name('toggle-status')->whereNumber('id');
                Route::post('/{id}/move', 'move')->name('move')->whereNumber('id');
            });
            Route::controller(PropertyFormController::class)->group(function () {
                Route::get('/agent-options', 'agentOptions')->name('agent-options')->middleware('throttle:120,1');
                Route::get('/nearby-places', 'nearbyPlaces')->name('nearby-places');
                Route::post('/translate', 'translate')->name('translate')->middleware('throttle:60,1');
                Route::post('/write-copy', 'writeCopy')->name('write-copy')->middleware('throttle:20,1');
                Route::post('/permit/validate', 'validatePermit')->name('permit.validate')->middleware('throttle:30,1');
            });
            // Spreadsheet import — upload + map columns, then a background import (next to the Property Finder sync).
            Route::controller(PropertyImportController::class)->prefix('imports')->name('imports.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store')->middleware('throttle:20,1');
                Route::get('/template', 'template')->name('template');
                Route::get('/latest', 'latest')->name('latest');
                Route::post('/{propertyImport}/start', 'start')->name('start');
                Route::get('/{propertyImport}', 'status')->name('status')->middleware('throttle:120,1');
                Route::get('/{propertyImport}/result', 'result')->name('result');
            });
            Route::get('/{id}/insights', PropertyInsightsController::class)->name('insights')->whereNumber('id')->middleware(['throttle:120,1', 'plan.feature:property_insights']);
            Route::controller(PropertyFeatureController::class)->prefix('/{id}/feature')->name('feature.')->whereNumber('id')->group(function () {
                Route::post('/', 'store')->name('store');
                Route::put('/', 'update')->name('update');
                Route::delete('/', 'destroy')->name('destroy');
            });
            // Auto-fill the listing form from a brochure / listing sheet / permit (PDF or photo), nothing stored.
            Route::post('/autofill', \App\Http\Controllers\Crm\Properties\PropertyAutofillController::class)->name('autofill')->middleware('throttle:10,1');
            // Photo editor: the edited photo as the gallery will save it (JPEG + watermark), nothing stored.
            Route::post('/images/preview', [PropertyGalleryController::class, 'preview'])->name('images.preview')->middleware('throttle:60,1');
            Route::controller(PropertyGalleryController::class)->prefix('/{id}/images')->name('images.')->whereNumber('id')->group(function () {
                Route::delete('/', 'destroyAll')->name('destroy-all');
                Route::post('/reorder', 'reorder')->name('reorder');
                Route::delete('/{number}', 'destroy')->name('destroy')->whereNumber('number');
            });
            // Cinematic walkthrough (AI video made from the gallery photos).
            Route::controller(\App\Http\Controllers\Crm\Properties\PropertyWalkthroughController::class)->prefix('/{id}/walkthrough')->name('walkthrough.')->whereNumber('id')->group(function () {
                Route::get('/', 'show')->name('show');
                Route::post('/', 'store')->name('store')->middleware('throttle:6,1');
                Route::delete('/', 'destroy')->name('destroy');
            });
            Route::controller(PropertySaleController::class)->group(function () {
                Route::get('/{id}/sale-leads', 'leads')->name('sale-leads')->whereNumber('id');
                Route::post('/{id}/mark-sold', 'markSold')->name('mark-sold')->whereNumber('id');
            });
        });

        // Premium — every live / scheduled premium listing, and booking several at once.
        Route::prefix('premium')->name('premium.')->middleware('portal.approved')->controller(PremiumController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('/eligible', 'eligible')->name('eligible')->middleware('throttle:120,1');
        });

        // Advertisements — book a banner in a website page's ad slider (plan-based), its review and report.
        Route::prefix('ads')->name('ads.')->middleware('portal.approved')->controller(CrmAdController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/form-options', 'formOptions')->name('form-options');
            Route::get('/availability', 'availability')->name('availability')->middleware('throttle:120,1');
            Route::get('/properties', 'properties')->name('properties')->middleware('throttle:120,1');
            Route::post('/', 'store')->name('store');
            Route::get('/{id}', 'show')->name('show')->whereNumber('id');
            Route::put('/{id}', 'update')->name('update')->whereNumber('id');
            Route::delete('/{id}', 'destroy')->name('destroy')->whereNumber('id');
        });

        // Advertisements, Super Admin (replaced CMS › Ad Management): MW Realty's ads, client review, placements.
        Route::prefix('ads/manage')->name('ads.manage.')->controller(ManageAdController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/form-options', 'formOptions')->name('form-options');
            Route::get('/properties', 'properties')->name('properties')->middleware('throttle:120,1');
            Route::get('/placements', 'placements')->name('placements');
            Route::put('/placements', 'updatePlacements')->name('placements.update');
            Route::post('/', 'store')->name('store');
            Route::get('/{id}', 'show')->name('show')->whereNumber('id');
            Route::put('/{id}', 'update')->name('update')->whereNumber('id');
            Route::delete('/{id}', 'destroy')->name('destroy')->whereNumber('id');
            Route::post('/{id}/toggle', 'toggle')->name('toggle')->whereNumber('id');
            Route::post('/{id}/move', 'move')->name('move')->whereNumber('id');
            Route::post('/{id}/approve', 'approve')->name('approve')->whereNumber('id');
            Route::post('/{id}/reject', 'reject')->name('reject')->whereNumber('id');
        });

        // Credits — add-ons next to the plan (extra listings, Premium by credits): history, calculator, top up.
        // Credits switched off in Admin › Credits: 404 for accounts with no credits left; buying is refused for all.
        Route::prefix('credits')->name('credits.')->middleware(['portal.approved', 'credits.enabled'])->controller(CreditController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/export', 'export')->name('export');
            Route::get('/calculator', 'calculatorOptions')->name('calculator');
            Route::post('/calculate', 'calculate')->name('calculate')->middleware('throttle:60,1');
            Route::get('/quote', 'quote')->name('quote')->middleware('throttle:120,1');
            Route::post('/top-up/intent', 'topUpIntent')->name('top-up.intent')->middleware('throttle:10,1');
            Route::post('/top-up/complete', 'topUpComplete')->name('top-up.complete');
        });

        // Sold Listings — sold / rented listings, their proof documents, putting one back on the market.
        Route::prefix('sold-listings')->name('sold-listings.')->middleware('portal.approved')->controller(SoldListingController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{id}/documents/{kind}', 'document')->name('document')->whereNumber('id')->whereIn('kind', ['ownership', 'contract']);
            Route::post('/{id}/revert', 'revert')->name('revert')->whereNumber('id');
        });

        // Marketing Properties — the home "Realty Property" list. Super Admin only (checked in the controller).
        Route::prefix('marketing-properties')->name('marketing.')->controller(MarketingPropertyController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/accounts', 'accounts')->name('accounts')->middleware('throttle:120,1');
            Route::get('/properties', 'properties')->name('properties')->middleware('throttle:120,1');
            Route::post('/', 'store')->name('store');
            Route::post('/reorder', 'reorder')->name('reorder');
            Route::delete('/{propertyId}', 'destroy')->name('destroy')->whereNumber('propertyId');
        });

        // Agents — a Company's own roster; Super Admin sees every agent (scoped in the controller).
        Route::prefix('agents')->name('agents.')->middleware('portal.approved')->controller(AgentController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::post('/invite', 'invite')->name('invite');
            Route::get('/{id}', 'show')->name('show')->whereNumber('id');
            Route::post('/{id}/accept-request', 'acceptRequest')->name('accept-request')->whereNumber('id');
            Route::post('/{id}/decline-request', 'declineRequest')->name('decline-request')->whereNumber('id');
            Route::post('/{id}/cancel', 'cancel')->name('cancel')->whereNumber('id');
            Route::post('/{id}/suspend', 'suspend')->name('suspend')->whereNumber('id');
            Route::post('/{id}/reactivate', 'reactivate')->name('reactivate')->whereNumber('id');
            Route::post('/{id}/remove', 'remove')->name('remove')->whereNumber('id');
            Route::post('/{id}/offer-plan', 'offerPlan')->name('offer-plan')->whereNumber('id');
            Route::post('/{id}/withdraw-plan-offer', 'withdrawPlanOffer')->name('withdraw-plan-offer')->whereNumber('id');
        });

        // Agent Insights — how an agency's agents handle their leads and listings (Super Admin: every agency).
        Route::prefix('agent-insights')->name('agent-insights.')->middleware(['portal.approved', 'plan.feature:agent_insights'])->controller(AgentInsightsController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{id}', 'show')->name('show')->whereNumber('id');
        });

        // Nearby Places — shared list managed by Super Admin, plus each Agent/Company's own places.
        Route::prefix('nearby-places')->name('nearby-places.')->middleware('portal.approved')->controller(NearbyPlaceController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/form-options', 'formOptions')->name('form-options');
            Route::post('/', 'store')->name('store');
            Route::get('/{id}', 'show')->name('show')->whereNumber('id');
            Route::put('/{id}', 'update')->name('update')->whereNumber('id');
            Route::post('/{id}/toggle-status', 'toggleStatus')->name('toggle-status')->whereNumber('id');
            Route::delete('/{id}', 'destroy')->name('destroy')->whereNumber('id');
        });

        // Listing Settings → Watermark stamped on uploaded listing photos.
        Route::prefix('listing-settings/watermark')->name('watermark.')->middleware(['portal.approved', 'plan.feature:listing_settings'])->controller(WatermarkController::class)->group(function () {
            Route::get('/', 'show')->name('show');
            Route::post('/', 'update')->name('update');
            Route::get('/accounts', 'accounts')->name('accounts');
            Route::get('/image', 'image')->name('image');
        });

        // Reports — a plan entitlement (checked in the controller: `locked` without it).
        Route::prefix('reports')->name('reports.')->middleware('portal.approved')->controller(ReportController::class)->group(function () {
            Route::get('/sales/export', 'exportSales')->name('sales.export');
            Route::get('/{report?}', 'show')->name('show')->whereIn('report', array_keys(ReportController::REPORTS));
        });

        // Contact Us — the account's support tickets. Reachable before KYC approval too, since getting
        // unstuck is often exactly what they need help with. Agent / company accounts only.
        Route::prefix('support')->name('support.')->controller(TicketController::class)->group(function () {
            Route::get('/meta', 'meta')->name('meta');
            Route::get('/tickets', 'index')->name('index');
            Route::post('/tickets', 'store')->name('store')->middleware('throttle:10,1');
            Route::get('/tickets/{ticket}', 'show')->name('show')->whereNumber('ticket');
            Route::post('/tickets/{ticket}/reply', 'reply')->name('reply')->whereNumber('ticket')->middleware('throttle:20,1');
            Route::post('/tickets/{ticket}/resolve', 'resolve')->name('resolve')->whereNumber('ticket');
            Route::post('/tickets/{ticket}/reopen', 'reopen')->name('reopen')->whereNumber('ticket');
            Route::get('/tickets/{ticket}/attachments/{message}', 'attachment')->name('attachment')->whereNumber(['ticket', 'message']);
        });

        // Listing Permits — Super Admin only (checked in the controller).
        Route::prefix('listing-permits')->name('listing-permits.')->controller(ListingPermitController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{id}', 'show')->name('show')->whereNumber('id');
            Route::post('/{id}/approve', 'approve')->name('approve')->whereNumber('id');
            Route::post('/{id}/take-down', 'takeDown')->name('take-down')->whereNumber('id');
        });

        // Listing Review (duplicates / risk screening) — Super Admin only (checked in the controller).
        Route::prefix('listing-review')->name('listing-review.')->controller(ListingReviewController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{id}', 'show')->name('show')->whereNumber('id');
            Route::post('/{id}/approve', 'approve')->name('approve')->whereNumber('id');
            Route::post('/{id}/reject', 'reject')->name('reject')->whereNumber('id');
        });

        // Integrations — hub, Facebook Lead Ads (Pages' leads arrive via /api/webhooks/facebook) and Property Finder.
        Route::prefix('integrations')->name('integrations.')->middleware(['portal.approved', 'plan.feature:facebook,property_finder'])->group(function () {
            Route::get('/', [IntegrationController::class, 'index'])->name('index');

            Route::controller(FacebookController::class)->prefix('facebook')->name('facebook.')->middleware('plan.feature:facebook')->group(function () {
                Route::get('/', 'show')->name('show');
                Route::get('/accounts', 'accounts')->name('accounts')->middleware('throttle:120,1');
                Route::get('/connect-url', 'connectUrl')->name('connect-url');
                Route::post('/pages', 'storePages')->name('pages.store');
                Route::post('/pages/cancel', 'cancelPages')->name('pages.cancel');
                Route::get('/import-status', 'importStatus')->name('import-status')->middleware('throttle:120,1');
                Route::post('/bulk-disconnect', 'bulkDestroy')->name('bulk-destroy');
                Route::post('/{id}/sync', 'sync')->name('sync')->whereNumber('id')->middleware('throttle:10,1');
                Route::delete('/{id}', 'destroy')->name('destroy')->whereNumber('id');
            });

            Route::controller(PropertyFinderController::class)->prefix('property-finder')->name('property-finder.')->middleware('plan.feature:property_finder')->group(function () {
                Route::get('/', 'show')->name('show');
                Route::post('/', 'connect')->name('connect')->middleware('throttle:10,1');
                Route::post('/sync', 'sync')->name('sync')->middleware('throttle:10,1');
                Route::get('/status', 'status')->name('status')->middleware('throttle:120,1');
                Route::delete('/', 'destroy')->name('destroy');
                Route::get('/review', 'review')->name('review');
                Route::post('/review', 'reviewAction')->name('review.action');
            });
        });

        // Ads (ported from LeadSnap): Dashboard + Ad accounts — each agency / agent connects its own Meta
        // (Facebook & Instagram), Google Ads and Microsoft Advertising accounts with that platform's own
        // sign-in, then runs them from the CRM (reports, changes, new campaigns). Pages for lead delivery
        // stay in Integrations › Facebook.
        Route::prefix('ad-manager')->name('ad-manager.')->middleware(['portal.approved', 'plan.feature:facebook_ads'])->group(function () {
            $ads = \App\Http\Controllers\Crm\Ads\AdsController::class;
            $acc = \App\Http\Controllers\Crm\Ads\AdAccountController::class;
            $new = \App\Http\Controllers\Crm\Ads\AdCampaignController::class;
            $prov = ['meta', 'google', 'microsoft'];
            Route::get('/catalog', [$ads, 'catalog'])->name('catalog');
            Route::get('/accounts', [$ads, 'index'])->name('accounts');
            Route::get('/usage', [$ads, 'usage'])->name('usage')->middleware('throttle:60,1');
            Route::get('/agent-options', [$ads, 'agentOptions'])->name('agent-options')->middleware('throttle:120,1');
            Route::get('/dashboard', [$ads, 'dashboard'])->name('dashboard')->middleware('throttle:60,1');
            Route::get('/platform/{provider}', [$ads, 'platform'])->name('platform')->whereIn('provider', $prov);
            Route::get('/platform/{provider}/connect', [$ads, 'connect'])->name('connect')->whereIn('provider', $prov)->middleware('throttle:20,1');
            Route::get('/platform/{provider}/choose', [$ads, 'choose'])->name('choose')->whereIn('provider', $prov);
            Route::post('/platform/{provider}/choose', [$ads, 'storeChosen'])->name('choose.store')->whereIn('provider', $prov)->middleware('throttle:20,1');
            Route::get('/campaigns-home', [$acc, 'campaignsHome'])->name('campaigns-home');
            Route::get('/campaigns/new', [$new, 'create'])->name('campaigns.create');
            Route::post('/campaigns', [$new, 'store'])->name('campaigns.store')->middleware('throttle:10,1');
            Route::prefix('/accounts/{account}')->whereNumber('account')->group(function () use ($ads, $acc) {
                Route::put('/', [$ads, 'update'])->name('account.update');
                Route::delete('/', [$ads, 'destroy'])->name('account.destroy');
                Route::post('/sync-leads', [$acc, 'syncLeads'])->name('sync-leads')->middleware('throttle:6,1');
                Route::get('/campaigns/{id}', [$acc, 'campaign'])->name('campaign')->whereNumber('id');
                Route::post('/campaigns/{id}/rename', [$acc, 'rename'])->name('campaign.rename')->whereNumber('id')->middleware('throttle:30,1');
                Route::delete('/campaigns/{id}', [$acc, 'destroyCampaign'])->name('campaign.destroy')->whereNumber('id')->middleware('throttle:10,1');
                Route::post('/ad-groups', [$acc, 'storeAdGroup'])->name('ad-groups.store')->middleware('throttle:20,1');
                Route::post('/keywords', [$acc, 'storeKeywords'])->name('keywords.store')->middleware('throttle:20,1');
                Route::post('/{level}/bulk', [$acc, 'bulk'])->name('bulk')->where('level', '[a-z_]+')->middleware('throttle:20,1');
                Route::post('/{level}/add', [$acc, 'add'])->name('add')->where('level', '[a-z_]+')->middleware('throttle:20,1');
                Route::get('/geo-suggest', [$acc, 'geoSuggest'])->name('geo-suggest')->middleware('throttle:60,1');
                Route::get('/keyword-ideas', [$acc, 'keywordIdeas'])->name('keyword-ideas')->middleware('throttle:20,1');
                Route::get('/meta/{what}', [$acc, 'metaLookup'])->name('meta-lookup')->where('what', 'geo|interest|forms')->middleware('throttle:60,1');
                Route::delete('/drafts/{draft}', [$acc, 'destroyDraft'])->name('drafts.destroy')->whereNumber('draft');
                Route::get('/leads', [$acc, 'leads'])->name('leads')->middleware('throttle:60,1');
                Route::get('/import-leads', [$acc, 'importLeads'])->name('import-leads')->middleware('throttle:30,1');
                Route::post('/import-leads', [$acc, 'storeImportLeads'])->name('import-leads.store')->middleware('throttle:10,1');
                Route::post('/import-leads-csv', [$acc, 'importLeadsCsv'])->name('import-leads-csv')->middleware('throttle:10,1');
                Route::post('/lead-delivery', [$acc, 'leadDelivery'])->name('lead-delivery')->middleware('throttle:10,1');
                Route::get('/lead-forms', [$acc, 'leadForms'])->name('lead-forms')->middleware('throttle:30,1');
                Route::get('/ads/{id}/edit', [$acc, 'editAd'])->name('ad.edit')->where('id', '[0-9~A-Za-z]+')->middleware('throttle:60,1');
                Route::post('/ads/{id}/edit', [$acc, 'updateAd'])->name('ad.update')->where('id', '[0-9~A-Za-z]+')->middleware('throttle:30,1');
                Route::post('/{level}/{id}/status', [$acc, 'status'])->name('status')->where(['level' => 'campaigns|ad_groups|ad_sets|ads|keywords', 'id' => '[0-9~A-Za-z]+'])->middleware('throttle:30,1');
                Route::post('/{level}/{id}/budget', [$acc, 'budget'])->name('budget')->where(['level' => 'campaigns|ad_sets', 'id' => '[0-9]+'])->middleware('throttle:30,1');
                Route::get('/{section?}', [$acc, 'show'])->name('account')->where('section', '[a-z_]+');
            });
        });

        // Master — the stages / tags / sources used on leads.
        Route::prefix('master')->name('master.')->middleware('portal.approved')->group(function () {
            Route::controller(StageController::class)->prefix('stages')->name('stages.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::post('/reorder', 'reorder')->name('reorder');
                Route::put('/{id}', 'update')->name('update')->whereNumber('id');
                Route::delete('/{id}', 'destroy')->name('destroy')->whereNumber('id');
                Route::post('/{id}/default', 'setDefault')->name('default')->whereNumber('id');
            });
            Route::controller(TagController::class)->prefix('tags')->name('tags.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::put('/{id}', 'update')->name('update')->whereNumber('id');
                Route::delete('/{id}', 'destroy')->name('destroy')->whereNumber('id');
            });
            Route::controller(SourceController::class)->prefix('sources')->name('sources.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::post('/reorder', 'reorder')->name('reorder');
                Route::put('/{id}', 'update')->name('update')->whereNumber('id');
                Route::delete('/{id}', 'destroy')->name('destroy')->whereNumber('id');
            });
            // Property form dropdown options — Super Admin only (checked in the controller).
            Route::controller(PropertyOptionController::class)->prefix('property-options')->name('property-options.')->group(function () {
                $lists = implode('|', array_keys(PropertyOptionController::LISTS));
                Route::get('/', 'index')->name('index');
                Route::post('/{key}', 'store')->name('store')->where('key', $lists);
                Route::post('/{key}/reorder', 'reorder')->name('reorder')->where('key', $lists);
                Route::put('/{key}/{id}', 'update')->name('update')->where('key', $lists)->whereNumber('id');
                Route::post('/{key}/{id}/toggle', 'toggle')->name('toggle')->where('key', $lists)->whereNumber('id');
                Route::delete('/{key}/{id}', 'destroy')->name('destroy')->where('key', $lists)->whereNumber('id');
            });
            Route::controller(LinkedLeadsController::class)->group(function () {
                Route::get('/{type}/{id}/leads', 'index')->name('linked-leads.index')->whereIn('type', ['stages', 'tags', 'sources'])->whereNumber('id');
                Route::post('/{type}/{id}/leads/remove', 'remove')->name('linked-leads.remove')->whereIn('type', ['stages', 'tags', 'sources'])->whereNumber('id');
            });
        });
    });
});
