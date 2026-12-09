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
 * PHPUnit tests for removing the FredKI content of deleted activities and courses.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_fredkicourseimport;

use mod_fredkicourseimport\local\fredki_client;
use mod_fredkicourseimport\local\hook_callbacks;
use mod_fredkicourseimport\local\remote_cleanup;
use mod_fredkicourseimport\local\token_manager;

/**
 * Only the documents of the deleted activity go; an empty, unused knowledge base is deleted.
 *
 * @covers \mod_fredkicourseimport\local\remote_cleanup
 * @covers \mod_fredkicourseimport\task\remote_cleanup
 * @covers \mod_fredkicourseimport\local\hook_callbacks
 */
final class remote_cleanup_test extends \advanced_testcase {
    /**
     * Set up.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/mod/fredkicourseimport/lib.php');
        $this->resetAfterTest();
    }

    /**
     * A FredKI client that keeps the knowledge bases in memory.
     *
     * @param array $documents knowledge base id => document ids
     * @return fredki_client
     */
    private function fake_client(array $documents): fredki_client {
        return new class ($documents) extends fredki_client {
            /** @var array knowledge base id => document ids */
            public $documents;
            /** @var string[] deleted knowledge bases */
            public $deletedkbs = [];

            /**
             * Constructor.
             *
             * @param array $documents
             */
            public function __construct(array $documents) {
                parent::__construct('https://fredki.example.org', 'default', 'user', 'secret');
                $this->documents = $documents;
            }

            /**
             * No login needed.
             *
             * @return string
             */
            public function login(): string {
                return 'token';
            }

            /**
             * Document ids; an unknown knowledge base answers 404.
             *
             * @param string $knowledgeid
             * @return array|null
             */
            public function list_document_ids(string $knowledgeid): ?array {
                if (!isset($this->documents[$knowledgeid])) {
                    $this->lasthttpcode = 404;
                    throw new \moodle_exception('externalapierror', 'mod_fredkicourseimport');
                }
                $this->lasthttpcode = 200;
                return array_values($this->documents[$knowledgeid]);
            }

            /**
             * Deletes a document.
             *
             * @param string $knowledgeid
             * @param string $documentid
             * @return array
             */
            public function delete_document(string $knowledgeid, string $documentid): array {
                $this->documents[$knowledgeid] = array_diff($this->documents[$knowledgeid], [$documentid]);
                return [];
            }

            /**
             * Deletes a knowledge base.
             *
             * @param string $knowledgeid
             */
            public function delete_knowledge_base(string $knowledgeid): void {
                unset($this->documents[$knowledgeid]);
                $this->deletedkbs[] = $knowledgeid;
            }
        };
    }

