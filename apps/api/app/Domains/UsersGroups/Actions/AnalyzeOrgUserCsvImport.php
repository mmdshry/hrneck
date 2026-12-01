<?php

namespace App\Domains\UsersGroups\Actions;

use App\Domains\IdentityAccess\Actions\ProvisionOrgUserPair;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Domains\UsersGroups\Support\OrgUserCsvParser;
use App\Domains\UsersGroups\Support\OrgUserCsvRowNormalizer;
use App\Domains\UsersGroups\Support\OrgUserProfileFields;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AnalyzeOrgUserCsvImport
{
    public function __construct(
        private readonly OrgUserCsvParser $parser,
        private readonly OrgUserCsvRowNormalizer $normalizer,
        private readonly ProvisionOrgUserPair $provision,
    ) {}

    /**
     * @param  array<string, string|null>  $columnMap
     * @return array{
     *   would_create: int,
     *   would_update: int,
     *   skipped: int,
     *   warning_count: int,
     *   errors: list<array{row: int, email: string|null, messages: list<string>}>,
     *   ready_rows: list<array{row: int, email: string, values: array<string, mixed>, warnings: list<string>, mapped_fields: list<string>}>
     * }
     */
    public function handle(string $absolutePath, array $columnMap): array
    {
        $columnMap = $this->parser->sanitizeColumnMap($columnMap);
        if (($columnMap['email'] ?? null) === null || $columnMap['email'] === '') {
            throw ValidationException::withMessages([
                'column_map.email' => ['Email column mapping is required.'],
            ]);
        }

        $parsed = $this->parser->parse($absolutePath);
        $headers = $parsed['headers'];
        $mappedFields = [];

        foreach ($columnMap as $field => $csvHeader) {
            if ($csvHeader === null || $csvHeader === '') {
                continue;
            }
            if (! in_array($csvHeader, $headers, true)) {
                throw ValidationException::withMessages([
                    "column_map.{$field}" => ["Mapped column \"{$csvHeader}\" was not found in the CSV header."],
                ]);
            }
            $mappedFields[] = $field;
        }

        $existingByEmail = OrgUser::query()
            ->get(['id', 'email', 'org_user_number'])
            ->keyBy(fn (OrgUser $t) => strtolower((string) $t->email));

        $orgUserNumbersInDb = [];
        foreach ($existingByEmail as $orgUser) {
            if (filled($orgUser->org_user_number)) {
                $orgUserNumbersInDb[strtolower((string) $orgUser->org_user_number)] = strtolower((string) $orgUser->email);
            }
        }

        $seenEmails = [];
        $seenOrgUserNumbers = [];
        $wouldCreate = 0;
        $wouldUpdate = 0;
        $skipped = 0;
        $warningCount = 0;
        $errors = [];
        $readyRows = [];

        foreach ($parsed['rows'] as $index => $rawRow) {
            $rowNumber = $index + 2; // header is row 1
            $mapped = $this->parser->applyColumnMap($headers, $columnMap, $rawRow);
            $emailRaw = trim((string) ($mapped['email'] ?? ''));

            if ($emailRaw === '') {
                $skipped++;
                $errors[] = [
                    'row' => $rowNumber,
                    'email' => null,
                    'messages' => ['Email is required.'],
                ];

                continue;
            }

            $email = $this->provision->normalizeEmail($emailRaw);
            $emailValidator = Validator::make(['email' => $email], ['email' => ['required', 'email']]);
            if ($emailValidator->fails()) {
                $skipped++;
                $errors[] = [
                    'row' => $rowNumber,
                    'email' => $emailRaw,
                    'messages' => ['Email is invalid.'],
                ];

                continue;
            }

            if (isset($seenEmails[$email])) {
                $skipped++;
                $errors[] = [
                    'row' => $rowNumber,
                    'email' => $email,
                    'messages' => ['Duplicate email in file; first row wins.'],
                ];

                continue;
            }

            $normalized = $this->normalizer->normalize($mapped);
            $values = $normalized['values'];
            $warnings = $normalized['warnings'];
            $orgUserNumber = $values['org_user_number'] ?? null;

            if (is_string($orgUserNumber) && $orgUserNumber !== '') {
                $empKey = strtolower($orgUserNumber);
                if (isset($seenOrgUserNumbers[$empKey]) && $seenOrgUserNumbers[$empKey] !== $email) {
                    $skipped++;
                    $errors[] = [
                        'row' => $rowNumber,
                        'email' => $email,
                        'messages' => ['Duplicate org_user_number in file.'],
                    ];

                    continue;
                }

                $dbOwner = $orgUserNumbersInDb[$empKey] ?? null;
                if ($dbOwner !== null && $dbOwner !== $email) {
                    $skipped++;
                    $errors[] = [
                        'row' => $rowNumber,
                        'email' => $email,
                        'messages' => ['org_user_number already belongs to another org_user.'],
                    ];

                    continue;
                }

                $seenOrgUserNumbers[$empKey] = $email;
            }

            $seenEmails[$email] = true;
            $exists = $existingByEmail->has($email);
            if ($exists) {
                $wouldUpdate++;
            } else {
                $wouldCreate++;
            }

            if ($warnings !== []) {
                $warningCount += count($warnings);
                $errors[] = [
                    'row' => $rowNumber,
                    'email' => $email,
                    'messages' => $warnings,
                ];
            }

            $readyRows[] = [
                'row' => $rowNumber,
                'email' => $email,
                'values' => $values,
                'warnings' => $warnings,
                'mapped_fields' => $mappedFields,
            ];
        }

        return [
            'would_create' => $wouldCreate,
            'would_update' => $wouldUpdate,
            'skipped' => $skipped,
            'warning_count' => $warningCount,
            'errors' => $errors,
            'ready_rows' => $readyRows,
            'platform_fields' => OrgUserProfileFields::CSV_HEADERS,
        ];
    }
}
