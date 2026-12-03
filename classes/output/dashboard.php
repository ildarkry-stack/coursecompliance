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
 * Dashboard presentation data.
 *
 * @package    tool_coursecompliance
 * @copyright  2026 MIA Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_coursecompliance\output;

use tool_coursecompliance\action_center_repository;
use tool_coursecompliance\dashboard_repository;

/**
 * Read-only dashboard view model for the Moodle Mustache template.
 */
final class dashboard implements \renderable, \templatable {
    /**
     * Export real current and historical audit data for the overview template.
     *
     * @param \renderer_base $output Moodle renderer.
     * @return array Template context.
     */
    public function export_for_template(\renderer_base $output): array {
        global $DB;

        $counts = dashboard_repository::readiness();
        $total = array_sum($counts);
        $percent = $total ? (int)round(100 * $counts['ready'] / $total) : 0;
        $severity = action_center_repository::severity_counts();
        $actionurl = new \moodle_url('/admin/tool/coursecompliance/action_center.php');
        $readinessurl = new \moodle_url('/admin/tool/coursecompliance/readiness.php');
        $metrics = [
            [
                'label' => get_string('dashboard_audited', 'tool_coursecompliance'),
                'value' => $total,
                'tone' => 'info',
            ],
            [
                'label' => get_string('dashboard_ready', 'tool_coursecompliance'),
                'value' => $counts['ready'],
                'tone' => 'success',
            ],
            [
                'label' => get_string('dashboard_attention', 'tool_coursecompliance'),
                'value' => $total - $counts['ready'],
                'tone' => 'warning',
            ],
            [
                'label' => get_string('dashboard_criticalissues', 'tool_coursecompliance'),
                'value' => $severity['critical'],
                'tone' => 'danger',
                'url' => (new \moodle_url($actionurl, ['severity' => 'critical']))->out(false),
            ],
        ];

        $states = [];
        $segments = [];
        $offset = 0.0;
        foreach ($counts as $state => $count) {
            $label = get_string('dashboard_state_' . $state, 'tool_coursecompliance');
            $states[] = [
                'label' => $label,
                'count' => $count,
                'percent' => $total ? format_float(100 * $count / $total, 1) : '0',
                'tone' => $state,
            ];
            if ($total && $count) {
                $length = 100 * $count / $total;
                $segments[] = [
                    'tone' => $state,
                    'length' => number_format($length, 8, '.', ''),
                    'offset' => number_format(-$offset, 8, '.', ''),
                ];
                $offset += $length;
            }
        }

        $anchor = dashboard_repository::latest_audit();
        $trend = $anchor ? dashboard_repository::trend($anchor) : [];
        $trendrows = [];
        $trendpoints = [];
        $coordinates = [];
        if (count($trend) >= 2) {
            foreach ($trend as $index => $point) {
                $date = userdate((int)$point->timecreated, get_string('strftimedateshort')) . ' #' . $point->id;
                $value = round(100 * (int)$point->readycount / (int)$point->total, 1);
                $x = number_format(42 + 308 * $index / (count($trend) - 1), 2, '.', '');
                $y = number_format(112 - $value, 2, '.', '');
                $trendrows[] = ['date' => $date, 'percent' => format_float($value, 1)];
                $trendpoints[] = ['x' => $x, 'y' => $y];
                $coordinates[] = $x . ',' . $y;
            }
        }

        $issues = [];
        foreach (dashboard_repository::issues() as $issue) {
            $issues[] = [
                'course' => format_string($issue->fullname),
                'message' => $issue->message,
                'severity' => $issue->severity,
                'severitylabel' => get_string('severity_' . $issue->severity, 'tool_coursecompliance'),
                'url' => (new \moodle_url('/admin/tool/coursecompliance/course_issues.php', [
                    'courseid' => $issue->courseid,
                ]))->out(false),
            ];
        }
        return [
            'metrics' => $metrics,
            'hasdata' => $total > 0,
            'percent' => $percent,
            'states' => $states,
            'segments' => $segments,
            'trendchart' => count($trendpoints) >= 2,
            'trendpoints' => $trendpoints,
            'trendline' => implode(' ', $coordinates),
            'trendrows' => $trendrows,
            'trendscope' => $anchor ? format_string($anchor->profilename) . ' / ' . format_string(
                $anchor->categoryname ?? ('#' . $anchor->categoryid)
            ) : '',
            'issues' => $issues,
            'hasissues' => !empty($issues),
            'actionurl' => $actionurl->out(false),
            'newissuesurl' => (new \moodle_url($actionurl, ['kind' => 'new']))->out(false),
            'readinessurl' => $readinessurl->out(false),
            'enabledprofiles' => $DB->count_records('tool_coursecompliance_profile', ['enabled' => 1]),
            'queue' => $DB->count_records_select(
                'tool_coursecompliance_scan',
                "parentid = 0 AND status IN ('queued', 'running')"
            ),
        ];
    }
}
