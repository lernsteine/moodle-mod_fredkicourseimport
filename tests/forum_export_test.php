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
 * PHPUnit tests for the forum export.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_fredkicourseimport;

use mod_fredkicourseimport\local\course_content_importer;
use mod_fredkicourseimport\local\forum_discussion_helper;

/**
 * Forum discussions: titles always, opening posts in complete mode, never group discussions or authors.
 *
 * @covers \mod_fredkicourseimport\local\course_content_importer
 * @covers \mod_fredkicourseimport\local\forum_discussion_helper
 */
final class forum_export_test extends \advanced_testcase {
    /**
     * Export one forum in the given mode and return the generated files keyed by path.
     *
     * @param string $mode Content mode: knowledge or reference.
     * @return array
     */
    private function export_forum(string $mode): array {
        global $USER;
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $target = $generator->create_module('label', ['course' => $course->id]);
        $forum = $generator->create_module('forum', ['course' => $course->id, 'name' => 'Q and A']);
        $group = $generator->create_group(['courseid' => $course->id]);
        $forumgenerator = $generator->get_plugin_generator('mod_forum');
        $base = ['course' => $course->id, 'forum' => $forum->id, 'userid' => $USER->id];
        $open = $forumgenerator->create_discussion($base + [
            'name' => 'How to plan the general meeting',
            'subject' => 'How to plan the general meeting',
            'message' => '<p>Start with the invitation four weeks ahead.</p>',
        ]);
        $forumgenerator->create_discussion($base + [
            'name' => 'Group only topic',
            'subject' => 'Group only topic',
            'message' => 'Only for one group',
            'groupid' => $group->id,
        ]);

        $course = get_course($course->id);
        $targetcm = get_coursemodule_from_id('label', $target->cmid, 0, false, MUST_EXIST);
        $importer = new class extends course_content_importer {
            /**
             * Expose generated files.
             *
             * @return array
             */
            public function files(): array {
                return $this->textfiles;
            }
        };
        $counts = $importer->import_course_content(
            $course,
            $targetcm,
            (object)['id' => 5150],
            [(int)$forum->cmid],
            false,
            [(int)$forum->cmid => $mode]
        );
        return [$counts, $importer->files(), (int)$forum->cmid, (int)$open->id, $USER];
    }

    /**
     * Reference mode: one overview document listing the discussion titles with links.
     */
    public function test_reference_mode_lists_titles(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$counts, $files, , $discussionid, $user] = $this->export_forum('reference');

        $this->assertSame(1, $counts['forums']);
        $this->assertCount(1, $files);
        $content = reset($files)['content'];
        $this->assertStringContainsString('How to plan the general meeting', $content);
        $this->assertStringContainsString('discuss.php?d=' . $discussionid, $content);
        $this->assertStringNotContainsString('Group only topic', $content);
        $this->assertStringNotContainsString('Start with the invitation', $content);
        $this->assertStringNotContainsString(fullname($user), $content);
    }

    /**
     * Complete mode: additionally one document per discussion with its opening post.
     */
    public function test_complete_mode_exports_each_discussion(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$counts, $files, $cmid, $discussionid, $user] = $this->export_forum('knowledge');

        $this->assertSame(1, $counts['forums']);
        $this->assertCount(2, $files);
        $key = forum_discussion_helper::FILEPATH . forum_discussion_helper::export_filename($cmid, $discussionid);
        $this->assertArrayHasKey($key, $files);
        $content = $files[$key]['content'];
        $this->assertStringContainsString('<h2>How to plan the general meeting</h2>', $content);
        $this->assertStringContainsString('Start with the invitation four weeks ahead.', $content);
        $this->assertStringContainsString('discuss.php?d=' . $discussionid, $content);
        $this->assertStringNotContainsString(fullname($user), $content);
        $this->assertStringNotContainsString('Group only topic', implode(' ', array_column($files, 'content')));
        $this->assertSame(
            ['cmid' => $cmid, 'discussionid' => $discussionid],
            forum_discussion_helper::parse_export_filename('/forums/', basename($key))
        );
    }
}
