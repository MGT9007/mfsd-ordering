<?php
/**
 * Plugin Name: MFSD Ordering Utility
 * Description: Shared course ordering, task sequencing and student progress utility for all MFSD plugins.
 * Version:     2.1.0
 * Author:      s47d
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'MFSD_ORDERING_VERSION', '2.1.0' );

require_once __DIR__ . '/includes/class-mfsd-pacing.php';
require_once __DIR__ . '/includes/pacing-api.php';
require_once __DIR__ . '/includes/class-mfsd-page-moves.php';
require_once __DIR__ . '/includes/page-urls.php';

// ─────────────────────────────────────────────
// ACTIVATION & DB VERSIONING
// ─────────────────────────────────────────────

register_activation_hook( __FILE__, 'mfsd_ordering_activate' );

function mfsd_ordering_activate() {
    mfsd_install_ordering_tables();
}

// Re-run on update if DB version has changed
// 2.0.0: a failed column migration is also retried (throttled), see mfsd_ordering_maybe_upgrade().
add_action( 'plugins_loaded', 'mfsd_ordering_maybe_upgrade' );

// ─────────────────────────────────────────────
// TABLE INSTALLATION
// ─────────────────────────────────────────────

function mfsd_install_ordering_tables() {
    global $wpdb;
    $c = $wpdb->get_charset_collate();
    if ( ! function_exists( 'dbDelta' ) ) require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    // Courses
    dbDelta( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mfsd_courses (
        id            INT UNSIGNED     AUTO_INCREMENT PRIMARY KEY,
        course_name   VARCHAR(255)     NOT NULL,
        course_slug   VARCHAR(100)     NOT NULL,
        active        TINYINT(1)       NOT NULL DEFAULT 1,
        created_at    DATETIME         DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_course_slug (course_slug)
    ) $c;" );

    // Task ordering — sequence_order is the single universal sort key across all weeks
    dbDelta( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mfsd_task_order (
        id             INT UNSIGNED     AUTO_INCREMENT PRIMARY KEY,
        course_id      INT UNSIGNED     NOT NULL,
        week           TINYINT UNSIGNED NOT NULL DEFAULT 1,
        task_no        TINYINT UNSIGNED NOT NULL DEFAULT 1,
        sequence_order SMALLINT UNSIGNED NOT NULL DEFAULT 1,
        task_slug      VARCHAR(100)     NOT NULL,
        display_name   VARCHAR(255)     NOT NULL,
        active         TINYINT(1)       NOT NULL DEFAULT 1,
        badge_slug             VARCHAR(50)        NULL,
        badge_image            VARCHAR(500)       NULL,
        coin_value             SMALLINT UNSIGNED  NOT NULL DEFAULT 10,
        is_rag                 TINYINT(1)         NOT NULL DEFAULT 0,
        counts_for_week_badge  TINYINT(1)         NOT NULL DEFAULT 1,
        shimmer_enabled        TINYINT(1)         NOT NULL DEFAULT 0,
        shimmer_interval       SMALLINT UNSIGNED  NOT NULL DEFAULT 5,
        INDEX idx_course_seq  (course_id, sequence_order),
        INDEX idx_task_slug   (task_slug)
    ) $c;" );

    // Week titles per course — replaces the hardcoded WEEK_CONFIG labels in mfsd-quest-log
    dbDelta( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mfsd_course_weeks (
        id          INT UNSIGNED     AUTO_INCREMENT PRIMARY KEY,
        course_id   INT UNSIGNED     NOT NULL,
        week        TINYINT UNSIGNED NOT NULL,
        title       VARCHAR(255)     NOT NULL,
        UNIQUE KEY uq_course_week (course_id, week)
    ) $c;" );

    // Per-student task progress — the single source of truth for the gate checks
    dbDelta( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mfsd_task_progress (
        id             INT UNSIGNED     AUTO_INCREMENT PRIMARY KEY,
        student_id     BIGINT UNSIGNED  NOT NULL,
        course_id      INT UNSIGNED     NOT NULL,
        task_slug      VARCHAR(100)     NOT NULL,
        status         ENUM('available','in_progress','completed') NOT NULL DEFAULT 'available',
        started_date   DATETIME         NULL,
        completed_date DATETIME         NULL,
        UNIQUE KEY uq_progress        (student_id, course_id, task_slug),
        INDEX  idx_student_course     (student_id, course_id)
    ) $c;" );

    // Enrolments — reserved for Parent Portal / Student Portal queries.
    // Not used for access control (ProfilePress handles that).
    dbDelta( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mfsd_enrolments (
        id            INT UNSIGNED     AUTO_INCREMENT PRIMARY KEY,
        student_id    BIGINT UNSIGNED  NOT NULL,
        course_id     INT UNSIGNED     NOT NULL,
        enrolled_date DATETIME         DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_enrolment (student_id, course_id)
    ) $c;" );

    // 2.0.0 — pacing columns. dbDelta can't add columns to tables created with
    // CREATE TABLE IF NOT EXISTS, so they are added here with SHOW COLUMNS + ALTER.
    // This runs on plugins_loaded for any request after an update (Deployer never
    // runs activation hooks), before the version option is written.
    mfsd_ordering_install_log_table();
    mfsd_ordering_migrate_columns();

    update_option( 'mfsd_ordering_db_version', MFSD_ORDERING_VERSION );
}

// ─────────────────────────────────────────────
// INTERNAL HELPERS
// ─────────────────────────────────────────────

/**
 * Fetch the ordering row for a given task slug.
 *
 * @param  string       $task_slug
 * @return object|null
 */
