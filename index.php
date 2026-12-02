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
 * Course compliance dashboard page.
 *
 * @package    tool_coursecompliance
 * @copyright  2026 MIA Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/formslib.php');
require_login();
$context = context_system::instance();
require_capability('tool/coursecompliance:view', $context);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/admin/tool/coursecompliance/index.php'));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('pluginname', 'tool_coursecompliance'));
$PAGE->set_heading(get_string('pluginname', 'tool_coursecompliance'));

$selectedcategoryid = optional_param('categoryid', 0, PARAM_INT);
$selectedprofileid = optional_param('profileid', 0, PARAM_INT);
$form = null;
if (has_capability('tool/coursecompliance:scan', $context)) {
    $form = new \tool_coursecompliance\form\scan_form(null, [
        'categoryid' => $selectedcategoryid,
        'profileid' => $selectedprofileid,
    ]);
    $PAGE->requires->js_call_amd('tool_coursecompliance/course_selector', 'init');
}
if ($form && ($data = $form->get_data())) {
    require_capability('tool/coursecompliance:scan', $context);
    $profileid = (int)$data->profileid;
    $profileexists = $profileid > 0 && $DB->record_exists(
        'tool_coursecompliance_profile',
        ['id' => $profileid, 'enabled' => 1]
    );
    if (!$profileexists) {
        throw new moodle_exception('profilemustbeselected', 'tool_coursecompliance');
    }
    $courseids = \tool_coursecompliance\form\scan_form::parse_course_ids((string)$data->courseidsjson);
    $scanid = $DB->insert_record('tool_coursecompliance_scan', (object)[
        'profileid' => $profileid,
        'categoryid' => (int)$data->categoryid,
        'courselimit' => 0,
        'scopejson' => json_encode(['courseids' => $courseids], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'userid' => $USER->id,
        'status' => 'queued',
        'timecreated' => time(),
    ]);
    \tool_coursecompliance\scan_scheduler::queue($scanid, $courseids, (int)$USER->id);
    redirect(
        new moodle_url('/admin/tool/coursecompliance/report.php', ['scanid' => $scanid]),
        get_string('scanqueued', 'tool_coursecompliance')
    );
}

$latestsql = "SELECT s.*, p.name AS profilename, cc.name AS categoryname
                FROM {tool_coursecompliance_scan} s
           LEFT JOIN {tool_coursecompliance_profile} p ON p.id = s.profileid
           LEFT JOIN {course_categories} cc ON cc.id = s.categoryid
               WHERE s.parentid = 0
            ORDER BY s.timecreated DESC";
$scans = $DB->get_records_sql($latestsql, [], 0, 20);
echo $OUTPUT->header();
echo \tool_coursecompliance\ui::primary_navigation('dashboard');
echo \tool_coursecompliance\ui::page_heading(
    get_string('dashboard', 'tool_coursecompliance'),
    get_string('dashboardintro', 'tool_coursecompliance')
);

$dashboard = new \tool_coursecompliance\output\dashboard();
echo $OUTPUT->render_from_template('tool_coursecompliance/dashboard', $dashboard->export_for_template($OUTPUT));

if ($form) {
    ob_start();
    echo html_writer::div(get_string('startnewscanhelp', 'tool_coursecompliance'), 'text-muted mb-3');
    $form->display();
    $scanformhtml = ob_get_clean();
    echo \tool_coursecompliance\ui::panel(
        get_string('startnewscan', 'tool_coursecompliance'),
        $scanformhtml
    );
}

if ($scans) {
    $table = new html_table();
    $table->attributes['class'] = 'generaltable table-sm align-middle';
    $table->head = [
        get_string('date'),
        get_string('profile', 'tool_coursecompliance'),
        get_string('category'),
        get_string('status', 'tool_coursecompliance'),
        get_string('courses', 'tool_coursecompliance'),
        get_string('critical', 'tool_coursecompliance'),
        get_string('warnings', 'tool_coursecompliance'),
        get_string('actions'),
    ];
    foreach ($scans as $scan) {
        $status = \tool_coursecompliance\ui::status_badge((string)$scan->status);
        $table->data[] = [
            userdate((int)$scan->timecreated),
            $scan->profilename ? format_string($scan->profilename) : '—',
            $scan->categoryname ? format_string($scan->categoryname) : '—',
            $status,
            (int)$scan->courses,
            (int)$scan->critical,
            (int)$scan->warnings,
            html_writer::link(
                new moodle_url('/admin/tool/coursecompliance/report.php', ['scanid' => $scan->id]),
                get_string('viewreport', 'tool_coursecompliance'),
                ['class' => 'btn btn-sm btn-outline-primary']
            ),
        ];
    }
    echo \tool_coursecompliance\ui::panel(
        get_string('recentscans', 'tool_coursecompliance'),
        html_writer::table($table)
    );
} else {
    echo \tool_coursecompliance\ui::panel(
        get_string('recentscans', 'tool_coursecompliance'),
        html_writer::div(get_string('noscansyet', 'tool_coursecompliance'), 'cc-empty-state')
    );
}
echo $OUTPUT->footer();
