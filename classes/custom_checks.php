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
 * Configurable read-only course content checks.
 *
 * @package    tool_coursecompliance
 * @copyright  2026 MIA Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_coursecompliance;

/**
 * Evaluates allowlisted conditions against course, section and activity metadata.
 */
final class custom_checks {
    /** @var int Maximum rules per standard. */
    public const MAX_RULES = 100;

    /**
     * Return supported checks by target.
     *
     * @return array Allowed conditions.
     */
    public static function conditions(): array {
        return [
            'course' => ['description', 'idnumber'],
            'section' => ['description', 'mincount', 'maxcount', 'nonempty', 'visible', 'hidden', 'named'],
            'activity' => ['description', 'mincount', 'maxcount', 'idnumber', 'completion', 'visible', 'hidden', 'availability'],
        ];
    }

    /**
     * List available activity types from installed Moodle plugins.
     *
     * @return array Module names.
     */
    public static function modules(): array {
        $modules = array_keys(\core_component::get_plugin_list('mod'));
        sort($modules);
        return $modules;
    }

    /**
     * Normalize and validate an individual rule, returning null for unsupported conditions.
     *
     * @param array $rule Input rule.
     * @return array|null Canonical rule.
     */
    public static function normalize(array $rule): ?array {
        $target = (string)($rule['target'] ?? '');
        $condition = (string)($rule['condition'] ?? '');
        $severity = (string)($rule['severity'] ?? '');
        $module = (string)($rule['module'] ?? '');
        $scope = (string)($rule['scope'] ?? 'all');
        $threshold = (int)($rule['threshold'] ?? 0);
        if (
            !in_array($condition, self::conditions()[$target] ?? [], true)
            || !in_array($severity, ['critical', 'warning', 'notice'], true)
            || !in_array($scope, ['all', 'visible', 'hidden'], true)
            || $threshold < 0 || $threshold > 10000
            || ($target === 'activity' && !preg_match('/^(?:[a-z][a-z0-9_]{0,40})?$/D', $module))
        ) {
            return null;
        }
        return [
            'target' => $target,
            'condition' => $condition,
            'module' => $target === 'activity' ? $module : '',
            'namefilter' => $target === 'course' ? '' : trim((string)($rule['namefilter'] ?? '')),
            'sectionfilter' => $target === 'activity' ? trim((string)($rule['sectionfilter'] ?? '')) : '',
            'scope' => $target === 'course' ? 'all' : $scope,
            'general' => $target === 'course' ? 0 : (int)!empty($rule['general']),
            'threshold' => in_array($condition, ['mincount', 'maxcount'], true) ? $threshold : 0,
            'severity' => $severity,
        ];
    }

    /**
     * Generate an identity independent of rule position and severity.
     *
     * @param array $rule Canonical rule.
     * @return string Stable identifier.
     */
    public static function key(array $rule): string {
        unset($rule['severity']);
        return substr(hash('sha256', json_encode($rule, JSON_UNESCAPED_UNICODE)), 0, 24);
    }

    /**
     * Normalize a stored list, deduplicate identical rules and enforce the per-standard limit.
     *
     * @param mixed $rules Stored rules.
     * @return array Valid rules keyed by stable identifier.
     */
    public static function rules($rules): array {
        $result = [];
        foreach (is_array($rules) ? $rules : [] as $rule) {
            if (is_array($rule) && ($normalized = self::normalize($rule))) {
                $result[self::key($normalized)] = $normalized;
            }
            if (count($result) >= self::MAX_RULES) {
                break;
            }
        }
        return $result;
    }

    /**
     * Check whether a raw HTML description has non-whitespace text or embedded media.
     *
     * @param string $html Stored description.
     * @return bool Whether content is present (not a semantic quality assessment).
     */
    public static function has_content(string $html): bool {
        $html = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $media = '/<(?:img|audio|video|iframe|object|embed|source)\b[^>]*'
            . '\b(?:src|data)\s*=\s*(?:"[^"]+"|\'[^\']+\'|[^\s>"\']+)/i';
        return preg_match('/[^\s\p{Z}\x{200B}\x{FEFF}]/u', $text) === 1
            || preg_match($media, $html) === 1;
    }