function mfsd_get_task_order_row( $task_slug ) {
    global $wpdb;
    return $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}mfsd_task_order
         WHERE task_slug = %s AND active = 1
         LIMIT 1",
        $task_slug
    ) );
}

/**
 * Fetch the progress row for a student + task.
 *
 * @param  int          $student_id
 * @param  string       $task_slug
 * @return object|null
 */
function mfsd_get_progress_row( $student_id, $task_slug ) {
    global $wpdb;
    return $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}mfsd_task_progress
         WHERE student_id = %d AND task_slug = %s
         LIMIT 1",
        $student_id,
        $task_slug
    ) );
}

// ─────────────────────────────────────────────
// PUBLIC API — used by every MFSD plugin
// ─────────────────────────────────────────────

/**
 * Get the current status of a task for a student.
 *
 * Return values:
 *   'not_configured' — task_slug not found in ordering table (fail-open)
 *   'locked'         — one or more prerequisites are not yet complete
 *   'available'      — prerequisites met, not yet started
 *   'in_progress'    — started but not complete
 *   'completed'      — fully complete
 *
 * @param  int    $student_id
 * @param  string $task_slug
 * @return string
 */
function mfsd_get_task_status( $student_id, $task_slug ) {
    $task = mfsd_get_task_order_row( $task_slug );
    if ( ! $task ) return 'not_configured';

    $progress = mfsd_get_progress_row( $student_id, $task_slug );
    if ( $progress ) {
        if ( $progress->status === 'completed'   ) return 'completed';
        if ( $progress->status === 'in_progress' ) return 'in_progress';
    }

    // 2.0.0: locked by sequence (an earlier task not complete) or, for a paced
    // student, by the course schedule / a missing start date. Still 'locked',
    // because callers test === 'locked'. mfsd_get_task_lock() gives the reason.
    $lock = mfsd_get_task_lock( $student_id, $task_slug, $task, $progress ?: null );
    return $lock['reason'] ? 'locked' : 'available';
}

/**
 * Set a task status for a student.
 * Only 'in_progress' and 'completed' may be written by plugins.
 *
 * @param  int    $student_id
 * @param  string $task_slug
 * @param  string $status     'in_progress' | 'completed'
 * @return bool
 */
function mfsd_set_task_status( $student_id, $task_slug, $status ) {
    global $wpdb;

    if ( ! in_array( $status, [ 'in_progress', 'completed' ], true ) ) return false;

    $task = mfsd_get_task_order_row( $task_slug );
    if ( ! $task ) return false;

    $existing = mfsd_get_progress_row( $student_id, $task_slug );
    $now      = current_time( 'mysql' );

    if ( $existing ) {
        // Never downgrade from completed
        if ( $existing->status === 'completed' && $status === 'in_progress' ) return true;

        $data   = [ 'status' => $status ];
        $format = [ '%s' ];

        if ( $status === 'completed' && empty( $existing->completed_date ) ) {
            $data['completed_date'] = $now;
            $format[]               = '%s';
        }

        return $wpdb->update(
            "{$wpdb->prefix}mfsd_task_progress",
            $data,
            [ 'id' => $existing->id ],
            $format,
            [ '%d' ]
        ) !== false;
    }

    // First write for this student + task
    $insert = [
        'student_id'   => $student_id,
        'course_id'    => $task->course_id,
        'task_slug'    => $task_slug,
        'status'       => $status,
        'started_date' => $now,
    ];
    if ( $status === 'completed' ) {
        $insert['completed_date'] = $now;
    }

    return $wpdb->insert( "{$wpdb->prefix}mfsd_task_progress", $insert ) !== false;
}

