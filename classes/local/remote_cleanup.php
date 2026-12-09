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
 * Removes the FredKI content of deleted activities and courses.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_fredkicourseimport\local;

/**
 * Deletes the documents an activity transferred and, if nothing else is left, the knowledge base.
 *
 * When an activity (or its whole course) is deleted, its FredKI documents are recorded in the
 * cleanup register and an ad hoc task removes them from FredKI. Documents from other sources
 * are never touched. A knowledge base is deleted completely only if it is empty afterwards and
 * no other activity on this site is connected to it.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class remote_cleanup {
    /** @var string Entry waits for the automatic removal. */
    public const PENDING = 'pending';

    /** @var string Entry has to be checked in FredKI by hand. */
    public const MANUAL = 'manual';

    /**
     * Records the FredKI documents of an activity that is being deleted and queues their removal.
     *
     * Called by fredkicourseimport_delete_instance() before the records of the activity are deleted.
     * The FredKI login of the authorising user is kept until the removal is finished.
     *
     * @param \stdClass $activity Record of the activity.
     * @return bool Whether an automatic removal was queued.
     */
    public static function register(\stdClass $activity): bool {
        global $DB;
        $activityid = (int)$activity->id;
        $maps = $DB->get_records_select(
            'fredkicourseimport_map',
            'activityid = :activityid AND fredki_document_id IS NOT NULL AND fredki_document_id <> :emptyid',
            ['activityid' => $activityid, 'emptyid' => '']
        );
        $userid = (int)($activity->authorizedbyuserid ?? 0);
        $automatic = $maps && !empty($activity->knowledgeid) && token_manager::has_credentials($activityid, $userid);
        $documentids = [];
        foreach ($maps as $mapping) {
            $documentid = (string)$mapping->fredki_document_id;
            if (isset($documentids[$documentid])) {
                continue;
            }
            $documentids[$documentid] = true;
            $DB->insert_record('fredkicourseimport_cleanup', (object)[
                'courseid' => (int)$activity->course,
                'activityid' => $activityid,
                'knowledgeid' => (string)$activity->knowledgeid,
                'workspace' => (string)($activity->workspace ?: 'default'),
                'documentid' => $documentid,
                'status' => $automatic ? self::PENDING : self::MANUAL,
                'timecreated' => time(),
            ]);
        }
        if (!$automatic) {
            token_manager::delete_activity($activityid);
            return false;
        }
        // Keep only the login needed for the removal.
        $DB->delete_records_select(
            'fredkicourseimport_auth',
            'activityid = :activityid AND userid <> :userid',
            ['activityid' => $activityid, 'userid' => $userid]
        );
        $task = new \mod_fredkicourseimport\task\remote_cleanup();
        $task->set_custom_data(['activityid' => $activityid, 'userid' => $userid]);
        \core\task\manager::queue_adhoc_task($task);
        return true;
    }

    /**
     * Removes the documents of a deleted activity from FredKI.
     *
     * @param int $activityid Id of the deleted activity.
     * @param int $userid User whose FredKI login is used.
     * @param fredki_client|null $client Client to use (tests); null = log in with the stored login.
     * @param bool $lastattempt Whether this is the last attempt; then open entries are left for a manual check.
     * @return string 'nothing', 'nologin', 'gone', 'documents', 'knowledgebase' or 'failed'
     * @throws \moodle_exception if FredKI could not be reached and the task should try again
     */
    public static function run(int $activityid, int $userid, ?fredki_client $client = null, bool $lastattempt = false): string {
        global $DB;
        $rows = $DB->get_records('fredkicourseimport_cleanup', ['activityid' => $activityid, 'status' => self::PENDING]);
        if (!$rows) {
            token_manager::delete_activity($activityid);
            return 'nothing';
        }
        $first = reset($rows);
        $knowledgeid = (string)$first->knowledgeid;
        $client = $client ?? self::client($activityid, $userid, (string)$first->workspace);
        if (!$client) {
            self::give_up($activityid);
            return 'nologin';
        }

        try {
            $existing = $client->list_document_ids($knowledgeid);
        } catch (\Throwable $e) {
            if ($client->get_last_http_code() === 404) {
                // The knowledge base no longer exists: nothing left to remove.
                $DB->delete_records('fredkicourseimport_cleanup', ['activityid' => $activityid, 'status' => self::PENDING]);
                token_manager::delete_activity($activityid);
                return 'gone';
            }
            return self::retry_or_give_up($activityid, $lastattempt);
        }

        $failed = false;
        foreach ($rows as $row) {
            if ($existing !== null && !in_array((string)$row->documentid, $existing, true)) {
                $DB->delete_records('fredkicourseimport_cleanup', ['id' => $row->id]);
                continue;
            }
            try {
                $client->delete_document($knowledgeid, (string)$row->documentid);
                $DB->delete_records('fredkicourseimport_cleanup', ['id' => $row->id]);
            } catch (\Throwable $e) {
                $failed = true;
            }
        }
        if ($failed) {
            return self::retry_or_give_up($activityid, $lastattempt);
        }

        $result = 'documents';
        // Delete the knowledge base only if no other activity uses it and it is really empty now.
        if (!$DB->record_exists('fredkicourseimport', ['knowledgeid' => $knowledgeid])) {
            try {
                if ($client->list_document_ids($knowledgeid) === []) {
                    $client->delete_knowledge_base($knowledgeid);
                    $result = 'knowledgebase';
                }
            } catch (\Throwable $e) {
                // The documents are gone; an empty knowledge base left behind does no harm.
                debugging('[mod_fredkicourseimport] Knowledge base not deleted: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        token_manager::delete_activity($activityid);
        return $result;
    }

    /**
     * A client logged in with the kept FredKI login of the deleted activity.
     *
     * @param int $activityid
     * @param int $userid
     * @param string $workspace
     * @return fredki_client|null null if no usable login is stored
     */
    protected static function client(int $activityid, int $userid, string $workspace): ?fredki_client {
        global $DB;
        $record = $DB->get_record('fredkicourseimport_auth', ['activityid' => $activityid, 'userid' => $userid]);
        if (!$record) {
            return null;
        }
        $password = '';
        if (!empty($record->passwordcipher)) {
            try {
                $password = (string)\core\encryption::decrypt($record->passwordcipher);
            } catch (\Throwable $e) {
                $password = '';
            }
        }
        $config = get_config('mod_fredkicourseimport');
        try {
            if ($password !== '' && !empty($record->fredkiusername)) {
                return new fredki_client(
                    $config->baseurl ?? '',
                    $workspace ?: 'default',
                    $record->fredkiusername,
                    $password,
                    $config->loginpath ?? '/admin/api/user/login',
                    !empty($config->debuglog)
                );
            }
            if (!empty($record->token) && (int)$record->tokenexpires > time()) {
                $client = new fredki_client(
                    $config->baseurl ?? '',
                    $workspace ?: 'default',
                    '',
                    '',
                    $config->loginpath ?? '/admin/api/user/login',
                    !empty($config->debuglog)
                );
                $client->set_token($record->token);
                return $client;
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /**
     * Ask the task to try again, or (last attempt) leave the open entries for a manual check.
     *
     * @param int $activityid
     * @param bool $lastattempt
     * @return string 'failed' on the last attempt
     * @throws \moodle_exception to make the task try again
     */
    protected static function retry_or_give_up(int $activityid, bool $lastattempt): string {
        if ($lastattempt) {
            self::give_up($activityid);
            return 'failed';
        }
        throw new \moodle_exception('cleanupretry', 'mod_fredkicourseimport');
    }

    /**
     * Leaves the open entries of an activity for a manual check and forgets its login.
     *
     * @param int $activityid
     */
    protected static function give_up(int $activityid): void {
        global $DB;
        $DB->set_field(
            'fredkicourseimport_cleanup',
            'status',
            self::MANUAL,
            ['activityid' => $activityid, 'status' => self::PENDING]
        );
        token_manager::delete_activity($activityid);
    }
}