    /**
     * Evaluate configured rules for a single course.
     *
     * @param \stdClass $course Course record.
     * @param mixed $stored Stored rules.
     * @return \Generator Findings for normal scanner persistence.
     */
    public static function evaluate(\stdClass $course, $stored): \Generator {
        global $DB;

        $rules = self::rules($stored);
        if (!$rules) {
            return;
        }
        $modinfo = get_fast_modinfo($course, -1);
        $sections = $modinfo->get_section_info_all();
        $format = \core_courseformat\base::instance($course);
        $installed = self::modules();
        $intros = [];
        $cmsbysection = [];
        $activities = [];
        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->deletioninprogress) {
                continue;
            }
            $section = $sections[$cm->sectionnum] ?? null;
            if (!$section) {
                continue;
            }
            $cmsbysection[$section->id][] = $cm;
            $activities[] = $cm;
        }

        foreach ($rules as $id => $rule) {
            $target = $rule['target'];
            $condition = $rule['condition'];
            $module = $rule['module'];
            if ($module !== '' && !in_array($module, $installed, true)) {
                yield self::finding($rule, $id, 'course', (int)$course->id, $course->fullname, 'unsupported', $module, 'notice');
                continue;
            }

            $objects = [];
            if ($target === 'course') {
                $objects[] = [
                    'id' => (int)$course->id,
                    'name' => $course->fullname,
                    'description' => $course->summary ?? '',
                    'idnumber' => $course->idnumber ?? '',
                ];
            } else if ($target === 'section') {
                foreach ($sections as $section) {
                    if (!$rule['general'] && (int)$section->section === 0) {
                        continue;
                    }
                    $name = $format->get_section_name($section);
                    if (!self::matches($name, $rule['namefilter']) || !self::in_scope((bool)$section->visible, $rule['scope'])) {
                        continue;
                    }
                    $objects[] = [
                        'id' => (int)$section->id,
                        'name' => $name,
                        'description' => $section->summary,
                        'named' => trim((string)$section->name) !== '',
                        'visible' => (bool)$section->visible,
                        'nonempty' => !empty($cmsbysection[$section->id]),
                    ];
                }
            } else {
                foreach ($activities as $cm) {
                    $section = $sections[$cm->sectionnum];
                    if (
                        (!$rule['general'] && (int)$section->section === 0)
                        || ($module !== '' && $module !== $cm->modname)
                        || !self::matches($cm->name, $rule['namefilter'])
                        || !self::matches($format->get_section_name($section), $rule['sectionfilter'])
                        || !self::in_scope((bool)$section->visible && (bool)$cm->visible, $rule['scope'])
                    ) {
                        continue;
                    }
                    $description = null;
                    if ($condition === 'description') {
                        if (!array_key_exists($cm->modname, $intros)) {
                            $intros[$cm->modname] = [];
                            if (
                                plugin_supports('mod', $cm->modname, FEATURE_MOD_INTRO, false)
                                && $DB->get_manager()->table_exists(new \xmldb_table($cm->modname))
                            ) {
                                $columns = $DB->get_columns($cm->modname);
                                if (isset($columns['intro'])) {
                                    $ids = [];
                                    foreach ($activities as $activity) {
                                        if ($activity->modname === $cm->modname) {
                                            $ids[] = (int)$activity->instance;
                                        }
                                    }
                                    $intros[$cm->modname] = $DB->get_records_list($cm->modname, 'id', $ids, '', 'id,intro');
                                }
                            }
                        }
                        $description = $intros[$cm->modname][$cm->instance]->intro ?? null;
                    }
                    $objects[] = [
                        'id' => (int)$cm->id,
                        'name' => $cm->name,
                        'description' => $description,
                        'idnumber' => $cm->idnumber,
                        'completion' => !empty($course->enablecompletion) && (int)$cm->completion !== COMPLETION_TRACKING_NONE,
                        'visible' => (bool)$section->visible && (bool)$cm->visible,
                        'availability' => self::has_restrictions($cm->availability),
                    ];
                }
            }

            if (in_array($condition, ['mincount', 'maxcount'], true)) {
                $count = count($objects);
                $threshold = $rule['threshold'];
                if (($condition === 'mincount' && $count < $threshold) || ($condition === 'maxcount' && $count > $threshold)) {
                    yield self::finding(
                        $rule,
                        $id,
                        'course',
                        (int)$course->id,
                        $course->fullname,
                        (string)$threshold,
                        (string)$count
                    );
                }
                continue;
            }
            foreach ($objects as $object) {
                $value = $object[$condition] ?? null;
                if ($condition === 'hidden') {
                    $value = !$object['visible'];
                } else if ($condition === 'description' && $value !== null) {
                    $value = self::has_content((string)$value);
                } else if ($condition === 'idnumber') {
                    $value = trim((string)$value) !== '';
                }
                if ($value === null) {
                    yield self::finding($rule, $id, $target, $object['id'], $object['name'], 'unsupported', '', 'notice');
                } else if (!$value) {
                    yield self::finding($rule, $id, $target, $object['id'], $object['name'], 'yes', 'no');
                }
            }
        }
    }

    /**
     * Determine whether a stored availability tree contains at least one condition.
     *
     * @param string|null $availability Stored availability JSON.
     * @return bool|null Whether restrictions exist, or null for invalid metadata.
     */
    private static function has_restrictions(?string $availability): ?bool {
        if (empty($availability)) {
            return false;
        }
        $tree = json_decode($availability, true);
        if (!is_array($tree) || !isset($tree['c']) || !is_array($tree['c'])) {
            return null;
        }
        $pending = $tree['c'];
        while ($pending) {
            $condition = array_pop($pending);
            if (!is_array($condition)) {
                return null;
            }
            if (!empty($condition['type'])) {
                return true;
            }
            if (!isset($condition['c']) || !is_array($condition['c'])) {
                return null;
            }
            foreach ($condition['c'] as $child) {
                $pending[] = $child;
            }
        }
        return false;
    }

    /**
     * Case-insensitive literal matching, never regex.
     *
     * @param string $name Object name.
     * @param string $filter Name fragment.
     * @return bool Match.
     */
    private static function matches(string $name, string $filter): bool {
        return $filter === '' || \core_text::strpos(\core_text::strtolower($name), \core_text::strtolower($filter)) !== false;
    }

    /**
     * Match configured visibility scope.
     *
     * @param bool $visible Visibility.
     * @param string $scope Scope.
     * @return bool Match.
     */
    private static function in_scope(bool $visible, string $scope): bool {
        return $scope === 'all' || ($scope === 'visible' && $visible) || ($scope === 'hidden' && !$visible);
    }

    /**
     * Build a read-only finding with a stable exception identity.
     *
     * @param array $rule Rule.
     * @param string $id Rule key.
     * @param string $component Target component.
     * @param int $objectid Object id.
     * @param string $name Object name.
     * @param string $expected Expected value.
     * @param string $actual Actual value.
     * @param string $severity Optional override for unsupported checks.
     * @return array Finding.
     */
    private static function finding(
        array $rule,
        string $id,
        string $component,
        int $objectid,
        string $name,
        string $expected,
        string $actual,
        string $severity = ''
    ): array {
        $condition = get_string('customcheck_' . $rule['condition'], 'tool_coursecompliance');
        $target = get_string('customcheck_target_' . $rule['target'], 'tool_coursecompliance');
        $message = $expected === 'unsupported'
            ? get_string('customcheck_unsupported', 'tool_coursecompliance', $condition)
            : get_string('customcheck_violation', 'tool_coursecompliance', (object)[
                'target' => $target,
                'condition' => $condition,
            ]);
        return [
            'component' => $component,
            'rulecode' => 'CUSTOM_' . strtoupper($rule['condition']) . '_' . strtoupper($id),
            'severity' => $severity ?: $rule['severity'],
            'objectid' => $objectid,
            'objectname' => \core_text::substr($name, 0, 255),
            'message' => $message,
            'expected' => $expected === 'yes' ? get_string('yes') : $expected,
            'actual' => $actual === 'no' ? get_string('no') : $actual,
        ];
    }
}