/**
 * Get the full progress overview for a student on a course.
 * Used by Parent Portal and future Student Portal.
 *
 * @param  int   $student_id
 * @param  int   $course_id
 * @return array  Keyed by task_slug, each value is an assoc array of task + progress data.
 */
function mfsd_get_course_progress( $student_id, $course_id ) {
    global $wpdb;

    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT t.task_slug, t.display_name, t.week, t.task_no, t.sequence_order,
                COALESCE(p.status, 'not_started') AS status,
                p.started_date, p.completed_date
         FROM   {$wpdb->prefix}mfsd_task_order t
         LEFT   JOIN {$wpdb->prefix}mfsd_task_progress p
                ON  p.task_slug  = t.task_slug
                AND p.student_id = %d
         WHERE  t.course_id = %d
           AND  t.active    = 1
         ORDER  BY t.sequence_order ASC",
        $student_id,
        $course_id
    ) );

    $result = [];
    foreach ( $rows as $row ) {
        $result[ $row->task_slug ] = [
            'display_name'   => $row->display_name,
            'week'           => (int) $row->week,
            'task_no'        => (int) $row->task_no,
            'sequence_order' => (int) $row->sequence_order,
            'status'         => $row->status,
            'started_date'   => $row->started_date,
            'completed_date' => $row->completed_date,
        ];
    }
    return $result;
}

/**
 * Get all active courses.
 *
 * @return array
 */
function mfsd_get_courses() {
    global $wpdb;
    return $wpdb->get_results(
        "SELECT * FROM {$wpdb->prefix}mfsd_courses WHERE active = 1 ORDER BY id ASC"
    );
}

/**
 * Return a locked-task HTML message for display in a shortcode.
 * Finds the first incomplete task in the course sequence and names it,
 * so the student knows exactly where to start rather than chasing
 * a chain of locked screens.
 *
 * @param  string $task_slug  The slug of the locked task.
 * @return string             HTML string safe to return from a shortcode.
 */
function mfsd_ordering_locked_message( $task_slug, $student_id = 0 ) {
    global $wpdb;

    $student_id = (int) ( $student_id ?: get_current_user_id() );
    $task       = mfsd_get_task_order_row( $task_slug );
    $title      = 'Activity Locked';
    $text       = 'You need to complete <strong>the first activity in this course</strong> before you can start this activity.';

    if ( $task ) {
        $lock = mfsd_get_task_lock( $student_id, $task_slug );
        if ( $lock['reason'] === 'no_start_date' ) {
            $title = 'Not open yet';
            $text  = 'Your course hasn\'t got a start date yet. Ask your parent to get in touch and we\'ll sort it.';
        } else {
            // Point at the child's first unfinished task. If that task is itself
            // waiting for its date, give the date (spec 3.3).
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT t.task_slug, t.display_name, COALESCE(p.status,'') AS pstatus
                 FROM   {$wpdb->prefix}mfsd_task_order t
                 LEFT   JOIN {$wpdb->prefix}mfsd_task_progress p
                        ON  p.task_slug = t.task_slug AND p.student_id = %d
                 WHERE  t.course_id = %d AND t.active = 1
                 ORDER  BY t.sequence_order ASC",
                $student_id, $task->course_id
            ) );
            $ctx  = mfsd_ordering_pacing_context( $student_id, $task->course_id );
            $list = [];
            foreach ( $rows as $r ) {
                $list[] = [ 'slug' => $r->task_slug, 'name' => $r->display_name, 'progress' => $r->pstatus,
                            'unlock_at' => mfsd_ordering_ctx_unlock_at( $ctx, $r->task_slug ) ];
            }
            $target = MFSD_Pacing::message_target( $list, mfsd_ordering_now()->format( 'Y-m-d H:i:s' ) );
            if ( $target && $target['kind'] === 'date' ) {
                $when  = mfsd_ordering_format_unlock( $target['unlock_at'] );
                $title = 'Not open yet';
                $text  = $target['slug'] === $task_slug
                    ? 'This activity opens on <strong>' . esc_html( $when ) . '</strong>. Steve will see you then.'
                    : 'Your next activity, <strong>' . esc_html( $target['name'] ) . '</strong>, opens on <strong>' . esc_html( $when ) . '</strong>. Steve will see you then.';
            } elseif ( $target ) {
                $text = 'You need to complete <strong>' . esc_html( $target['name'] ) . '</strong> before you can start this activity.';
            }
        }
    }

    ob_start();
    ?>
    <div style="max-width:600px;margin:40px auto;padding:32px;background:#fff;border:1px solid #e5e5e5;border-radius:14px;box-shadow:0 2px 8px rgba(0,0,0,.06);text-align:center;font-family:system-ui,-apple-system,sans-serif;">
        <div style="font-size:48px;margin-bottom:16px;">🔒</div>
        <h3 style="margin:0 0 12px;font-size:20px;color:#1d2327;"><?php echo esc_html( $title ); ?></h3>
        <p style="color:#555;font-size:16px;line-height:1.6;margin:0 0 20px;"><?php echo wp_kses( $text, [ 'strong' => [] ] ); ?></p>
        <a href="javascript:history.back()"
           style="display:inline-block;padding:10px 24px;background:#111;color:#fff;border-radius:10px;text-decoration:none;font-size:14px;font-weight:600;">
            ← Go Back
        </a>
    </div>
    <?php
    return ob_get_clean();
}

