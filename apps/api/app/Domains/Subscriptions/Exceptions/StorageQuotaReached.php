<?php

namespace App\Domains\Subscriptions\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class StorageQuotaReached extends RuntimeException
{
    public function __construct(
        public readonly ?int $limitBytes,
        public readonly int $usedBytes,
        public readonly int $requestedBytes,
        public readonly bool $subscriptionInactive = false,
    ) {
        parent::__construct($subscriptionInactive
            ? 'The subscription is not active, so new files cannot be uploaded.'
            : sprintf(
                'Storage quota reached: %s of %s used, this upload needs %s more.',
                self::format($usedBytes),
                self::format((int) $limitBytes),
                self::format($requestedBytes),
            ));
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'storage_quota_exceeded',
            'limit_bytes' => $this->limitBytes,
            'used_bytes' => $this->usedBytes,
            'requested_bytes' => $this->requestedBytes,
        ], 403);
    }

    public function toValidationException(string $field): ValidationException
    {
        return ValidationException::withMessages([$field => [$this->getMessage()]]);
    }

    private static function format(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? sprintf('%.1f MB', $bytes / (1024 * 1024))
            : sprintf('%d KB', (int) ceil($bytes / 1024));
    }
}
