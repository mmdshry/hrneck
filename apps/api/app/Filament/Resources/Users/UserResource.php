<?php

namespace App\Filament\Resources\Users;

use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Actions\MoveUserToOrganization;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\Subscriptions\Exceptions\PlanLimitReached;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Storage\StorageSource;
use App\Support\Storage\StoreQuotedUpload;
use App\Support\Uploads\UploadedFileStore;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationLabel = 'Users';

    protected static string|\UnitEnum|null $navigationGroup = 'Directory';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(120),
            TextInput::make('email')
                ->email()
                ->required()
                ->unique(
                    ignoreRecord: true,
                    modifyRuleUsing: fn (Unique $rule, callable $get): Unique => $rule->where('tenant_id', $get('tenant_id') ?: null),
                ),
            TextInput::make('password')
                ->password()
                ->revealable()
                ->dehydrated(fn (?string $state): bool => filled($state))
                ->required(fn (string $operation): bool => $operation === 'create'),
            Select::make('tenant_id')
                ->label('Organization')
                ->helperText('Leave empty for platform staff. Set to provision an organization admin.')
                ->options(fn (): array => Tenant::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->nullable(),
            Select::make('roles')
                ->label('Platform roles')
                ->multiple()
                ->options([
                    OrgPermissionCatalog::PLATFORM_SUPER_ADMIN => 'Platform super admin',
                    OrgPermissionCatalog::PLATFORM_AGENT => 'Platform agent',
                ])
                ->visible(fn (callable $get): bool => blank($get('tenant_id')))
                ->dehydrated(fn (callable $get): bool => blank($get('tenant_id'))),
            FileUpload::make('avatar_path')
                ->label('Photo')
                ->image()
                ->disk((string) config('filesystems.training_disk', 'local'))
                ->directory(fn (callable $get): string => 'tenants/'.(string) ($get('tenant_id') ?: 'central').'/avatars')
                ->visibility('private')
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                ->maxSize(2048)
                ->saveUploadedFileUsing(fn (TemporaryUploadedFile $file, callable $get): string => app(StoreQuotedUpload::class)->handle(
                    $get('tenant_id') ?: null,
                    $file,
                    (string) config('filesystems.training_disk', 'local'),
                    'tenants/'.(string) ($get('tenant_id') ?: 'central').'/avatars',
                    StorageSource::Avatar,
                    'data.avatar_path',
                ))
                ->helperText(UploadedFileStore::maxSizeHint(2048)),
            Toggle::make('mfa_enabled')->label('MFA enabled')->disabled()->dehydrated(false),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('roles'))
            ->columns([
                ImageColumn::make('avatar_path')
                    ->label('Photo')
                    ->disk((string) config('filesystems.training_disk', 'local'))
                    ->circular()
                    ->defaultImageUrl(null),
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('email')->searchable()->sortable(),
                TextColumn::make('tenant_id')->label('Org')->placeholder('Platform')->badge(),
                TextColumn::make('roles.name')->badge()->label('Roles'),
                IconColumn::make('mfa_enabled')->boolean()->label('MFA'),
                TextColumn::make('created_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                EditAction::make()
                    ->mutateFormDataUsing(function (array $data): array {
                        unset($data['mfa_enabled']);

                        return $data;
                    })
                    ->using(function (User $record, array $data): User {
                        return static::persistUser($record, $data);
                    }),
                DeleteAction::make()
                    ->visible(fn (User $record): bool => $record->email !== config('brand.demo_admin_email')),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function persistUser(?User $record, array $data): User
    {
        $tenantId = $data['tenant_id'] ?? null;
        $password = $data['password'] ?? null;
        $roles = is_array($data['roles'] ?? null) ? $data['roles'] : [];
        unset($data['roles'], $data['password']);
        $plainPassword = is_string($password) && $password !== '' ? $password : null;

        if ($record instanceof User) {
            if (filled($tenantId)) {
                if ((string) $record->tenant_id === (string) $tenantId) {
                    return static::saveInPlace($record, $data, $plainPassword);
                }

                return app(MoveUserToOrganization::class)->handle(
                    $record,
                    (string) $tenantId,
                    $data,
                    $plainPassword,
                );
            }

            return app(MoveUserToOrganization::class)->releaseToPlatform($record, $data, $plainPassword, $roles);
        }

        if (filled($tenantId)) {
            try {
                return app(CreateOrgUser::class)->handle(
                    (string) $tenantId,
                    (string) $data['name'],
                    (string) $data['email'],
                    (string) $password,
                    [OrgPermissionCatalog::ORG_ADMIN],
                );
            } catch (ValidationException $e) {
                Notification::make()->danger()->title($e->getMessage())->send();
                throw $e;
            } catch (PlanLimitReached $e) {
                Notification::make()->danger()->title($e->getMessage())->send();
                throw $e->toValidationException('email');
            }
        }

        setPermissionsTeamId(null);

        $user = User::query()->create([
            ...$data,
            'password' => Hash::make((string) $password),
            'tenant_id' => null,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $user->syncRoles($roles !== [] ? $roles : [OrgPermissionCatalog::PLATFORM_SUPER_ADMIN]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function saveInPlace(User $record, array $data, ?string $password): User
    {
        $record->fill($data);
        if (filled($password)) {
            $record->password = Hash::make($password);
        }
        if ($record->email_verified_at === null) {
            $record->email_verified_at = now();
        }
        $record->save();

        return $record;
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageUsers::route('/'),
        ];
    }
}
