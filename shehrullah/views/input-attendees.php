<?php
initial_processing();

do_for_post('_handle_form_submit');

function initial_processing()
{
    //Extract URI param and find sabeel
    $en_sabeel = getAppData('arg1');
    $sabeel = do_decrypt($en_sabeel);
    shehrullah_assert_sabeel_allowed(trim((string) $sabeel));

    $sabeel_data = get_thaalilist_data($sabeel);
    if (is_null($sabeel_data)) {
        do_redirect_with_message('/jamaat/index.php', 'No records found for Sabeel ' . $sabeel . '.');
    }

    setAppData('sabeel_data', $sabeel_data);

    $hof_id = $sabeel_data->ITS_No;    
    setAppData('hof_id', $hof_id);

    $hijri_year = get_current_hijri_year();
    setAppData('hijri_year', $hijri_year);

    // $data = getClearanceData($hof_id);
    // if( is_null($data) ) {
    //     do_redirect_with_message('/input-sabeel', "Your clearance process is pensing. Please visit jamaat office.");
    // }

    $attendees_data = get_attendees_data_for($hof_id, $hijri_year, false);
    if (is_null($attendees_data)) {
        do_redirect_with_message('/jamaat/index.php', 'Error: Seems your ITS (' . $hof_id . ') belong to other mohalla. Please contact jamaat office.');
    }

    setAppData('attendees_data', $attendees_data);
}

function _handle_form_submit()
{
    $hijri_year = getAppData('hijri_year');
    $attendees_data = getAppData('attendees_data');

    $sabeel_data = getAppData('sabeel_data');
    $sabeel = $sabeel_data->Thali;
    $hof_id = $sabeel_data->ITS_No;

    $action = $_POST['action'] ?? '';
    $venue = 'kalimi_masjid';
    $family_hub = 0;
    $pirsa_count = 0;
    $chair_count = 0;
    $parking_count = 0;
    $niyaz_type = 'family';

    if ('save_now' == $action) {
        $markaz_data = get_shehrullah_data_for($hijri_year);
        if (is_null($markaz_data)) {
            $markaz_data = (object) ['per_kid_niyaz' => 0, 'zero_hub_age' => 0, 'half_hub_age' => 0, 'family_niyaz' => 0]; //Empty object
        }

        $pirsa_preferences = [];
        foreach ($attendees_data as $attendees_data_record) {
            $itsid = $attendees_data_record->its_id;
            $pirsa_preference = ($_POST["pirsa_preference_for_$itsid"] ?? 'N') === 'Y' ? 'Y' : 'N';
            $pirsa_preferences[$itsid] = $pirsa_preference;
            if ($pirsa_preference === 'Y') {
                $pirsa_count++;
            }
        }

        if ($pirsa_count > 2) {
            $arg1 = getAppData('arg1');
            do_redirect_with_message('/input-attendees/' . $arg1, 'Maximum 2 Pirsa selections are allowed.');
        }

        foreach ($attendees_data as $attendees_data_record) {
            $itsid = $attendees_data_record->its_id;

            $attendance_type = $_POST["attendance_type_for_$itsid"] ?? 'N';
            $chair_preference = $_POST["chair_preference_for_$itsid"] ?? 'N';
            $pirsa_preference = $pirsa_preferences[$itsid] ?? 'N';

            if ($attendance_type === 'Y') {
                $family_hub += get_hub_for_age($attendees_data_record->age, $markaz_data);
            }

            if ($chair_preference === 'Y') {
                $chair_count++;
            }

            $success = add_shehrullah_attendees(
                $hijri_year,
                $itsid,
                $hof_id,
                $attendance_type,
                $chair_preference,
                $pirsa_preference
            );
            if (!$success) {
                setSessionData(TRANSIT_DATA, 'Failed to record data for ' . $itsid);
            }
        }

        $whatsapp = $_POST['whatsapp'];

        // $year,
        // $hof_id,
        // $family_hub,
        // $pirsa_count,
        // $chair_count,
        // $parking_count,
        // $venue

        $update_input_change_result = add_shehrullah_takhmeen(
            $hijri_year,
            $hof_id,
            $family_hub,
            $pirsa_count,
            $chair_count,
            $parking_count,
            $venue,
            $whatsapp,
            $sabeel
        );

        if (!$update_input_change_result) {
            setSessionData(TRANSIT_DATA, 'Ops! something went wrong');
        }

        $arg1 = getAppData('arg1');
        do_redirect("/print-form/$arg1");
    }

}


