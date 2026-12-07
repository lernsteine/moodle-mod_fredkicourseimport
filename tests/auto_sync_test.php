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
 * PHPUnit tests for the automatic update task.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_fredkicourseimport;

use mod_fredkicourseimport\task\auto_sync;

/**
 * Due calculation and behaviour without a valid FredKI login.
 *
 * @covers \mod_fredkicourseimport\task\auto_sync
 */
final class auto_sync_test extends \advanced_testcase {
    /**
     * The interval decides when an activity is due.
     */
    public function test_is_due(): void {
        $now = 1_800_000_000;
        $this->assertFalse(auto_sync::is_due((object)['autosync' => 0, 'autosynclast' => 0], $now));
        $this->assertTrue(auto_sync::is_due((object)['autosync' => 1, 'autosynclast' => 0], $now));
        $this->assertFalse(auto_sync::is_due((object)['autosync' => 1, 'autosynclast' => $now - 1800], $now));
        $this->assertTrue(auto_sync::is_due((object)['autosync' => 1, 'autosynclast' => $now - 3400], $now));
        $this->assertFalse(auto_sync::is_due((object)['autosync' => 24, 'autosynclast' => $now - 7200], $now));
    }

    /**
     * Without a FredKI login the task records a paused status instead of failing.
     */
    public function test_missing_login_is_reported(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('label', ['course' => $course->id]);
        $activityid = $DB->insert_record('fredkicourseimport', (object)[
            'course' => $course->id,
            'name' => 'FredKI',
            'knowledgeid' => 'kb-1',
            'authorizedbyuserid' => get_admin()->id,
            'autosync' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        // Attach a course module for the activity so the task can find it.
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'fredkicourseimport']);
        $DB->set_field('course_modules', 'module', $moduleid, ['id' => $cm->cmid]);
        $DB->set_field('course_modules', 'instance', $activityid, ['id' => $cm->cmid]);
        rebuild_course_cache($course->id, true);

        ob_start();
        (new auto_sync())->execute();
        ob_end_clean();

        $record = $DB->get_record('fredkicourseimport', ['id' => $activityid], '*', MUST_EXIST);
        $this->assertGreaterThan(0, (int)$record->autosynclast);
        $this->assertSame(get_string('autosyncnologin', 'mod_fredkicourseimport'), $record->autosyncstatus);
    }
}
