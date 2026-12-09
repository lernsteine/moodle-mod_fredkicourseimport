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
 * Ad hoc task removing the FredKI content of a deleted activity.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_fredkicourseimport\task;

/**
 * Removes the documents of a deleted activity (and an empty knowledge base) from FredKI.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class remote_cleanup extends \core\task\adhoc_task {
    /**
     * Name of the task.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_remotecleanup', 'mod_fredkicourseimport');
    }

    /**
     * Runs the removal; an exception makes Moodle try again later.
     */
    public function execute() {
        $data = (array)$this->get_custom_data();
        $lastattempt = method_exists($this, 'get_attempts_available') && $this->get_attempts_available() <= 1;
        $result = \mod_fredkicourseimport\local\remote_cleanup::run(
            (int)($data['activityid'] ?? 0),
            (int)($data['userid'] ?? 0),
            null,
            $lastattempt
        );
        mtrace('FredKI cleanup of activity ' . (int)($data['activityid'] ?? 0) . ': ' . $result);
    }
}
