<?php

use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Support\AvatarStorage;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\Subscriptions\Models\SubscriptionPlan;
use App\Domains\Subscriptions\Models\TenantStorageFile;
use App\Domains\Subscriptions\Models\TenantSubscription;
use App\Domains\Subscriptions\Support\StorageQuota;
use App\Domains\Subscriptions\Support\SubscriptionStatus;
use App\Domains\TrainingLms\Models\Lesson;
use App\Models\Tenant;
use App\Support\Storage\StorageLedger;
use App\Support\Storage\StorageSource;
use App\Support\Storage\StoreQuotedUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\Facades\Tenancy;

beforeEach(function () {
    $this->user = orgAdmin();
    $this->tenant = Tenant::query()->findOrFail('itneck');
});

/**
 * Points the seeded "itneck" organization at a plan with the given storage default, and sets its override.
 * Null means "not set" for either value.
 */
function setItneckStorageQuota(?int $planMegabytes, ?int $overrideMegabytes): void
{
    $plan = SubscriptionPlan::factory()->create(['storage_limit_mb' => $planMegabytes]);

    TenantSubscription::query()->updateOrCreate(['tenant_id' => 'itneck'], [
        'subscription_plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active,
        'starts_at' => now(),
        'ends_at' => null,
        'trial_ends_at' => null,
        'storage_limit_mb' => $overrideMegabytes,
    ]);
}

/**
 * A PDF with real bytes, so the size the quota reads and the size measured on disk agree.
 */
function storageTestPdf(string $name, int $bytes): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, '%PDF-1.4'.str_repeat(' ', max(0, $bytes - 8)));
}

function uploadItneckTrainingPdf(object $test, int $bytes, string $name = 'guide.pdf'): TestResponse
{
    return $test->actingAs($test->user)
        ->post('/api/v1/org/training/media/upload', [
            'content_type' => 'pdf',
            'file' => storageTestPdf($name, $bytes),
        ], ['X-Tenant' => 'itneck']);
}

function itneckLedgerCount(): int
{
    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $count = TenantStorageFile::query()->count();
    Tenancy::end();

    return $count;
}

/**
 * Files under a prefix on the tenant's local disk. The tenant's root only applies while tenancy is
 * initialized (and the request middleware leaves it initialized), so the count is taken inside the
 * tenant. The disk is shared across runs, so tests compare before and after counts.
 */
function itneckFileCount(string $prefix): int
{
    $wasInitialized = tenancy()->initialized;
    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $count = count(Storage::disk('local')->allFiles($prefix));

    if (! $wasInitialized) {
        Tenancy::end();
    }

    return $count;
}

test('an organization with no storage left cannot upload and no file is written', function () {
    Storage::fake('local');
    setItneckStorageQuota(0, null);
    $before = itneckFileCount('tenants/itneck/training');

    uploadItneckTrainingPdf($this, 120 * 1024)
        ->assertForbidden()
        ->assertJsonPath('code', 'storage_quota_exceeded');

    expect(itneckFileCount('tenants/itneck/training'))->toBe($before)
        ->and(itneckLedgerCount())->toBe(0);
});

test('an upload that would pass the limit is refused while files already stored keep counting', function () {
    Storage::fake('local');
    setItneckStorageQuota(1, null);
    $before = itneckFileCount('tenants/itneck/training');

    uploadItneckTrainingPdf($this, 120 * 1024)->assertCreated();

    uploadItneckTrainingPdf($this, 1024 * 1024, 'handbook.pdf')
        ->assertForbidden()
        ->assertJsonPath('code', 'storage_quota_exceeded')
        ->assertJsonPath('used_bytes', 120 * 1024)
        ->assertJsonPath('limit_bytes', 1024 * 1024);

    expect(itneckFileCount('tenants/itneck/training'))->toBe($before + 1)
        ->and(itneckLedgerCount())->toBe(1);
});

test('the storage limit comes from the organization override first, then the plan, then is unlimited', function () {
    $quota = app(StorageQuota::class);

    setItneckStorageQuota(10, 5);
    expect($quota->limitBytes('itneck'))->toBe(5 * 1024 * 1024);

    setItneckStorageQuota(10, null);
    expect($quota->limitBytes('itneck'))->toBe(10 * 1024 * 1024);

    setItneckStorageQuota(null, null);
    expect($quota->limitBytes('itneck'))->toBeNull();
});

test('a lesson size sent by the client is ignored in favour of the size measured on disk', function () {
    Storage::fake('local');
    setItneckStorageQuota(null, null);

    $course = $this->actingAs($this->user)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/training/courses', [
            'title' => 'Size check',
            'description' => 'Client sizes are not trusted',
            'duration_minutes' => 5,
        ])
        ->assertCreated()
        ->json('data');

    $upload = uploadItneckTrainingPdf($this, 40 * 1024)->assertCreated()->json('data');

    $lesson = $this->actingAs($this->user)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson("/api/v1/org/training/courses/{$course['id']}/lessons", [
            'title' => 'Spoofed size',
            'content_type' => 'pdf',
            'media_disk_path' => $upload['media_disk_path'],
            'media_mime' => $upload['media_mime'],
            'media_size' => 999_999_999,
        ])
        ->assertCreated()
        ->json('data');

    Tenancy::initialize($this->tenant);
    expect(Lesson::query()->findOrFail($lesson['id'])->media_size)->toBe(40 * 1024);
    Tenancy::end();
});