    /**
     * An activity connected to a knowledge base, with transferred documents and a stored login.
     *
     * @param int $courseid
     * @param string $knowledgeid
     * @param string[] $documentids
     * @param bool $login whether a FredKI login is stored
     * @return \stdClass activity record
     */
    private function create_activity(int $courseid, string $knowledgeid, array $documentids, bool $login = true): \stdClass {
        global $DB;
        $userid = get_admin()->id;
        $activity = (object)[
            'course' => $courseid,
            'name' => 'FredKI',
            'knowledgeid' => $knowledgeid,
            'knowledgebasename' => 'Knowledge ' . $knowledgeid,
            'workspace' => 'default',
            'authorizedbyuserid' => $userid,
            'timecreated' => time(),
            'timemodified' => time(),
        ];
        $activity->id = $DB->insert_record('fredkicourseimport', $activity);
        foreach ($documentids as $i => $documentid) {
            $DB->insert_record('fredkicourseimport_map', (object)[
                'cmid' => 0,
                'activityid' => $activity->id,
                'sourcecmid' => $i + 1,
                'pathnamehash' => sha1($documentid),
                'filename' => $documentid . '.html',
                'contenthash' => sha1($documentid),
                'fredki_document_id' => $documentid,
                'status' => 'synced',
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }
        if ($login) {
            token_manager::store((int)$activity->id, $userid, 'user', 'token', 'secret');
        }
        return $activity;
    }

    /**
     * Documents from another source stay, and so does the knowledge base.
     */
    public function test_other_documents_are_kept(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->create_activity($course->id, 'kb-1', ['d1', 'd2']);

        $this->assertTrue(fredkicourseimport_delete_instance($activity->id));
        $this->assertEquals(2, $DB->count_records('fredkicourseimport_cleanup', ['status' => remote_cleanup::PENDING]));
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks('\mod_fredkicourseimport\task\remote_cleanup'));
        $this->assertTrue($DB->record_exists('fredkicourseimport_auth', ['activityid' => $activity->id]));

        $client = $this->fake_client(['kb-1' => ['d1', 'd2', 'other']]);
        $this->assertSame('documents', remote_cleanup::run((int)$activity->id, get_admin()->id, $client));
        $this->assertEquals(['other'], array_values($client->documents['kb-1']));
        $this->assertSame([], $client->deletedkbs);
        $this->assertEquals(0, $DB->count_records('fredkicourseimport_cleanup'));
        $this->assertFalse($DB->record_exists('fredkicourseimport_auth', ['activityid' => $activity->id]));
    }

    /**
     * A knowledge base with only the content of the deleted activity is deleted completely,
     * but never while another activity is still connected to it.
     */
    public function test_empty_knowledge_base_is_deleted(): void {
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->create_activity($course->id, 'kb-2', ['d3']);
        fredkicourseimport_delete_instance($activity->id);
        $client = $this->fake_client(['kb-2' => ['d3']]);
        $this->assertSame('knowledgebase', remote_cleanup::run((int)$activity->id, get_admin()->id, $client));
        $this->assertSame(['kb-2'], $client->deletedkbs);

        // Another course is still connected to the knowledge base: it stays (empty).
        $other = $this->getDataGenerator()->create_course();
        $this->create_activity($other->id, 'kb-3', []);
        $activity = $this->create_activity($course->id, 'kb-3', ['d4']);
        fredkicourseimport_delete_instance($activity->id);
        $client = $this->fake_client(['kb-3' => ['d4']]);
        $this->assertSame('documents', remote_cleanup::run((int)$activity->id, get_admin()->id, $client));
        $this->assertSame([], $client->deletedkbs);
        $this->assertSame([], array_values($client->documents['kb-3']));
    }

    /**
     * Deleting a whole course removes the content of all its FredKI activities.
     */
    public function test_course_deletion(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('label', ['course' => $course->id]);
        $activity = $this->create_activity($course->id, 'kb-4', ['d5', 'd6']);
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'fredkicourseimport']);
        $DB->set_field('course_modules', 'module', $moduleid, ['id' => $cm->cmid]);
        $DB->set_field('course_modules', 'instance', $activity->id, ['id' => $cm->cmid]);
        $DB->delete_records('label', ['id' => $cm->id]);
        rebuild_course_cache($course->id, true);

        $this->assertEquals(['Knowledge kb-4'], hook_callbacks::knowledge_base_names((int)$course->id));
        ob_start();
        delete_course($course->id, false);
        ob_end_clean();

        $this->assertFalse($DB->record_exists('fredkicourseimport', ['id' => $activity->id]));
        $this->assertEquals(2, $DB->count_records('fredkicourseimport_cleanup', ['activityid' => $activity->id]));
        $client = $this->fake_client(['kb-4' => ['d5', 'd6']]);
        $this->assertSame('knowledgebase', remote_cleanup::run((int)$activity->id, get_admin()->id, $client));
    }

    /**
     * Without a stored login the documents are left for a manual check; a vanished knowledge base ends the job.
     */
    public function test_no_login_and_vanished_knowledge_base(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->create_activity($course->id, 'kb-5', ['d7'], false);
        fredkicourseimport_delete_instance($activity->id);
        $this->assertEquals(1, $DB->count_records('fredkicourseimport_cleanup', ['status' => remote_cleanup::MANUAL]));
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks('\mod_fredkicourseimport\task\remote_cleanup'));

        $activity = $this->create_activity($course->id, 'kb-6', ['d8']);
        fredkicourseimport_delete_instance($activity->id);
        $this->assertSame('gone', remote_cleanup::run((int)$activity->id, get_admin()->id, $this->fake_client([])));
        $this->assertFalse($DB->record_exists('fredkicourseimport_cleanup', ['activityid' => $activity->id]));
    }
}
