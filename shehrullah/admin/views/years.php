<?php
require_once __DIR__ . '/../../../jamaat/src/ShehrullahAccess.php';

use JamaatReport\ShehrullahAccess;

if( !is_user_a(SUPER_ADMIN) ) {
    do_redirect_with_message('/home' , 'Redirected as tried to access unauthorized area.');
}

$year = getAppData('arg1');
$action = is_null($year) ? 'list' : ($year > 0 ? 'edit' : 'new');
setAppData('action', $action);

$hijri_data = (object) [];
if ($year > 0) {
    $result = get_hijri_record_for($year);
    if (is_null($result)) {
        do_redirect_with_message('/users', "Year ($year) not found.");
    }
    $hijri_data = $result;
}

setAppData('hijri_data', $hijri_data);

do_for_post('_handle_add_year_data');

function content_display()
{
    $action = getAppData('action');
    switch ($action) {
        case 'list':
            show_year_list();
            break;
        case 'edit':
        case 'new':
            show_input_year();
            break;
    }
}

function show_input_year()
{
    $year = getAppData('arg1');

    $hijri_data = getAppData('hijri_data');
    ?>
    <div class="card">
        <div class="card-body">
            <form action="" method="post">
                <input type='hidden' name='req_year' value="<?= $year ?>" />
                <div class="mb-3 row">
                    <label for="year" class="col-4 form-label">HIJRI YEAR</label>
                    <div class="col-8">
                        <?php if ($year > 0) { ?>
                            <input type='hidden' name='year' value="<?= $hijri_data->year ?>" />
                            <?= $hijri_data->year ?>
                        <?php } else { ?>
                            <input type='text' pattern="^[0-9]{4}$" class='form-control' name='year'
                                value="<?= $hijri_data->year ?? '' ?>" required />
                        <?php } ?>
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="start_eng_date" class="col-4 form-label">Hijri English Start Date</label>
                    <div class="col-8">
                        <input type='date' class='form-control' name='start_eng_date'  value="<?=$hijri_data->start_eng_date??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="form_starts_at" class="col-4 form-label">Form Opens At (IST)</label>
                    <div class="col-8">
                        <?php
                        $form_starts_at_value = '';
                        if (!empty($hijri_data->form_starts_at)
                            && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $hijri_data->form_starts_at)) {
                            $form_starts_at_value = str_replace(' ', 'T', substr((string) $hijri_data->form_starts_at, 0, 16));
                        }
                        ?>
                        <input type='datetime-local' class='form-control' name='form_starts_at' id='form_starts_at'
                            value="<?= htmlspecialchars($form_starts_at_value, ENT_QUOTES, 'UTF-8') ?>" />
                        <div class="form-text">When members may open the Sherullah form (IST). Leave blank to use the fallback in jamaat/config/config.php.</div>
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="early_access_sabeels" class="col-4 form-label">Early Access Sabeel Nos.</label>
                    <div class="col-8">
                        <?php
                        $early_access_value = '';
                        if (!empty($hijri_data->early_access_sabeels)) {
                            $early_access_value = implode(
                                "\n",
                                ShehrullahAccess::parseSabeelList((string) $hijri_data->early_access_sabeels)
                            );
                        }
                        ?>
                        <textarea class="form-control" name="early_access_sabeels" id="early_access_sabeels" rows="4"
                            placeholder="One Sabeel number per line or comma-separated"><?= htmlspecialchars($early_access_value, ENT_QUOTES, 'UTF-8') ?></textarea>
                        <div class="form-text">These Sabeel numbers may fill the form before the opening time above. One per line or comma-separated. They still need a valid Sabeel statement pass.</div>
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="full_niyaz" class="col-4 form-label">Full Niyaz Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' name='full_niyaz' value="<?=$hijri_data->full_niyaz??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="threeforth_niyaz" class="col-4 form-label">Three Fourths Niyaz Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' id='threeforth_niyaz' name='threeforth_niyaz' value="<?=htmlspecialchars((string)($hijri_data->threeforth_niyaz??''), ENT_QUOTES, 'UTF-8')?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="half_niyaz" class="col-4 form-label">Half Niyaz Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' name='half_niyaz' value="<?=$hijri_data->half_niyaz??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="oneforth_niyaz" class="col-4 form-label">One Fourth Niyaz Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' id='oneforth_niyaz' name='oneforth_niyaz' value="<?=htmlspecialchars((string)($hijri_data->oneforth_niyaz??''), ENT_QUOTES, 'UTF-8')?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="per_person_niyaz" class="col-4 form-label">Per Head Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' name='per_person_niyaz' value="<?=$hijri_data->family_niyaz??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="per_kid_niyaz" class="col-4 form-label">Kids Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' name='per_kid_niyaz' value="<?=$hijri_data->per_kid_niyaz??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="half_hub_age" class="col-4 form-label">Kids Hub Max Age</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,2}$" class='form-control' name='half_hub_age' value="<?=$hijri_data->half_hub_age??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="zero_hub_age" class="col-4 form-label">Zero Hub Age</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,2}$" class='form-control' name='zero_hub_age' value="<?=$hijri_data->zero_hub_age??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="full_niyaz" class="col-4 form-label">Sehori Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' name='sehori' value="<?=$hijri_data->sehori??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="full_niyaz" class="col-4 form-label">Iftari Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' name='iftar' value="<?=$hijri_data->iftar??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="full_niyaz" class="col-4 form-label">Zabihat Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' name='zabihat' value="<?=$hijri_data->zabihat??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="full_niyaz" class="col-4 form-label">Fateha Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' name='fateha' value="<?=$hijri_data->fateha??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="full_niyaz" class="col-4 form-label">Khajoor Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' name='khajoor' value="<?=$hijri_data->khajoor??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="full_niyaz" class="col-4 form-label">Chair Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' name='chair' value="<?=$hijri_data->chair??''?>" required />
                    </div>
                </div>
                <div class="mb-3 row">
                    <label for="full_niyaz" class="col-4 form-label">Parking Hub</label>
                    <div class="col-8">
                        <input type='text' pattern="^[0-9]{1,8}$" class='form-control' name='parking' value="<?=$hijri_data->parking??''?>" required />
                    </div>
                </div>
                <div class="mb-3">
                    <button type="submit" class="btn btn-light">Save</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}
