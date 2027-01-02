<?php
$enc_hof_id = getAppData('arg1');
$hof_id = do_decrypt($enc_hof_id); 
if( is_null($hof_id) || !is_numeric($hof_id) ) {
    do_redirect_with_message('/input-sabeel' , 'Invalid request. Try again...');
}

setAppData('hof_id', $hof_id);

if( $hof_id == 0 ) {
    do_redirect_with_message('/input-sabeel', 'Oops! unexpected flow.');
}
$hijri_year = get_current_hijri_year();

$mumineen_data = get_attendees_data_for_nonsab($hof_id, $hijri_year, true);

setAppData('mumineen_data', $mumineen_data);
setAppData('form_no', ensure_shehrullah_form_no($hijri_year, $hof_id));

$print_url = null;
if (shehrullah_valid_grant('shehrullah_access')) {
    $print_url = '/print-form/' . do_encrypt((string) $_SESSION['shehrullah_access']['sabeel']);
}
setAppData('print_url', $print_url);

do_for_post('_handle_form_submission');

function content_display()
{
    $mumineen_data = getAppData('mumineen_data');
    $hof_id = getAppData('hof_id');
    $form_no = getAppData('form_no');
    $print_url = getAppData('print_url');
    ?>
    <div class="card">
        <div class="card-body">
            <h2 class="mb-2">Shukran! Your form has been submitted.</h2>
            <p class="mb-3">
                Form No: <strong><?= htmlspecialchars((string) $form_no, ENT_QUOTES, 'UTF-8') ?></strong>
            </p>
            <?php if ($print_url !== null): ?>
                <p class="mb-3">
                    <a class="btn btn-light" href="<?= htmlspecialchars($print_url, ENT_QUOTES, 'UTF-8') ?>">Print Form</a>
                </p>
            <?php endif; ?>
            <form class="forms-sample" action="" method="POST">
                <div class="row mb-3">
                    <?php __display_family_list([$mumineen_data]) ?>
                </div>                        
            </form>
        </div>
    </div>
    <?php
}

function __display_family_list($data)
{
    $records = $data[0];
    util_show_data_table($records, [
        'its_id' => 'ITS ID',
        'full_name' => 'Name',
        'chair_preference'=>'Chair',
        'pirsa_preference'=>'Pirsa'
    ]);
}

