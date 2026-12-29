<?php
/**
 * Pacing gate — WordPress layer (#27 spec v1.5.0 section 3).
 * Decisions live in MFSD_Pacing (pure, tested); this file reads and writes the DB.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

// ─────────────────────────────────────────────
// SCHEMA — columns added with SHOW COLUMNS + ALTER (dbDelta can't, see 3.1)
// ─────────────────────────────────────────────

function mfsd_ordering_wanted_columns() {
    global $wpdb;
    $p = $wpdb->prefix;
    return [
        "{$p}mfsd_courses" => [
            'length_weeks'   => "TINYINT UNSIGNED NOT NULL DEFAULT 6",
            'pacing_enabled' => "TINYINT(1) NOT NULL DEFAULT 0",
            'unlock_time'    => "TIME NOT NULL DEFAULT '07:00:00'",
        ],
        "{$p}mfsd_task_order" => [
            'unlock_day' => "SMALLINT NULL DEFAULT NULL",
            'page_url'   => "VARCHAR(500) NULL DEFAULT NULL",
        ],
        "{$p}mfsd_enrolments" => [
            'start_date'         => "DATE NULL DEFAULT NULL",
            'pacing_override'    => "ENUM('none','off') NOT NULL DEFAULT 'none'",
            'override_parent_id' => "BIGINT UNSIGNED NULL DEFAULT NULL",
            'override_note'      => "VARCHAR(255) NULL DEFAULT NULL",
            'override_by'        => "BIGINT UNSIGNED NULL DEFAULT NULL",
            'override_at'        => "DATETIME NULL DEFAULT NULL",
        ],
    ];
}

/**
 * Add any missing column. Idempotent. Returns true when every wanted column exists
 * afterwards; records that in mfsd_ordering_schema_ok so pacing can switch on.
 */
function mfsd_ordering_migrate_columns() {
    global $wpdb;
    $ok = true;
    foreach ( mfsd_ordering_wanted_columns() as $table => $wanted ) {
        $existing = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
        if ( ! is_array( $existing ) || ! $existing ) { $ok = false; continue; }
        foreach ( MFSD_Pacing::missing_columns( $existing, $wanted ) as $col => $def ) {
            // Two first requests can race; the loser's "Duplicate column" is harmless, so keep it out of the log.
            $prev = $wpdb->suppress_errors( true );
            $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}" );
            $wpdb->suppress_errors( $prev );
        }
        $after = array_map( 'strtolower', (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 ) );
        foreach ( array_keys( $wanted ) as $col ) {
            if ( ! in_array( strtolower( $col ), $after, true ) ) {
                $ok = false;
                error_log( "[MFSD Ordering] migration could not add {$table}.{$col}" );
            }
        }
    }
    update_option( 'mfsd_ordering_schema_ok', $ok ? MFSD_ORDERING_VERSION : '0' );
    if ( ! $ok ) set_transient( 'mfsd_ordering_migrate_retry', 1, 600 ); // retry in 10 minutes
    mfsd_ordering_reset_cache();
    return $ok;
}

/**
 * Runs on plugins_loaded. A version change runs the full install. A migration that
 * failed is retried at most every 10 minutes until every column is confirmed (review S1).
 */
function mfsd_ordering_maybe_upgrade() {
    if ( get_option( 'mfsd_ordering_db_version' ) !== MFSD_ORDERING_VERSION ) {
        mfsd_install_ordering_tables();
        return;
    }
    if ( get_option( 'mfsd_ordering_schema_ok' ) !== MFSD_ORDERING_VERSION && ! get_transient( 'mfsd_ordering_migrate_retry' ) ) {
        set_transient( 'mfsd_ordering_migrate_retry', 1, 600 );
        mfsd_ordering_migrate_columns();
    }
}

/** Fail-safe (M2): pacing only reads its columns once the migration has confirmed them. */
function mfsd_ordering_schema_ok() {
    return get_option( 'mfsd_ordering_schema_ok' ) === MFSD_ORDERING_VERSION;
}