/** "Wednesday 14 January at 7am" from a site-local Y-m-d H:i:s. */
function mfsd_ordering_format_unlock( $local ) {
    $d = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', (string) $local, wp_timezone() );
    if ( ! $d ) return (string) $local;
    $time = $d->format( 'i' ) === '00' ? $d->format( 'ga' ) : $d->format( 'g:ia' );
    return $d->format( 'l j F' ) . ' at ' . $time;
}

/**
 * Get badge/coin config for a course, grouped by week.
 * Replaces the WEEK_BADGES / WEEK_CONFIG constants previously hardcoded in
 * mfsd-quest-log — Quest Log's engine and renderer both read this instead.
 *
 * @param  int   $course_id
 * @param  bool  $active_only  Default true (matches original behaviour — used
 *                              by award/evaluation logic and admin config UIs).
 *                              Pass false to also include inactive tasks (each
 *                              row includes an 'active' bool) — needed by the
 *                              Quest Log renderer, which must keep showing an
 *                              already-earned badge even after its task is
 *                              later deactivated in Course Manager.
 * @return array  [ week_num => [ task_slug => [ display_name, badge_slug, badge_image,
 *                                                coin_value, is_rag, counts_for_week_badge,
 *                                                shimmer_enabled, shimmer_interval, active ] ] ]
 *                Ordered by sequence_order within each week.
 */
function mfsd_get_course_badge_config( $course_id, $active_only = true ) {
    global $wpdb;

    $sql = "SELECT week, task_slug, display_name, badge_slug, badge_image,
                   coin_value, is_rag, counts_for_week_badge,
                   shimmer_enabled, shimmer_interval, active
            FROM   {$wpdb->prefix}mfsd_task_order
            WHERE  course_id = %d";
    if ( $active_only ) {
        $sql .= " AND active = 1";
    }
    $sql .= " ORDER BY week ASC, sequence_order ASC";

    $rows = $wpdb->get_results( $wpdb->prepare( $sql, $course_id ) );

    $result = [];
    foreach ( $rows as $row ) {
        $week = (int) $row->week;
        if ( ! isset( $result[ $week ] ) ) {
            $result[ $week ] = [];
        }
        $result[ $week ][ $row->task_slug ] = [
            'display_name'          => $row->display_name,
            'badge_slug'            => $row->badge_slug,
            'badge_image'           => $row->badge_image,
            'coin_value'            => (int) $row->coin_value,
            'is_rag'                => (bool) $row->is_rag,
            'counts_for_week_badge' => (bool) $row->counts_for_week_badge,
            'shimmer_enabled'       => (bool) $row->shimmer_enabled,
            'shimmer_interval'      => (int) $row->shimmer_interval,
            'active'                => (bool) $row->active,
        ];
    }
    return $result;
}

/**
 * Get week titles for a course.
 * Falls back to "Week N" for any week that has active tasks but no row yet
 * in wp_mfsd_course_weeks (e.g. immediately after the schema migration,
 * before a title has been set from Course Manager).
 *
 * @param  int   $course_id
 * @return array  [ week_num => title ]
 */
function mfsd_get_course_week_titles( $course_id ) {
    global $wpdb;

    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT week, title FROM {$wpdb->prefix}mfsd_course_weeks WHERE course_id = %d",
        $course_id
    ) );

    $titles = [];
    foreach ( $rows as $row ) {
        $titles[ (int) $row->week ] = $row->title;
    }

    $weeks_with_tasks = $wpdb->get_col( $wpdb->prepare(
        "SELECT DISTINCT week FROM {$wpdb->prefix}mfsd_task_order WHERE course_id = %d AND active = 1",
        $course_id
    ) );
    foreach ( $weeks_with_tasks as $week ) {
        $week = (int) $week;
        if ( ! isset( $titles[ $week ] ) ) {
            $titles[ $week ] = "Week {$week}";
        }
    }

    ksort( $titles );
    return $titles;
}