<?php
// ITS ID => password_hash() value. The file is git-ignored; see
// _credentials.php.example for how to create it.
$credentials_file = __DIR__ . '/../_credentials.php';
$admin_users = is_file($credentials_file) ? require $credentials_file : [];

if( is_post() ) {
    $its_id = (string) ($_POST['its_id'] ?? '');
    $password = (string) ($_POST['password'] ?? '');
    if( isset($admin_users[$its_id]) && password_verify($password, $admin_users[$its_id]) ) {
        session_regenerate_id(true);
        setSessionData(THE_SESSION_ID, ['ITSID'=>$its_id]);
        do_redirect('');
    }

    setSessionData(TRANSIT_DATA, 'Oops! Check your credentials.');
}

function content_display()
{
?>
<form method="post">
    <div class='col-12'>
        <div class="mb-3 row">
            <label for="its_id" class="col-3 col-form-label">ITS ID</label>
            <div class="col-9">
                <input type="text" pattern="^[0-9]{8}$" required class="form-control" id="its_id" name="its_id">
            </div>
        </div>
        <div class="mb-3 row">
            <label for="full_name" class="col-3 col-form-label">Password</label>
            <div class="col-9">
                <input type="password" required class="form-control" id="password" name="password">
            </div>
        </div>

        <div class="mb-3 offset-3 col-9">
            <button type="submit" class="btn btn-light">Save</button>
        </div>
    </div>
</form>
<?php } ?>