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
 * Bulk read-only activity data for configurable course checks.
 *
 * @package    tool_coursecompliance
 * @copyright  2026 MIA Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_coursecompliance;

/**
 * Loads book and quiz properties once per course, without reading attempts or student grades.
 */
final class custom_activity_data {
    /**
     * Check that each book has chapters and every chapter has content.
     *
     * @param int $courseid Course ID.
     * @return array Book instance ID to content readiness.
     */
    public static function books(int $courseid): array {
        global $DB;

        $result = [];
        $sql = "SELECT ch.id, ch.bookid, ch.content
                  FROM {book_chapters} ch
                  JOIN {book} b ON b.id = ch.bookid
                 WHERE b.course = :courseid";
        $records = $DB->get_recordset_sql($sql, ['courseid' => $courseid]);
        try {
            foreach ($records as $chapter) {
                $result[$chapter->bookid] = ($result[$chapter->bookid] ?? true)
                    && custom_checks::has_content($chapter->content);
            }
        } finally {
            $records->close();
        }
        return $result;
    }

    /**
     * Load configured quiz properties and slot counts.
     *
     * @param int $courseid Course ID.
     * @return array Quiz properties by instance ID.
     */
    public static function quizzes(int $courseid): array {
        global $DB;

        $sql = "SELECT q.id, q.attempts, q.timelimit, q.grade, q.shuffleanswers, q.timeopen, q.timeclose,
                       COALESCE(s.questioncount, 0) AS questioncount,
                       COALESCE(s.randomcount, 0) AS randomcount
                  FROM {quiz} q
             LEFT JOIN (
                       SELECT slot.quizid, COUNT(1) AS questioncount,
                              SUM(CASE WHEN EXISTS (
                                  SELECT 1 FROM {question_set_references} sr
                                   WHERE sr.itemid = slot.id AND sr.component = 'mod_quiz'
                                     AND sr.questionarea = 'slot'
                              ) THEN 1 ELSE 0 END) AS randomcount
                         FROM {quiz_slots} slot
                         JOIN {quiz} scoped ON scoped.id = slot.quizid
                        WHERE scoped.course = :scopecourse
                     GROUP BY slot.quizid
                       ) s ON s.quizid = q.id
                 WHERE q.course = :courseid";
        $quizzes = $DB->get_records_sql($sql, ['scopecourse' => $courseid, 'courseid' => $courseid]);
        $gradeitems = $DB->get_records('grade_items', [
            'courseid' => $courseid, 'itemtype' => 'mod', 'itemmodule' => 'quiz', 'itemnumber' => 0,
        ], '', 'id,iteminstance,gradepass');
        $passes = [];
        foreach ($gradeitems as $item) {
            $passes[$item->iteminstance] = array_key_exists($item->iteminstance, $passes) ? null : (float)$item->gradepass;
        }
        $result = [];
        foreach ($quizzes as $quiz) {
            $result[$quiz->id] = [
                'quizattempts' => (int)$quiz->attempts,
                'quizminutes' => (int)$quiz->timelimit / 60,
                'quizgrade' => (float)$quiz->grade,
                'quizpass' => $passes[$quiz->id] ?? null,
                'quizquestions' => (int)$quiz->questioncount,
                'quizrandom' => (int)$quiz->randomcount,
                'quizshuffle' => (bool)$quiz->shuffleanswers,
                'quizdates' => !$quiz->timeopen || !$quiz->timeclose || $quiz->timeclose > $quiz->timeopen,
                'quizdatesrequired' => $quiz->timeopen > 0 && $quiz->timeclose > $quiz->timeopen,
            ];
        }
        return $result;
    }
}
