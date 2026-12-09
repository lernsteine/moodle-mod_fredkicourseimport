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
 * Hook callbacks.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_fredkicourseimport\local;

/**
 * Notices when a course or an activity connected to FredKI is about to be deleted.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {
    /**
     * Shows the notice on the "Delete course" page and the old "Delete activity" page, and prepares
     * the notice for the delete dialogue on the course page.
     *
     * @param \core\hook\output\before_standard_top_of_body_html_generation $hook
     */
    public static function before_standard_top_of_body_html_generation(
        \core\hook\output\before_standard_top_of_body_html_generation $hook
    ): void {
        global $PAGE;
        if (during_initial_install() || !isloggedin() || isguestuser()) {
            return;
        }
        try {
            $pagetype = (string)$PAGE->pagetype;
            if ($pagetype === 'course-delete') {
                // The confirmation page only, not the page that runs the deletion.
                if (optional_param('delete', '', PARAM_ALPHANUM) !== '') {
                    return;
                }
                $names = self::knowledge_base_names(optional_param('id', 0, PARAM_INT));
                if ($names) {
                    $text = get_string('deletenoticecourse', 'mod_fredkicourseimport', implode(', ', $names));
                    $hook->add_html(self::notification($text));
                }
                return;
            }
            if ($pagetype === 'course-mod') {
                $cmid = optional_param('delete', 0, PARAM_INT);
                if ($cmid && !optional_param('confirm', 0, PARAM_BOOL)) {
                    $cm = get_coursemodule_from_id('fredkicourseimport', $cmid, 0, false, IGNORE_MISSING);
                    $names = $cm ? self::knowledge_base_names((int)$cm->course, (int)$cm->instance) : [];
                    if ($names) {
                        $hook->add_html(self::notification(
                            get_string('deletenoticeactivity', 'mod_fredkicourseimport', implode(', ', $names))
                        ));
                    }
                }
                return;
            }
            $courseview = strpos($pagetype, 'course-view-') === 0 || $pagetype === 'course-section';
            if ($courseview && !empty($PAGE->course->id) && $PAGE->user_is_editing()) {
                $notices = [];
                foreach (get_fast_modinfo($PAGE->course)->get_instances_of('fredkicourseimport') as $cm) {
                    $names = self::knowledge_base_names((int)$cm->course, (int)$cm->instance);
                    if (!$names) {
                        continue;
                    }
                    $notices[$cm->id] = self::html(
                        get_string('deletenoticeactivity', 'mod_fredkicourseimport', implode(', ', $names))
                    );
                }
                if ($notices) {
                    $PAGE->requires->js_call_amd('mod_fredkicourseimport/deletenotice', 'init', [
                        $notices,
                        self::html(get_string('deletenoticeactivities', 'mod_fredkicourseimport')),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            // A notice must never break a page.
            debugging('[mod_fredkicourseimport] Delete notice: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Names of the knowledge bases the FredKI course data activities of a course are connected to.
     *
     * @param int $courseid
     * @param int $instanceid only this activity (0 = all of the course)
     * @return string[]
     */
    public static function knowledge_base_names(int $courseid, int $instanceid = 0): array {
        global $DB;
        if ($courseid <= 0) {
            return [];
        }
        $conditions = ['course' => $courseid];
        if ($instanceid) {
            $conditions['id'] = $instanceid;
        }
        $names = [];
        foreach ($DB->get_records('fredkicourseimport', $conditions, 'id', 'id, knowledgeid, knowledgebasename') as $record) {
            if (trim((string)$record->knowledgeid) === '') {
                continue;
            }
            $name = trim((string)$record->knowledgebasename) ?: (string)$record->knowledgeid;
            $names[$name] = $name;
        }
        return array_values($names);
    }

    /**
     * Escaped text with a raised ® sign.
     *
     * @param string $text
     * @return string HTML
     */
    protected static function html(string $text): string {
        return str_replace('®', '<sup>®</sup>', s($text));
    }

    /**
     * Warning box.
     *
     * @param string $text
     * @return string HTML
     */
    protected static function notification(string $text): string {
        global $OUTPUT;
        return $OUTPUT->notification(self::html($text), \core\output\notification::NOTIFY_WARNING, false);
    }
}
