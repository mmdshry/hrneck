<?php

use App\Domains\IdentityAccess\Jobs\SendUserInviteJob;
use App\Domains\IdentityAccess\Notifications\UserInviteNotification;
use App\Domains\Tenancy\Support\TenantAddress;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\TenantSampleSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Stancl\Tenancy\Facades\Tenancy;

function createInvitedOrgUser(string $email): User
{
    return User::factory()->create([
        'email' => $email,
        'tenant_id' => 'itneck',
        'must_set_password' => true,
    ]);
}

function inviteResetPayload(string $email, string $token): array
{
    // Invite links name the user's organization, as the set-password page sends it.
    return [
        'email' => $email,
        'tenant' => 'itneck',
        'token' => $token,
        'password' => 'NewPass!23456',
        'password_confirmation' => 'NewPass!23456',
    ];
}

test('invite job skips reserved example domains instead of contacting smtp', function () {
    Notification::fake();
    $user = createInvitedOrgUser('sam.patel+mmdshry@example.test');

    (new SendUserInviteJob($user->id))->handle();

    Notification::assertNothingSent();
});

test('sample audience seed does not queue invite mail', function () {
    Queue::fake();
    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));

    try {
        (new TenantSampleSeeder)->run();
    } finally {
        Tenancy::end();
    }

    Queue::assertNotPushed(SendUserInviteJob::class);
});

test('user invite sends a set-password link stored in the invite token table', function () {
    Notification::fake();
    $orgUser = createInvitedOrgUser('invited.user@itneck.test');

    (new SendUserInviteJob($orgUser->id))->handle();

    Notification::assertSentTo($orgUser, UserInviteNotification::class);
    Notification::assertNotSentTo($orgUser, ResetPassword::class);
    // Token rows are keyed by the organization login (tenant|email), so the same email can be invited elsewhere too.
    expect(DB::table('user_invite_tokens')->where('email', $orgUser->getEmailForPasswordReset())->exists())->toBeTrue()
        ->and(DB::table('user_invite_tokens')->where('email', 'itneck|invited.user@itneck.test')->exists())->toBeTrue()
        ->and(DB::table('password_reset_tokens')->where('email', $orgUser->getEmailForPasswordReset())->exists())->toBeFalse();
});

test('an invite email links to the set-password page with the invite flag', function () {
    $orgUser = createInvitedOrgUser('invite.mail@itneck.test');

    $mail = (new UserInviteNotification('tok123'))->toMail($orgUser);

    $addresses = app(TenantAddress::class);

    expect($mail->hasTo('invite.mail@itneck.test'))->toBeTrue()
        ->and($mail->actions[0]['url'])->toStartWith($addresses->origin('itneck').'/login/reset?')
        ->and($mail->render())
        ->toContain('token=tok123')
        ->toContain('email=invite.mail%40itneck.test')
        ->toContain('invite=1')
        ->toContain('This link expires in 7 days.')
        ->toContain('Sign in to your organization: <a href="'.$addresses->loginUrl('itneck').'"');
});

test('an invite token sets the password, clears must_set_password and cannot be reused', function () {
    $orgUser = createInvitedOrgUser('set.password@itneck.test');
    $token = Password::broker(UserInviteNotification::PASSWORD_BROKER)->createToken($orgUser);

    $this->postJson('/api/v1/auth/password/reset', inviteResetPayload('set.password@itneck.test', $token))
        ->assertOk()
        ->assertJsonPath('message', 'Password has been reset.');

    $orgUser->refresh();
    expect($orgUser->must_set_password)->toBeFalse()
        ->and(Hash::check('NewPass!23456', $orgUser->getAuthPassword()))->toBeTrue();

    $this->postJson('/api/v1/auth/password/reset', inviteResetPayload('set.password@itneck.test', $token))
        ->assertStatus(422);
});

test('an invite link still works on day six', function () {
    $orgUser = createInvitedOrgUser('invite.valid@itneck.test');
    $token = Password::broker(UserInviteNotification::PASSWORD_BROKER)->createToken($orgUser);
    $this->travel(6)->days();

    $this->postJson('/api/v1/auth/password/reset', inviteResetPayload('invite.valid@itneck.test', $token))
        ->assertOk();

    $this->travelBack();
});

test('an invite link is rejected once the seven day window has passed', function () {
    $orgUser = createInvitedOrgUser('invite.expired@itneck.test');
    $token = Password::broker(UserInviteNotification::PASSWORD_BROKER)->createToken($orgUser);
    $this->travel(8)->days();

    $this->postJson('/api/v1/auth/password/reset', inviteResetPayload('invite.expired@itneck.test', $token))
        ->assertStatus(422);

    expect(Hash::check('NewPass!23456', $orgUser->fresh()->getAuthPassword()))->toBeFalse()
        ->and($orgUser->fresh()->must_set_password)->toBeTrue();

    $this->travelBack();
});

test('an invite link does not re-enable a disabled user account', function () {
    $orgUser = createInvitedOrgUser('disabled.invite@itneck.test');
    $orgUser->forceFill(['disabled_at' => now()])->save();
    $token = Password::broker(UserInviteNotification::PASSWORD_BROKER)->createToken($orgUser);

    $this->postJson('/api/v1/auth/password/reset', inviteResetPayload('disabled.invite@itneck.test', $token))
        ->assertStatus(422);

    $orgUser->refresh();
    expect($orgUser->disabled_at)->not->toBeNull()
        ->and(Hash::check('NewPass!23456', $orgUser->getAuthPassword()))->toBeFalse();
});
