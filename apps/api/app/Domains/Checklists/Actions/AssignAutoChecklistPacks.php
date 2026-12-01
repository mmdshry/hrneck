<?php

namespace App\Domains\Checklists\Actions;

use App\Domains\Checklists\Models\ChecklistPack;
use App\Domains\UsersGroups\Models\OrgUser;
use Throwable;

class AssignAutoChecklistPacks
{
    public function __construct(private AssignChecklistPack $assignPack) {}

    /**
     * Assign all published packs flagged for auto-assign on user create.
     *
     * @return int Number of checklist instances created
     */
    public function handle(OrgUser $orgUser, ?int $actorId = null): int
    {
        $packs = ChecklistPack::query()
            ->where('status', ChecklistPack::STATUS_PUBLISHED)
            ->where('auto_assign_on_create', true)
            ->with(['items.template'])
            ->orderBy('id')
            ->get();

        $created = 0;
        foreach ($packs as $pack) {
            try {
                $instances = $this->assignPack->handle(
                    $pack,
                    [$orgUser->id],
                    [],
                    $actorId,
                    requireCreated: false,
                );
                $created += count($instances);
            } catch (Throwable $exception) {
                // User create must not fail because of checklist assignment.
                report($exception);

                continue;
            }
        }

        return $created;
    }
}
