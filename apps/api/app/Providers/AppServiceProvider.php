<?php

namespace App\Providers;

use App\Domains\Assistant\Support\AssistantRequestContext;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\Notifications\Mails\BrandedNotificationMail;
use App\Domains\Subscriptions\Support\PlanFeature;
use App\Domains\Subscriptions\Support\TenantEntitlements;
use App\Domains\Tenancy\Support\TenantAddress;
use App\Http\Middleware\AuthenticateAssistantTool;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Session\ConcurrentSafeSessionManager;
use App\Support\StaffTenant;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Pennant\Feature;
use SocialiteProviders\Azure\Provider as AzureSocialiteProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;
use Tests\Support\ParallelTenantDatabases;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Session saves merge with the stored copy, so overlapping requests cannot erase each other's changes.
        $this->app->extend('session', fn ($manager, $app) => new ConcurrentSafeSessionManager($app));
    }

    public function boot(): void
    {
        // ParaTest invokes these hooks from the parent process, which never loads tests/Pest.php.
        if ($this->app->runningInConsole() && class_exists(ParallelTenantDatabases::class)) {
            ParallelTenantDatabases::register();
        }

        RateLimiter::for('tenant-api', function (Request $request) {
            $tenant = $request->header('X-Tenant', 'central');
            $key = $tenant.'|'.($request->user()?->id ?: $request->ip());
            // Playwright drives many org pages as one shared tenant admin; a 120/min bucket trips mid-suite
            // and silently drops reads (e.g. the ticket dialog's desk list). Keep prod tight.
            $perMinute = app()->environment(['local', 'testing']) ? 1200 : 120;

            return Limit::perMinute($perMinute)->by($key);
        });

        RateLimiter::for('mfa', function (Request $request) {
            $key = ($request->user()?->id ?: $request->ip()).'|'.$request->ip();

            return Limit::perMinute(5)->by($key);
        });

        // SSO takes three requests per sign-in (redirect, callback, exchange), so it has its own per-IP budget.
        RateLimiter::for('sso', function (Request $request) {
            $perMinute = app()->environment(['local', 'testing']) ? 300 : 30;

            return Limit::perMinute($perMinute)->by('sso-ip:'.$request->ip());
        });

        RateLimiter::for('auth-login', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));
            // Local/testing runs many sequential browser logins (Playwright); keep prod tight.
            $perMinute = app()->environment(['local', 'testing']) ? 120 : 5;

            return [
                Limit::perMinute($perMinute)->by('auth-ip:'.$request->ip()),
                Limit::perMinute($perMinute)->by('auth-email:'.$email.'|'.$request->ip()),
            ];
        });

        // The sign-in finder looks up organizations by slug. Each visit to the main domain makes one request.
        RateLimiter::for('org-lookup', function (Request $request) {
            $perMinute = app()->environment(['local', 'testing']) ? 300 : 30;

            return Limit::perMinute($perMinute)->by('org-lookup-ip:'.$request->ip());
        });

        // Public demo form: a small per-IP budget per hour, looser outside production so suites can run.
        RateLimiter::for('demo-request', function (Request $request) {
            $perHour = app()->environment(['local', 'testing']) ? 1000 : 10;

            return Limit::perHour($perHour)->by('demo-request-ip:'.$request->ip());
        });

        // Chat messages wait on Copilot Studio, so they get a tighter per-user budget than other org APIs.
        RateLimiter::for('assistant-messages', function (Request $request) {
            $tenant = (string) $request->header('X-Tenant', 'central');

            return [
                Limit::perMinute(20)->by('assistant-user|'.$tenant.'|'.($request->user()?->id ?: $request->ip())),
                Limit::perMinute(300)->by('assistant-tenant|'.$tenant),
            ];
        });

        RateLimiter::for('assistant-tools', function (Request $request) {
            $context = $request->attributes->get(AuthenticateAssistantTool::CONTEXT_ATTRIBUTE);
            $key = $context instanceof AssistantRequestContext ? $context->conversation->id : $request->ip();

            return Limit::perMinute(120)->by('assistant-tools|'.$key);
        });

        Gate::before(function ($user, string $ability) {
            if (! $user instanceof User) {
                return null;
            }

            // Never elevate platform ops tooling via staff tenant context.
            if (in_array($ability, ['viewHorizon', 'viewTelescope'], true)) {
                return null;
            }

            $tenantId = tenant('id');
            if (! is_string($tenantId) || $tenantId === '') {
                return null;
            }

            // A platform super admin email holds the whole organization catalog in every tenant, without entering it.
            if (in_array($ability, OrgPermissionCatalog::all(), true) && $user->isPlatformSuperAdminIdentity()) {
                return true;
            }

            if (
                $user->isPlatformStaff()
                && StaffTenant::matches($tenantId)
                && in_array($ability, OrgPermissionCatalog::staffTenantPermissionsFor($user), true)
            ) {
                return true;
            }

            return null;
        });

        // The link opens on the organization's own address and names one specific login, since emails can repeat across
        // organizations. Platform staff (no tenant) get the staff host.
        $resetUrl = static function (object $notifiable, string $token): string {
            $query = http_build_query([
                'token' => $token,
                'email' => (string) $notifiable->email,
                'tenant' => $notifiable->tenant_id,
            ]);

            return app(TenantAddress::class)->url($notifiable->tenant_id, '/login/reset?'.$query);
        };

        ResetPassword::createUrlUsing($resetUrl);
        ResetPassword::toMailUsing(static function (object $notifiable, string $token) use ($resetUrl): BrandedNotificationMail {
            $expiresInMinutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);

            return BrandedNotificationMail::passwordReset(
                $resetUrl($notifiable, $token),
                $expiresInMinutes,
                app(TenantAddress::class)->loginUrl($notifiable->tenant_id),
            )->to((string) $notifiable->email);
        });

        // socialiteproviders/microsoft-azure is registered under the "azure" driver name (see config/services.php).
        Event::listen(function (SocialiteWasCalled $event): void {
            $event->extendSocialite('azure', AzureSocialiteProvider::class);
        });

        foreach (PlanFeature::cases() as $planFeature) {
            Feature::define($planFeature->value, function (mixed $scope) use ($planFeature): bool {
                return $scope instanceof Tenant
                    && app(TenantEntitlements::class)->hasFeature((string) $scope->getKey(), $planFeature);
            });
        }
    }
}
