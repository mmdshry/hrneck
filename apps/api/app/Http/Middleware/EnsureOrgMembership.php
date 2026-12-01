<?php

namespace App\Http\Middleware;

use App\Domains\Audit\Actions\LogOrgActivity;
use App\Models\User;
use App\Support\ActiveOrgTenant;
use App\Support\StaffTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOrgMembership
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user) {
            abort(401);
        }

        $tenantId = tenant('id');
        if (! is_string($tenantId) || $tenantId === '') {
            abort(400, 'Tenant context is required.');
        }

        if ($user->belongsToTenant($tenantId)) {
            if (! ActiveOrgTenant::matches($tenantId)) {
                ActiveOrgTenant::set($tenantId);
            }

            return $next($request);
        }

        if ($user->canActInTenantAsPlatformStaff($tenantId)) {
            if (! StaffTenant::matches($tenantId)) {
                $this->recordUnenteredAccess($request, $tenantId);
            }

            return $next($request);
        }

        abort(403, 'You do not belong to this organization.');
    }

    /**
     * Entering a tenant through MSP writes an audit entry. A platform super admin reaches the tenant without entering,
     * so the first access per session and tenant is recorded here instead.
     */
    private function recordUnenteredAccess(Request $request, string $tenantId): void
    {
        $sessionKey = 'platform_super_admin_access.'.$tenantId;
        if ($request->hasSession()) {
            if ($request->session()->has($sessionKey)) {
                return;
            }

            $request->session()->put($sessionKey, true);
        }

        app(LogOrgActivity::class)->handle(
            'msp',
            'platform_super_admin_tenant_access',
            'Platform super admin accessed tenant context without entering',
            null,
            ['tenant_id' => $tenantId],
        );
    }
}
