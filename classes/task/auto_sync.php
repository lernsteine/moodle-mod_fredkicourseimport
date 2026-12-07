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
 * Automatic update of FredKI knowledge bases.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_fredkicourseimport\task;

use mod_fredkicourseimport\local\sync_runner;
use mod_fredkicourseimport\local\token_manager;

/**
 * Runs "update changes" for every activity whose automatic update interval has passed.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class auto_sync extends \core\task\scheduled_task {
    /** @var int Seconds of tolerance, so a run started a little early still counts. */
    private const TOLERANCE = 300;

    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_autosync', 'mod_fredkicourseimport');
    }

    /**
     * Whether an activity is due for an automatic update.
     *
     * @param \stdClass $activity Activity record with autosync and autosynclast.
     * @param int $now Current time.
     * @return bool
     */
    public static function is_due(\stdClass $activity, int $now): bool {
        $hours = (int)($activity->autosync ?? 0);
        if ($hours <= 0) {
            return false;
        }
        return $now >= (int)($activity->autosynclast ?? 0) + $hours * HOURSECS - self::TOLERANCE;
    }

    /**
     * Run the task.
     */
    public function execute(): void {
        global $DB;

        $now = time();
        $activities = $DB->get_records_select(
            'fredkicourseimport',
            "autosync > 0 AND knowledgeid <> '' AND authorizedbyuserid IS NOT NULL AND authorizedbyuserid > 0",
            null,
            'autosynclast ASC'
        );
        foreach ($activities as $activity) {
            if (!self::is_due($activity, $now)) {
                continue;
            }
            $cm = get_coursemodule_from_instance('fredkicourseimport', $activity->id, $activity->course, false, IGNORE_MISSING);
            if (!$cm || !empty($cm->deletioninprogress)) {
                continue;
            }

            $status = '';
            if (!token_manager::has_credentials((int)$activity->id, (int)$activity->authorizedbyuserid)) {
                $status = get_string('autosyncnologin', 'mod_fredkicourseimport');
            } else {
                try {
                    $course = get_course($activity->course);
                    $counts = sync_runner::run($course, $cm, $activity, [], false, [], false, true, 0);
                    $status = get_string('autosyncok', 'mod_fredkicourseimport', (object)$counts);
                } catch (\moodle_exception $e) {
                    if ($e->errorcode === 'syncalreadyrunning') {
                        // A trainer is synchronising right now; try again on the next run.
                        mtrace('FredKI activity ' . $activity->id . ': synchronisation already running, skipped.');
                        continue;
                    }
                    $status = get_string('autosyncfailed', 'mod_fredkicourseimport', $e->getMessage());
                } catch (\Throwable $e) {
                    $status = get_string('autosyncfailed', 'mod_fredkicourseimport', $e->getMessage());
                }
            }

            $DB->update_record('fredkicourseimport', (object)[
                'id' => $activity->id,
                'autosynclast' => $now,
                'autosyncstatus' => \core_text::substr($status, 0, 255),
            ]);
            mtrace('FredKI activity ' . $activity->id . ': ' . $status);
        }
    }
}
