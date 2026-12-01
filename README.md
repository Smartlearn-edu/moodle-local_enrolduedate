# Relative due dates (`local_enrolduedate`)

A Moodle local plugin that calculates personalised per-student activity dates (open/available, due/close/deadline, and cut-off dates) relative to each student's course enrolment or prerequisite activity progress, rather than fixed course-wide dates.

## Screenshots

### Automated Per-Student Due Dates
![Automated Per-Student Due Dates](images/1.png)

### Flexible Anchor Trigger Events
![Flexible Anchor Trigger Events](images/2.png)

### Smart Time-of-Day Snapping
![Smart Time-of-Day Snapping](images/3.png)

## Features

- **Flexible Anchor Triggers**
  - **Course enrolment**: Calculates deadlines from each student's enrolment timestamp using configurable course policies (`Earliest active enrolment, floored at course start date`, `Earliest active enrolment (exact)`, or `Most recent active enrolment`).
  - **Reference activity completed**: Starts the student's clock when a prerequisite activity is completed.
  - **Reference activity viewed**: Starts the student's clock when a prerequisite activity with view completion tracking is viewed.
- **Automatic Prerequisite Gating**: Optionally manages a `completion` availability restriction on the target assignment until the reference activity trigger is met.
- **Timezone-Aware Snapping**: Supports **End of day (23:59 in student timezone)** (with positive open delays snapped to 00:00) or **Exact time from anchor**.
- **Manual Override Protection**: Detects manual teacher edits or deletions to `{assign_overrides}` and locks those rows (`manual_locked`) so automatic syncs never overwrite manual accommodations. Teachers can unlock and reset individual rows from the course report.
- **Course Management & Status Report**: Provides a dedicated **Relative due dates** page in course navigation showing configured rules, filterable per-student anchor/open/due/cut-off dates, sync statuses, and one-click recalculation.
- **Unlock Notifications**: Sends Moodle notifications (`duedateunlocked` message provider via popup, email, and mobile airnotifier) when completing or viewing a prerequisite activity unlocks a personalised assignment schedule.
- **Scalable Synchronization**: Syncs inline for small courses and automatically dispatches adhoc background tasks (`\local_enrolduedate\task\sync_rule_adhoc`) when eligible student counts exceed the configured threshold, backed by an hourly reconciliation task (`\local_enrolduedate\task\reconcile_scheduled`).
- **Backup & Restore**: Full Moodle 2 course/module backup and restore support, including `refcmid` remapping and optional user tracking data restore.
- **GDPR / Privacy API**: Implements `\core_privacy\local\metadata\provider`, `\core_privacy\local\request\core_userlist_provider`, and `\core_privacy\local\request\plugin\provider`.
- **Moodle 5.x Grade Penalty Support**: Preserves late submission grade penalty settings when fixed assignment dates are cleared.

## Requirements

- **Moodle**: 4.1 LTS – 5.2 (`$plugin->requires = 2022112800`, `$plugin->supported = [401, 502]`)
- **PHP**: 8.0+ (tested on PHP 8.4)
- **Supported Activity Modules**:
  - Assignment (`mod_assign`, excluding team/group submissions) — `allowsubmissionsfromdate`, `duedate`, `cutoffdate`
  - Quiz (`mod_quiz`) — `timeopen`, `timeclose`
  - Lesson (`mod_lesson`) — `available`, `deadline`

## Installation

### From the Moodle Plugins Directory or ZIP
1. Download the plugin ZIP archive.
2. In Moodle, navigate to **Site administration → Plugins → Install plugins**.
3. Upload the ZIP file and follow the on-screen upgrade prompts.

### Using Git
Clone the repository into your Moodle `local/enrolduedate` directory:

```bash
git clone https://github.com/Smartlearn-edu/moodle-local_enrolduedate.git local/enrolduedate
```

Then visit **Site administration → Notifications** (or run `php admin/cli/upgrade.php`) to complete the installation.

## Configuration

### Site Administration
Navigate to **Site administration → Plugins → Local plugins → Relative due dates** (`local_enrolduedate`):
- **Default course enrolment anchor** (`defaultenrolanchormode`): Default strategy for courses without an explicit course-level setting.
- **Default time-of-day snapping** (`defaultsnapmode`): Default snapping mode preselected on new assignment rules.
- **Inline sync student threshold** (`syncthreshold`, default `30`): Maximum number of eligible students synced inline on save; larger courses queue an adhoc task.
- **Send due date unlocked notifications** (`enablenotifications`, default enabled): Controls student notifications when activity triggers unlock dates.

### Course-Level Settings & Report
Open any course and select **Relative due dates** from the course navigation menu:
- Configure the **Course enrolment anchor policy** and optionally trigger immediate recalculation.
- View all configured assignment rules, broken-reference alerts, and the paginated **Student schedule status** table.

### Per-Assignment Configuration
Edit an assignment's settings and expand the **Relative due dates** section:
- Check **Enable relative due dates** (automatically clears fixed assignment dates).
- Choose the **Anchor trigger event**, optional **Reference activity**, **Allow submissions from offset**, **Due date offset**, **Cut-off date offset**, and **Time-of-day snapping**.

## Capabilities

- `local/enrolduedate:manage` (`editingteacher`, `manager`): Configure relative due dates, course anchor policies, recalculate rules, and unlock manual overrides.
- `local/enrolduedate:viewreport` (`teacher`, `editingteacher`, `manager`): View the course relative due dates status report.

## Scheduled & Adhoc Tasks

- `\local_enrolduedate\task\reconcile_scheduled`: Runs hourly (`minute = 15`) to reconcile active rules, catch bulk completions or expired enrolments, and flag broken reference activities.
- `\local_enrolduedate\task\sync_rule_adhoc`: Background task queued when rule synchronization exceeds `syncthreshold` or after module restore.

## Privacy

`local_enrolduedate` stores course anchor preferences (`local_enrolduedate_course`), activity rules (`local_enrolduedate_rule`), and per-student computed schedule tracking (`local_enrolduedate_applied`). All tables implement Moodle's Privacy API for data discovery, export, and deletion.

## License

This program is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version. See [LICENSE](LICENSE) for details.
