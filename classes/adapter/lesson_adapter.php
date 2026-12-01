<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_enrolduedate\adapter;

use local_enrolduedate\local\anchor_resolver;
use local_enrolduedate\local\sync_manager;
use stdClass;

/**
 * Adapter implementing per-student user overrides for mod_lesson.
 *
 * @package    local_enrolduedate
 * @copyright  2025 Mohammad Nabil <mohammad@smartlearn.education>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lesson_adapter implements activity_adapter {
    /**
     * Returns the module name handled by this adapter.
     *
     * @return string
     */
    public function get_modname(): string {
        return 'lesson';
    }

    /**
     * Lessons use available and deadline without a separate cut-off date.
     *
     * @return bool
     */
    public function supports_cutoff_date(): bool {
        return false;
    }

    /**
     * Returns fixed date fields on {lesson} and mod_lesson_mod_form.
     *
     * @return string[]
     */
    public function get_fixed_date_fields(): array {
        return ['available', 'deadline'];
    }

    /**
     * Checks whether the lesson instance supports per-student relative due dates.
     *
     * @param stdClass $cm Course module record.
     * @param stdClass|null $instance Optional preloaded lesson record.
     * @return bool
     */
    public function supports_relative_due_dates(stdClass $cm, ?stdClass $instance = null): bool {
        return true;
    }

    /**
     * Returns eligible enrolled students (holding mod/lesson:view and not mod/lesson:manage).
     *
     * @param stdClass $cm Course module record.
     * @param stdClass $course Course record.
     * @return array<int, stdClass> User records keyed by userid.
     */
    public function get_eligible_users(stdClass $cm, stdClass $course): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/enrollib.php');

        $cmcontext = \context_module::instance((int)$cm->id);
        $fields = 'u.id, u.timezone, u.firstname, u.lastname, u.email, u.mailformat, u.lang';
        $capusers = get_users_by_capability($cmcontext, 'mod/lesson:view', $fields, 'u.id ASC', '', '', '', '', false);
        if (empty($capusers)) {
            return [];
        }

        $managers = get_users_by_capability($cmcontext, 'mod/lesson:manage', 'u.id', '', '', '', '', '', false);
        $managermap = [];
        foreach ($managers as $manager) {
            $managermap[(int)$manager->id] = true;
        }

        $now = time();
        $sql = "SELECT DISTINCT ue.userid
                  FROM {user_enrolments} ue
                  JOIN {enrol} e ON e.id = ue.enrolid
                 WHERE e.courseid = :courseid
                   AND e.status = :enrolenabled
                   AND ue.status = :useractive
                   AND (ue.timeend = 0 OR ue.timeend > :now)";
        $activeids = $DB->get_fieldset_sql($sql, [
            'courseid' => (int)$course->id,
            'enrolenabled' => ENROL_INSTANCE_ENABLED,
            'useractive' => ENROL_USER_ACTIVE,
            'now' => $now,
        ]);
        if (empty($activeids)) {
            return [];
        }

        $activemap = array_flip(array_map('intval', $activeids));
        $eligible = [];
        foreach ($capusers as $user) {
            $uid = (int)$user->id;
            if (isset($activemap[$uid]) && !isset($managermap[$uid])) {
                $eligible[$uid] = $user;
            }
        }
        return $eligible;
    }

    /**
     * Checks whether a single user is eligible for relative lesson overrides.
     *
     * @param stdClass $cm Course module record.
     * @param int $userid User ID.
     * @return bool
     */
    public function is_user_eligible(stdClass $cm, int $userid): bool {
        $cmcontext = \context_module::instance((int)$cm->id);
        if (!has_capability('mod/lesson:view', $cmcontext, $userid, false)) {
            return false;
        }
        if (has_capability('mod/lesson:manage', $cmcontext, $userid, false)) {
            return false;
        }
        return anchor_resolver::has_any_active_enrolment((int)$cm->course, $userid);
    }

    /**
     * Zeroes out fixed lesson available and deadline dates and updates calendar events.
     *
     * @param stdClass $cm Course module record.
     * @param stdClass|null $formdata Optional submitted form data object.
     * @return void
     */
    public function clear_base_dates(stdClass $cm, ?stdClass $formdata = null): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/lesson/lib.php');

        $lessonrecord = $DB->get_record('lesson', ['id' => (int)$cm->instance], '*', MUST_EXIST);
        $update = (object)[
            'id' => $lessonrecord->id,
            'available' => 0,
            'deadline' => 0,
            'timemodified' => time(),
        ];
        $DB->update_record('lesson', $update);

        $lessonrecord->available = 0;
        $lessonrecord->deadline = 0;
        lesson_update_events($lessonrecord);
    }

    /**
     * Fetches existing user overrides in {lesson_overrides} keyed by userid.
     *
     * @param int $instanceid Lesson ID.
     * @param int[] $userids Student user IDs.
     * @return array<int, stdClass>
     */
    public function get_overrides_by_users(int $instanceid, array $userids): array {
        global $DB;
        $userids = array_values(array_unique(array_map('intval', $userids)));
        if (empty($userids)) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'uid');
        $sql = "SELECT *
                  FROM {lesson_overrides}
                 WHERE lessonid = :lessonid
                   AND userid {$insql}";
        $params = array_merge($inparams, ['lessonid' => $instanceid]);
        $records = $DB->get_records_sql($sql, $params);

        $byuser = [];
        foreach ($records as $record) {
            $byuser[(int)$record->userid] = $record;
        }
        return $byuser;
    }

    /**
     * Fetches a single {lesson_overrides} row by primary ID.
     *
     * @param int $overrideid Override ID.
     * @return stdClass|null
     */
    public function get_override_by_id(int $overrideid): ?stdClass {
        global $DB;
        $record = $DB->get_record('lesson_overrides', ['id' => $overrideid]);
        return $record ?: null;
    }

    /**
     * Checks whether a {lesson_overrides} row matches the applied tracking record.
     *
     * @param stdClass $override Override record.
     * @param stdClass $applied Applied tracking record.
     * @return bool
     */
    public function override_matches_applied(stdClass $override, stdClass $applied): bool {
        return assign_adapter::same_nullable_int(
            $override->available,
            $applied->computedopen !== null ? (int)$applied->computedopen : null
        )
            && assign_adapter::same_nullable_int(
                $override->deadline,
                $applied->computeddue !== null ? (int)$applied->computeddue : null
            );
    }

    /**
     * Creates or updates one user override in {lesson_overrides}.
     *
     * @param stdClass $cm Course module record.
     * @param stdClass $course Course record.
     * @param int $userid Student user ID.
     * @param stdClass $dates Object with open (?int), due (int), cutoff (?int).
     * @param int|null $existingoverrideid Existing override ID if present.
     * @param bool $updateevents Whether to run single-override calendar event sync immediately.
     * @return stdClass
     */
    public function apply_user_override(
        stdClass $cm,
        stdClass $course,
        int $userid,
        stdClass $dates,
        ?int $existingoverrideid = null,
        bool $updateevents = true
    ): stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/lesson/lib.php');

        $lessonid = (int)$cm->instance;
        $cmcontext = \context_module::instance((int)$cm->id);

        $existing = null;
        if ($existingoverrideid !== null) {
            $existing = $this->get_override_by_id($existingoverrideid);
        }
        if (!$existing) {
            $existing = $DB->get_record('lesson_overrides', [
                'lessonid' => $lessonid,
                'userid' => $userid,
            ]) ?: null;
        }

        $targetopen = $dates->open !== null ? (int)$dates->open : null;
        $targetdue = (int)$dates->due;

        if (
            $existing &&
            assign_adapter::same_nullable_int($existing->available, $targetopen) &&
            assign_adapter::same_nullable_int($existing->deadline, $targetdue)
        ) {
            return (object)[
                'id' => (int)$existing->id,
                'open' => $targetopen,
                'due' => $targetdue,
                'cutoff' => null,
                'changed' => false,
            ];
        }

        $override = sync_manager::run_as_internal(function () use (
            $DB,
            $lessonid,
            $cmcontext,
            $userid,
            $existing,
            $targetopen,
            $targetdue,
            $updateevents
        ): stdClass {
            $record = (object)[
                'lessonid' => $lessonid,
                'groupid' => null,
                'userid' => $userid,
                'available' => $targetopen,
                'deadline' => $targetdue,
                'timelimit' => $existing->timelimit ?? null,
                'review' => $existing->review ?? null,
                'maxattempts' => $existing->maxattempts ?? null,
                'retake' => $existing->retake ?? null,
                'password' => $existing->password ?? null,
            ];

            if ($existing) {
                $record->id = (int)$existing->id;
                $DB->update_record('lesson_overrides', $record);
                $eventclass = \mod_lesson\event\user_override_updated::class;
            } else {
                $record->id = (int)$DB->insert_record('lesson_overrides', $record);
                $eventclass = \mod_lesson\event\user_override_created::class;
            }

            \cache::make('mod_lesson', 'overrides')->delete("{$lessonid}_u_{$userid}");

            $eventclass::create([
                'context' => $cmcontext,
                'objectid' => $record->id,
                'relateduserid' => $userid,
                'other' => ['lessonid' => $lessonid],
            ])->trigger();

            if ($updateevents) {
                $lessonrecord = $DB->get_record('lesson', ['id' => $lessonid], '*', MUST_EXIST);
                lesson_update_events($lessonrecord, $record);
            }

            return $record;
        });

        return (object)[
            'id' => (int)$override->id,
            'open' => $targetopen,
            'due' => $targetdue,
            'cutoff' => null,
            'changed' => true,
        ];
    }

    /**
     * Deletes a plugin-generated user override from {lesson_overrides}.
     *
     * @param stdClass $cm Course module record.
     * @param stdClass $course Course record.
     * @param int $overrideid Override ID to delete.
     * @param bool $updateevents Unused; core override deletion handles calendar cleanup.
     * @return void
     */
    public function delete_user_override(stdClass $cm, stdClass $course, int $overrideid, bool $updateevents = true): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');

        if (!$DB->record_exists('lesson_overrides', ['id' => $overrideid])) {
            return;
        }
        $lessonrecord = $DB->get_record('lesson', ['id' => (int)$cm->instance]);
        if (!$lessonrecord) {
            return;
        }

        sync_manager::run_as_internal(function () use ($lessonrecord, $cm, $course, $overrideid): void {
            $lesson = new \lesson($lessonrecord, $cm, $course);
            $lesson->delete_override($overrideid);
        });
    }

    /**
     * Reconciles all calendar action events for this lesson in a single pass.
     *
     * @param stdClass $cm Course module record.
     * @param stdClass $course Course record.
     * @return void
     */
    public function reconcile_events(stdClass $cm, stdClass $course): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/lesson/lib.php');

        $lessonrecord = $DB->get_record('lesson', ['id' => (int)$cm->instance]);
        if ($lessonrecord) {
            lesson_update_events($lessonrecord);
        }
    }

    /**
     * Returns the formatted lesson display name.
     *
     * @param stdClass $cm Course module record.
     * @return string
     */
    public function get_activity_name(stdClass $cm): string {
        global $DB;
        $name = $DB->get_field('lesson', 'name', ['id' => (int)$cm->instance]);
        return format_string((string)$name, true);
    }
}
