<?php

use App\Support\Session\ConcurrentSafeSessionStore;
use Illuminate\Encryption\Encrypter;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Support\Str;

/**
 * Two requests can share one session: a stale one loads it, a newer one writes to it, then the stale one saves.
 * The stale save must not erase what the newer request wrote.
 */
function loadConcurrentSession(ArraySessionHandler $handler, string $id, ?Encrypter $encrypter = null): ConcurrentSafeSessionStore
{
    $store = new ConcurrentSafeSessionStore('session', $handler, $id, 'php', $encrypter);
    $store->start();

    return $store;
}

function storedConcurrentSession(ArraySessionHandler $handler, string $id, ?Encrypter $encrypter = null): array
{
    return loadConcurrentSession($handler, $id, $encrypter)->all();
}

test('a stale save keeps the staff tenant that another request entered', function () {
    $handler = new ArraySessionHandler(120);
    $id = Str::random(40);
    loadConcurrentSession($handler, $id)->save();

    $stale = loadConcurrentSession($handler, $id);
    $enter = loadConcurrentSession($handler, $id);
    $enter->put('staff_tenant_id', 'test');
    $enter->save();

    $stale->save();

    expect(storedConcurrentSession($handler, $id))->toHaveKey('staff_tenant_id', 'test');
});

test('a save keeps keys it did not change and applies the keys it did change', function () {
    $handler = new ArraySessionHandler(120);
    $id = Str::random(40);
    $seed = loadConcurrentSession($handler, $id);
    $seed->put('locale', 'en');
    $seed->save();

    $stale = loadConcurrentSession($handler, $id);
    $newer = loadConcurrentSession($handler, $id);
    $newer->put('staff_tenant_id', 'test');
    $newer->save();

    $stale->put('locale', 'de');
    $stale->save();

    expect(storedConcurrentSession($handler, $id))
        ->toHaveKey('staff_tenant_id', 'test')
        ->toHaveKey('locale', 'de');
});

test('a key removed by one request is removed, and keys added by another request survive', function () {
    $handler = new ArraySessionHandler(120);
    $id = Str::random(40);
    $seed = loadConcurrentSession($handler, $id);
    $seed->put('announcement', 'dismissed-me');
    $seed->save();

    $remover = loadConcurrentSession($handler, $id);
    $adder = loadConcurrentSession($handler, $id);
    $adder->put('staff_tenant_id', 'test');
    $adder->save();

    $remover->forget('announcement');
    $remover->save();

    $stored = storedConcurrentSession($handler, $id);
    expect($stored)->not->toHaveKey('announcement')
        ->and($stored)->toHaveKey('staff_tenant_id', 'test');
});

test('a regenerated session is written whole under its new id', function () {
    $handler = new ArraySessionHandler(120);
    $store = loadConcurrentSession($handler, Str::random(40));
    $store->put('staff_tenant_id', 'test');
    $store->regenerate();
    $store->save();

    expect(storedConcurrentSession($handler, $store->getId()))->toHaveKey('staff_tenant_id', 'test');
});

test('a flushed session does not keep stored keys it did not load', function () {
    $handler = new ArraySessionHandler(120);
    $id = Str::random(40);
    $flushing = loadConcurrentSession($handler, $id);
    $writer = loadConcurrentSession($handler, $id);
    $writer->put('staff_tenant_id', 'test');
    $writer->save();

    $flushing->flush();
    $flushing->save();

    expect(storedConcurrentSession($handler, $id))->not->toHaveKey('staff_tenant_id');
});

function sessionTestRedisReachable(): bool
{
    try {
        return app('redis')->connection()->ping() !== false;
    } catch (Throwable) {
        return false;
    }
}

test('a save under the session write lock merges with the stored copy and releases the lock', function () {
    $lockProvider = app('cache')->store('redis')->getStore();
    $handler = new ArraySessionHandler(120);
    $id = Str::random(40);

    $seed = new ConcurrentSafeSessionStore('session', $handler, $id, 'php', null, $lockProvider);
    $seed->start();
    $seed->put('locale', 'en');
    $seed->save();

    $stale = new ConcurrentSafeSessionStore('session', $handler, $id, 'php', null, $lockProvider);
    $stale->start();

    $enter = new ConcurrentSafeSessionStore('session', $handler, $id, 'php', null, $lockProvider);
    $enter->start();
    $enter->put('staff_tenant_id', 'test');
    $enter->save();

    $stale->save();

    expect(storedConcurrentSession($handler, $id))->toHaveKey('staff_tenant_id', 'test')
        ->and($lockProvider->get('session-write-lock:'.$id))->toBeNull();
})->skip(fn () => ! sessionTestRedisReachable(), 'Redis is not running.');

test('the merge works on encrypted session payloads and keeps the payload encrypted', function () {
    $encrypter = new Encrypter(random_bytes(32), 'AES-256-CBC');
    $handler = new ArraySessionHandler(120);
    $id = Str::random(40);
    loadConcurrentSession($handler, $id, $encrypter)->save();

    $stale = loadConcurrentSession($handler, $id, $encrypter);
    $enter = loadConcurrentSession($handler, $id, $encrypter);
    $enter->put('staff_tenant_id', 'test');
    $enter->save();

    $stale->save();

    expect(storedConcurrentSession($handler, $id, $encrypter))->toHaveKey('staff_tenant_id', 'test')
        ->and($handler->read($id))->not->toContain('staff_tenant_id');
});
