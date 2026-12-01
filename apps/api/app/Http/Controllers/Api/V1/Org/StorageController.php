<?php

namespace App\Http\Controllers\Api\V1\Org;

use App\Domains\Subscriptions\Models\TenantStorageFile;
use App\Domains\Subscriptions\Support\StorageQuota;
use App\Http\Controllers\Controller;
use App\Support\Storage\StorageSource;
use Illuminate\Http\JsonResponse;

/**
 * Shows the organization's upload quota and which files and items are counted against it.
 */
class StorageController extends Controller
{
    private const LARGEST_FILES = 100;

    public function __invoke(StorageQuota $quota): JsonResponse
    {
        $tenantId = (string) tenant('id');
        $summary = $quota->summary($tenantId);

        $breakdown = TenantStorageFile::query()
            ->selectRaw('source, COUNT(*) as file_count, SUM(size_bytes) as total_bytes')
            ->groupBy('source')
            ->orderByDesc('total_bytes')
            ->toBase()
            ->get()
            ->map(function (object $row): array {
                $source = StorageSource::tryFrom((string) $row->source);

                return [
                    'source' => (string) $row->source,
                    'label' => $source?->label() ?? (string) $row->source,
                    'file_count' => (int) $row->file_count,
                    'bytes' => (int) $row->total_bytes,
                ];
            })
            ->values()
            ->all();

        $files = TenantStorageFile::query()
            ->orderByDesc('size_bytes')
            ->limit(self::LARGEST_FILES)
            ->get()
            ->map(fn (TenantStorageFile $file): array => [
                'id' => $file->id,
                'name' => $file->original_name ?: basename($file->path),
                'source' => $file->source->value,
                'source_label' => $file->source->label(),
                'size_bytes' => $file->size_bytes,
                'mime' => $file->mime,
                'subject' => $file->subject_type === null
                    ? null
                    : class_basename($file->subject_type).' #'.$file->subject_id,
                'created_at' => $file->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => [
                'used_bytes' => $summary['used_bytes'],
                'limit_bytes' => $summary['limit_bytes'],
                'remaining_bytes' => $summary['limit_bytes'] === null
                    ? null
                    : max(0, $summary['limit_bytes'] - $summary['used_bytes']),
                'over_limit' => $summary['over_limit'],
                'breakdown' => $breakdown,
                'largest_files' => $files,
            ],
        ]);
    }
}
