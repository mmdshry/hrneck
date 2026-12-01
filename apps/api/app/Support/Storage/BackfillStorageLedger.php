<?php

namespace App\Support\Storage;

use App\Domains\Checklists\Models\ChecklistAnswer;
use App\Domains\Ticketing\Models\SdTicketAttachment;
use App\Domains\TrainingLms\Models\Lesson;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Domains\UsersGroups\Models\OrgUserImportSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Adds uploads that were stored before the quota existed to the ledger. Run for one organization at a time,
 * inside its tenant context. Files no longer on disk are skipped, and running it again is harmless.
 */
final class BackfillStorageLedger
{
    public function __construct(private readonly StorageLedger $ledger) {}

    /**
     * @return int How many files were recorded or refreshed.
     */
    public function handle(string $tenantId): int
    {
        $disk = (string) config('filesystems.training_disk', 'local');
        $recorded = 0;

        Lesson::query()->whereNotNull('media_disk_path')->chunkById(200, function ($lessons) use (&$recorded, $tenantId, $disk): void {
            foreach ($lessons as $lesson) {
                $recorded += $this->recordIfPresent($tenantId, $disk, $lesson->media_disk_path, StorageSource::TrainingMedia, $lesson, null, $lesson->media_mime);
            }
        });

        SdTicketAttachment::query()->chunkById(200, function ($attachments) use (&$recorded, $tenantId): void {
            foreach ($attachments as $attachment) {
                $recorded += $this->recordIfPresent(
                    $tenantId,
                    $attachment->disk ?: 'local',
                    $attachment->path,
                    StorageSource::TicketAttachment,
                    $attachment,
                    $attachment->original_name,
                    $attachment->mime,
                );
            }
        });

        ChecklistAnswer::query()->whereNotNull('file_disk_path')->chunkById(200, function ($answers) use (&$recorded, $tenantId, $disk): void {
            foreach ($answers as $answer) {
                $recorded += $this->recordIfPresent($tenantId, $disk, $answer->file_disk_path, StorageSource::ChecklistFile, $answer, null, $answer->file_mime);
            }
        });

        $logoPath = DB::table('organization_settings')->value('logo_path');
        $recorded += $this->recordIfPresent($tenantId, $disk, is_string($logoPath) ? $logoPath : null, StorageSource::BrandingLogo, null);

        OrgUser::query()->whereNotNull('avatar_path')->chunkById(200, function ($orgUsers) use (&$recorded, $tenantId, $disk): void {
            foreach ($orgUsers as $orgUser) {
                $recorded += $this->recordIfPresent($tenantId, $disk, $orgUser->avatar_path, StorageSource::Avatar, $orgUser);
            }
        });

        User::query()->where('tenant_id', $tenantId)->whereNotNull('avatar_path')->chunkById(200, function ($users) use (&$recorded, $tenantId, $disk): void {
            foreach ($users as $user) {
                $recorded += $this->recordIfPresent($tenantId, $disk, $user->avatar_path, StorageSource::Avatar, $user);
            }
        });

        // Import files stay unlinked (their keys are UUIDs), so the staged-file prune releases them after they expire.
        OrgUserImportSession::query()->where('expires_at', '>', now())->whereNotNull('disk_path')->chunkById(200, function ($sessions) use (&$recorded, $tenantId): void {
            foreach ($sessions as $session) {
                $recorded += $this->recordIfPresent($tenantId, 'local', $session->disk_path, StorageSource::ImportFile, null);
            }
        }, column: 'id');

        return $recorded;
    }

    private function recordIfPresent(
        string $tenantId,
        string $disk,
        ?string $path,
        StorageSource $source,
        ?Model $subject,
        ?string $originalName = null,
        ?string $mime = null,
    ): int {
        if (! is_string($path) || $path === '' || ! Storage::disk($disk)->exists($path)) {
            return 0;
        }

        $this->ledger->record($tenantId, $disk, $path, $source, $subject, $originalName, $mime);

        return 1;
    }
}