/** Enrolment change log (start dates, test families). New table, so dbDelta is fine. */
function mfsd_ordering_install_log_table() {
    global $wpdb;
    $c = $wpdb->get_charset_collate();
    dbDelta( "CREATE TABLE {$wpdb->prefix}mfsd_enrolment_log (
        id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        student_id  BIGINT UNSIGNED NOT NULL,
        course_id   INT UNSIGNED NOT NULL,
        action      VARCHAR(40) NOT NULL,
        old_value   VARCHAR(255) NULL,
        new_value   VARCHAR(255) NULL,
        note        VARCHAR(255) NULL,
        by_user     BIGINT UNSIGNED NOT NULL DEFAULT 0,
        created_at  DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY idx_student (student_id, course_id)
    ) $c;" );
}

function mfsd_ordering_log( $student_id, $course_id, $action, $old = null, $new = null, $note = null ) {
    global $wpdb;
    $wpdb->insert( "{$wpdb->prefix}mfsd_enrolment_log", [
        'student_id' => (int) $student_id,
        'course_id'  => (int) $course_id,
        'action'     => $action,
        'old_value'  => $old,
        'new_value'  => $new,
        'note'       => $note,
        'by_user'    => get_current_user_id(),
        'created_at' => current_time( 'mysql' ),
    ] );
}

// ─────────────────────────────────────────────
// CONTEXT
// ─────────────────────────────────────────────

/** "Now" in the site time zone. Filter mfsd_ordering_now lets QA test a future date. */
function mfsd_ordering_now() {
    $now = apply_filters( 'mfsd_ordering_now', new DateTimeImmutable( 'now', wp_timezone() ) );
    return $now instanceof DateTimeImmutable ? $now : new DateTimeImmutable( 'now', wp_timezone() );
}

/** Per-request cache (course rows and pacing contexts). */
function mfsd_ordering_reset_cache() {
    $GLOBALS['mfsd_ordering_cache'] = [ 'course' => [], 'ctx' => [] ];
}

function mfsd_get_course_row( $course_id ) {
    global $wpdb;
    $course_id = (int) $course_id;
    if ( ! isset( $GLOBALS['mfsd_ordering_cache'] ) ) mfsd_ordering_reset_cache();
    if ( ! array_key_exists( $course_id, $GLOBALS['mfsd_ordering_cache']['course'] ) ) {
        $GLOBALS['mfsd_ordering_cache']['course'][ $course_id ] = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mfsd_courses WHERE id = %d", $course_id ) );
    }
    return $GLOBALS['mfsd_ordering_cache']['course'][ $course_id ];
}

function mfsd_get_enrolment( $student_id, $course_id ) {
    global $wpdb;
    return $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}mfsd_enrolments WHERE student_id = %d AND course_id = %d LIMIT 1",
        $student_id, $course_id
    ) );
}

/**
 * Everything the lock needs for one child on one course, cached per request.
 * Roles are those of $student_id — never the logged-in user (S1).
 */
