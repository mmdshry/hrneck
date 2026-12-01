<?php

namespace App\Support\Session;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Session\SessionManager;

/**
 * Builds every session with {@see ConcurrentSafeSessionStore}, for all drivers and both encrypted and plain sessions.
 */
final class ConcurrentSafeSessionManager extends SessionManager
{
    protected function buildSession($handler)
    {
        // A cache-backed session takes its write lock from the store that holds its data, so both share one keyspace.
        $lockProvider = $handler instanceof CacheBasedSessionHandler
            && $handler->getCache()->getStore() instanceof LockProvider
            ? $handler->getCache()->getStore()
            : null;

        return new ConcurrentSafeSessionStore(
            $this->config->get('session.cookie'),
            $handler,
            null,
            $this->config->get('session.serialization', 'php'),
            $this->config->get('session.encrypt') ? $this->container['encrypter'] : null,
            $lockProvider,
        );
    }
}
