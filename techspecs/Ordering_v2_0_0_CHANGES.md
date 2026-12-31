# MFSD Ordering 2.0.0 — pacing gate (build list #27)

Spec: `handovers/specs-2026-10-23/COURSE_6_WEEKS_TechSpec_v1_5_0.md`, section 3.

## New capability
Tasks unlock on a weekly pace from each child's Monday start date (catch-up allowed, no running ahead). Off until a course's **Pacing** box is ticked in Course Manager, so deploying changes nothing.

## Files
- `includes/class-mfsd-pacing.php` — pure rules (no WordPress): effective days (NULL = same as the row before; first row 0; inactive rows pass their day on), default Mon/Wed/Sat schedule, unlock time in the site time zone with calendar days (BST-safe), Monday rules, course week, lock decision, locked-message target, migration column diff, out-of-order check, planned-order parser.
- `includes/pacing-api.php` — DB layer and public API.
- `mfsd-ordering.php` — version 2.0.0; `mfsd_get_task_status()` now uses the lock; new locked message.
- `tests/` — `php tests/run.php` (109 tests: pure rules, plus the real plugin loaded into a fake WordPress so status, lock and locked message run end to end).

## Schema (3.1)
Columns are added with SHOW COLUMNS + ALTER inside `mfsd_install_ordering_tables()`, which runs on `plugins_loaded` for any request when the version changes (the Deployer never runs activation hooks). Idempotent.
- `wp_mfsd_courses`: `length_weeks` (6), `pacing_enabled` (0), `unlock_time` ('07:00:00').
- `wp_mfsd_task_order`: `unlock_day` (NULL), `page_url` (NULL).
- `wp_mfsd_enrolments`: `start_date`, `pacing_override` ('none'|'off'), `override_parent_id`, `override_note`, `override_by`, `override_at`.
- New table `wp_mfsd_enrolment_log` (enrol, start-date changes, test family on/off).
- Option `mfsd_ordering_schema_ok` = '2.0.0' only when every column is confirmed. Until then pacing is off (never "no start date").
- A failed migration is retried by `mfsd_ordering_maybe_upgrade()` (plugins_loaded) at most every 10 minutes, so it can't stay stuck until the next version and can't run on every request.
- Concurrent first requests: the losing ALTER's "Duplicate column" error is suppressed.

## Rules (3.3)
- Paced only when the **student ID passed in** has the `student` role (never the logged-in user), the course has pacing on, and the enrolment isn't a test family.
- Locked = earlier task not complete, or (paced) before the unlock time, or (paced) no enrolment / no start date. Still returns `'locked'`; in-progress and completed tasks never re-lock.
- Locked message: names the child's first unfinished task; if that task is waiting for its date, gives the date ("opens on Wednesday 14 January at 7am"); no start date → "ask your parent to get in touch".

## Performance with pacing off (review)
A status check is the same 4 queries as 1.6.0 territory: task row, progress row, course row (cached per request), order count. The pacing context (enrolment, user, task days) is only read when the course has pacing on. The locked message works out unlock times from one context instead of a lookup per task.

## Public API (new)
- `mfsd_get_task_lock( $student_id, $slug )` → `['reason' => null|'no_start_date'|'sequence'|'schedule', 'unlock_at']`
- `mfsd_get_task_unlock_at( $student_id, $slug )`
- `mfsd_get_course_week( $student_id, $course_id )` (calendar week; 0 before start; capped at length)
- `mfsd_enrol_student( $student_id, $course_id, $monday )` — refuses re-enrol, non-Monday, non-student.
- `mfsd_set_start_date( ... )` — admin only, logged. `mfsd_preview_start_date_change( ... )` for the confirm step.
- `mfsd_set_pacing_override( $student_id, $course_id, 'off'|'none', $parent_id, $note )` — admin only, logged. `mfsd_is_test_family_child( $student_id )`.
- `mfsd_ordering_pacing_check( $course_id, $planned_slugs = null )`, `mfsd_apply_task_plan()`, `mfsd_apply_default_schedule()` (HP Debate left NULL; filter `mfsd_ordering_same_day_as_previous`).
- `mfsd_ordering_students_missing_start( $course_id )`; daily cron `mfsd_ordering_daily` emails the admin about new ones.
- `mfsd_ordering_locked_message( $slug, $student_id = 0 )` — optional second argument.
- Filter `mfsd_ordering_now` (a DateTimeImmutable) — lets QA test a future date.
- `mfsd_preview_start_date_change()` only lists tasks the order rule would let through.

## Not in this plugin (later steps)
HP Debate checking its own lock (and its section 7 test), week-free page URLs in each plugin, parent emails (mfsd-notifications).

## Tests and mbstring
The tests define an `mb_substr` fallback if PHP has no mbstring. WordPress supplies its own on the site.

# 2.1.0 — week-free page addresses (#27 step 3, batch 1)
- `mfsd_get_task_page_url( $slug, $fallback_path = '', $student_id = 0 )`, `mfsd_get_task_page_urls()`.
- Moved pages: `post_updated` remembers a page's (and its child pages') old address in `mfsd_ordering_moved_pages`, updates any Task Order page address that pointed at it, and `template_redirect` 301s the old address (query kept) on a 404.
- `mfsd_get_task_page_urls()`: active rows only, cached per request.
- `includes/class-mfsd-page-moves.php` (pure, tested), `includes/page-urls.php`. Tests: 147 (redirect: 404 only, query kept, unpublished target, address in use again).
