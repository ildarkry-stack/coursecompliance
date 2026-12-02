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
 * Read-only dashboard data queries.
 *
 * @package    tool_coursecompliance
 * @copyright  2026 MIA Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_coursecompliance;

/**
 * Aggregates published readiness and comparable historical audits.
 */
final class dashboard_repository {
    /**
     * Count each existing course once, using its worst current enabled-standard result.
     *
     * @return array Readiness counts by state.
     */
    public static function readiness(): array {
        global $DB;

        $current = current_scan::predicate('s', 'cs.courseid');
        $sql = "SELECT states.weight, COUNT(1) AS coursecount
                  FROM (
                        SELECT cs.courseid,
                               MAX(CASE cs.status
                                   WHEN 'ready' THEN 0
                                   WHEN 'notice' THEN 1
                                   WHEN 'warning' THEN 2
                                   WHEN 'critical' THEN 3
                                   ELSE 4 END) AS weight
                          FROM {tool_coursecompliance_course} cs
                          JOIN {tool_coursecompliance_scan} s ON s.id = cs.scanid
                          JOIN {course} c ON c.id = cs.courseid
                         WHERE $current
                           AND c.id <> :siteid
                      GROUP BY cs.courseid
                       ) states
              GROUP BY states.weight";
        $counts = ['ready' => 0, 'notice' => 0, 'warning' => 0, 'critical' => 0, 'unknown' => 0];
        $states = array_keys($counts);
        foreach ($DB->get_records_sql($sql, ['siteid' => SITEID]) as $record) {
            $counts[$states[(int)$record->weight]] = (int)$record->coursecount;
        }
        return $counts;
    }

    /**
     * Return the most urgent current issue rows, bounded by the requested limit.
     *
     * @return array Current issue records.
     */
    public static function issues(): array {
        return action_center_repository::page('', '', 0, 5);
    }

    /**
     * Find the latest completed parent audit with course snapshots and an enabled standard.
     *
     * @return \stdClass|null Latest audit, if present.
     */
    public static function latest_audit(): ?\stdClass {
        global $DB;

        $sql = "SELECT s.id, s.profileid, s.categoryid, s.confighash, s.timecreated,
                       p.name AS profilename, cc.name AS categoryname
                  FROM {tool_coursecompliance_scan} s
                  JOIN {tool_coursecompliance_profile} p ON p.id = s.profileid
             LEFT JOIN {course_categories} cc ON cc.id = s.categoryid
                 WHERE s.status = :status
                   AND s.scantype = :scantype
                   AND s.parentid = 0
                   AND p.enabled = 1
                   AND EXISTS (SELECT 1 FROM {tool_coursecompliance_course} cs WHERE cs.scanid = s.id)
              ORDER BY s.id DESC";
        $records = $DB->get_records_sql($sql, ['status' => 'complete', 'scantype' => 'audit'], 0, 1);
        return $records ? reset($records) : null;
    }

    /**
     * Return up to ten comparable audits, oldest first.
     *
     * Compare only audits with an identical stored configuration hash and identical
     * sets of audited course IDs. Legacy audits without a hash cannot be compared safely.
     *
     * @param \stdClass $anchor Latest published audit.
     * @return array Historical readiness points.
     */
    public static function trend(\stdClass $anchor): array {
        global $DB;

        if (empty($anchor->confighash)) {
            return [];
        }
        // Bound historical candidates before the more expensive cohort comparison.
        $candidates = $DB->get_records_select(
            'tool_coursecompliance_scan',
            'profileid = :profileid AND categoryid = :categoryid AND confighash = :confighash
             AND status = :status AND scantype = :scantype AND parentid = 0 AND id <= :anchorid',
            [
                'profileid' => $anchor->profileid,
                'categoryid' => $anchor->categoryid,
                'confighash' => $anchor->confighash,
                'status' => 'complete',
                'scantype' => 'audit',
                'anchorid' => $anchor->id,
            ],
            'id DESC',
            'id',
            0,
            30
        );
        if (!$candidates) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($candidates), SQL_PARAMS_NAMED, 'trend');
        $params += ['baseline1' => $anchor->id, 'baseline2' => $anchor->id];
        $sql = "SELECT s.id, s.timecreated, COUNT(1) AS total,
                       SUM(CASE WHEN cs.status = 'ready' THEN 1 ELSE 0 END) AS readycount
                  FROM {tool_coursecompliance_scan} s
                  JOIN {tool_coursecompliance_course} cs ON cs.scanid = s.id
                 WHERE s.id $insql
                   AND NOT EXISTS (
                       SELECT 1 FROM {tool_coursecompliance_course} a
                        WHERE a.scanid = :baseline1
                          AND NOT EXISTS (
                              SELECT 1 FROM {tool_coursecompliance_course} b
                               WHERE b.scanid = s.id AND b.courseid = a.courseid
                          )
                   )
                   AND NOT EXISTS (
                       SELECT 1 FROM {tool_coursecompliance_course} b
                        WHERE b.scanid = s.id
                          AND NOT EXISTS (
                              SELECT 1 FROM {tool_coursecompliance_course} a
                               WHERE a.scanid = :baseline2 AND a.courseid = b.courseid
                          )
                   )
              GROUP BY s.id, s.timecreated
              ORDER BY s.id DESC";
        return array_reverse(array_values($DB->get_records_sql($sql, $params, 0, 10)));
    }
}
