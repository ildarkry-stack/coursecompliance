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