function mfsd_ordering_pacing_context( $student_id, $course_id, $fresh = false ) {
    global $wpdb;
    if ( ! isset( $GLOBALS['mfsd_ordering_cache'] ) ) mfsd_ordering_reset_cache();
    $key = (int) $student_id . ':' . (int) $course_id;
    if ( $fresh ) { unset( $GLOBALS['mfsd_ordering_cache']['course'][ (int) $course_id ] ); }
    if ( ! $fresh && isset( $GLOBALS['mfsd_ordering_cache']['ctx'][ $key ] ) ) return $GLOBALS['mfsd_ordering_cache']['ctx'][ $key ];

    $schema = mfsd_ordering_schema_ok();
    $course = mfsd_get_course_row( $course_id );
    $ctx = [ 'paced' => false, 'start_date' => null, 'unlock_time' => '07:00:00', 'length' => 6, 'days' => [], 'override' => null, 'enrolled' => false ];

    // Pacing off (or columns not confirmed): no more queries, behaves exactly as 1.6.0 (review S2).
    if ( ! $schema || ! $course || empty( $course->pacing_enabled ) ) {
        return $GLOBALS['mfsd_ordering_cache']['ctx'][ $key ] = $ctx;
    }

    $enrol = mfsd_get_enrolment( $student_id, $course_id );
    $user  = get_userdata( (int) $student_id );        // the child checked, never the logged-in user (S1)
    $roles = $user ? (array) $user->roles : [];
    $override = $enrol ? (string) ( $enrol->pacing_override ?? 'none' ) : null;

    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT task_slug AS slug, unlock_day, active FROM {$wpdb->prefix}mfsd_task_order
         WHERE course_id = %d ORDER BY sequence_order ASC, id ASC", $course_id
    ), ARRAY_A );

    return $GLOBALS['mfsd_ordering_cache']['ctx'][ $key ] = [
        'paced'       => MFSD_Pacing::is_paced( $roles, true, true, $override ),
        'start_date'  => ( $enrol && ! empty( $enrol->start_date ) ) ? $enrol->start_date : null,
        'unlock_time' => ! empty( $course->unlock_time ) ? $course->unlock_time : '07:00:00',
        'length'      => ! empty( $course->length_weeks ) ? (int) $course->length_weeks : 6,
        'days'        => MFSD_Pacing::effective_days( $rows ?: [] ),
        'override'    => $override,
        'enrolled'    => (bool) $enrol,
    ];
}

/** Unlock moment for a slug from a context (no extra query). */
function mfsd_ordering_ctx_unlock_at( array $ctx, $slug ) {
    if ( ! $ctx['paced'] || ! $ctx['start_date'] ) return null;
    return MFSD_Pacing::unlock_at( $ctx['start_date'], $ctx['days'][ $slug ] ?? 0, $ctx['unlock_time'], wp_timezone() )->format( 'Y-m-d H:i:s' );
}

function mfsd_ordering_sequence_blocked( $student_id, $task ) {
    global $wpdb;
    if ( (int) $task->sequence_order <= 1 ) return false;
    return (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*)
         FROM   {$wpdb->prefix}mfsd_task_order  t
         LEFT   JOIN {$wpdb->prefix}mfsd_task_progress p
                ON  p.task_slug  = t.task_slug
                AND p.student_id = %d
         WHERE  t.course_id      = %d
           AND  t.sequence_order < %d
           AND  t.active         = 1
           AND  (p.status IS NULL OR p.status != 'completed')",
        $student_id, $task->course_id, $task->sequence_order
    ) ) > 0;
}

// ─────────────────────────────────────────────
// PUBLIC API
// ─────────────────────────────────────────────

/**
 * Why a task is locked for a student.
 * @return array [ 'reason' => null|'no_start_date'|'sequence'|'schedule', 'unlock_at' => 'Y-m-d H:i:s'|null ]
 */
function mfsd_get_task_lock( $student_id, $task_slug, $task = null, $progress = false ) {
    if ( $task === null ) $task = mfsd_get_task_order_row( $task_slug );
    if ( ! $task ) return [ 'reason' => null, 'unlock_at' => null ];

    if ( $progress === false ) $progress = mfsd_get_progress_row( $student_id, $task_slug );
    $pstatus  = $progress ? (string) $progress->status : '';
    if ( in_array( $pstatus, [ 'in_progress', 'completed' ], true ) ) return [ 'reason' => null, 'unlock_at' => null ];

    $ctx = mfsd_ordering_pacing_context( $student_id, $task->course_id );
    return MFSD_Pacing::decide( [
        'progress'         => $pstatus,
        'sequence_blocked' => mfsd_ordering_sequence_blocked( $student_id, $task ),
        'paced'            => $ctx['paced'],
        'start_date'       => $ctx['start_date'],
        'day'              => $ctx['days'][ $task_slug ] ?? 0,
        'unlock_time'      => $ctx['unlock_time'],
    ], mfsd_ordering_now(), wp_timezone() );
}