function show_year_list()
{
    $hijri_data = get_hijri_records();
    $url = getAppData('BASE_URI');
    ?>
    <div class="card">
        <div class="card-body">
            <div class="row align-items-center">
                <div class="col-6">
                    <h2 class="mb-3">Hijri Data</h2>
                </div>
                <div class="col-6 text-end">
                    <a href="<?= $url ?>/years/0" class="btn btn-light mb-3">Add New</a>
                </div>
            </div>
            <?php __display_hijri_list([$hijri_data]) ?>
        </div>
    </div>
    <?php
}

function __display_hijri_list($data)
{
    $records = $data[0];
    util_show_data_table($records, [
        '__show_row_sequence' => 'S/no',
        'year' => 'Hijri Year',
        'start_eng_date' => 'Start Date (English)',
        '__show_form_starts_at' => 'Form Opens At (IST)',
        '__show_early_access_sabeels' => 'Early Access Sabeel Nos.',
        '__show_link2markaz_list' => 'Action'
    ]);
    // util_show_data_table($records, [
    //     '__show_row_sequence' => 'S/no',
    //     'itsid' => 'ITS ID',
    //     'name' => 'Name',
    //     'roles' => 'Roles',
    //     '__show_link2markaz_list' => 'Action'
    // ]);
}

function __show_form_starts_at($row, $index)
{
    $value = trim((string) ($row->form_starts_at ?? ''));

    return $value !== '' ? htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . ' IST' : '';
}

function __show_early_access_sabeels($row, $index)
{
    $value = (string) ($row->early_access_sabeels ?? '');
    $sabeels = ShehrullahAccess::parseSabeelList($value);

    return $sabeels !== [] ? htmlspecialchars(implode(', ', $sabeels), ENT_QUOTES, 'UTF-8') : '';
}

function __show_link2markaz_list($row, $index)
{
    $year = $row->year;
    $uri = getAppData('BASE_URI');
    return "<a href='$uri/years/$year' class='btn btn-light'><i class='bi bi-pencil-square'></i></a>";
}


function _handle_add_year_data()
{
    $year = $_POST['year'];
    $start_eng_date = $_POST['start_eng_date'];
    $full_niyaz = $_POST['full_niyaz'];
    $threeforth_niyaz = $_POST['threeforth_niyaz'];
    $half_niyaz = $_POST['half_niyaz'];
    $oneforth_niyaz = $_POST['oneforth_niyaz'];
    $per_person_niyaz = $_POST['per_person_niyaz'];
    $per_kid_niyaz = $_POST['per_kid_niyaz'];
    $zero_hub_age = $_POST['zero_hub_age'];
    $half_hub_age = $_POST['half_hub_age'];
    $sehori = $_POST['sehori'];
    $iftar = $_POST['iftar'];
    $zabihat = $_POST['zabihat'];
    $fateha = $_POST['fateha'];
    $khajoor = $_POST['khajoor'];
    $chair = $_POST['chair'];
    $parking = $_POST['parking'];

    // datetime-local submits IST wall-clock time; store as 'Y-m-d H:i:s' IST.
    $form_starts_at = trim((string) ($_POST['form_starts_at'] ?? ''));
    if ($form_starts_at !== '') {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $form_starts_at, new DateTimeZone('Asia/Kolkata'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($dt === false || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            do_redirect_with_message('/years', 'Invalid "Form Opens At" date and time.');
        }
        $form_starts_at = $dt->format('Y-m-d H:i:s');
    }

    $early_access_raw = trim((string) ($_POST['early_access_sabeels'] ?? ''));
    $early_access_list = [];
    if ($early_access_raw !== '') {
        $parts = preg_split('/[\s,;]+/', $early_access_raw, -1, PREG_SPLIT_NO_EMPTY);
        $seen = [];
        foreach ($parts ?: [] as $part) {
            if (!ctype_digit($part)) {
                do_redirect_with_message('/years', 'Invalid Early Access Sabeel number: ' . $part);
            }
            if (!isset($seen[$part])) {
                $seen[$part] = true;
                $early_access_list[] = $part;
            }
        }
    }
    $early_access_sabeels = implode(',', $early_access_list);

    $msg = 'Year data added successfully!';
    $result = add_markaz_hub_data(
        $year,
        $start_eng_date,
        $full_niyaz,
        $threeforth_niyaz,
        $half_niyaz,
        $oneforth_niyaz,
        $per_person_niyaz,
        $per_kid_niyaz,
        $zero_hub_age,
        $half_hub_age,
        $sehori,
        $iftar,
        $zabihat,
        $fateha,
        $khajoor,
        $chair,
        $parking,
        $form_starts_at,
        $early_access_sabeels
    );
    if (!is_null($result)) {
        $msg = 'Failed with error: ' . $result;
    }
    do_redirect_with_message('/years', $msg);
}
