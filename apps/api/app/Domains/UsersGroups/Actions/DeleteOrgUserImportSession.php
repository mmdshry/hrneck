<?php

namespace App\Domains\UsersGroups\Actions;

use App\Domains\UsersGroups\Models\OrgUserImportSession;
use App\Support\Storage\StorageLedger;
use Illuminate\Support\Facades\Storage;

final class DeleteOrgUserImportSession
{
    public function __construct(private readonly StorageLedger $ledger) {}

    public function handle(OrgUserImportSession $session): void
    {
        if ($session->disk_path !== '' && Storage::disk('local')->exists($session->disk_path)) {
            Storage::disk('local')->delete($session->disk_path);
        }
        $this->ledger->forget((string) tenant('id'), 'local', $session->disk_path);
        $session->delete();
    }
}
