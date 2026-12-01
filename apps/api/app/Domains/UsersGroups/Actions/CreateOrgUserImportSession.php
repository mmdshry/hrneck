<?php

namespace App\Domains\UsersGroups\Actions;

use App\Domains\Subscriptions\Support\StorageQuota;
use App\Domains\UsersGroups\Models\OrgUserImportSession;
use App\Domains\UsersGroups\Support\OrgUserCsvHeaderAliases;
use App\Domains\UsersGroups\Support\OrgUserCsvParser;
use App\Domains\UsersGroups\Support\OrgUserProfileFields;
use App\Support\Storage\StorageLedger;
use App\Support\Storage\StorageSource;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CreateOrgUserImportSession
{
    public function __construct(
        private readonly OrgUserCsvParser $parser,
        private readonly StorageQuota $quota,
        private readonly StorageLedger $ledger,
    ) {}

    /**
     * @return array{
     *   session: OrgUserImportSession,
     *   suggested_map: array<string, string|null>,
     *   platform_fields: list<string>
     * }
     */
    public function handle(UploadedFile $file, ?int $createdBy = null): array
    {
        $size = $file->getSize();
        if ($size !== false && $size > OrgUserCsvParser::MAX_BYTES) {
            throw ValidationException::withMessages([
                'file' => ['CSV must be 5 MB or smaller.'],
            ]);
        }

        $uuid = (string) Str::uuid();
        $relativePath = 'imports/users/'.$uuid.'.csv';
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false) {
            throw ValidationException::withMessages([
                'file' => ['Unable to read uploaded file.'],
            ]);
        }

        // Import sessions use UUID keys, which the ledger's integer subject cannot hold. The file stays unlinked
        // and is released when the session is deleted, or by the staged-file prune once the session has expired.
        $tenantId = (string) tenant('id');
        $this->quota->writeWithinQuota($tenantId, strlen($contents), function () use ($tenantId, $relativePath, $contents, $file): void {
            Storage::disk('local')->put($relativePath, $contents);
            $this->ledger->record($tenantId, 'local', $relativePath, StorageSource::ImportFile, null, $file->getClientOriginalName() ?: 'users.csv', 'text/csv');
        });
        $absolute = Storage::disk('local')->path($relativePath);

        try {
            $parsed = $this->parser->parse($absolute);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($relativePath);
            $this->ledger->forget($tenantId, 'local', $relativePath);
            throw $e;
        }

        $sampleRows = array_slice($parsed['rows'], 0, OrgUserCsvParser::SAMPLE_ROWS);
        $suggested = OrgUserCsvHeaderAliases::suggestMap($parsed['headers']);

        $session = OrgUserImportSession::query()->create([
            'id' => $uuid,
            'disk_path' => $relativePath,
            'original_filename' => mb_substr($file->getClientOriginalName() ?: 'users.csv', 0, 255),
            'headers' => $parsed['headers'],
            'sample_rows' => $sampleRows,
            'row_count' => $parsed['row_count'],
            'created_by' => $createdBy,
            'expires_at' => now()->addHours(24),
        ]);

        return [
            'session' => $session,
            'suggested_map' => $suggested,
            'platform_fields' => OrgUserProfileFields::CSV_HEADERS,
        ];
    }
}
