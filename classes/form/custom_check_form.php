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
 * Custom audit rule editor form.
 *
 * @package    tool_coursecompliance
 * @copyright  2026 MIA Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_coursecompliance\form;

use tool_coursecompliance\custom_checks;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Creates or edits a single allowlisted content check.
 */
final class custom_check_form extends \moodleform {
    /**
     * Define the rule editor fields.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $mform->addElement('hidden', 'profileid', (int)$this->_customdata['profileid']);
        $mform->setType('profileid', PARAM_INT);
        $mform->addElement('hidden', 'edit', (string)($this->_customdata['edit'] ?? ''));
        $mform->setType('edit', PARAM_ALPHANUM);

        $targets = [];
        $conditions = [];
        foreach (custom_checks::conditions() as $target => $allowed) {
            $targets[$target] = get_string('customcheck_target_' . $target, 'tool_coursecompliance');
            foreach ($allowed as $condition) {
                $conditions[$condition] = get_string('customcheck_' . $condition, 'tool_coursecompliance');
            }
        }
        $mform->addElement('select', 'target', get_string('customcheck_target', 'tool_coursecompliance'), $targets);
        $mform->setDefault('target', 'section');
        $mform->addElement('select', 'condition', get_string('customcheck_condition', 'tool_coursecompliance'), $conditions);
        $mform->setDefault('condition', 'description');

        $modules = ['' => get_string('customcheck_anymodule', 'tool_coursecompliance')];
        foreach (custom_checks::modules() as $module) {
            $modules[$module] = get_string('modulename', $module);
        }
        $previousmodule = (string)($this->_customdata['module'] ?? '');
        if ($previousmodule !== '' && !isset($modules[$previousmodule])) {
            $modules[$previousmodule] = $previousmodule;
        }
        $mform->addElement('select', 'module', get_string('customcheck_module', 'tool_coursecompliance'), $modules);
        $mform->disabledIf('module', 'target', 'neq', 'activity');
        $mform->addElement('text', 'namefilter', get_string('customcheck_namefilter', 'tool_coursecompliance'));
        $mform->setType('namefilter', PARAM_TEXT);
        $mform->disabledIf('namefilter', 'target', 'eq', 'course');
        $mform->addElement('text', 'sectionfilter', get_string('customcheck_sectionfilter', 'tool_coursecompliance'));
        $mform->setType('sectionfilter', PARAM_TEXT);
        $mform->disabledIf('sectionfilter', 'target', 'eq', 'course');
        $mform->disabledIf('sectionfilter', 'target', 'eq', 'section');
        $mform->addElement('text', 'sectionnumber', get_string('customcheck_sectionnumber', 'tool_coursecompliance'));
        $mform->setType('sectionnumber', PARAM_INT);
        $mform->setDefault('sectionnumber', -1);
        $mform->disabledIf('sectionnumber', 'target', 'eq', 'course');
        $mform->addElement('text', 'idfilter', get_string('customcheck_idfilter', 'tool_coursecompliance'));
        $mform->setType('idfilter', PARAM_TEXT);
        $mform->disabledIf('idfilter', 'target', 'eq', 'course');
        $mform->disabledIf('idfilter', 'target', 'eq', 'section');
        $mform->addElement('advcheckbox', 'persection', get_string('customcheck_persection', 'tool_coursecompliance'));
        $mform->disabledIf('persection', 'target', 'eq', 'course');
        $mform->disabledIf('persection', 'target', 'eq', 'section');
        $mform->addElement('advcheckbox', 'general', get_string('customcheck_general', 'tool_coursecompliance'));
        $mform->setDefault('general', 1);
        $mform->disabledIf('general', 'target', 'eq', 'course');
        $scopes = [];
        foreach (['all', 'visible', 'hidden'] as $scope) {
            $scopes[$scope] = get_string('customcheck_scope_' . $scope, 'tool_coursecompliance');
        }
        $mform->addElement('select', 'scope', get_string('customcheck_scope', 'tool_coursecompliance'), $scopes);
        $mform->disabledIf('scope', 'target', 'eq', 'course');
        $mform->addElement('text', 'threshold', get_string('customcheck_threshold', 'tool_coursecompliance'));
        $mform->setType('threshold', PARAM_INT);
        $mform->setDefault('threshold', 1);
        $operators = [];
        foreach (['eq', 'min', 'max'] as $operator) {
            $operators[$operator] = get_string('customcheck_operator_' . $operator, 'tool_coursecompliance');
        }
        $mform->addElement('select', 'operator', get_string('customcheck_operator', 'tool_coursecompliance'), $operators);
        $mform->disabledIf('operator', 'target', 'neq', 'quiz');
        $mform->addElement('text', 'expectedvalue', get_string('customcheck_expectedvalue', 'tool_coursecompliance'));
        $mform->setType('expectedvalue', PARAM_FLOAT);
        $mform->setDefault('expectedvalue', 0);
        $mform->disabledIf('expectedvalue', 'target', 'neq', 'quiz');
        $severity = [];
        foreach (['critical', 'warning', 'notice'] as $value) {
            $severity[$value] = get_string('severity_' . $value, 'tool_coursecompliance');
        }
        $mform->addElement('select', 'severity', get_string('severity', 'tool_coursecompliance'), $severity);
        $mform->setDefault('severity', 'warning');
        $mform->addElement('static', 'customcheckhelp', '', get_string('customcheck_help', 'tool_coursecompliance'));
        $this->add_action_buttons(true, get_string('savechanges'));
    }

    /**
     * Validate supported target/condition pairs and numeric thresholds.
     *
     * @param array $data Submitted data.
     * @param array $files Submitted files.
     * @return array Validation errors.
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        if (!custom_checks::normalize($data)) {
            $errors['condition'] = get_string('customcheck_invalid', 'tool_coursecompliance');
        }
        if (
            ($data['target'] ?? '') === 'activity'
            && !empty($data['module'])
            && !in_array($data['module'], custom_checks::modules(), true)
        ) {
            $errors['module'] = get_string('customcheck_invalid', 'tool_coursecompliance');
        }
        return $errors;
    }
}
