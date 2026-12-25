<?php

use App\Models\User;
use Tests\FakeHttp;

beforeAll(function () {
    putenv("ENVIRONMENT=test");
});

// Service body rights resolve against the BMLT service body list.
beforeEach(function () {
    FakeHttp::install();

    User::saveUser('Manager', 'manager', 'manager-pass', [1], [1053]);
    User::saveUser('Same Area', 'same', 'same-pass', [0], [1053]);
    User::saveUser('Other Area', 'other', 'other-pass', [0], [1060]);
    User::saveUser('Top', 'top', 'top-pass', [0], []);
    User::where('username', 'top')->update(['is_admin' => 1]);
});

/** Send the next requests with a real token, as the admin portal does. */
function useTokenOf(string $username): string
{
    $token = User::where('username', $username)->first()->createToken('API Token')->plainTextToken;
    useToken($token);
    return $token;
}

function useToken(string $token): void
{
    app('auth')->forgetGuards();
    test()->withToken($token);
}

function storedUser(string $username): ?User
{
    return User::where('username', $username)->first();
}

test('a user manager cannot edit a top level admin', function (string $username) {
    useTokenOf('manager');
    $before = storedUser('top')->getAttributes();

    $this->putJson("/api/v1/users/$username", [
        'name' => 'x', 'password' => 'changed-pass', 'permissions' => [1], 'service_bodies' => [1053],
    ])->assertStatus(404);

    expect(storedUser('top')->getAttributes())->toBe($before);
})->with(['top', 'TOP']);

test('a user manager cannot delete a top level admin', function () {
    useTokenOf('manager');
    $this->deleteJson('/api/v1/users/top')->assertStatus(404);
    expect(storedUser('top'))->not->toBeNull();
});

test('a top level admin can edit and delete a top level admin', function () {
    User::factory()->admin()->create(['username' => 'top2']);
    useTokenOf('top');

    $this->putJson('/api/v1/users/top2', [
        'name' => 'Renamed', 'password' => 'changed-pass', 'permissions' => [1], 'service_bodies' => [1060],
    ])->assertStatus(200);
    expect(storedUser('top2')->name)->toBe('Renamed');
    $this->deleteJson('/api/v1/users/top2')->assertStatus(200);
});

test('a user manager can manage users in their service bodies', function () {
    useTokenOf('manager');

    $this->postJson('/api/v1/users', [
        'name' => 'New', 'username' => 'new', 'password' => 'new-pass', 'permissions' => ['1'], 'service_bodies' => [1053],
    ])->assertStatus(200);
    $this->putJson('/api/v1/users/same', [
        'name' => 'Renamed', 'password' => 'changed-pass', 'permissions' => ['1'], 'service_bodies' => [1053],
    ])->assertStatus(200);
    expect(storedUser('same')->checkPassword('changed-pass'))->toBeTrue();
    $this->deleteJson('/api/v1/users/new')->assertStatus(200);
});

test('a user manager cannot give access they do not have', function (array $permissions, array $serviceBodies) {
    useTokenOf('manager');
    $access = ['permissions' => $permissions, 'service_bodies' => $serviceBodies];

    $this->postJson('/api/v1/users', ['name' => 'N', 'username' => 'new', 'password' => 'p'] + $access)
        ->assertStatus(403);
    expect(storedUser('new'))->toBeNull();

    // Also through another spelling of their own username.
    foreach (['same', 'MANAGER'] as $username) {
        $before = storedUser($username)->getAttributes();
        $this->putJson("/api/v1/users/$username", ['name' => 'N'] + $access)->assertStatus(403);
        expect(storedUser($username)->getAttributes())->toBe($before);
    }
})->with([
    'service body' => [[0], [1053, 1060]],
    'service bodies in one string' => [[0], ['1053,1060']],
    'service body as a boolean' => [[0], [1053, true]],
    'permission' => [[2], [1053]],
    'permission as a fraction' => [[1.6], [1053]],
    'every permission' => [[-1], [1053]],
]);

test('a user manager can rename a user with other service bodies but not set their password', function () {
    useTokenOf('manager');
    $same = ['name' => 'Renamed', 'permissions' => [0], 'service_bodies' => [1060]];

    $this->putJson('/api/v1/users/other', $same)->assertStatus(200);
    expect(storedUser('other')->name)->toBe('Renamed');

    $this->putJson('/api/v1/users/other', ['service_bodies' => []] + $same + ['password' => 'changed-pass'])
        ->assertStatus(403);
    expect(storedUser('other')->checkPassword('other-pass'))->toBeTrue();
    expect(storedUser('other')->service_bodies)->toBe('1060');
});

test('updating a user that does not exist is a 404', function () {
    useTokenOf('top');
    $this->putJson('/api/v1/users/nobody', ['name' => 'x', 'permissions' => [], 'service_bodies' => []])
        ->assertStatus(404);
});

test('changing your own password ends your other sessions', function () {
    $other = useTokenOf('same');
    $current = useTokenOf('same');

    $this->putJson('/api/v1/users/same', ['name' => 'Renamed'])->assertStatus(200);
    expect(storedUser('same')->tokens()->count())->toBe(2);

    $this->putJson('/api/v1/users/same', ['name' => 'Renamed', 'password' => 'changed-pass'])->assertStatus(200);
    useToken($current);
    $this->getJson('/api/v1/user')->assertStatus(200);
    useToken($other);
    $this->getJson('/api/v1/user')->assertStatus(401);
});

test('setting the password of another user ends their sessions', function () {
    $theirs = useTokenOf('same');
    $mine = useTokenOf('manager');

    $this->putJson('/api/v1/users/same', [
        'name' => 'Same', 'password' => 'changed-pass', 'permissions' => [0], 'service_bodies' => [1053],
    ])->assertStatus(200);

    useToken($mine);
    $this->getJson('/api/v1/user')->assertStatus(200);
    useToken($theirs);
    $this->getJson('/api/v1/user')->assertStatus(401);
});
