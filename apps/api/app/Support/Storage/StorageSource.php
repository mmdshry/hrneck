<?php

namespace App\Support\Storage;

enum StorageSource: string
{
    case TrainingMedia = 'training_media';
    case TicketAttachment = 'ticket_attachment';
    case ChecklistFile = 'checklist_file';
    case BrandingLogo = 'branding_logo';
    case Avatar = 'avatar';
    case ImportFile = 'import_file';

    public function label(): string
    {
        return match ($this) {
            self::TrainingMedia => 'Training media',
            self::TicketAttachment => 'Ticket attachments',
            self::ChecklistFile => 'Checklist files',
            self::BrandingLogo => 'Logo',
            self::Avatar => 'Avatars',
            self::ImportFile => 'Import files',
        };
    }

    /**
     * Files written before their owning record is saved. Only these can be orphaned and pruned.
     */
    public function isStaged(): bool
    {
        return match ($this) {
            self::TrainingMedia, self::TicketAttachment, self::ChecklistFile, self::ImportFile => true,
            self::BrandingLogo, self::Avatar => false,
        };
    }
}