function content_display()
{
    //$hof_id = getAppData('hof_id');
    $attendees_data = getAppData('attendees_data');
    $hijri_year = get_current_hijri_year();

    $sabeel_data = getAppData('sabeel_data');
    $sabeel = $sabeel_data->Thali;
    $hof_id = $sabeel_data->ITS_No;

    $whatsapp = $sabeel_data->WhatsApp ?? '';

    $takhmeen_data = get_shehrullah_takhmeen_for($hof_id, $hijri_year);
    if( ! is_null($takhmeen_data) ) {
        $whatsapp = $takhmeen_data->whatsapp;
    }
    ?>
            <div class="card">
                <div class="card-body">
                    <h2 class="mb-2">Shehrullah Registration</h2>
                    <p class="mb-3"><small>Select the attendess and enter the required details. </small></p>
                    <form class="forms-sample" method="POST">
                        <input type="hidden" name="sabeel" value="<?= $sabeel ?>">
                        <input type="hidden" name="hof_id" value="<?= $hof_id ?>">
                        <input type="hidden" name="action" value="save_now">

                        <div class="row mb-3">
                            <?php __display_family_list([$attendees_data]) ?>
                        </div>
                        <div class="row mb-3">
                            <label for="whatsapp" class="col-4 form-label">Whatsapp Number</label>
                            <div class="col-8">
                                <input type="text" class="form-control" pattern="^[0-9]{10,13}$" id="whatsapp"
                                    name="whatsapp" placeholder="WhatsApp Number" value='<?= $whatsapp ?>' required>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-light">Submit</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal for Chair Information -->
    <div class="modal fade" id="chairInfoModal" tabindex="-1" role="dialog" aria-labelledby="chairInfoModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
			<div class="modal-content">
				<div class="modal-header">
					<h4 class="modal-title">Chair Arrangement Information</h4>
					<button type="button" class="btn ms-auto" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
				</div>
                <div class="modal-body">
                    <p>Chairs will not be allowed in Masjid, Rahat block for gents is in SEHEN and for ladies in MAWAID</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-dismiss="modal" data-bs-dismiss="modal" onclick="closeChairModal()">OK</button>
                </div>
            </div>
        </div>
    </div>

    <script>
        function showChairModal() {
            const modal = document.getElementById('chairInfoModal');
            // Bootstrap 5
            if (typeof bootstrap !== 'undefined') {
                bootstrap.Modal.getOrCreateInstance(modal).show();
            }
            // Bootstrap 4 / jQuery
            else if (typeof $ !== 'undefined' && $.fn.modal) {
                $(modal).modal('show');
            }
            // Fallback
            else {
                alert('Chairs will not be allowed in Masjid, Rahat block for gents is in SEHEN and for ladies in MAWAID');
            }
        }

        function closeChairModal() {
            const modal = document.getElementById('chairInfoModal');
            // Bootstrap 5
            if (typeof bootstrap !== 'undefined') {
                bootstrap.Modal.getInstance(modal)?.hide();
            }
            // Bootstrap 4 / jQuery
            else if (typeof $ !== 'undefined' && $.fn.modal) {
                $(modal).modal('hide');
            }
            // Fallback cleanup
            else {
                modal.classList.remove('show');
                modal.style.display = 'none';
                document.body.classList.remove('modal-open');
                document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
            }
        }

        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('input[name^="chair_preference_for_"]').forEach(function(checkbox) {
                checkbox.addEventListener('change', function() {
                    if (this.checked) {
                        showChairModal();
                    }
                });
            });

            const pirsaCheckboxes = Array.from(document.querySelectorAll('input[name^="pirsa_preference_for_"]'));
            function enforcePirsaLimit() {
                const checkedCount = pirsaCheckboxes.filter(function(checkbox) {
                    return checkbox.checked;
                }).length;

                pirsaCheckboxes.forEach(function(checkbox) {
                    if (!checkbox.checked) {
                        checkbox.disabled = checkedCount >= 2;
                    }
                });
            }

            pirsaCheckboxes.forEach(function(checkbox) {
                checkbox.addEventListener('change', function() {
                    const checkedCount = pirsaCheckboxes.filter(function(item) {
                        return item.checked;
                    }).length;
                    if (this.checked && checkedCount > 2) {
                        this.checked = false;
                    }
                    enforcePirsaLimit();
                });
            });
            enforcePirsaLimit();
        });
    </script>
    <?php
}

function __display_family_list($data)
{
    //case when sa.masalla is null then '' else sa.masalla end as masalla, 
// case when sa.attendance_type is null then 'Yes' else sa.attendance_type end as attendance_type,
// case when sa.chair_preference is null then 'No' else sa.chair_preference end as chair_preference,
// m.its_id,m.full_name,m.age,m.gender
    $records = $data[0];
    util_show_data_table($records, [
        '__show_attends_checkbox' => 'Attends?',
        '__show_chair_checkbox' => 'Chair?',
        '__show_pirsa_checkbox' => 'Pirsa?',
        'full_name' => 'Name',
    ]);
}

function __show_attends_checkbox($row, $index)
{
    $itsid = $row->its_id;
    $attendance_type = $row->attendance_type ?? '';

    return "
        <div class='form-check'>                            
            <input class='form-check-input' type='checkbox' name='attendance_type_for_$itsid' value='Y' " . ($attendance_type == 'Y' ? 'checked' : '') . ">
        </div>
    ";

    //return "<input class='form-check-input' type='checkbox' name='attendance_type_for_$itsid' value='Y' " . ($attendance_type == 'Y' ? 'checked' : '') . ">";
}

function __show_chair_checkbox($row, $index)
{
    // $itsid = $row->ITS_ID;
    // $chair_preference = $row->chair_preference ?? '';
    $itsid = $row->its_id;
    $chair_preference = $row->chair_preference ?? '';

    return "<div class='form-check'>                            
		<input class='form-check-input' type='checkbox' name='chair_preference_for_$itsid' value='Y' " . ($chair_preference == 'Y' ? 'checked' : '') . ">
	</div>";

    //return "<input class='form-check-input' type='checkbox' name='chair_preference_for_$itsid' value='Y' " . ($chair_preference == 'Y' ? 'checked' : '') . ">";
}

function __show_pirsa_checkbox($row, $index)
{
    $itsid = $row->its_id;
    $pirsa_preference = $row->pirsa_preference ?? '';

    return "<div class='form-check'>
        <input class='form-check-input' type='checkbox' name='pirsa_preference_for_$itsid' value='Y' " . ($pirsa_preference == 'Y' ? 'checked' : '') . ">
    </div>";
}