test('deleting a course releases its uploaded file from the storage ledger', function () {
    Storage::fake('local');
    setItneckStorageQuota(null, null);

    $course = $this->actingAs($this->user)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/training/courses', [
            'title' => 'Ledger cleanup',
            'description' => 'Files go with the course',
            'duration_minutes' => 5,
        ])
        ->assertCreated()
        ->json('data');

    $upload = uploadItneckTrainingPdf($this, 40 * 1024, 'cleanup.pdf')->assertCreated()->json('data');

    $this->actingAs($this->user)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson("/api/v1/org/training/courses/{$course['id']}/lessons", [
            'title' => 'Cleanup PDF',
            'content_type' => 'pdf',
            'media_disk_path' => $upload['media_disk_path'],
            'media_mime' => $upload['media_mime'],
            'media_size' => $upload['media_size'],
        ])
        ->assertCreated();

    expect(itneckLedgerCount())->toBe(1);

    $this->actingAs($this->user)
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson("/api/v1/org/training/courses/{$course['id']}")
        ->assertOk();

    Storage::disk('local')->assertMissing($upload['media_disk_path']);
    expect(itneckLedgerCount())->toBe(0);
});

test('the storage summary lists what is counted and is limited to settings managers', function () {
    Storage::fake('local');
    setItneckStorageQuota(10, null);

    uploadItneckTrainingPdf($this, 120 * 1024)->assertCreated();

    $this->actingAs($this->user)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/storage')
        ->assertOk()
        ->assertJsonPath('data.used_bytes', 120 * 1024)
        ->assertJsonPath('data.limit_bytes', 10 * 1024 * 1024)
        ->assertJsonPath('data.breakdown.0.source', StorageSource::TrainingMedia->value)
        ->assertJsonPath('data.breakdown.0.file_count', 1)
        ->assertJsonPath('data.largest_files.0.name', 'guide.pdf');

    $learner = app(CreateOrgUser::class)->handle(
        'itneck',
        'Plain Learner',
        'plain.learner@itneck.test',
        'DemoPass!234',
        [OrgPermissionCatalog::LEARNER],
    );

    $this->actingAs($learner)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/storage')
        ->assertForbidden();
});

test('the storage ledger row and file are removed when an avatar is deleted', function () {
    Storage::fake('local');
    $path = 'tenants/itneck/avatars/ledger-check.webp';
    Storage::disk('local')->put($path, 'webp-bytes');

    app(StorageLedger::class)->record('itneck', AvatarStorage::disk(), $path, StorageSource::Avatar, null, 'avatar.webp', 'image/webp');
    expect(itneckLedgerCount())->toBe(1);

    AvatarStorage::deleteIfUnreferenced($path, null, 'itneck');

    Storage::disk('local')->assertMissing($path);
    expect(itneckLedgerCount())->toBe(0);
});

test('a form upload over the quota reports the error on its field and writes nothing', function () {
    Storage::fake('local');
    setItneckStorageQuota(0, null);
    $before = itneckFileCount('tenants/itneck/branding');

    $caught = null;

    try {
        app(StoreQuotedUpload::class)->handle(
            'itneck',
            UploadedFile::fake()->image('logo.png', 10, 10),
            'local',
            'tenants/itneck/branding',
            StorageSource::BrandingLogo,
            'data.logo_path',
        );
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull()
        ->and($caught->errors())->toHaveKey('data.logo_path')
        ->and(itneckFileCount('tenants/itneck/branding'))->toBe($before);
});

test('the prune deletes only old staged uploads that no record claimed', function () {
    $ledger = app(StorageLedger::class);
    $old = 'tenants/itneck/training/prune-old-'.Str::uuid().'.pdf';
    $fresh = 'tenants/itneck/training/prune-fresh-'.Str::uuid().'.pdf';
    $logo = 'tenants/itneck/branding/prune-logo-'.Str::uuid().'.png';

    $wasInitialized = tenancy()->initialized;
    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));

    try {
        foreach ([$old, $fresh, $logo] as $path) {
            Storage::disk('local')->put($path, 'bytes');
        }

        $ledger->record('itneck', 'local', $old, StorageSource::TrainingMedia, null, 'old.pdf', 'application/pdf');
        $ledger->record('itneck', 'local', $fresh, StorageSource::TrainingMedia, null, 'fresh.pdf', 'application/pdf');
        $ledger->record('itneck', 'local', $logo, StorageSource::BrandingLogo, null, 'logo.png', 'image/png');

        TenantStorageFile::query()->whereIn('path', [$old, $logo])->update(['created_at' => now()->subHours(48)]);

        $ledger->pruneUnlinked('itneck', now()->subHours(24));

        expect(Storage::disk('local')->exists($old))->toBeFalse()
            ->and(TenantStorageFile::query()->where('path', $old)->exists())->toBeFalse()
            ->and(Storage::disk('local')->exists($fresh))->toBeTrue()
            ->and(TenantStorageFile::query()->where('path', $fresh)->exists())->toBeTrue()
            ->and(Storage::disk('local')->exists($logo))->toBeTrue()
            ->and(TenantStorageFile::query()->where('path', $logo)->exists())->toBeTrue();
    } finally {
        TenantStorageFile::query()->whereIn('path', [$old, $fresh, $logo])->delete();
        Storage::disk('local')->delete([$old, $fresh, $logo]);

        if (! $wasInitialized) {
            Tenancy::end();
        }
    }
});
