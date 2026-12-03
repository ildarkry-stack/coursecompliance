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
 * Tests for configurable course content checks.
 *
 * @package    tool_coursecompliance
 * @copyright  2026 MIA Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_coursecompliance;

/**
 * Custom check regression tests.
 *
 * @covers \tool_coursecompliance\custom_checks
 * @covers \tool_coursecompliance\custom_activity_data
 * @covers \tool_coursecompliance\scanner
 */
final class custom_checks_test extends \advanced_testcase {
    /**
     * Empty markup does not count as a description.
     */
    public function test_content_presence(): void {
        $this->assertFalse(custom_checks::has_content('<p>&nbsp;<br></p>'));
        $this->assertFalse(custom_checks::has_content(''));
        $this->assertTrue(custom_checks::has_content('<p>Описание</p>'));
        $this->assertTrue(custom_checks::has_content('<img src="@@PLUGINFILE@@/diagram.png">'));
    }

    /**
     * Invalid target-condition combinations are rejected and duplicates have stable identity.
     */
    public function test_normalization_and_identity(): void {
        $rule = $this->rule('section', 'description');
        $this->assertNull(custom_checks::normalize($this->rule('section', 'completion')));
        $first = custom_checks::normalize($rule);
        $rule['severity'] = 'critical';
        $second = custom_checks::normalize($rule);
        $this->assertSame(custom_checks::key($first), custom_checks::key($second));
        $this->assertCount(1, custom_checks::rules([$first, $second]));
        $this->assertSame([], profile_config::decode('{}')['customchecks']);
        $config = profile_config::defaults();
        $config['customchecks'] = [$first];
        $this->assertSame([$first], profile_config::decode(profile_config::encode($config))['customchecks']);
    }

