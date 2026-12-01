<?php

namespace App\Support\Storage;

use App\Domains\Subscriptions\Exceptions\StorageQuotaReached;
use App\Domains\Subscriptions\Support\StorageQuota;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Writes an upload that comes from a form (for example a Filament file field) and counts it against
 * the organization's quota. Without a tenant, the file is stored and not counted.
 */
final class StoreQuotedUpload
{
    public function __construct(
        private readonly StorageQuota $quota,
        private readonly StorageLedger $ledger,
    ) {}

    /**
     * @param  string  $field  The form field to report a quota error on, for example `data.logo_path`.
     *
     * @throws ValidationException when the organization is over its storage quota.
     */
    public function handle(
        ?string $tenantId,
        File $file,
        string $disk,
        string $directory,
        StorageSource $source,
        string $field,
    ): string {
        $originalName = $file instanceof UploadedFile ? $file->getClientOriginalName() : basename($file->getPathname());
        $name = Str::uuid()->toString().'.'.($file->guessExtension() ?? 'bin');

        $write = function () use ($file, $disk, $directory, $name, $tenantId, $source, $originalName): string {
            $path = Storage::disk($disk)->putFileAs($directory, $file, $name);

            if ($tenantId !== null && $tenantId !== '') {
                $this->ledger->record($tenantId, $disk, $path, $source, null, $originalName, $file->getMimeType());
            }

            return $path;
        };

        if ($tenantId === null || $tenantId === '') {
            return $write();
        }

        try {
            return $this->quota->writeWithinQuota($tenantId, (int) $file->getSize(), $write);
        } catch (StorageQuotaReached $e) {
            throw $e->toValidationException($field);
        }
    }
}
