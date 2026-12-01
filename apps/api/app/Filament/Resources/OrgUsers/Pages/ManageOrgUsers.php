<?php

namespace App\Filament\Resources\OrgUsers\Pages;

use App\Domains\Subscriptions\Exceptions\PlanLimitReached;
use App\Domains\Subscriptions\Support\TenantEntitlements;
use App\Domains\UsersGroups\Actions\RecalculateOrgUserRisk;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Filament\Resources\OrgUsers\OrgUserResource;
use App\Filament\Resources\Pages\ManageTenantRecords;
use App\Support\AppLocale;
use App\Support\FilamentTenant;
use App\Support\Uploads\UploadedFileStore;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ManageOrgUsers extends ManageTenantRecords
{
    protected static string $resource = OrgUserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->visible(fn (): bool => FilamentTenant::has())
                ->before(function (): void {
                    $this->checkPlan(
                        fn (TenantEntitlements $entitlements) => $entitlements->assertCanAddUsers((string) FilamentTenant::id()),
                        'email',
                    );
                })
                ->mutateFormDataUsing(function (array $data): array {
                    unset($data['risk_score'], $data['risk_tier'], $data['risk_source'], $data['risk_updated_at']);

                    if (array_key_exists('preferred_language', $data)) {
                        $raw = $data['preferred_language'];
                        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                            $data['preferred_language'] = null;
                        } else {
                            $data['preferred_language'] = AppLocale::normalize(is_string($raw) ? $raw : null);
                        }
                    }

                    return $data;
                })
                ->after(function (OrgUser $record): void {
                    app(RecalculateOrgUserRisk::class)->handle($record, force: true);
                }),
            Action::make('importCsv')
                ->label('Import CSV')
                ->icon('heroicon-o-arrow-up-tray')
                ->visible(fn (): bool => FilamentTenant::has())
                ->form([
                    FileUpload::make('file')
                        ->acceptedFileTypes(['text/csv', 'text/plain', '.csv'])
                        ->maxSize(5120)
                        ->helperText(UploadedFileStore::maxSizeHint(5120))
                        ->required()
                        ->storeFiles(false),
                ])
                ->action(function (array $data): void {
                    /** @var TemporaryUploadedFile $file */
                    $file = $data['file'];
                    $rows = $this->readCsvRows($file->getRealPath());

                    $emails = array_map(fn (array $item): string => (string) $item['email'], $rows);
                    $this->checkPlan(
                        fn (TenantEntitlements $entitlements) => $entitlements->assertCanAddUsersForEmails((string) FilamentTenant::id(), $emails),
                        'file',
                    );

                    foreach ($rows as $item) {
                        OrgUser::query()->updateOrCreate(
                            ['email' => trim((string) $item['email'])],
                            [
                                'first_name' => $item['first_name'] ?? null,
                                'last_name' => $item['last_name'] ?? null,
                                'department' => $item['department'] ?? null,
                                'status' => 'active',
                            ],
                        );
                    }

                    Notification::make()->title(__('filament.imported_rows', ['count' => count($rows)]))->success()->send();
                }),
        ];
    }

    public function getHeading(): string
    {
        return FilamentTenant::has()
            ? __('filament.users')
            : __('filament.org_users_select_organization');
    }

    /**
     * Reads CSV rows that have a matching column count and a non-empty email.
     *
     * @return list<array<string, string|null>>
     */
    private function readCsvRows(string $path): array
    {
        $handle = fopen($path, 'r');
        $header = fgetcsv($handle) ?: [];
        $rows = [];

        while (($row = fgetcsv($handle)) !== false) {
            if (count($header) !== count($row)) {
                continue;
            }

            $item = array_combine($header, $row);
            if (empty($item['email'])) {
                continue;
            }

            $rows[] = $item;
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @param  callable(TenantEntitlements): void  $check
     */
    private function checkPlan(callable $check, string $field): void
    {
        try {
            $check(app(TenantEntitlements::class));
        } catch (PlanLimitReached $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            throw $e->toValidationException($field);
        }
    }
}
