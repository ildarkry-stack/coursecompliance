<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Manage custom checks for an individual course standard.
 *
 * @package    tool_coursecompliance
 * @copyright  2026 MIA Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../config.php');

require_login();
$context = context_system::instance();
require_capability('tool/coursecompliance:manageprofiles', $context);

$profileid = required_param('profileid', PARAM_INT);
$edit = optional_param('edit', '', PARAM_ALPHANUM);
$remove = optional_param('remove', '', PARAM_ALPHANUM);
$profile = $DB->get_record('tool_coursecompliance_profile', ['id' => $profileid], '*', MUST_EXIST);
$config = \tool_coursecompliance\profile_config::decode($profile->configjson);
$rules = \tool_coursecompliance\custom_checks::rules($config['customchecks']);
$url = new moodle_url('/admin/tool/coursecompliance/custom_checks.php', ['profileid' => $profileid]);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url($url, $edit === '' ? [] : ['edit' => $edit]));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('customchecks', 'tool_coursecompliance'));
$PAGE->set_heading(get_string('customchecks', 'tool_coursecompliance'));

if ($remove !== '') {
    require_sesskey();
    if (!data_submitted() || !isset($rules[$remove])) {
        throw new moodle_exception('customcheck_invalid', 'tool_coursecompliance');
    }
    unset($rules[$remove]);
    $config['customchecks'] = array_values($rules);
    $DB->update_record('tool_coursecompliance_profile', (object)[
        'id' => $profileid,
        'configjson' => \tool_coursecompliance\profile_config::encode($config),
        'timemodified' => time(),
    ]);
    redirect($url, get_string('profilesaved', 'tool_coursecompliance'));
}
if ($edit !== '' && !isset($rules[$edit])) {
    throw new moodle_exception('customcheck_invalid', 'tool_coursecompliance');
}
$form = new \tool_coursecompliance\form\custom_check_form($url, [
    'profileid' => $profileid,
    'edit' => $edit,
    'module' => $rules[$edit]['module'] ?? '',
]);
if ($edit !== '') {
    $form->set_data((object)($rules[$edit] + ['profileid' => $profileid, 'edit' => $edit]));
}
if ($form->is_cancelled()) {
    redirect($url);
}
if ($data = $form->get_data()) {
    require_sesskey();
    $rule = \tool_coursecompliance\custom_checks::normalize((array)$data);
    if (!$rule) {
        throw new moodle_exception('customcheck_invalid', 'tool_coursecompliance');
    }
    $key = \tool_coursecompliance\custom_checks::key($rule);
    if ($edit !== '') {
        unset($rules[$edit]);
    }
    if (!isset($rules[$key]) && count($rules) >= \tool_coursecompliance\custom_checks::MAX_RULES) {
        throw new moodle_exception('customcheck_limit', 'tool_coursecompliance');
    }
    $rules[$key] = $rule;
    $config['customchecks'] = array_values($rules);
    $DB->update_record('tool_coursecompliance_profile', (object)[
        'id' => $profileid,
        'configjson' => \tool_coursecompliance\profile_config::encode($config),
        'timemodified' => time(),
    ]);
    redirect($url, get_string('profilesaved', 'tool_coursecompliance'));
}

echo $OUTPUT->header();
echo \tool_coursecompliance\ui::primary_navigation('standards');
echo \tool_coursecompliance\ui::standards_navigation('profiles');
echo $OUTPUT->heading(format_string($profile->name));
echo html_writer::tag('p', get_string('customcheck_intro', 'tool_coursecompliance'));
echo html_writer::link(
    new moodle_url('/admin/tool/coursecompliance/profiles.php'),
    get_string('standards', 'tool_coursecompliance')
);

if ($rules) {
    $table = new html_table();
    $table->attributes['class'] = 'generaltable table-sm align-middle';
    $table->head = [
        get_string('customcheck_target', 'tool_coursecompliance'),
        get_string('customcheck_condition', 'tool_coursecompliance'),
        get_string('customcheck_scope', 'tool_coursecompliance'),
        get_string('severity', 'tool_coursecompliance'),
        get_string('actions'),
    ];
    foreach ($rules as $id => $rule) {
        $target = get_string('customcheck_target_' . $rule['target'], 'tool_coursecompliance');
        if ($rule['module'] !== '') {
            $target .= ' / ' . s($rule['module']);
        }
        $condition = get_string('customcheck_' . $rule['condition'], 'tool_coursecompliance');
        if (in_array($rule['condition'], ['mincount', 'maxcount', 'exactcount'], true)) {
            $condition .= ': ' . $rule['threshold'];
        }
        if (in_array($rule['condition'], \tool_coursecompliance\custom_checks::numeric_conditions(), true)) {
            $condition .= ' · ' . get_string('customcheck_operator_' . $rule['operator'], 'tool_coursecompliance')
                . ' ' . $rule['expectedvalue'];
        }
        $scope = get_string('customcheck_scope_' . $rule['scope'], 'tool_coursecompliance');
        if (isset($rule['sectionnumber'])) {
            $scope .= html_writer::div(get_string('section') . ' ' . $rule['sectionnumber']);
        }
        if (!empty($rule['idfilter'])) {
            $scope .= html_writer::div(s($rule['idfilter']));
        }
        if (!empty($rule['persection'])) {
            $scope .= html_writer::div(get_string('customcheck_persection', 'tool_coursecompliance'));
        }
        if ($rule['namefilter'] !== '') {
            $scope .= html_writer::div(s($rule['namefilter']));
        }
        if ($rule['sectionfilter'] !== '') {
            $scope .= html_writer::div(s($rule['sectionfilter']));
        }
        if ($rule['general']) {
            $scope .= html_writer::div(get_string('customcheck_general', 'tool_coursecompliance'), 'small text-muted');
        }
        $actions = html_writer::link(
            new moodle_url($url, ['edit' => $id]),
            get_string('edit'),
            ['class' => 'btn btn-sm btn-outline-primary']
        );
        $actions .= $OUTPUT->single_button(
            new moodle_url($url, ['remove' => $id, 'sesskey' => sesskey()]),
            get_string('delete'),
            'post'
        );
        $table->data[] = [
            $target,
            $condition,
            $scope,
            \tool_coursecompliance\ui::severity_badge($rule['severity']),
            $actions,
        ];
    }
    echo html_writer::div(html_writer::table($table), 'table-responsive mt-3');
} else {
    echo html_writer::div(get_string('customcheck_empty', 'tool_coursecompliance'), 'cc-empty-state');
}
echo $OUTPUT->heading(get_string($edit === '' ? 'customcheck_add' : 'customcheck_edit', 'tool_coursecompliance'), 3);
$form->display();
echo $OUTPUT->footer();
