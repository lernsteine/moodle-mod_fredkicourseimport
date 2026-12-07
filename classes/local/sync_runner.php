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
 * Runs one synchronisation of a FredKI course import activity.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_fredkicourseimport\local;

/**
 * Runs one synchronisation; shared by the activity page and the automatic update task.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sync_runner {
    /**
     * Synchronise the activity with FredKI.
     *
     * @param \stdClass $course The course record.
     * @param \stdClass $cm The course module of the FredKI activity.
     * @param \stdClass $activity The FredKI activity record.
     * @param array $selectedcmids The selected course module ids.
     * @param bool $includesectiontexts Whether to include section texts.
     * @param array $contentmodes The content modes per module.
     * @param bool $persistselection Save the given selection before syncing.
     * @param bool $reloadselection Ignore the given selection and use the saved one.
     * @param int $locktimeout Seconds to wait for a running synchronisation.
     * @return array Counters of this run.
     */
    public static function run(
        \stdClass $course,
        \stdClass $cm,
        \stdClass $activity,
        array $selectedcmids,
        bool $includesectiontexts,
        array $contentmodes,
        bool $persistselection = false,
        bool $reloadselection = false,
        int $locktimeout = 5
    ): array {
        global $DB;

        // A second trainer must not clear the generated-file area or alter mappings
        // while the first import is running. The lock spans import, upload and deletion.
        $lockfactory = \core\lock\lock_config::get_lock_factory('mod_fredkicourseimport_sync');
        $lock = $lockfactory->get_lock('activity:' . (int)$activity->id, $locktimeout, 3600);
        if (!$lock) {
            throw new \moodle_exception('syncalreadyrunning', 'mod_fredkicourseimport');
        }

        try {
            // Selection and synchronisation share the same lock. Without this,
            // concurrent editors could overwrite the saved selection while an
            // earlier upload is still in progress.
            if ($reloadselection) {
                $selection = selection_manager::resolve(
                    $course,
                    (int)$cm->id,
                    (int)$activity->id
                );
                $selectedcmids = $selection['selectedcmids'];
                $includesectiontexts = $selection['includesectiontexts'];
                $contentmodes = $selection['contentmodes'];
            } else if ($persistselection) {
                selection_manager::save(
                    $course,
                    (int)$cm->id,
                    (int)$activity->id,
                    $selectedcmids,
                    $includesectiontexts,
                    $contentmodes
                );
            }

            // Fresh authentication before a write operation prevents a seemingly valid
            // locally cached token from failing after a FredKI restart or key rotation.
            // Existing legacy tokens (without renewable credentials) remain usable
            // until expiry; their owners can reauthorise without recreating mappings.
            $auth = $DB->get_record('fredkicourseimport_auth', [
                'activityid' => $activity->id,
                'userid' => (int)$activity->authorizedbyuserid,
            ]);
            if (
                $auth && !empty($auth->passwordcipher) &&
                    !token_manager::renew(
                        (int)$activity->id,
                        (int)$activity->authorizedbyuserid
                    )
            ) {
                throw new \moodle_exception('renewalfailed', 'mod_fredkicourseimport');
            }

            // Result counters describe only this synchronization run.
            $DB->set_field('fredkicourseimport_map', 'lastresult', null, ['activityid' => $activity->id]);

            $importer = new course_content_importer();
            $counts = $importer->import_course_content(
                $course,
                $cm,
                $activity,
                $selectedcmids,
                $includesectiontexts,
                $contentmodes
            );

            // Changed Moodle metadata (including custom-field tags) is detected by
            // file_sync_helper via its metadata fingerprint. Only genuinely changed
            // source activities are therefore queued for FredKI.

            $pending = $DB->get_records(
                'fredkicourseimport_map',
                ['activityid' => $activity->id, 'status' => 'pending'],
                'timecreated ASC'
            );
            foreach ($pending as $record) {
                manual_sync_service::sync_record($activity, $record);
            }

            $deleted = $DB->get_records(
                'fredkicourseimport_map',
                ['activityid' => $activity->id, 'status' => 'deleted'],
                'timemodified ASC'
            );
            foreach ($deleted as $record) {
                manual_sync_service::delete_record($activity, $record);
            }

            return $counts;
        } finally {
            $lock->release();
        }

    }
}
