<?php

namespace App\Support\Storage;

use App\Domains\Subscriptions\Models\TenantStorageFile;
use App\Support\Tenancy\RunsInTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * Keeps the per-organization file ledger that the upload quota is counted from.
 * Sizes are always measured on the disk, never taken from client input.
 */
final class StorageLedger
{
    use RunsInTenant;

    /**
     * Creates or refreshes the ledger row for a stored file. Passing a subject links the file to its owner.
     */
    public function record(
        string $tenantId,
        string $disk,
        string $path,
        StorageSource $source,
        ?Model $subject = null,
        ?string $originalName = null,
        ?string $mime = null,
    ): TenantStorageFile {
        // Measured in the caller's disk context, where the file was just written.
        $sizeBytes = (int) Storage::disk($disk)->size($path);

        return $this->inTenant($tenantId, function () use ($disk, $path, $source, $subject, $originalName, $mime, $sizeBytes): TenantStorageFile {
            $file = TenantStorageFile::query()->firstOrNew(['disk' => $disk, 'path' => $path]);

            if (! $file->exists) {
                $file->uploaded_by = auth()->id();
            }

            $file->fill([
                'size_bytes' => $sizeBytes,
                'source' => $source,
                'original_name' => $originalName ?? $file->original_name,
                'mime' => $mime ?? $file->mime,
            ]);

            if ($subject !== null) {
                $file->subject()->associate($subject);
            }

            $file->save();

            return $file;
        });
    }

    /**
     * Removes the ledger row for a file that has been deleted from its disk.
     */
    public function forget(string $tenantId, string $disk, ?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        $this->inTenant($tenantId, function () use ($disk, $path): void {
            TenantStorageFile::query()->where('disk', $disk)->where('path', $path)->delete();
        });
    }

    /**
     * Deletes staged files that were never linked to a record (for example a training video that was
     * uploaded but whose lesson was never saved). Returns how many files were removed.
     */
    public function pruneUnlinked(string $tenantId, CarbonInterface $createdBefore): int
    {
        $stagedSources = array_values(array_map(
            fn (StorageSource $source): string => $source->value,
            array_filter(StorageSource::cases(), fn (StorageSource $source): bool => $source->isStaged()),
        ));

        return $this->inTenant($tenantId, function () use ($stagedSources, $createdBefore): int {
            $removed = 0;

            TenantStorageFile::query()
                ->whereNull('subject_type')
                ->whereIn('source', $stagedSources)
                ->where('created_at', '<', $createdBefore)
                ->chunkById(200, function ($files) use (&$removed): void {
                    foreach ($files as $file) {
                        if (Storage::disk($file->disk)->exists($file->path)) {
                            Storage::disk($file->disk)->delete($file->path);
                        }

                        $file->delete();
                        $removed++;
                    }
                });

            return $removed;
        });
    }
}
