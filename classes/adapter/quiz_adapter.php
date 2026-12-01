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
 * Adapter implementing per-student user overrides for mod_quiz.
 *
 * @package    local_enrolduedate
 * @copyright  2025 Mohammad Nabil <mohammad@smartlearn.education>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quiz_adapter implements activity_adapter {
    /**
     * Returns the module name handled by this adapter.
     *
     * @return string
     */
    public function get_modname(): string {
        return 'quiz';
    }

    /**
     * Quizzes use timeopen and timeclose without a separate cut-off date.
     *
     * @return bool
     */
    public function supports_cutoff_date(): bool {
        return false;
    }

    /**
     * Returns fixed date fields on {quiz} and mod_quiz_mod_form.
     *
     * @return string[]
     */
    public function get_fixed_date_fields(): array {
        return ['timeopen', 'timeclose'];
    }

    /**
     * Checks whether the quiz instance supports per-student relative due dates.
     *
     * @param stdClass $cm Course module record.
     * @param stdClass|null $instance Optional preloaded quiz record.
     * @return bool
     */
    public function supports_relative_due_dates(stdClass $cm, ?stdClass $instance = null): bool {
        return true;
    }

    /**
     * Returns eligible enrolled students holding mod/quiz:attempt capability.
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
        $capusers = get_users_by_capability($cmcontext, 'mod/quiz:attempt', $fields, 'u.id ASC', '', '', '', '', false);
        if (empty($capusers)) {
            return [];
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
            if (isset($activemap[$uid])) {
                $eligible[$uid] = $user;
            }
        }
        return $eligible;
    }

    /**
     * Checks whether a single user is eligible for relative quiz overrides.
     *
     * @param stdClass $cm Course module record.
     * @param int $userid User ID.
     * @return bool
     */
    public function is_user_eligible(stdClass $cm, int $userid): bool {
        $cmcontext = \context_module::instance((int)$cm->id);
        if (!has_capability('mod/quiz:attempt', $cmcontext, $userid, false)) {
            return false;
        }
        return anchor_resolver::has_any_active_enrolment((int)$cm->course, $userid);
    }

    /**
     * Zeroes out fixed quiz open and close dates and updates calendar events.
     *
     * @param stdClass $cm Course module record.
     * @param stdClass|null $formdata Optional submitted form data object.
     * @return void
     */
    public function clear_base_dates(stdClass $cm, ?stdClass $formdata = null): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/lib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $quiz = $DB->get_record('quiz', ['id' => (int)$cm->instance], '*', MUST_EXIST);
        $update = (object)[
            'id' => $quiz->id,
            'timeopen' => 0,
            'timeclose' => 0,
            'timemodified' => time(),
        ];
        $DB->update_record('quiz', $update);

        $quiz->timeopen = 0;
        $quiz->timeclose = 0;
        quiz_update_open_attempts(['quizid' => $quiz->id]);
        quiz_update_events($quiz);
    }

    /**
     * Fetches existing user overrides in {quiz_overrides} keyed by userid.
     *
     * @param int $instanceid Quiz ID.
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
                  FROM {quiz_overrides}
                 WHERE quiz = :quizid
                   AND userid {$insql}";
        $params = array_merge($inparams, ['quizid' => $instanceid]);
        $records = $DB->get_records_sql($sql, $params);

        $byuser = [];
        foreach ($records as $record) {
            $byuser[(int)$record->userid] = $record;
        }
        return $byuser;
    }

    /**
     * Fetches a single {quiz_overrides} row by primary ID.
     *
     * @param int $overrideid Override ID.
     * @return stdClass|null
     */
    public function get_override_by_id(int $overrideid): ?stdClass {
        global $DB;
        $record = $DB->get_record('quiz_overrides', ['id' => $overrideid]);
        return $record ?: null;
    }

    /**
     * Checks whether a {quiz_overrides} row matches the applied tracking record.
     *
     * @param stdClass $override Override record.
     * @param stdClass $applied Applied tracking record.
     * @return bool
     */
    public function override_matches_applied(stdClass $override, stdClass $applied): bool {
        return assign_adapter::same_nullable_int(
            $override->timeopen,
            $applied->computedopen !== null ? (int)$applied->computedopen : null
        )
            && assign_adapter::same_nullable_int(
                $override->timeclose,
                $applied->computeddue !== null ? (int)$applied->computeddue : null
            );
    }

    /**
     * Creates or updates one user override in {quiz_overrides}.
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
        require_once($CFG->dirroot . '/mod/quiz/lib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $quizid = (int)$cm->instance;
        $cmcontext = \context_module::instance((int)$cm->id);

        $existing = null;
        if ($existingoverrideid !== null) {
            $existing = $this->get_override_by_id($existingoverrideid);
        }
        if (!$existing) {
            $existing = $DB->get_record('quiz_overrides', [
                'quiz' => $quizid,
                'userid' => $userid,
            ]) ?: null;
        }

        $targetopen = $dates->open !== null ? (int)$dates->open : null;
        $targetdue = (int)$dates->due;

        if (
            $existing &&
            assign_adapter::same_nullable_int($existing->timeopen, $targetopen) &&
            assign_adapter::same_nullable_int($existing->timeclose, $targetdue)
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
            $quizid,
            $cmcontext,
            $userid,
            $existing,
            $targetopen,
            $targetdue,
            $updateevents
        ): stdClass {
            $record = (object)[
                'quiz' => $quizid,
                'groupid' => null,
                'userid' => $userid,
                'timeopen' => $targetopen,
                'timeclose' => $targetdue,
                'timelimit' => $existing->timelimit ?? null,
                'attempts' => $existing->attempts ?? null,
                'password' => $existing->password ?? null,
            ];

            if ($existing) {
                $record->id = (int)$existing->id;
                $DB->update_record('quiz_overrides', $record);
                $eventclass = \mod_quiz\event\user_override_updated::class;
            } else {
                $record->id = (int)$DB->insert_record('quiz_overrides', $record);
                $eventclass = \mod_quiz\event\user_override_created::class;
            }

            if (class_exists(\mod_quiz\local\quiz_overrides_cache_manager::class)) {
                \mod_quiz\local\quiz_overrides_cache_manager::purge_for_user($quizid, $userid);
            } else {
                \cache::make('mod_quiz', 'overrides')->delete("{$quizid}_u_{$userid}");
            }

            $eventclass::create([
                'context' => $cmcontext,
                'objectid' => $record->id,
                'relateduserid' => $userid,
                'other' => ['quizid' => $quizid],
            ])->trigger();

            quiz_update_open_attempts(['quizid' => $quizid]);

            if ($updateevents) {
                $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
                quiz_update_events($quiz, $record);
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
     * Deletes a plugin-generated user override from {quiz_overrides}.
     *
     * @param stdClass $cm Course module record.
     * @param stdClass $course Course record.
     * @param int $overrideid Override ID to delete.
     * @param bool $updateevents Unused; core override deletion handles calendar cleanup.
     * @return void
     */
    public function delete_user_override(stdClass $cm, stdClass $course, int $overrideid, bool $updateevents = true): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/lib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $override = $DB->get_record('quiz_overrides', ['id' => $overrideid]);
        if (!$override) {
            return;
        }
        $quiz = $DB->get_record('quiz', ['id' => (int)$cm->instance]);
        if (!$quiz) {
            return;
        }

        $cmcontext = \context_module::instance((int)$cm->id);
        sync_manager::run_as_internal(function () use ($cm, $cmcontext, $quiz, $override, $overrideid): void {
            if (class_exists(\mod_quiz\local\override_manager::class)) {
                $quiz->cmid = (int)$cm->id;
                $manager = new \mod_quiz\local\override_manager($quiz, $cmcontext);
                $manager->delete_overrides([$override], true);
            } else {
                quiz_delete_override($quiz, $overrideid, true);
            }
        });
    }

    /**
     * Reconciles all calendar action events for this quiz in a single pass.
     *
     * @param stdClass $cm Course module record.
     * @param stdClass $course Course record.
     * @return void
     */
    public function reconcile_events(stdClass $cm, stdClass $course): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/lib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $quiz = $DB->get_record('quiz', ['id' => (int)$cm->instance]);
        if ($quiz) {
            quiz_update_open_attempts(['quizid' => $quiz->id]);
            quiz_update_events($quiz);
        }
    }

    /**
     * Returns the formatted quiz display name.
     *
     * @param stdClass $cm Course module record.
     * @return string
     */
    public function get_activity_name(stdClass $cm): string {
        global $DB;
        $name = $DB->get_field('quiz', 'name', ['id' => (int)$cm->instance]);
        return format_string((string)$name, true);
    }
}