/** Calendar course week (3.8): 0 before the start date or with none, capped at the course length. */
function mfsd_get_course_week( $student_id, $course_id ) {
    if ( ! mfsd_ordering_schema_ok() ) return 0;
    $e = mfsd_get_enrolment( $student_id, $course_id );
    if ( ! $e || empty( $e->start_date ) ) return 0;
    $c = mfsd_get_course_row( $course_id );
    $length = ( $c && ! empty( $c->length_weeks ) ) ? (int) $c->length_weeks : 6;
    return MFSD_Pacing::course_week( $e->start_date, mfsd_ordering_now(), $length, wp_timezone() );
}

/** Unlock moment for a task for this child, or null when not paced. Site-local Y-m-d H:i:s. */
function mfsd_get_task_unlock_at( $student_id, $task_slug ) {
    $task = mfsd_get_task_order_row( $task_slug );
    if ( ! $task ) return null;
    return mfsd_ordering_ctx_unlock_at( mfsd_ordering_pacing_context( $student_id, $task->course_id ), $task_slug );
}

function mfsd_ordering_is_student( $student_id ) {
    $u = get_userdata( (int) $student_id );
    return $u && in_array( 'student', (array) $u->roles, true );
}

/**
 * Enrol a student with a Monday start date (3.7). Refuses an existing enrolment (S6),
 * a non-Monday, and a non-student. Returns true or WP_Error.
 */
function mfsd_enrol_student( $student_id, $course_id, $start_monday ) {
    global $wpdb;
    $student_id = (int) $student_id; $course_id = (int) $course_id; $start_monday = (string) $start_monday;
    if ( ! mfsd_ordering_is_student( $student_id ) )                return new WP_Error( 'not_student', 'Only student accounts can be enrolled.' );
    if ( ! mfsd_get_course_row( $course_id ) )                      return new WP_Error( 'no_course', 'Course not found.' );
    if ( ! MFSD_Pacing::is_monday( $start_monday, wp_timezone() ) ) return new WP_Error( 'not_monday', 'The start date must be a Monday.' );
    if ( mfsd_get_enrolment( $student_id, $course_id ) )            return new WP_Error( 'already_enrolled', 'Student is already enrolled on this course. Change the start date instead.' );
    if ( ! mfsd_ordering_schema_ok() )                              return new WP_Error( 'schema', 'Course tables are still updating. Try again in a moment.' );

    $ok = $wpdb->insert( "{$wpdb->prefix}mfsd_enrolments", [
        'student_id'    => $student_id,
        'course_id'     => $course_id,
        'enrolled_date' => current_time( 'mysql' ),
        'start_date'    => $start_monday,
    ] );
    if ( ! $ok ) return new WP_Error( 'db', 'Could not save the enrolment.' );
    mfsd_ordering_log( $student_id, $course_id, 'enrol', null, $start_monday );
    mfsd_ordering_pacing_context( $student_id, $course_id, true );
    return true;
}

/**
 * Tasks whose state would change if the start date moved (for the confirm step).
 * Only untouched tasks can change; completed and in-progress are never affected.
 * @return array [ 'relock' => [names], 'unlock' => [names] ]
 */
