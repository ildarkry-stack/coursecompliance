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
 * Tests for current dashboard data and historical comparison.
 *
 * @package    tool_coursecompliance
 * @copyright  2026 MIA Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_coursecompliance;

/**
 * Dashboard repository tests.
 *
 * @covers \tool_coursecompliance\dashboard_repository
 */
final class dashboard_repository_test extends \advanced_testcase {
    /**
     * Current state excludes workers, disabled standards and deleted courses.
     */
    public function test_current_readiness_counts_unique_courses_and_latest_states(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category();
        $first = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $second = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $third = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $disabled = $this->profile(false);
        $profile = $this->profile(true);
        $other = $this->profile(true);
        $old = $this->scan($profile, $category->id);
        $this->snapshot($old, $first->id, 'critical');
        $this->snapshot($old, $second->id, 'warning');
        $latest = $this->scan($profile, $category->id, 'recheck');
        $this->snapshot($latest, $first->id, 'ready');
        $additional = $this->scan($other, $category->id);
        $this->snapshot($additional, $first->id, 'notice');
        $this->snapshot($additional, $third->id, 'ready');
        $inactive = $this->scan($disabled, $category->id);
        $this->snapshot($inactive, $third->id, 'critical');
        $worker = $this->scan($profile, $category->id, 'batch', $old);
        $this->snapshot($worker, $second->id, 'critical');
        $queued = $this->scan($profile, $category->id, 'audit', 0, 'queued');
        $this->snapshot($queued, $third->id, 'critical');
        $this->snapshot($additional, 999999, 'critical');

        $this->assertSame(
            ['ready' => 1, 'notice' => 1, 'warning' => 1, 'critical' => 0, 'unknown' => 0],
            dashboard_repository::readiness()
        );

        $DB->set_field('tool_coursecompliance_profile', 'enabled', 0, ['id' => $other]);
        $this->assertSame(
            ['ready' => 1, 'notice' => 0, 'warning' => 1, 'critical' => 0, 'unknown' => 0],
            dashboard_repository::readiness()
        );
    }

    /**
     * Historical comparison requires the exact same course set and configuration.
     */
    public function test_trend_excludes_incomparable_audits(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category();
        $first = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $second = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $third = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $profile = $this->profile(true);
        $old = $this->scan($profile, $category->id);
        $this->snapshot($old, $first->id, 'ready');
        $this->snapshot($old, $second->id, 'critical');
        $different = $this->scan($profile, $category->id);
        $this->snapshot($different, $first->id, 'ready');
        $this->snapshot($different, $third->id, 'ready');
        $changed = $this->scan($profile, $category->id);
        $DB->set_field('tool_coursecompliance_scan', 'confighash', str_repeat('b', 64), ['id' => $changed]);
        $this->snapshot($changed, $first->id, 'ready');
        $this->snapshot($changed, $second->id, 'ready');
        $anchor = $this->scan($profile, $category->id);
        $this->snapshot($anchor, $first->id, 'ready');
        $this->snapshot($anchor, $second->id, 'ready');
        $recheck = $this->scan($profile, $category->id, 'recheck');
        $this->snapshot($recheck, $first->id, 'critical');

        $latest = dashboard_repository::latest_audit();
        $this->assertSame($anchor, (int)$latest->id);
        $trend = dashboard_repository::trend($latest);
        $this->assertSame([$old, $anchor], array_map(static fn ($row): int => (int)$row->id, $trend));
        $this->assertSame([1, 2], array_map(static fn ($row): int => (int)$row->readycount, $trend));
        $this->assertSame([2, 2], array_map(static fn ($row): int => (int)$row->total, $trend));
        $latest->confighash = null;
        $this->assertSame([], dashboard_repository::trend($latest));
    }

    /**
     * Empty installations have no audit history and zero readiness counts.
     */
    public function test_empty_dashboard(): void {
        $this->resetAfterTest();
        $this->assertSame(0, array_sum(dashboard_repository::readiness()));
        $this->assertNull(dashboard_repository::latest_audit());
        $this->assertSame([], dashboard_repository::issues());
    }

    /**
     * Create a test profile.
     *
     * @param bool $enabled Whether the standard is active.
     * @return int Profile id.
     */
    private function profile(bool $enabled): int {
        global $DB;

        return (int)$DB->insert_record('tool_coursecompliance_profile', (object)[
            'name' => 'Dashboard standard',
            'description' => '',
            'enabled' => (int)$enabled,
            'configjson' => '{}',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Create an audit fixture.
     *
     * @param int $profileid Profile id.
     * @param int $categoryid Category id.
     * @param string $type Audit type.
     * @param int $parentid Parent id.
     * @param string $status Publication status.
     * @return int Scan id.
     */
    private function scan(
        int $profileid,
        int $categoryid,
        string $type = 'audit',
        int $parentid = 0,
        string $status = 'complete'
    ): int {
        global $DB, $USER;

        return (int)$DB->insert_record('tool_coursecompliance_scan', (object)[
            'profileid' => $profileid,
            'categoryid' => $categoryid,
            'scantype' => $type,
            'parentid' => $parentid,
            'userid' => $USER->id,
            'status' => $status,
            'timecreated' => time(),
            'finishedat' => time(),
            'confighash' => str_repeat('a', 64),
        ]);
    }

    /**
     * Create a course snapshot fixture.
     *
     * @param int $scanid Scan id.
     * @param int $courseid Course id.
     * @param string $status Course status.
     */
    private function snapshot(int $scanid, int $courseid, string $status): void {
        global $DB;

        $DB->insert_record('tool_coursecompliance_course', (object)[
            'scanid' => $scanid,
            'courseid' => $courseid,
            'status' => $status,
            'timecreated' => time(),
        ]);
    }
}
