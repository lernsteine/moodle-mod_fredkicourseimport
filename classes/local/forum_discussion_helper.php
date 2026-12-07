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
 * Forum discussions transferred to FredKI.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_fredkicourseimport\local;

/**
 * Selects forum discussions for FredKI and builds their stable file identity and links.
 *
 * Only discussions for all participants are used: discussions of a single group, and
 * discussions outside their display period, are never transferred. Author names are
 * never transferred.
 *
 * @package    mod_fredkicourseimport
 * @copyright  2026 lernsteine.com
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class forum_discussion_helper {
    /** @var string Generated file path used for forum exports. */
    public const FILEPATH = '/forums/';

    /**
     * Discussions for all participants with their opening post, newest activity first.
     *
     * @param int $forumid Forum instance id.
     * @param int|null $now Current time.
     * @return \stdClass[] Records with id, subject, message and messageformat.
     */
    public static function get_discussions(int $forumid, ?int $now = null): array {
        global $DB;
        $now = $now ?? time();
        $sql = "SELECT d.id, COALESCE(p.subject, d.name) AS subject, p.message, p.messageformat
                  FROM {forum_discussions} d
             LEFT JOIN {forum_posts} p ON p.id = d.firstpost
                 WHERE d.forum = :forumid
                   AND d.groupid = :allgroups
                   AND d.timestart <= :now1
                   AND (d.timeend = 0 OR d.timeend >= :now2)
              ORDER BY d.timemodified DESC, d.id DESC";
        return array_values($DB->get_records_sql($sql, [
            'forumid' => $forumid,
            'allgroups' => -1,
            'now1' => $now,
            'now2' => $now,
        ]));
    }

    /**
     * Generated filename for one discussion.
     *
     * @param int $cmid Forum course module id.
     * @param int $discussionid Discussion id.
     * @return string
     */
    public static function export_filename(int $cmid, int $discussionid): string {
        if ($cmid <= 0 || $discussionid <= 0) {
            throw new \coding_exception('Forum course module and discussion ids must be positive.');
        }
        return 'cm' . $cmid . '-forum-d' . $discussionid . '.html';
    }

    /**
     * Parse a generated discussion filename.
     *
     * @param string $filepath Generated file path.
     * @param string $filename Generated file name.
     * @return array|null Array with keys cmid and discussionid, or null if this is no discussion export.
     */
    public static function parse_export_filename(string $filepath, string $filename): ?array {
        if (
            $filepath !== self::FILEPATH ||
                !preg_match('/^cm([1-9][0-9]*)-forum-d([1-9][0-9]*)\.html$/D', $filename, $parts)
        ) {
            return null;
        }
        return ['cmid' => (int)$parts[1], 'discussionid' => (int)$parts[2]];
    }

    /**
     * Direct Moodle link to one discussion.
     *
     * @param int $discussionid Discussion id.
     * @return string
     */
    public static function direct_url(int $discussionid): string {
        if ($discussionid <= 0) {
            throw new \coding_exception('Discussion id must be positive.');
        }
        return (new \moodle_url('/mod/forum/discuss.php', ['d' => $discussionid]))->out(false);
    }
}
