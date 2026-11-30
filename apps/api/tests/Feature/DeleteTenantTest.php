<?php

use App\Domains\Assistant\Models\AssistantConversation;
use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Actions\EnsureTenantMembership;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\Subscriptions\Models\SubscriptionPlan;
use App\Domains\Tenancy\Actions\DeleteTenant;
use App\Domains\Tenancy\Actions\ProvisionTenant;
use App\Filament\Resources\Tenants\Pages\ManageTenants;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Support\FilamentTenant;
use App\Support\StaffTenant;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\TestingTenancyState;

test('deleting a tenant removes its database users files and central rows', function () {
    $slug = 'del-'.substr(uniqid(), -6);
    TestingTenancyState::markDirty();

    $tenant = app(ProvisionTenant::class)->handle([
        'slug' => $slug,
        'name' => 'Delete Me',
    ]);

    try {
        $exclusive = app(CreateOrgUser::class)->handle(
            $slug,
            'Exclusive User',
            'exclusive-'.$slug.'@example.test',
            'DemoPass!234',
            [OrgPermissionCatalog::ORG_ADMIN],
        );

        $shared = app(CreateOrgUser::class)->handle(
            'company',
            'Shared User',
            'shared-'.$slug.'@example.test',
            'DemoPass!234',
            [OrgPermissionCatalog::ORG_ADMIN],
        );
        app(EnsureTenantMembership::class)->handle($shared, $slug);
        $shared->forceFill(['tenant_id' => $slug])->save();

        AssistantConversation::query()->create([
            'tenant_id' => $slug,
            'user_id' => $shared->id,
            'copilot_conversation_id' => 'conv-'.$slug,
            'direct_line_token' => 'token',
            'expires_at' => now()->addHour(),
        ]);

        $central = (string) config('tenancy.database.central_connection');
        DB::connection($central)->table('sessions')->insert([
            'id' => 'sess-'.$slug,
            'user_id' => $exclusive->id,
            'payload' => 'x',
            'last_activity' => time(),
        ]);
        DB::connection($central)->table('personal_access_tokens')->insert([
            'tokenable_type' => $exclusive->getMorphClass(),
            'tokenable_id' => $exclusive->id,
            'name' => 'device',
            'token' => hash('sha256', 'delete-tenant-'.$slug),
            'abilities' => '["*"]',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection($central)->table('employee_invite_tokens')->insert([
            ['email' => $slug.'|'.$exclusive->email, 'token' => 'gone', 'created_at' => now()],
            ['email' => 'company|kept-'.$slug.'@example.test', 'token' => 'kept', 'created_at' => now()],
        ]);

        Storage::disk('local')->put('tenants/'.$slug.'/branding/logo.webp', 'logo');
        Storage::disk('public')->put('tenants/'.$slug.'/branding/logo.webp', 'logo');
        $suffixRoot = storage_path((string) config('tenancy.filesystem.suffix_base').$slug);
        File::ensureDirectoryExists($suffixRoot.'/app');
        file_put_contents($suffixRoot.'/app/marker.txt', 'x');

        $planCount = SubscriptionPlan::query()->count();
        $dbName = $tenant->database()->getName();
        $companyRoles = DB::connection($central)->table('roles')->where('tenant_id', 'company')->count();

        session([
            FilamentTenant::SESSION_KEY => $slug,
            StaffTenant::SESSION_KEY => $slug,
        ]);

        $this->actingAs(platformAdmin());
        app(DeleteTenant::class)->handle($tenant->fresh());

        expect(Tenant::query()->whereKey($slug)->exists())->toBeFalse()
            ->and(DB::connection($central)->select('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?', [$dbName]))->toBeEmpty()
            ->and(User::query()->whereKey($exclusive->id)->exists())->toBeFalse()
            ->and(User::query()->whereKey($shared->id)->exists())->toBeTrue()
            ->and(User::query()->find($shared->id)?->tenant_id)->toBe('company')
            ->and(TenantMembership::query()->where('user_id', $shared->id)->where('tenant_id', $slug)->exists())->toBeFalse()
            ->and(TenantMembership::query()->where('user_id', $shared->id)->where('tenant_id', 'company')->exists())->toBeTrue()
            ->and(DB::connection($central)->table('roles')->where('tenant_id', $slug)->exists())->toBeFalse()
            ->and(DB::connection($central)->table('roles')->where('tenant_id', 'company')->count())->toBe($companyRoles)
            ->and(DB::connection($central)->table('assistant_conversations')->where('tenant_id', $slug)->exists())->toBeFalse()
            ->and(DB::connection($central)->table('domains')->where('tenant_id', $slug)->exists())->toBeFalse()
            ->and(DB::connection($central)->table('tenant_subscriptions')->where('tenant_id', $slug)->exists())->toBeFalse()
            ->and(DB::connection($central)->table('sessions')->where('user_id', $exclusive->id)->exists())->toBeFalse()
            ->and(DB::connection($central)->table('personal_access_tokens')->where('tokenable_id', $exclusive->id)->exists())->toBeFalse()
            ->and(DB::connection($central)->table('employee_invite_tokens')->where('email', $slug.'|'.$exclusive->email)->exists())->toBeFalse()
            ->and(DB::connection($central)->table('employee_invite_tokens')->where('email', 'company|kept-'.$slug.'@example.test')->exists())->toBeTrue()
            ->and(Storage::disk('local')->exists('tenants/'.$slug.'/branding/logo.webp'))->toBeFalse()
            ->and(Storage::disk('public')->exists('tenants/'.$slug.'/branding/logo.webp'))->toBeFalse()
            ->and(is_dir($suffixRoot))->toBeFalse()
            ->and(SubscriptionPlan::query()->count())->toBe($planCount)
            ->and(User::query()->whereKey(platformAdmin()->id)->exists())->toBeTrue()
            ->and(FilamentTenant::id())->toBeNull()
            ->and(session(StaffTenant::SESSION_KEY))->toBeNull()
            ->and(tenancy()->initialized)->toBeFalse();

        $activity = Activity::on($central)
            ->where('event', 'tenant_deleted')
            ->where('properties->tenant_id', $slug)
            ->first();

        expect($activity)->not->toBeNull()
            ->and($activity?->getProperty('name'))->toBe('Delete Me')
            ->and($activity?->getProperty('reassigned_users'))->toBe(1)
            ->and($activity?->getProperty('deleted_users'))->toBeGreaterThan(0)
            ->and($activity?->subject_id)->toBeNull()
            ->and($activity?->causer_id)->toBe(platformAdmin()->id);
    } finally {
        $leftover = Tenant::query()->find($slug);
        if ($leftover !== null) {
            app(DeleteTenant::class)->handle($leftover);
        }
    }
});

test('only a platform super admin sees delete organization and a wrong slug does nothing', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $itneck = Tenant::query()->findOrFail('itneck');

    Livewire::actingAs(platformAdmin())
        ->test(ManageTenants::class)
        ->assertTableActionVisible('deleteOrganization', $itneck)
        ->callTableAction('deleteOrganization', $itneck, data: [
            'confirm_slug' => 'not-the-slug',
        ])
        ->assertHasTableActionErrors(['confirm_slug']);

    expect(Tenant::query()->whereKey('itneck')->exists())->toBeTrue();

    $agent = User::query()->create([
        'name' => 'Platform Agent',
        'email' => 'platform-agent-'.uniqid('', true).'@hrneck.test',
        'password' => Hash::make('DemoPass!234'),
        'tenant_id' => null,
    ]);
    $agent->forceFill(['email_verified_at' => now()])->save();
    setPermissionsTeamId(null);
    Role::findOrCreate(OrgPermissionCatalog::PLATFORM_AGENT, OrgPermissionCatalog::GUARD);
    $agent->syncRoles([OrgPermissionCatalog::PLATFORM_AGENT]);

    Livewire::actingAs($agent)
        ->test(ManageTenants::class)
        ->assertTableActionHidden('deleteOrganization', $itneck);
});