function mfsd_preview_start_date_change( $student_id, $course_id, $new_monday ) {
    global $wpdb;
    $ctx = mfsd_ordering_pacing_context( $student_id, $course_id, true );
    $out = [ 'relock' => [], 'unlock' => [] ];
    if ( ! $ctx['paced'] ) return $out;
    $tz  = wp_timezone(); $now = mfsd_ordering_now();
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT t.task_slug, t.display_name, COALESCE(p.status,'') AS pstatus
         FROM {$wpdb->prefix}mfsd_task_order t
         LEFT JOIN {$wpdb->prefix}mfsd_task_progress p ON p.task_slug = t.task_slug AND p.student_id = %d
         WHERE t.course_id = %d AND t.active = 1 ORDER BY t.sequence_order ASC", $student_id, $course_id
    ) );
    // Only tasks the order rule would let through can open or lock because of a date (review S4).
    $earlier_unfinished = false;
    foreach ( $rows as $r ) {
        if ( $r->pstatus === '' && ! $earlier_unfinished ) {
            $day  = $ctx['days'][ $r->task_slug ] ?? 0;
            $was  = $ctx['start_date'] && $now >= MFSD_Pacing::unlock_at( $ctx['start_date'], $day, $ctx['unlock_time'], $tz );
            $will = $now >= MFSD_Pacing::unlock_at( $new_monday, $day, $ctx['unlock_time'], $tz );
            if ( $was && ! $will ) $out['relock'][] = $r->display_name;
            if ( ! $was && $will ) $out['unlock'][] = $r->display_name;
        }
        if ( $r->pstatus !== 'completed' ) $earlier_unfinished = true;
    }
    return $out;
}

/** Admin-only start date change (3.7). Logged. Returns true or WP_Error. */
function mfsd_set_start_date( $student_id, $course_id, $start_monday ) {
    global $wpdb;
    if ( ! current_user_can( 'manage_options' ) )                         return new WP_Error( 'forbidden', 'Only an admin can change a start date.' );
    if ( ! MFSD_Pacing::is_monday( (string) $start_monday, wp_timezone() ) ) return new WP_Error( 'not_monday', 'The start date must be a Monday.' );
    if ( ! mfsd_ordering_schema_ok() )                                    return new WP_Error( 'schema', 'Course tables are still updating. Try again in a moment.' );
    $e = mfsd_get_enrolment( $student_id, $course_id );
    if ( ! $e ) return new WP_Error( 'not_enrolled', 'Student is not enrolled on this course.' );
    if ( (string) $e->start_date === (string) $start_monday ) return true;

    $wpdb->update( "{$wpdb->prefix}mfsd_enrolments", [ 'start_date' => $start_monday ], [ 'id' => $e->id ] );
    mfsd_ordering_log( $student_id, $course_id, 'start_date', $e->start_date, $start_monday );
    mfsd_ordering_pacing_context( $student_id, $course_id, true );
    return true;
}

/**
 * Test family on/off (3.5). $mode 'off' turns pacing off for this child; 'none' turns it back on.
 * Admin-only, logged. Returns true or WP_Error.
 */
function mfsd_set_pacing_override( $student_id, $course_id, $mode, $parent_id = 0, $note = '' ) {
    global $wpdb;
    if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Admins only.' );
    if ( ! in_array( $mode, [ 'none', 'off' ], true ) ) return new WP_Error( 'mode', 'Unknown pacing mode.' );
    if ( ! mfsd_ordering_schema_ok() ) return new WP_Error( 'schema', 'Course tables are still updating. Try again in a moment.' );
    $e = mfsd_get_enrolment( $student_id, $course_id );
    if ( ! $e ) return new WP_Error( 'not_enrolled', 'Enrol the child on this course first.' );

    $data = $mode === 'off'
        ? [ 'pacing_override' => 'off', 'override_parent_id' => (int) $parent_id ?: null, 'override_note' => mb_substr( (string) $note, 0, 255 ), 'override_by' => get_current_user_id(), 'override_at' => current_time( 'mysql' ) ]
        : [ 'pacing_override' => 'none', 'override_parent_id' => null, 'override_note' => null, 'override_by' => get_current_user_id(), 'override_at' => current_time( 'mysql' ) ];
    $wpdb->update( "{$wpdb->prefix}mfsd_enrolments", $data, [ 'id' => $e->id ] );
    mfsd_ordering_log( $student_id, $course_id, 'pacing_' . $mode, $e->pacing_override ?? 'none', $mode, $note ?: null );
    mfsd_ordering_pacing_context( $student_id, $course_id, true );
    return true;
}