    /**
     * Check section descriptions, activity descriptions, scope and counts against generated Moodle data.
     */
    public function test_course_content_rules(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'section' => 1,
            'name' => 'Lecture',
            'intro' => '<p>&nbsp;</p>',
        ]);
        $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'section' => 2,
            'name' => 'Reading',
            'intro' => '<p>Read this.</p>',
        ]);
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
        $DB->set_field('course_sections', 'name', 'Theory', ['id' => $section->id]);
        $DB->set_field('course_sections', 'summary', '<p>&nbsp;</p>', ['id' => $section->id]);
        rebuild_course_cache($course->id, true);
        $sectionrule = $this->rule('section', 'description', ['namefilter' => 'theory']);
        $activityrule = $this->rule('activity', 'description', ['module' => 'page']);
        $count = $this->rule('activity', 'mincount', ['module' => 'page', 'threshold' => 2, 'sectionfilter' => 'theory']);
        $findings = iterator_to_array(custom_checks::evaluate($course, [$sectionrule, $activityrule, $count]), false);
        $this->assertCount(3, $findings);
        $this->assertSame('section', $findings[0]['component']);
        $this->assertSame((int)$section->id, $findings[0]['objectid']);
        $this->assertSame('activity', $findings[1]['component']);
        $this->assertSame('Lecture', $findings[1]['objectname']);
        $this->assertSame('2', $findings[2]['expected']);
        $this->assertSame('1', $findings[2]['actual']);
        $this->assertSame('warning', $findings[2]['severity']);

        $DB->set_field('course_sections', 'summary', '<p>Study the theory.</p>', ['id' => $section->id]);
        rebuild_course_cache($course->id, true);
        $this->assertSame([], iterator_to_array(custom_checks::evaluate($course, [$sectionrule]), false));
    }

    /**
     * Missing or unavailable module types are notices rather than fabricated missing activities.
     */
    public function test_unknown_module_is_not_critical(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $rule = $this->rule('activity', 'mincount', [
            'module' => 'notinstalledxyz',
            'severity' => 'critical',
            'threshold' => 1,
        ]);
        $findings = iterator_to_array(custom_checks::evaluate($course, [$rule]), false);
        $this->assertCount(1, $findings);
        $this->assertSame('notice', $findings[0]['severity']);
    }

    /**
     * The header rule checks section zero, not the course summary or other sections.
     */
    public function test_header_description(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['summary' => 'Course summary']);
        $rule = $this->rule('course', 'headerdescription');
        $this->assertCount(1, iterator_to_array(custom_checks::evaluate($course, [$rule]), false));
        $DB->set_field('course_sections', 'summary', '<p>Welcome</p>', [
            'course' => $course->id,
            'section' => 0,
        ]);
        rebuild_course_cache($course->id, true);
        $this->assertSame([], iterator_to_array(custom_checks::evaluate($course, [$rule]), false));
    }

    /**
     * Exact counts use each selected section, including sections without matching activities.
     */
    public function test_exact_and_per_section_counts(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('page', [
            'course' => $course->id, 'section' => 1,
        ]);
        $this->getDataGenerator()->create_module('page', [
            'course' => $course->id, 'section' => 1,
        ]);
        $this->getDataGenerator()->create_module('forum', [
            'course' => $course->id, 'section' => 2,
        ]);
        $DB->set_field('course_sections', 'name', 'Theory A', ['course' => $course->id, 'section' => 1]);
        $DB->set_field('course_sections', 'name', 'Theory B', ['course' => $course->id, 'section' => 2]);
        rebuild_course_cache($course->id, true);
        $total = $this->rule('activity', 'exactcount', ['module' => 'page', 'threshold' => 2]);
        $this->assertSame([], iterator_to_array(custom_checks::evaluate($course, [$total]), false));
        $each = $this->rule('activity', 'mincount', [
            'module' => 'page', 'sectionfilter' => 'theory', 'threshold' => 1, 'persection' => 1,
        ]);
        $findings = iterator_to_array(custom_checks::evaluate($course, [$each]), false);
        $this->assertCount(1, $findings);
        $this->assertSame('Theory B', $findings[0]['objectname']);
        $this->assertSame('0', $findings[0]['actual']);
        $literature = $this->rule('section', 'mincount', ['namefilter' => 'Literature', 'threshold' => 1]);
        $this->assertCount(1, iterator_to_array(custom_checks::evaluate($course, [$literature]), false));
        $DB->set_field('course_sections', 'name', 'Literature', ['course' => $course->id, 'section' => 2]);
        rebuild_course_cache($course->id, true);
        $this->assertSame([], iterator_to_array(custom_checks::evaluate($course, [$literature]), false));
    }

    /**
     * Books are checked for missing or empty chapters, not for chapter names or counts.
     */
    public function test_book_chapters(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $book = $this->getDataGenerator()->create_module('book', ['course' => $course->id, 'section' => 1]);
        $rule = $this->rule('activity', 'bookcontent', ['module' => 'book']);
        $DB->delete_records('book_chapters', ['bookid' => $book->id]);
        $this->assertCount(1, iterator_to_array(custom_checks::evaluate($course, [$rule]), false));
        $chapter = $DB->insert_record('book_chapters', (object)[
            'bookid' => $book->id,
            'pagenum' => 1,
            'title' => 'Chapter',
            'content' => '<p>&nbsp;</p>',
            'importsrc' => '',
        ]);
        $this->assertCount(1, iterator_to_array(custom_checks::evaluate($course, [$rule]), false));
        $DB->set_field('book_chapters', 'content', '<p>Content</p>', ['id' => $chapter]);
        $this->assertSame([], iterator_to_array(custom_checks::evaluate($course, [$rule]), false));
    }

    /**
     * Arbitrary assessments can have independent numeric settings and exact ID filters.
     */
    public function test_independent_quiz_settings(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $practice = $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id, 'section' => 1, 'name' => 'Practice',
            'attempts' => 3, 'timelimit' => 1800,
        ]);
        $exam = $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id, 'section' => 1, 'name' => 'Final',
            'attempts' => 1, 'timelimit' => 1800,
        ]);
        $DB->set_field('course_modules', 'idnumber', 'practice', ['id' => $practice->cmid]);
        $DB->set_field('course_modules', 'idnumber', 'final', ['id' => $exam->cmid]);
        rebuild_course_cache($course->id, true);
        $rules = [
            $this->rule('quiz', 'quizattempts', ['idfilter' => 'practice', 'expectedvalue' => 3]),
            $this->rule('quiz', 'quizattempts', ['idfilter' => 'final', 'expectedvalue' => 1]),
            $this->rule('quiz', 'quizminutes', ['expectedvalue' => 30]),
            $this->rule('quiz', 'exactcount', ['idfilter' => 'practice', 'threshold' => 1]),
        ];
        $this->assertSame([], iterator_to_array(custom_checks::evaluate($course, $rules), false));
        $DB->set_field('quiz', 'attempts', 2, ['id' => $practice->id]);
        $findings = iterator_to_array(custom_checks::evaluate($course, $rules), false);
        $this->assertCount(1, $findings);
        $this->assertSame('Practice', $findings[0]['objectname']);
        $this->assertSame('2', $findings[0]['actual']);
    }

    /**
     * A custom-only standard produces ordinary findings and course snapshots without fixed exam checks.
     */
    public function test_custom_only_scanner(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category();
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $config = profile_config::defaults();
        $config['customonly'] = true;
        $config['customchecks'] = [$this->rule('course', 'headerdescription')];
        $profileid = $DB->insert_record('tool_coursecompliance_profile', (object)[
            'name' => 'Custom standard',
            'description' => '',
            'enabled' => 1,
            'configjson' => profile_config::encode($config),
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $scanid = $DB->insert_record('tool_coursecompliance_scan', (object)[
            'profileid' => $profileid,
            'categoryid' => $category->id,
            'userid' => $USER->id,
            'status' => 'queued',
            'timecreated' => time(),
            'scopejson' => json_encode(['courseids' => [(int)$course->id]]),
        ]);
        (new scanner())->run($scanid);
        $findings = array_values($DB->get_records('tool_coursecompliance_result', ['scanid' => $scanid]));
        $this->assertCount(1, $findings);
        $this->assertStringStartsWith('CUSTOM_HEADERDESCRIPTION_', $findings[0]->rulecode);
        $state = $DB->get_record('tool_coursecompliance_course', ['scanid' => $scanid, 'courseid' => $course->id]);
        $this->assertSame('warning', $state->status);
        $this->assertSame('complete', $DB->get_field('tool_coursecompliance_scan', 'status', ['id' => $scanid]));
        $this->assertSame(1, action_center_repository::count());
        $DB->set_field('course_sections', 'summary', '<p>Welcome</p>', ['course' => $course->id, 'section' => 0]);
        rebuild_course_cache($course->id, true);
        $recheck = clone $DB->get_record('tool_coursecompliance_scan', ['id' => $scanid], '*', MUST_EXIST);
        unset($recheck->id);
        $recheck->status = 'queued';
        $recheck->scantype = 'recheck';
        $recheckid = $DB->insert_record('tool_coursecompliance_scan', $recheck);
        (new scanner())->run($recheckid);
        $this->assertSame(0, action_center_repository::count());
        $this->assertSame('ready', $DB->get_field('tool_coursecompliance_course', 'status', ['scanid' => $recheckid]));
        $this->assertSame(1, $DB->count_records('tool_coursecompliance_result', ['scanid' => $scanid]));
    }

    /**
     * Boolean quiz failures retain course-module identities, just like numeric quiz failures.
     */
    public function test_quiz_boolean_findings_use_activity_identity(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id,
            'section' => 1,
            'shuffleanswers' => 0,
            'timeopen' => 0,
            'timeclose' => 0,
            'completion' => COMPLETION_TRACKING_NONE,
        ]);
        $rules = [];
        foreach (['quizshuffle', 'quizdatesrequired', 'completion', 'availability'] as $condition) {
            $rules[] = $this->rule('quiz', $condition);
        }
        $findings = iterator_to_array(custom_checks::evaluate($course, $rules), false);
        $this->assertCount(4, $findings);
        foreach ($findings as $finding) {
            $this->assertSame('activity', $finding['component']);
            $this->assertSame((int)$quiz->cmid, $finding['objectid']);
            $this->assertSame('warning', $finding['severity']);
        }
    }

    /**
     * A literal zero ID number is an exact filter, not an empty filter.
     */
    public function test_zero_idnumber_filter(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $selected = $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id, 'section' => 1, 'attempts' => 1,
        ]);
        $other = $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id, 'section' => 1, 'attempts' => 3,
        ]);
        $DB->set_field('course_modules', 'idnumber', '0', ['id' => $selected->cmid]);
        rebuild_course_cache($course->id, true);
        $rules = [
            $this->rule('quiz', 'exactcount', ['idfilter' => '0', 'threshold' => 1]),
            $this->rule('quiz', 'quizattempts', ['idfilter' => '0', 'expectedvalue' => 1]),
        ];
        $this->assertSame([], iterator_to_array(custom_checks::evaluate($course, $rules), false));
        $presence = [$this->rule('activity', 'idnumber', ['module' => 'quiz'])];
        $findings = iterator_to_array(custom_checks::evaluate($course, $presence), false);
        $this->assertCount(1, $findings);
        $this->assertSame((int)$other->cmid, $findings[0]['objectid']);
        $DB->set_field('quiz', 'attempts', 2, ['id' => $selected->id]);
        $findings = iterator_to_array(custom_checks::evaluate($course, $rules), false);
        $this->assertCount(1, $findings);
        $this->assertSame((int)$selected->cmid, $findings[0]['objectid']);
    }

    /**
     * Zero attempts and time limits mean unlimited when comparing bounds.
     */
    public function test_unlimited_quiz_limits(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id, 'section' => 1, 'attempts' => 0, 'timelimit' => 0,
        ]);
        foreach (['quizattempts', 'quizminutes'] as $condition) {
            $minimum = $this->rule('quiz', $condition, ['operator' => 'min', 'expectedvalue' => 2]);
            $maximum = $this->rule('quiz', $condition, ['operator' => 'max', 'expectedvalue' => 2]);
            $unlimited = $this->rule('quiz', $condition, ['operator' => 'eq', 'expectedvalue' => 0]);
            $this->assertSame([], iterator_to_array(custom_checks::evaluate($course, [$minimum, $unlimited]), false));
            $this->assertCount(1, iterator_to_array(custom_checks::evaluate($course, [$maximum]), false));
        }
    }

    /**
     * A missing grade item cannot prove an invalid grade-to-pass value.
     */
    public function test_missing_grade_item_is_notice(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'section' => 1]);
        $DB->delete_records('grade_items', ['itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $quiz->id]);
        $rule = $this->rule('quiz', 'quizpass', ['severity' => 'critical', 'expectedvalue' => 50]);
        $findings = iterator_to_array(custom_checks::evaluate($course, [$rule]), false);
        $this->assertCount(1, $findings);
        $this->assertSame('notice', $findings[0]['severity']);
        $this->assertSame('unsupported', $findings[0]['expected']);
        $this->assertSame('activity', $findings[0]['component']);
        $this->assertSame((int)$quiz->cmid, $findings[0]['objectid']);
    }

    /**
     * Optional quiz dates and required date windows have different semantics.
     */
    public function test_quiz_date_windows(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id, 'section' => 1, 'timeopen' => 0, 'timeclose' => 0,
        ]);
        $optional = $this->rule('quiz', 'quizdates');
        $required = $this->rule('quiz', 'quizdatesrequired');
        $this->assertSame([], iterator_to_array(custom_checks::evaluate($course, [$optional]), false));
        $this->assertCount(1, iterator_to_array(custom_checks::evaluate($course, [$required]), false));
        $now = time();
        $DB->update_record('quiz', (object)['id' => $quiz->id, 'timeopen' => $now, 'timeclose' => $now + HOURSECS]);
        $this->assertSame([], iterator_to_array(custom_checks::evaluate($course, [$optional, $required]), false));
        $DB->set_field('quiz', 'timeclose', $now, ['id' => $quiz->id]);
        $this->assertCount(2, iterator_to_array(custom_checks::evaluate($course, [$optional, $required]), false));
    }

    /**
     * Build a rule fixture.
     *
     * @param string $target Rule target.
     * @param string $condition Rule condition.
     * @param array $overrides Additional fields.
     * @return array Rule.
     */
    private function rule(string $target, string $condition, array $overrides = []): array {
        return array_replace([
            'target' => $target,
            'condition' => $condition,
            'severity' => 'warning',
            'scope' => 'all',
            'general' => 0,
        ], $overrides);
    }
}
