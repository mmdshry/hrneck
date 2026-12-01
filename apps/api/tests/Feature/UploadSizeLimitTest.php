<?php

use App\Domains\Ticketing\Models\SdDesk;
use App\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Stancl\Tenancy\Facades\Tenancy;

beforeEach(function () {
    $this->user = orgAdmin();
    $this->tenant = Tenant::query()->findOrFail('itneck');
});

test('training media upload rejects files over 100 MB', function () {
    Storage::fake('local');

    $this->actingAs($this->user)
        ->post('/api/v1/org/training/media/upload', [
            'content_type' => 'video',
            'file' => UploadedFile::fake()->create('lecture.mp4', 102401, 'video/mp4'),
        ], ['X-Tenant' => 'itneck'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', 'The file may not be larger than 100 MB.');
});

test('checklist evidence upload rejects files over 100 MB', function () {
    Storage::fake('local');

    $this->actingAs($this->user)
        ->post('/api/v1/org/checklists/media/upload', [
            'file' => UploadedFile::fake()->create('evidence.pdf', 102401, 'application/pdf'),
        ], ['X-Tenant' => 'itneck'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', 'The file may not be larger than 100 MB.');
});

test('ticket attachments accept documents up to 100 MB and cap images at 10 MB', function () {
    Storage::fake('local');

    Tenancy::initialize($this->tenant);
    $deskId = SdDesk::query()->where('slug', 'incident')->firstOrFail()->id;
    Tenancy::end();

    $ticketId = $this->actingAs($this->user)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/ticketing/tickets', [
            'desk_id' => $deskId,
            'summary' => 'Upload limit check',
        ])
        ->assertCreated()
        ->json('data.id');

    $attachmentUrl = "/api/v1/org/ticketing/tickets/{$ticketId}/attachments";

    $this->actingAs($this->user)
        ->post($attachmentUrl, [
            'file' => UploadedFile::fake()->image('screenshot.png', 32, 32)->size(10241),
        ], ['X-Tenant' => 'itneck'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', 'Images may not be larger than 10 MB.');

    $this->actingAs($this->user)
        ->post($attachmentUrl, [
            'file' => UploadedFile::fake()->create('handbook.pdf', 102401, 'application/pdf'),
        ], ['X-Tenant' => 'itneck'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', 'The file may not be larger than 100 MB.');

    $attachment = $this->actingAs($this->user)
        ->post($attachmentUrl, [
            'file' => UploadedFile::fake()->create('handbook.pdf', 20480, 'application/pdf'),
        ], ['X-Tenant' => 'itneck'])
        ->assertCreated()
        ->json('data');

    expect($attachment['path'])->toStartWith("ticketing/{$ticketId}/")
        ->and($attachment['path'])->toEndWith('.pdf')
        ->and($attachment['size'])->toBe(20480 * 1024);
    Storage::disk('local')->assertExists($attachment['path']);
});
