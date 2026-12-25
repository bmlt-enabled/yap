@include('admin.partials.nav')
<?php
if (!$canManageUsers) {
    echo("Access Denied");
    exit();
}
?>
<div class="container">
    <div class="row">
        <button class="btn btn-sm btn-primary" onclick="showAddUsersModal();">Add User</button>
    </div>
    <div class="row">
        <div class="col-md">
            <table class="table table-striped table-borderless table-responsive">
                <thead>
                <tr>
                    <th scope="col"></th>
                    <th scope="col">Username</th>
                    <th scope="col">Name</th>
                    <th scope="col">Service Bodies</th>
                    <th scope="col">Permissions</th>
                    <?php if (boolval($_SESSION['auth_is_admin'])) { ?>
                    <th scope="col">Admin</th>
                    <?php } ?>
                    <th scope="col">Date Created</th>
                </tr>
                </thead>
                <tbody>
                <?php
                foreach ($users as $user) {?>
                <tr>
                    <td>
                        <?php if ($isTopLevelAdmin || !$user->is_admin) { ?>
                        <button class="btn btn-sm btn-warning" onclick="editUser({{ \Illuminate\Support\Js::from((string) $user->username) }}, {{ \Illuminate\Support\Js::from((string) $user->name) }}, {{ \Illuminate\Support\Js::from((string) $user->permissions) }}, {{ \Illuminate\Support\Js::from((string) $user->service_bodies) }}, 'edit')">Edit</button>
                            <?php if ($user->username !== $_SESSION['username']) { ?>
                        <button class="btn btn-sm btn-danger" onclick="deleteUserHandling({{ \Illuminate\Support\Js::from((string) $user->username) }})">Delete</button>
                            <?php } ?>
                        <?php } ?>
                    </td>
                    <td>{{ $user->username }}</td>
                    <td>{{ $user->name }}</td>
                    <td>{{ $user->service_bodies }}</td>
                    <td><?php echo $user->permissions ?></td>
                        <?php if (boolval($_SESSION['auth_is_admin'])) { ?>
                    <td><input type="checkbox" <?php echo boolval($user->is_admin) ? "checked" : "" ?> disabled="true"></td>
                        <?php } ?>
                    <td><?php echo $user->created_on ?></td>
                </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
@include('admin.partials.footer')
