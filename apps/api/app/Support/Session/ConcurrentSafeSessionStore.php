<?php

namespace App\Support\Session;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter as EncrypterContract;
use Illuminate\Session\Store;
use SessionHandlerInterface;

/**
 * A session store whose save writes only what its own request changed.
 *
 * Laravel writes the whole attribute array back at the end of every request. A request that loaded the session
 * before another request wrote to it therefore saves its older copy and erases that write. Platform staff hit this
 * when the Next.js proxy's server-side /auth/me checks ran alongside the enter request: their stale copies dropped the
 * entered tenant from the session. Here a save reloads the stored session and applies only the keys this request
 * added, changed or removed.
 *
 * When the session lives in a cache store, the read-merge-write runs under a short lock from that same store. Without
 * it, a save could still slip between another request's read and write of the same session. Two requests that change
 * the same key still resolve to the later save.
 */
final class ConcurrentSafeSessionStore extends Store
{
    private const LOCK_TTL_SECONDS = 5;

    private const LOCK_WAIT_SECONDS = 2;

    /** @var array<string, mixed> The attributes as they were loaded for this request. */
    private array $loadedAttributes = [];

    private ?string $loadedId = null;

    private bool $flushed = false;

    public function __construct(
        $name,
        SessionHandlerInterface $handler,
        $id = null,
        $serialization = 'php',
        private readonly ?EncrypterContract $encrypter = null,
        private readonly ?LockProvider $lockProvider = null,
    ) {
        parent::__construct($name, $handler, $id, $serialization);
    }

    protected function loadSession()
    {
        // Record exactly what the handler holds for this id. Laravel merges the stored data into the attributes already
        // in memory, and a store reused across requests in one process still holds the previous request's keys. Those
        // keys were never stored under this id, so they must not count as loaded.
        $this->loadedAttributes = $this->readFromHandler();
        $this->loadedId = $this->getId();

        $this->attributes = array_replace($this->attributes, $this->loadedAttributes);

        $this->marshalErrorBag();
    }

    public function flush()
    {
        $this->flushed = true;

        parent::flush();
    }

    public function save()
    {
        $this->whileLocked(fn () => $this->saveMergedAttributes());
    }

    private function saveMergedAttributes(): void
    {
        // A regenerated session is written whole under its new id, which holds nothing yet. A flushed session is
        // meant to be cleared, so the stored copy must not survive either.
        if (! $this->flushed && $this->getId() === $this->loadedId) {
            $this->attributes = $this->storedAttributesWithChanges();
        }

        $this->flushed = false;

        parent::save();

        $this->loadedAttributes = $this->attributes;
        $this->loadedId = $this->getId();
    }

    /**
     * The stored attributes with this request's own additions, changes and removals applied on top.
     *
     * @return array<string, mixed>
     */
    private function storedAttributesWithChanges(): array
    {
        $merged = $this->readFromHandler();

        $keys = array_unique(array_merge(array_keys($this->loadedAttributes), array_keys($this->attributes)));

        foreach ($keys as $key) {
            $inRequest = array_key_exists($key, $this->attributes);
            $inLoaded = array_key_exists($key, $this->loadedAttributes);

            if ($inRequest && (! $inLoaded || $this->attributes[$key] !== $this->loadedAttributes[$key])) {
                $merged[$key] = $this->attributes[$key];
            } elseif (! $inRequest && $inLoaded) {
                unset($merged[$key]);
            }
        }

        return $merged;
    }

    /**
     * Runs the callback while holding this session's write lock. If the lock stays busy past the wait, the save runs
     * anyway: a stalled lock must not turn into a failed request.
     */
    private function whileLocked(callable $callback): void
    {
        if ($this->lockProvider === null) {
            $callback();

            return;
        }

        try {
            $this->lockProvider
                ->lock('session-write-lock:'.$this->getId(), self::LOCK_TTL_SECONDS)
                ->block(self::LOCK_WAIT_SECONDS, $callback);
        } catch (LockTimeoutException) {
            $callback();
        }
    }

    /**
     * Mirrors Illuminate\Session\EncryptedStore so encrypted sessions keep their payload format.
     */
    protected function prepareForUnserialize($data)
    {
        if ($this->encrypter === null) {
            return $data;
        }

        try {
            return $this->encrypter->decrypt($data);
        } catch (DecryptException) {
            return $this->serialization === 'json' ? json_encode([]) : serialize([]);
        }
    }

    protected function prepareForStorage($data)
    {
        return $this->encrypter === null ? $data : $this->encrypter->encrypt($data);
    }
}
