<?php

use App\Support\Uploads\UploadedFileStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Storage::fake('local');
});

test('general upload rule and message use the 100 MB cap', function () {
    expect(UploadedFileStore::sizeRule())->toBe('max:102400')
        ->and(UploadedFileStore::validationMessages())->toBe([
            'file.max' => 'The file may not be larger than 100 MB.',
        ]);
});

test('form help text states the limit in megabytes', function () {
    expect(UploadedFileStore::maxSizeHint(2048))->toBe('Maximum file size: 2 MB.')
        ->and(UploadedFileStore::maxSizeHint((int) config('uploads.max_kb')))->toBe('Maximum file size: 100 MB.');
});

test('non-image uploads are streamed to the disk unchanged', function () {
    $file = UploadedFile::fake()->create('notes.pdf', 20, 'application/pdf');

    $stored = app(UploadedFileStore::class)->store($file, 'local', 'ticketing/7');

    expect($stored['path'])->toStartWith('ticketing/7/')
        ->and($stored['path'])->toEndWith('.pdf')
        ->and($stored['mime'])->toBe('application/pdf')
        ->and($stored['size'])->toBe(20 * 1024)
        ->and($stored['original_name'])->toBe('notes.pdf');

    Storage::disk('local')->assertExists($stored['path']);
});

test('raster images are converted to webp and stored', function () {
    $file = UploadedFile::fake()->image('photo.png', 32, 32);

    $stored = app(UploadedFileStore::class)->store($file, 'local', 'tenants/itneck/checklists');

    expect($stored['path'])->toStartWith('tenants/itneck/checklists/')
        ->and($stored['path'])->toEndWith('.webp')
        ->and($stored['mime'])->toBe('image/webp')
        ->and($stored['original_name'])->toEndWith('.webp')
        ->and($stored['size'])->toBeGreaterThan(0);

    Storage::disk('local')->assertExists($stored['path']);
});

test('images above the image cap are rejected', function () {
    $file = UploadedFile::fake()->image('huge.png', 32, 32)->size(10241);

    expect(fn () => app(UploadedFileStore::class)->store($file, 'local', 'ticketing/7'))
        ->toThrow(ValidationException::class);
});

test('svg uploads are rejected', function () {
    $file = UploadedFile::fake()->createWithContent(
        'logo.svg',
        '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    );

    expect(fn () => app(UploadedFileStore::class)->store($file, 'local', 'ticketing/7'))
        ->toThrow(ValidationException::class);
});
