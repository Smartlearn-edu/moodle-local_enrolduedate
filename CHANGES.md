# Changelog

All notable changes to `local_enrolduedate` will be documented in this file.

## [1.0.0] - 2026-11-14

### Added
- Initial stable release of **Relative due dates (`local_enrolduedate`)** for Moodle 4.1 LTS – 5.2.
- Per-activity relative due date rules for **Assignment (`mod_assign`)**, **Quiz (`mod_quiz`)**, and **Lesson (`mod_lesson`)** with `enrolment`, `activity_completed`, and `activity_viewed` triggers.
- Course-level enrolment anchor policies (`earliest_floored`, `earliest_raw`, `latest_raw`) and timezone-aware snapping (`endofday`, `exact`).
- Manual override conflict detection, lock preservation, and teacher unlock workflow.
- Course management & student schedule status dashboard (`index.php` and `course_overview` template).
- Student unlock notifications (`duedateunlocked` message provider).
- Event observers, hourly reconciliation scheduled task, and adhoc background sync task for large courses.
- Moodle 2 backup/restore support with `refcmid` remapping and GDPR Privacy API implementation.
- PHPUnit test suite covering `anchor_resolver`, `calculator`, `sync_manager`, and `backup_restore`.
