<?php

namespace App\Support\Uploads;

use App\Support\Images\ConvertUploadedImageToWebp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class UploadedFileStore
{
    public function __construct(private readonly ConvertUploadedImageToWebp $images) {}

    /**
     * Validation rule for the general upload cap (config `uploads.max_kb`).
     */
    public static function sizeRule(): string
    {
        return 'max:'.config('uploads.max_kb');
    }

    /**
     * @return array<string, string>
     */
    public static function validationMessages(): array
    {
        return [
            'file.max' => __('uploads.too_large', ['max' => self::megabytes((int) config('uploads.max_kb'))]),
        ];
    }

    /**
     * Human-readable limit for form help text, e.g. "Maximum file size: 2 MB." for 2048 KB.
     */
    public static function maxSizeHint(int $maxKb): string
    {
        return __('uploads.max_size_hint', ['max' => self::megabytes($maxKb)]);
    }

    /**
     * Stores an already-validated upload. Raster images are re-encoded to WebP and read into memory,
     * so they are capped at `uploads.image_max_kb`. Everything else is streamed to the disk.
     *
     * @return array{path: string, mime: string, size: int, original_name: string}
     */
    public function store(UploadedFile $file, string $disk, string $directory): array
    {
        $originalName = $file->getClientOriginalName();
        $extension = strtolower((string) ($file->getClientOriginalExtension() ?: pathinfo($originalName, PATHINFO_EXTENSION)));
        $mime = strtolower((string) ($file->getMimeType() ?: $file->getClientMimeType() ?: ''));

        if ($mime === 'image/svg+xml' || $extension === 'svg') {
            throw ValidationException::withMessages([
                'file' => [__('uploads.svg_not_allowed')],
            ]);
        }

        if (! $this->images->isConvertibleImage($file)) {
            $path = Storage::disk($disk)->putFileAs(
                $directory,
                $file,
                Str::uuid()->toString().'.'.($extension !== '' ? $extension : 'bin'),
            );
            if ($path === false) {
                throw new RuntimeException('Unable to store uploaded file.');
            }

            return [
                'path' => $path,
                'mime' => $mime !== '' ? $mime : 'application/octet-stream',
                'size' => (int) $file->getSize(),
                'original_name' => $originalName,
            ];
        }

        $imageMaxBytes = (int) config('uploads.image_max_kb') * 1024;
        if ((int) $file->getSize() > $imageMaxBytes) {
            throw ValidationException::withMessages([
                'file' => [__('uploads.image_too_large', ['max' => self::megabytes((int) config('uploads.image_max_kb'))])],
            ]);
        }

        $converted = $this->images->handle($file);
        $path = sprintf(
            '%s/%s.%s',
            $directory,
            Str::uuid()->toString(),
            $converted['extension'] !== '' ? $converted['extension'] : 'bin',
        );
        Storage::disk($disk)->put($path, $converted['contents']);

        if ($converted['converted']) {
            $originalName = pathinfo($originalName, PATHINFO_FILENAME).'.webp';
        }

        return [
            'path' => $path,
            'mime' => $converted['mime'],
            'size' => strlen($converted['contents']),
            'original_name' => $originalName,
        ];
    }

    private static function megabytes(int $kilobytes): int
    {
        return intdiv($kilobytes, 1024);
    }
}
