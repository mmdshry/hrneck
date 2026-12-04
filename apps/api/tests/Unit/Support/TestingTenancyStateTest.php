<?php

use Tests\Support\TestingTenancyState;

afterEach(function () {
    TestingTenancyState::$dirtyTablesByTenant = [];
});

test('write sql names the table being changed', function () {
    expect(TestingTenancyState::tableFromWriteSql('insert into `sd_tickets` (`summary`) values (?)'))
        ->toBe('sd_tickets')
        ->and(TestingTenancyState::tableFromWriteSql('update `courses` set `title` = ? where `id` = ?'))
        ->toBe('courses')
        ->and(TestingTenancyState::tableFromWriteSql('delete from group_org_user where group_id = ?'))
        ->toBe('group_org_user')
        ->and(TestingTenancyState::tableFromWriteSql('insert into `tenant_db`.`org_users` (`email`) values (?)'))
        ->toBe('org_users');
});

test('unparsed and migration writes do not name a table', function () {
    expect(TestingTenancyState::tableFromWriteSql('alter table `courses` add `code` varchar(16) null'))
        ->toBeNull()
        ->and(TestingTenancyState::tableFromWriteSql('insert into `migrations` (`migration`) values (?)'))
        ->toBeNull();
});

test('a parsed write records only that table for the tenant', function () {
    TestingTenancyState::recordWrite('itneck', 'insert into `sd_tickets` (`summary`) values (?)');
    TestingTenancyState::recordWrite('itneck', 'insert into `sd_tickets` (`summary`) values (?)');
    TestingTenancyState::recordWrite('test', 'update `courses` set `title` = ?');

    expect(TestingTenancyState::$dirtyTablesByTenant)->toBe([
        'itneck' => ['sd_tickets'],
        'test' => ['courses'],
    ]);
});

test('an unknown write resets the whole tenant and an unknown tenant resets every standard tenant', function () {
    TestingTenancyState::recordWrite('itneck', 'insert into `sd_tickets` (`summary`) values (?)');
    TestingTenancyState::recordWrite('itneck', 'alter table `courses` add `code` varchar(16) null');
    TestingTenancyState::recordWrite(null, 'delete from `org_users`');

    expect(TestingTenancyState::$dirtyTablesByTenant['itneck'])->toBeNull()
        ->and(TestingTenancyState::$dirtyTablesByTenant['test'])->toBeNull()
        ->and(TestingTenancyState::$dirtyTablesByTenant['company'])->toBeNull();
});

test('a tenant created during a test does not dirty the standard fixtures', function () {
    TestingTenancyState::recordWrite('acme', 'insert into `sd_tickets` (`summary`) values (?)');

    expect(TestingTenancyState::$dirtyTablesByTenant)->toBe([]);
});