/** True when the child is a test family (pacing turned off for them). */
function mfsd_is_test_family_child( $student_id, $course_id = 0 ) {
    global $wpdb;
    if ( ! mfsd_ordering_schema_ok() ) return false;
    $sql = "SELECT COUNT(*) FROM {$wpdb->prefix}mfsd_enrolments WHERE student_id = %d AND pacing_override = 'off'";
    $args = [ (int) $student_id ];
    if ( $course_id ) { $sql .= " AND course_id = %d"; $args[] = (int) $course_id; }
    return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) ) > 0;
}

/**
 * Pacing check report (3.6). With $planned_slugs, runs as a dry run against that order.
 * @return array rows: student_id, name, start_date, override, problems[], next_task, next_unlock_at
 */
function mfsd_ordering_pacing_check( $course_id, $planned_slugs = null ) {
    global $wpdb;
    $order = $planned_slugs ?: $wpdb->get_col( $wpdb->prepare(
        "SELECT task_slug FROM {$wpdb->prefix}mfsd_task_order WHERE course_id = %d AND active = 1 ORDER BY sequence_order ASC", $course_id
    ) );
    $names = [];
    foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT task_slug, display_name FROM {$wpdb->prefix}mfsd_task_order WHERE course_id = %d", $course_id ) ) as $t ) {
        $names[ $t->task_slug ] = $t->display_name;
    }
    $enrols = $wpdb->get_results( $wpdb->prepare(
        "SELECT e.*, u.display_name FROM {$wpdb->prefix}mfsd_enrolments e
         JOIN {$wpdb->users} u ON u.ID = e.student_id WHERE e.course_id = %d ORDER BY u.display_name", $course_id
    ) );
    $out = [];
    foreach ( $enrols as $e ) {
        $done = $wpdb->get_col( $wpdb->prepare(
            "SELECT task_slug FROM {$wpdb->prefix}mfsd_task_progress WHERE student_id = %d AND status = 'completed'", $e->student_id
        ) );
        $problems = [];
        $override = mfsd_ordering_schema_ok() ? ( $e->pacing_override ?? 'none' ) : 'none';
        if ( $override !== 'off' && empty( $e->start_date ) ) $problems[] = 'No start date';
        foreach ( MFSD_Pacing::out_of_order( $order, $done ) as $s ) {
            $problems[] = 'Not done but now before finished tasks: ' . ( $names[ $s ] ?? $s );
        }
        $next = null;
        foreach ( $order as $s ) if ( ! in_array( $s, $done, true ) ) { $next = $s; break; }
        $next_at = null;
        if ( $next && ! empty( $e->start_date ) ) {
            $ctx = mfsd_ordering_pacing_context( $e->student_id, $course_id );
            $next_at = MFSD_Pacing::unlock_at( $e->start_date, $ctx['days'][ $next ] ?? 0, $ctx['unlock_time'], wp_timezone() )->format( 'Y-m-d H:i' );
        }
        $out[] = [
            'student_id'     => (int) $e->student_id,
            'name'           => $e->display_name,
            'start_date'     => $e->start_date ?? null,
            'override'       => $override,
            'problems'       => $problems,
            'next_task'      => $next ? ( $names[ $next ] ?? $next ) : null,
            'next_unlock_at' => $next_at,
        ];
    }
    return $out;
}

/**
 * Apply a planned order (3.6): every task row of the course must appear once.
 * Sets week, task_no and sequence_order. Returns true or WP_Error.
 */
function mfsd_apply_task_plan( $course_id, array $rows ) {
    global $wpdb;
    if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Admins only.' );
    $all = $wpdb->get_col( $wpdb->prepare( "SELECT task_slug FROM {$wpdb->prefix}mfsd_task_order WHERE course_id = %d", $course_id ) );
    $plan = array_column( $rows, 'slug' );
    $missing = array_diff( $all, $plan ); $unknown = array_diff( $plan, $all );
    if ( $missing ) return new WP_Error( 'missing', 'The plan leaves out: ' . implode( ', ', $missing ) );
    if ( $unknown ) return new WP_Error( 'unknown', 'Not tasks on this course: ' . implode( ', ', $unknown ) );
    foreach ( $rows as $i => $r ) {
        $wpdb->update( "{$wpdb->prefix}mfsd_task_order",
            [ 'week' => (int) $r['week'], 'task_no' => (int) $r['task_no'], 'sequence_order' => $i + 1 ],
            [ 'course_id' => (int) $course_id, 'task_slug' => $r['slug'] ] );
    }
    return true;
}

