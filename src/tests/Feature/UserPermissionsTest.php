<?php

use App\Constants\AuthMechanism;
use App\Models\User;
use App\Services\RootServerService;
use Tests\RootServerMocks;

beforeAll(function () {
    putenv("ENVIRONMENT=test");
});

beforeEach(function () {
    @session_start();
    $_SERVER['REQUEST_URI'] = "/";
    $_REQUEST = null;
    $_SESSION = null;
    app()->instance(RootServerService::class, (new RootServerMocks())->getService());

    User::saveUser('Manager', 'manager', 'manager-pass', [1], [1053]);
    User::saveUser('Same Area', 'same', 'same-pass', [0], [1053]);
    User::saveUser('Other Area', 'other', 'other-pass', [0], [1060]);
    User::saveUser('Top', 'top', 'top-pass', [0], []);
    User::where('username', 'top')->update(['is_admin' => 1]);
});

function signInAs(string $username, string $password): void
{
    $_SESSION = null;
    test()->post('/admin/login', ['username' => $username, 'password' => $password])
        ->assertHeader('Location', 'http://localhost/admin/home');
}

function storedUser(string $username): ?User
{
    return User::where('username', $username)->first();
}

test('a user manager cannot edit a top level admin', function (string $username) {
    signInAs('manager', 'manager-pass');
    $before = storedUser('top')->getAttributes();

    $this->putJson("/api/v1/users/$username", [
        'name' => 'x', 'password' => 'changed-pass', 'permissions' => [1], 'service_bodies' => [1053],
    ])->assertStatus(404);

    expect(storedUser('top')->getAttributes())->toBe($before);
})->with(['top', 'TOP']);

test('a user manager cannot delete a top level admin', function () {
    signInAs('manager', 'manager-pass');
    $this->deleteJson('/api/v1/users/top')->assertStatus(404);
    expect(storedUser('top'))->not->toBeNull();
});

test('a top level admin can edit and delete a top level admin', function () {
    signInAs('top', 'top-pass');
    User::saveUser('Top 2', 'top2', 'top2-pass', [0], []);
    User::where('username', 'top2')->update(['is_admin' => 1]);

    $this->putJson('/api/v1/users/top2', [
        'name' => 'Renamed', 'password' => 'changed-pass', 'permissions' => [1], 'service_bodies' => [1060],
    ])->assertStatus(200);
    expect(storedUser('top2')->name)->toBe('Renamed');
    $this->deleteJson('/api/v1/users/top2')->assertStatus(200);
});

test('a user manager can manage users in their service bodies', function () {
    signInAs('manager', 'manager-pass');

    $this->postJson('/api/v1/users', [
        'name' => 'New', 'username' => 'new', 'password' => 'new-pass', 'permissions' => ['1'], 'service_bodies' => ['1053'],
    ])->assertStatus(200);
    $this->putJson('/api/v1/users/same', [
        'name' => 'Renamed', 'password' => 'changed-pass', 'permissions' => ['1'], 'service_bodies' => ['1053'],
    ])->assertStatus(200);
    expect(storedUser('same')->password)->toBe(hash('sha256', 'changed-pass'));
    $this->deleteJson('/api/v1/users/new')->assertStatus(200);
});

test('a user manager cannot give access they do not have', function (array $permissions, array $serviceBodies) {
    signInAs('manager', 'manager-pass');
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
    signInAs('manager', 'manager-pass');
    $same = ['name' => 'Renamed', 'permissions' => [0], 'service_bodies' => ['1060']];

    $this->putJson('/api/v1/users/other', $same + ['password' => ''])->assertStatus(200);
    expect(storedUser('other')->name)->toBe('Renamed');

    $this->putJson('/api/v1/users/other', ['service_bodies' => []] + $same + ['password' => 'changed-pass'])
        ->assertStatus(403);
    expect(storedUser('other')->password)->toBe(hash('sha256', 'other-pass'));
    expect(storedUser('other')->service_bodies)->toBe('1060');
});

test('updating a user that does not exist is a 404', function () {
    signInAs('top', 'top-pass');
    $this->putJson('/api/v1/users/nobody', ['name' => 'x', 'permissions' => [], 'service_bodies' => []])
        ->assertStatus(404);
});

test('a BMLT login cannot edit the local user with the same name', function () {
    $_SESSION['auth_mechanism'] = AuthMechanism::V1;
    $_SESSION['username'] = 'top';
    $_SESSION['bmlt_auth_session'] = null;
    $authentication = mock(\App\Repositories\AuthenticationRepository::class);
    $authentication->shouldReceive('verifyV1')->andReturn(true);
    app()->instance(\App\Repositories\AuthenticationRepository::class, $authentication);

    $this->putJson('/api/v1/users/top', ['name' => 'x', 'password' => 'changed-pass'])->assertStatus(404);
    expect(storedUser('top')->password)->toBe(hash('sha256', 'top-pass'));
});

test('getting service bodies keeps the access the user signed in with', function () {
    signInAs('same', 'same-pass');
    $this->getJson('/api/v1/rootServer/servicebodies')->assertStatus(200)->assertJsonCount(1);
    expect((bool) $_SESSION['auth_is_admin'])->toBeFalse();

    $this->postJson('/api/v1/users', [
        'name' => 'N', 'username' => 'new', 'password' => 'p', 'permissions' => [], 'service_bodies' => [],
    ])->assertStatus(404);
});

test('changing a password ends the other sessions of that user', function () {
    signInAs('same', 'same-pass');
    $this->getJson('/api/v1/users/same')->assertStatus(200);
    $other = $_SESSION;

    // The session that changes it stays signed in.
    $this->putJson('/api/v1/users/same', ['name' => 'Same', 'password' => 'changed-pass'])->assertStatus(200);
    $this->getJson('/api/v1/users/same')->assertStatus(200);

    $_SESSION = $other;
    $this->getJson('/api/v1/users/same')->assertRedirect('/admin');
});

test('the users page only offers changes the user can make', function (string $username, bool $offered) {
    signInAs($username, "$username-pass");
    $page = $this->get('/admin/users')->assertStatus(200);
    $offered
        ? $page->assertSee("editUser('top'", false)
        : $page->assertDontSee("editUser('top'", false)->assertDontSee("deleteUserHandling('top')", false);
    $page->assertSee("editUser('same'", false);
})->with([['manager', false], ['top', true]]);

test('names are shown as text on the admin pages', function () {
    $name = "x'); alert(1); ('<script>alert(2)</script>";
    signInAs('same', 'same-pass');
    $this->putJson('/api/v1/users/same', ['name' => $name])->assertStatus(200);

    // Their own Profile button.
    signInAs('same', 'same-pass');
    $this->get('/admin/home')->assertStatus(200)->assertDontSee($name, false)->assertDontSee('<script>alert(2)', false);

    signInAs('top', 'top-pass');
    $this->get('/admin/users')->assertStatus(200)
        ->assertDontSee("x'); alert(1)", false)
        ->assertDontSee('<script>alert(2)', false)
        ->assertSee($name);
});

test('a session from before the password check has to sign in again', function () {
    signInAs('same', 'same-pass');
    unset($_SESSION['auth_password_check']);
    $_SESSION['auth_is_admin'] = true;
    $this->getJson('/api/v1/users')->assertRedirect('/admin');
});
