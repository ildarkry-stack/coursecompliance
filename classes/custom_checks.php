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
            'course' => ['description', 'idnumber', 'headerdescription'],
            'section' => ['description', 'mincount', 'maxcount', 'exactcount', 'nonempty', 'visible', 'hidden', 'named'],
            'activity' => [
                'description', 'mincount', 'maxcount', 'exactcount', 'idnumber', 'completion',
                'visible', 'hidden', 'availability', 'bookcontent',
            ],
            'quiz' => [
                'mincount', 'maxcount', 'exactcount', 'quizattempts', 'quizminutes', 'quizgrade', 'quizpass',
                'quizquestions', 'quizrandom', 'quizshuffle', 'quizdates', 'quizdatesrequired', 'completion', 'availability',
            ],
        ];
    }

    /**
     * Return numeric quiz properties.
     *
     * @return array Numeric condition names.
     */
    public static function numeric_conditions(): array {
        return ['quizattempts', 'quizminutes', 'quizgrade', 'quizpass', 'quizquestions', 'quizrandom'];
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
        $sectionnumber = (int)($rule['sectionnumber'] ?? -1);
        $idfilter = trim((string)($rule['idfilter'] ?? ''));
        $operator = (string)($rule['operator'] ?? 'eq');
        $expected = $rule['expectedvalue'] ?? 0;
        $persection = !empty($rule['persection']);
        $countcheck = in_array($condition, ['mincount', 'maxcount', 'exactcount'], true);
        $numeric = in_array($condition, self::numeric_conditions(), true);
        if (
            !in_array($condition, self::conditions()[$target] ?? [], true)
            || !in_array($severity, ['critical', 'warning', 'notice'], true)
            || !in_array($scope, ['all', 'visible', 'hidden'], true)
            || ($countcheck && ($threshold < 0 || $threshold > 10000))
            || $sectionnumber < -1 || $sectionnumber > 10000
            || ($condition === 'bookcontent' && $module !== 'book')
            || ($numeric && (!is_numeric($expected) || !is_finite((float)$expected) || $expected < 0 || $expected > 1000000))
            || ($numeric && !in_array($operator, ['eq', 'min', 'max'], true))
            || ($target === 'activity' && !preg_match('/^(?:[a-z][a-z0-9_]{0,40})?$/D', $module))
        ) {
            return null;
        }
        $normalized = [
            'target' => $target,
            'condition' => $condition,
            'module' => $target === 'quiz' ? 'quiz' : ($target === 'activity' ? $module : ''),
            'namefilter' => $target === 'course' ? '' : trim((string)($rule['namefilter'] ?? '')),
            'sectionfilter' => in_array($target, ['activity', 'quiz'], true) ? trim((string)($rule['sectionfilter'] ?? '')) : '',
            'scope' => $target === 'course' ? 'all' : $scope,
            'general' => $target === 'course' ? 0 : (int)!empty($rule['general']),
            'threshold' => $countcheck ? $threshold : 0,
            'severity' => $severity,
        ];
        // Only persist non-default extensions so existing rule identities remain stable.
        if ($target !== 'course' && $sectionnumber >= 0) {
            $normalized['sectionnumber'] = $sectionnumber;
            if ($sectionnumber === 0) {
                $normalized['general'] = 1;
            }
        }
        if (in_array($target, ['activity', 'quiz'], true) && $idfilter !== '') {
            $normalized['idfilter'] = $idfilter;
        }
        if (in_array($target, ['activity', 'quiz'], true) && $countcheck && $persection) {
            $normalized['persection'] = 1;
        }
        if ($numeric) {
            $normalized['operator'] = $operator;
            $normalized['expectedvalue'] = (float)$expected;
        }
        return $normalized;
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
        $quizdata = null;
        $bookdata = null;
        $idnumbers = null;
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
            $matchingsections = [];
            if ($target === 'course') {
                $objects[] = [
                    'id' => (int)$course->id,
                    'name' => $course->fullname,
                    'description' => $course->summary ?? '',
                    'idnumber' => $course->idnumber ?? '',
                    'headerdescription' => self::has_content((string)($sections[0]->summary ?? '')),
                ];
            } else if ($target === 'section') {
                foreach ($sections as $section) {
                    if (!self::section_matches($section, $rule)) {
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
                if ($idnumbers === null && (isset($rule['idfilter']) || $condition === 'idnumber')) {
                    // Modinfo drops empty() values, including the valid ID number "0".
                    $idnumbers = $DB->get_records_menu('course_modules', ['course' => $course->id], '', 'id, idnumber');
                }
                if (!empty($rule['persection'])) {
                    foreach ($sections as $section) {
                        if (
                            self::section_matches($section, $rule)
                            && self::matches($format->get_section_name($section), $rule['sectionfilter'])
                            && ($rule['scope'] !== 'visible' || $section->visible)
                        ) {
                            $matchingsections[(int)$section->id] = $section;
                        }
                    }
                }
                foreach ($activities as $cm) {
                    $section = $sections[$cm->sectionnum];
                    $idnumber = (string)($idnumbers[$cm->id] ?? $cm->idnumber);
                    if (
                        !self::section_matches($section, $rule)
                        || ($module !== '' && $module !== $cm->modname)
                        || (isset($rule['idfilter']) && $rule['idfilter'] !== $idnumber)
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
                    if ($condition === 'bookcontent' && $bookdata === null) {
                        $bookdata = custom_activity_data::books((int)$course->id);
                    }
                    if ($target === 'quiz' && $quizdata === null) {
                        $quizdata = custom_activity_data::quizzes((int)$course->id);
                    }
                    $objects[] = [
                        'id' => (int)$cm->id,
                        'sectionid' => (int)$section->id,
                        'instance' => (int)$cm->instance,
                        'bookcontent' => $condition === 'bookcontent' ? ($bookdata[$cm->instance] ?? false) : null,
                        'name' => $cm->name,
                        'description' => $description,
                        'idnumber' => $idnumber,
                        'completion' => !empty($course->enablecompletion) && (int)$cm->completion !== COMPLETION_TRACKING_NONE,
                        'visible' => (bool)$section->visible && (bool)$cm->visible,
                        'availability' => self::has_restrictions($cm->availability),
                    ];
                }
            }

            if (in_array($condition, ['mincount', 'maxcount', 'exactcount'], true)) {
                if (!empty($rule['persection'])) {
                    $sectioncounts = array_fill_keys(array_keys($matchingsections), 0);
                    foreach ($objects as $object) {
                        $sectionid = $object['sectionid'];
                        if (isset($sectioncounts[$sectionid])) {
                            $sectioncounts[$sectionid]++;
                        }
                    }
                    if (!$matchingsections && $rule['threshold'] > 0 && $condition !== 'maxcount') {
                        yield self::finding(
                            $rule,
                            $id,
                            'course',
                            (int)$course->id,
                            $course->fullname,
                            (string)$rule['threshold'],
                            '0'
                        );
                    }
                    foreach ($matchingsections as $sectionid => $section) {
                        $count = $sectioncounts[$sectionid];
                        if (!self::count_matches($condition, $count, $rule['threshold'])) {
                            yield self::finding(
                                $rule,
                                $id,
                                'section',
                                $sectionid,
                                $format->get_section_name($section),
                                (string)$rule['threshold'],
                                (string)$count
                            );
                        }
                    }
                    continue;
                }
                $count = count($objects);
                $threshold = $rule['threshold'];
                if (!self::count_matches($condition, $count, $threshold)) {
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
                if ($target === 'quiz' && in_array($condition, self::numeric_conditions(), true)) {
                    $actual = $quizdata[$object['instance']][$condition] ?? null;
                    if ($actual === null) {
                        yield self::finding(
                            $rule,
                            $id,
                            'activity',
                            $object['id'],
                            $object['name'],
                            'unsupported',
                            '',
                            'notice'
                        );
                    } else if (!self::numeric_matches($rule, (float)$actual)) {
                        yield self::finding(
                            $rule,
                            $id,
                            'activity',
                            $object['id'],
                            $object['name'],
                            get_string('customcheck_operator_' . $rule['operator'], 'tool_coursecompliance')
                                . ' ' . $rule['expectedvalue'],
                            (string)$actual
                        );
                    }
                    continue;
                }
                $value = $object[$condition] ?? null;
                if ($target === 'quiz' && in_array($condition, ['quizshuffle', 'quizdates', 'quizdatesrequired'], true)) {
                    $value = $quizdata[$object['instance']][$condition] ?? null;
                }
                $component = $target === 'quiz' ? 'activity' : $target;
                if ($condition === 'hidden') {
                    $value = !$object['visible'];
                } else if ($condition === 'description' && $value !== null) {
                    $value = self::has_content((string)$value);
                } else if ($condition === 'idnumber') {
                    $value = trim((string)$value) !== '';
                }
                if ($value === null) {
                    yield self::finding($rule, $id, $component, $object['id'], $object['name'], 'unsupported', '', 'notice');
                } else if (!$value) {
                    yield self::finding($rule, $id, $component, $object['id'], $object['name'], 'yes', 'no');
                }
            }
        }
    }

    /**
     * Match a section number and general section setting.
     *
     * @param \section_info $section Section information.
     * @param array $rule Rule.
     * @return bool Match.
     */
    private static function section_matches(\section_info $section, array $rule): bool {
        return (!isset($rule['sectionnumber']) || (int)$section->section === $rule['sectionnumber'])
            && ($rule['general'] || (int)$section->section !== 0);
    }

    /**
     * Evaluate count comparison.
     *
     * @param string $condition Condition.
     * @param int $count Actual count.
     * @param int $threshold Expected count.
     * @return bool Whether condition is satisfied.
     */
    private static function count_matches(string $condition, int $count, int $threshold): bool {
        return match ($condition) {
            'mincount' => $count >= $threshold,
            'maxcount' => $count <= $threshold,
            default => $count === $threshold,
        };
    }

    /**
     * Evaluate numeric comparison.
     *
     * @param array $rule Rule.
     * @param float $actual Actual value.
     * @return bool Whether condition is satisfied.
     */
    private static function numeric_matches(array $rule, float $actual): bool {
        $expected = $rule['expectedvalue'];
        if (
            in_array($rule['condition'], ['quizattempts', 'quizminutes'], true)
            && $rule['operator'] !== 'eq'
        ) {
            // Zero represents unlimited, not a smaller finite limit.
            $actual = $actual == 0 ? INF : $actual;
            $expected = $expected == 0 ? INF : $expected;
        }
        return match ($rule['operator']) {
            'min' => $actual >= $expected,
            'max' => $actual <= $expected,
            default => abs($actual - $expected) < 0.00001,
        };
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
        $filters = [];
        foreach (['module', 'namefilter', 'sectionfilter', 'idfilter'] as $field) {
            if (isset($rule[$field]) && $rule[$field] !== '') {
                $filters[] = $rule[$field];
            }
        }
        if (isset($rule['sectionnumber'])) {
            $filters[] = get_string('section') . ' ' . $rule['sectionnumber'];
        }
        if ($filters) {
            $message .= ' ' . get_string('customcheck_qualifier', 'tool_coursecompliance') . ': ' . implode(' / ', $filters);
        }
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
