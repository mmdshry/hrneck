<?php

use Database\Seeders\TestingTenancySeeder;
use Database\Seeders\TestingTenantFixtureSeeder;

test('a non-fixture write truncates only that table', function () {
    $plan = TestingTenancySeeder::resetPlan(
        ['sd_tickets'],
        ['sd_tickets', 'courses', 'org_users', 'migrations'],
    );

    expect($plan)->toBe([
        'tables' => ['sd_tickets'],
        'reseedFixture' => false,
    ]);
});

test('a fixture write truncates every fixture table that exists and asks for a reseed', function () {
    $plan = TestingTenancySeeder::resetPlan(
        ['courses', 'sd_tickets'],
        ['courses', 'org_users', 'sd_tickets', 'sd_desks', 'migrations'],
    );

    expect($plan['reseedFixture'])->toBeTrue()
        ->and($plan['tables'])->toContain('courses', 'org_users', 'sd_tickets', 'sd_desks')
        ->and($plan['tables'])->not->toContain('migrations');

    foreach (TestingTenantFixtureSeeder::FIXTURE_TABLES as $table) {
        if (in_array($table, ['courses', 'org_users', 'sd_desks'], true)) {
            expect($plan['tables'])->toContain($table);
        }
    }
});

test('an unidentified write truncates every existing table except migrations', function () {
    $plan = TestingTenancySeeder::resetPlan(
        null,
        ['courses', 'sd_tickets', 'migrations'],
    );

    expect($plan)->toBe([
        'tables' => ['courses', 'sd_tickets'],
        'reseedFixture' => true,
    ]);
});