/** Apply the default Monday / Wednesday / Saturday schedule (3.2). The Debate is left NULL. */
function mfsd_apply_default_schedule( $course_id ) {
    global $wpdb;
    if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'forbidden', 'Admins only.' );
    if ( ! mfsd_ordering_schema_ok() ) return new WP_Error( 'schema', 'Course tables are still updating. Try again in a moment.' );
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, task_slug, week, task_no, is_rag FROM {$wpdb->prefix}mfsd_task_order WHERE course_id = %d", $course_id
    ) );
    $same_as_previous = apply_filters( 'mfsd_ordering_same_day_as_previous', [ 'high_performance_debate' ] );
    foreach ( $rows as $r ) {
        $day = in_array( $r->task_slug, $same_as_previous, true ) ? null : MFSD_Pacing::default_day( (int) $r->week, (int) $r->task_no, (bool) $r->is_rag );
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}mfsd_task_order SET unlock_day = " . ( $day === null ? 'NULL' : '%d' ) . " WHERE id = %d",
            ...( $day === null ? [ $r->id ] : [ $day, $r->id ] )
        ) );
    }
    return true;
}

/** Paced students on a course with no start date (enrolled without one, or not enrolled at all). */
function mfsd_ordering_students_missing_start( $course_id ) {
    global $wpdb;
    if ( ! mfsd_ordering_schema_ok() ) return [];
    $course = mfsd_get_course_row( $course_id );
    if ( ! $course || empty( $course->pacing_enabled ) ) return [];
    $out = [];
    foreach ( get_users( [ 'role' => 'student', 'fields' => [ 'ID', 'display_name' ] ] ) as $u ) {
        $e = mfsd_get_enrolment( $u->ID, $course_id );
        if ( $e && ( $e->pacing_override ?? 'none' ) === 'off' ) continue;
        if ( ! $e || empty( $e->start_date ) ) $out[ (int) $u->ID ] = $u->display_name;
    }
    return $out;
}

// ─────────────────────────────────────────────
// DAILY ADMIN EMAIL — new children with no start date (3.4)
// ─────────────────────────────────────────────

add_action( 'mfsd_ordering_daily', 'mfsd_ordering_daily_missing_start_email' );
add_action( 'init', function () {
    if ( ! wp_next_scheduled( 'mfsd_ordering_daily' ) ) {
        $first = ( new DateTimeImmutable( 'tomorrow 06:30', wp_timezone() ) )->getTimestamp();
        wp_schedule_event( $first, 'daily', 'mfsd_ordering_daily' );
    }
} );

function mfsd_ordering_daily_missing_start_email() {
    $already = (array) get_option( 'mfsd_ordering_missing_start_notified', [] );
    $new = [];
    foreach ( mfsd_get_courses() as $c ) {
        foreach ( mfsd_ordering_students_missing_start( $c->id ) as $id => $name ) {
            $key = $c->id . ':' . $id;
            if ( ! in_array( $key, $already, true ) ) { $new[] = "- {$name} ({$c->course_name})"; $already[] = $key; }
        }
    }
    if ( ! $new ) return;
    $link = admin_url( 'admin.php?page=mfsd-course-manager&tab=enrolments' );
    wp_mail( get_option( 'admin_email' ), 'MFSD: children with no course start date',
        "These children are locked out of the course because they have no start date:\n\n" . implode( "\n", $new ) . "\n\nSet their start dates here: {$link}\n" );
    update_option( 'mfsd_ordering_missing_start_notified', array_slice( $already, -2000 ), false );
}
