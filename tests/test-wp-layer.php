<?php
/**
 * WordPress-layer tests with a fake WordPress (#27 spec v1.5.0, 3.1/3.3/3.7, review fixes).
 * Loads the real mfsd-ordering.php, so mfsd_get_task_status / mfsd_get_task_lock /
 * mfsd_ordering_locked_message run end to end against an in-memory fake DB.
 */

// ── Fake WordPress ──────────────────────────────────────────
class WP_Error { public $code; public $msg; function __construct( $c = '', $m = '' ) { $this->code = $c; $this->msg = $m; } function get_error_code() { return $this->code; } function get_error_message() { return $this->msg; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
$GLOBALS['fake'] = [];
function get_option( $k, $d = false ) { return $GLOBALS['fake']['options'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['fake']['options'][ $k ] = $v; return true; }
function get_transient( $k ) { return $GLOBALS['fake']['tr'][ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['fake']['tr'][ $k ] = $v; return true; }
function wp_timezone() { return new DateTimeZone( 'Europe/London' ); }
function get_userdata( $id ) { return $GLOBALS['fake']['users'][ $id ] ?? false; }
function get_current_user_id() { return $GLOBALS['fake']['current']; }
function current_user_can( $cap ) { return in_array( $cap, $GLOBALS['fake']['caps'], true ); }
function current_time( $t ) { return '2027-01-05 10:00:00'; }
function add_action( $h, $cb = null ) { $GLOBALS['fake']['hooks'][ $h ][] = $cb; }
function add_filter() {}
function apply_filters( $h, $v ) { return ( $h === 'mfsd_ordering_now' && isset( $GLOBALS['mfsd_ordering_now_override'] ) ) ? $GLOBALS['mfsd_ordering_now_override'] : $v; }
function register_activation_hook() {}
function wp_next_scheduled() { return true; } function wp_schedule_event() {}
function dbDelta( $sql ) { $GLOBALS['fake']['dbdelta'][] = $sql; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function wp_kses( $s, $allowed ) { return $s; }
function admin_url( $p = '' ) { return 'https://example.test/wp-admin/' . $p; }
function wp_mail( $to, $s, $b ) { $GLOBALS['fake']['mail'][] = [ $to, $s ]; return true; }
function get_users() { return []; }
function home_url( $p = '' ) { return 'https://academy.test' . ( $p === '' ? '' : '/' . ltrim( $p, '/' ) ); }
function add_query_arg( $k, $v, $u ) { return $u . ( strpos( $u, '?' ) === false ? '?' : '&' ) . $k . '=' . $v; }
function get_permalink( $p ) { $id = is_object( $p ) ? $p->ID : $p; return $GLOBALS['fake']['permalinks'][ is_object( $p ) ? 'obj:' . $p->post_name . ':' . $p->post_parent : $id ] ?? ''; }
function is_404() { return $GLOBALS['fake']['is_404'] ?? false; }
function get_post_status( $id ) { return $GLOBALS['fake']['post_status'][ $id ] ?? 'publish'; }
class Redirected extends Exception {}
function wp_safe_redirect( $to, $code = 302 ) { $GLOBALS['fake']['redirect'] = [ $to, $code ]; throw new Redirected(); }
function get_pages( $a ) { return $GLOBALS['fake']['children'][ $a['child_of'] ] ?? []; }
if ( ! function_exists( 'mb_substr' ) ) { function mb_substr( $s, $a, $l = null ) { return substr( $s, $a, $l ); } }
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

/** In-memory fake of the queries mfsd-ordering makes. Counts queries. */
class Fake_WPDB {
    public $prefix = 'wp_';
    public $users = 'wp_users';
    public $columns = [];
    public $courses = [];
    public $enrolments = [];
    public $tasks = [];     // [ course_id, task_slug, display_name, sequence_order, active, unlock_day ]
    public $progress = [];  // [ student_id, task_slug, status ]
    public $alters = [];
    public $fail_alter = [];
    public $queries = 0;
    private $next_id = 100;

    function prepare( $q, ...$a ) { if ( count( $a ) === 1 && is_array( $a[0] ) ) $a = $a[0]; $i = 0; return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $a ) { $v = $a[ $i++ ] ?? ''; return $m[0] === '%d' ? (int) $v : "'" . addslashes( (string) $v ) . "'"; }, $q ); }
    function get_charset_collate() { return ''; }
    function suppress_errors( $s = true ) { return false; }
    private function task( $slug ) { foreach ( $this->tasks as $t ) if ( $t['task_slug'] === $slug ) return $t; return null; }
    private function prog( $sid, $slug ) { foreach ( $this->progress as $p ) if ( $p['student_id'] == $sid && $p['task_slug'] === $slug ) return $p; return null; }
    function get_col( $q, $x = 0 ) {
        $this->queries++;
        if ( preg_match( '/SHOW COLUMNS FROM `([^`]+)`/', $q, $m ) ) return $this->columns[ $m[1] ] ?? [];
        return [];
    }
    function query( $q ) {
        $this->queries++;
        if ( preg_match( '/ALTER TABLE `([^`]+)` ADD COLUMN `([^`]+)`/', $q, $m ) ) {
            $this->alters[] = "$m[1].$m[2]";
            if ( in_array( $m[2], $this->fail_alter, true ) ) return false;
            $this->columns[ $m[1] ][] = $m[2];
        }
        return true;
    }
    function get_row( $q ) {
        $this->queries++;
        if ( preg_match( '/FROM wp_mfsd_courses WHERE id = (\d+)/', $q, $m ) ) return isset( $this->courses[ $m[1] ] ) ? (object) $this->courses[ $m[1] ] : null;
        if ( preg_match( '/FROM wp_mfsd_enrolments WHERE student_id = (\d+) AND course_id = (\d+)/', $q, $m ) ) {
            foreach ( $this->enrolments as $e ) if ( $e['student_id'] == $m[1] && $e['course_id'] == $m[2] ) return (object) $e;
            return null;
        }
        if ( preg_match( "/FROM wp_mfsd_task_order\s+WHERE task_slug = '([^']+)' AND active = 1/", $q, $m ) ) {
            $t = $this->task( $m[1] ); return ( $t && $t['active'] ) ? (object) ( $t + [ 'id' => 1 ] ) : null;
        }
        if ( preg_match( "/FROM wp_mfsd_task_progress\s+WHERE student_id = (\d+) AND task_slug = '([^']+)'/", $q, $m ) ) {
            $p = $this->prog( $m[1], $m[2] ); return $p ? (object) $p : null;
        }
        return null;
    }
    function get_results( $q, $out = OBJECT ) {
        $this->queries++;
        if ( strpos( $q, 'SELECT task_slug, page_url FROM wp_mfsd_task_order' ) !== false ) {
            $active_only = strpos( $q, 'active = 1' ) !== false;
            $r = []; foreach ( $this->page_urls as $k => $v ) if ( $v !== '' && $v !== null && ! ( $active_only && in_array( $k, $this->inactive, true ) ) ) $r[] = (object) [ 'task_slug' => $k, 'page_url' => $v ]; return $r;
        }
        if ( strpos( $q, 'AS slug, unlock_day, active' ) !== false ) {
            $r = [];
            foreach ( $this->sorted() as $t ) $r[] = [ 'slug' => $t['task_slug'], 'unlock_day' => $t['unlock_day'], 'active' => $t['active'] ];
            return $r;
        }
        if ( strpos( $q, "COALESCE(p.status,'') AS pstatus" ) !== false && preg_match( '/p\.student_id = (\d+)/', $q, $m ) ) {
            $r = [];
            foreach ( $this->sorted() as $t ) {
                if ( ! $t['active'] ) continue;
                $p = $this->prog( $m[1], $t['task_slug'] );
                $r[] = (object) [ 'task_slug' => $t['task_slug'], 'display_name' => $t['display_name'], 'pstatus' => $p ? $p['status'] : '', 'sequence_order' => $t['sequence_order'] ];
            }
            return $r;
        }
        return [];
    }
    private function sorted() { $t = $this->tasks; usort( $t, function ( $a, $b ) { return $a['sequence_order'] <=> $b['sequence_order']; } ); return $t; }
    public $page_urls = []; public $inactive = [];
    function get_var( $q ) {
        $this->queries++;
        if ( preg_match( "/SELECT page_url FROM wp_mfsd_task_order WHERE task_slug = '([^']+)'/", $q, $m ) ) return $this->page_urls[ $m[1] ] ?? null;
        if ( preg_match( "/SELECT task_slug FROM wp_mfsd_task_order/", $q ) ) return null;
        if ( preg_match( '/p\.student_id = (\d+).*t\.course_id\s+= (\d+).*t\.sequence_order < (\d+)/s', $q, $m ) ) {
            $n = 0;
            foreach ( $this->tasks as $t ) {
                if ( $t['course_id'] != $m[2] || ! $t['active'] || $t['sequence_order'] >= $m[3] ) continue;
                $p = $this->prog( $m[1], $t['task_slug'] );
                if ( ! $p || $p['status'] !== 'completed' ) $n++;
            }
            return $n;
        }
        return 0;
    }
    function insert( $t, $d ) {
        $this->queries++;
        if ( $t === 'wp_mfsd_enrolments' ) { $d['id'] = $this->next_id++; $d += [ 'pacing_override' => 'none' ]; $this->enrolments[ $d['id'] ] = $d; }
        if ( $t === 'wp_mfsd_enrolment_log' ) $GLOBALS['fake']['log'][] = $d;
        return 1;
    }
    function update( $t, $d, $w ) {
        $this->queries++;
        if ( $t === 'wp_mfsd_task_order' && isset( $w['page_url'] ) ) { foreach ( $this->page_urls as $k => $v ) if ( $v === $w['page_url'] ) $this->page_urls[ $k ] = $d['page_url']; return 1; }
        if ( $t === 'wp_mfsd_enrolments' && isset( $this->enrolments[ $w['id'] ] ) ) $this->enrolments[ $w['id'] ] = array_merge( $this->enrolments[ $w['id'] ], $d );
        return 1;
    }
}

global $wpdb;
$wpdb = new Fake_WPDB();
require_once __DIR__ . '/../mfsd-ordering.php';
t_eq( true, in_array( 'mfsd_ordering_maybe_upgrade', $GLOBALS['fake']['hooks']['plugins_loaded'] ?? [], true ), 'plugins_loaded runs mfsd_ordering_maybe_upgrade on every request' );

/** Fresh fake site: one course, five tasks, one student (10), one parent (20), one admin (1). */
function fake_reset( $pacing = 1 ) {
    global $wpdb;
    $wpdb = new Fake_WPDB();
    $wpdb->columns = [
        'wp_mfsd_courses'     => [ 'id', 'course_name', 'course_slug', 'active' ],
        'wp_mfsd_task_order'  => [ 'id', 'course_id', 'week', 'task_no', 'sequence_order', 'task_slug' ],
        'wp_mfsd_enrolments'  => [ 'id', 'student_id', 'course_id', 'enrolled_date' ],
    ];
    $GLOBALS['fake'] = [ 'options' => [], 'tr' => [], 'hooks' => [], 'users' => [
        10 => (object) [ 'ID' => 10, 'roles' => [ 'student' ] ],
        20 => (object) [ 'ID' => 20, 'roles' => [ 'parent' ] ],
        1  => (object) [ 'ID' => 1,  'roles' => [ 'administrator' ] ],
    ], 'current' => 0, 'caps' => [], 'mail' => [], 'log' => [] ];
    $wpdb->courses[1] = [ 'id' => 1, 'course_name' => 'Foundation', 'pacing_enabled' => $pacing, 'unlock_time' => '07:00:00', 'length_weeks' => 6 ];
    $wpdb->tasks = [
        [ 'course_id' => 1, 'task_slug' => 'solution_lens',    'display_name' => 'Solution Lens',    'sequence_order' => 1, 'active' => 1, 'unlock_day' => 0 ],
        [ 'course_id' => 1, 'task_slug' => 'word_association', 'display_name' => 'Word Association', 'sequence_order' => 2, 'active' => 1, 'unlock_day' => 2 ],
        [ 'course_id' => 1, 'task_slug' => 'rag_week_1',       'display_name' => 'Weekly Check-in',  'sequence_order' => 3, 'active' => 1, 'unlock_day' => 5 ],
        [ 'course_id' => 1, 'task_slug' => 'who_am_i',         'display_name' => 'Who Am I',         'sequence_order' => 4, 'active' => 1, 'unlock_day' => 7 ],
        [ 'course_id' => 1, 'task_slug' => 'super_strengths',  'display_name' => 'Super Strengths',  'sequence_order' => 5, 'active' => 1, 'unlock_day' => 9 ],
    ];
}
function fake_migrated( $pacing = 1 ) { fake_reset( $pacing ); mfsd_ordering_migrate_columns(); mfsd_ordering_reset_cache(); }
function fake_done( $sid, $slug, $status = 'completed' ) { $GLOBALS['wpdb']->progress[] = [ 'student_id' => $sid, 'task_slug' => $slug, 'status' => $status ]; }
function fake_enrol( $sid, $start, $override = 'none' ) { $GLOBALS['wpdb']->enrolments[] = [ 'id' => 50 + $sid, 'student_id' => $sid, 'course_id' => 1, 'start_date' => $start, 'pacing_override' => $override ]; mfsd_ordering_reset_cache(); }
/** Freeze "now" for the pacing layer. */
function fake_now( $s ) { $GLOBALS['mfsd_ordering_now_override'] = new DateTimeImmutable( $s, wp_timezone() ); }

// ── Migration (M1/M2) ───────────────────────────────────────
fake_reset();
t_eq( false, mfsd_ordering_schema_ok(), 'before migration: schema not ok → pacing off' );
t_true( mfsd_ordering_migrate_columns(), 'migration adds every column' );
t_eq( 11, count( $wpdb->alters ), 'eleven columns added' );
t_true( mfsd_ordering_schema_ok(), 'after migration: schema ok' );
$wpdb->alters = [];
mfsd_ordering_migrate_columns();
t_eq( 0, count( $wpdb->alters ), 'second run adds nothing (idempotent)' );

fake_reset();
$wpdb->fail_alter = [ 'start_date' ];
t_eq( false, mfsd_ordering_migrate_columns(), 'a failed ALTER is reported' );
t_eq( false, mfsd_ordering_schema_ok(), 'failed migration keeps pacing off (never "no start date")' );
t_eq( false, mfsd_ordering_pacing_context( 10, 1, true )['paced'], 'student not paced while a column is missing' );

// Front-end request straight after the version change: plugins_loaded runs the install.
fake_reset( 0 ); // a newly added pacing_enabled column is 0
$GLOBALS['fake']['options']['mfsd_ordering_db_version'] = '1.6.0';
mfsd_ordering_maybe_upgrade();
t_eq( MFSD_ORDERING_VERSION, get_option( 'mfsd_ordering_db_version' ), 'version recorded after a clean upgrade' );
t_true( mfsd_ordering_schema_ok(), 'front-end request migrated the columns' );
t_eq( 'available', mfsd_get_task_status( 10, 'solution_lens' ), 'and locks nobody (pacing off by default on a new column)' );

// Review S1: a failed migration is retried (not stuck until the next version).
fake_reset();
$GLOBALS['fake']['options']['mfsd_ordering_db_version'] = '1.6.0';
$wpdb->fail_alter = [ 'start_date' ];
mfsd_ordering_maybe_upgrade();
t_eq( false, mfsd_ordering_schema_ok(), 'first attempt failed' );
$wpdb->fail_alter = [];
mfsd_ordering_maybe_upgrade();
t_eq( false, mfsd_ordering_schema_ok(), 'retry is throttled (no ALTER storm on every request)' );
$GLOBALS['fake']['tr'] = [];
mfsd_ordering_maybe_upgrade();
t_true( mfsd_ordering_schema_ok(), 'retried after the throttle window' );

// ── Pacing off = exactly 1.6.0 (review: regressions) ───────
fake_migrated( 0 );
t_eq( 'available', mfsd_get_task_status( 10, 'solution_lens' ), 'pacing off: first task available' );
t_eq( 'locked', mfsd_get_task_status( 10, 'word_association' ), 'pacing off: second task sequence-locked' );
fake_done( 10, 'solution_lens' );
t_eq( 'available', mfsd_get_task_status( 10, 'word_association' ), 'pacing off: opens once the first is done (no start date needed)' );
t_eq( 'not_configured', mfsd_get_task_status( 10, 'nope' ), 'unknown slug: not_configured' );
$msg = mfsd_ordering_locked_message( 'rag_week_1', 10 );
t_true( strpos( $msg, 'You need to complete <strong>Word Association</strong> before you can start this activity.' ) !== false, 'pacing off: 1.6.0 message text' );
t_true( strpos( $msg, 'Activity Locked' ) !== false, 'pacing off: 1.6.0 title' );

// Review S2: pacing off skips the pacing queries.
fake_migrated( 0 );
fake_done( 10, 'solution_lens' );
mfsd_ordering_reset_cache();
$wpdb->queries = 0;
mfsd_get_task_status( 10, 'word_association' );
t_true( $wpdb->queries <= 4, 'pacing off: one status check costs at most 4 queries (was ' . $wpdb->queries . ')' );

// ── End-to-end lock with pacing on ─────────────────────────
fake_migrated( 1 );
fake_enrol( 10, '2027-01-04' );
fake_now( '2027-01-06 06:59' );
fake_done( 10, 'solution_lens' );
t_eq( [ 'reason' => 'schedule', 'unlock_at' => '2027-01-06 07:00:00' ], mfsd_get_task_lock( 10, 'word_association' ), 'paced: Wednesday task waits for 07:00' );
t_eq( 'locked', mfsd_get_task_status( 10, 'word_association' ), 'paced: status locked' );
$GLOBALS['fake']['current'] = 0; mfsd_ordering_reset_cache();
t_eq( 'schedule', mfsd_get_task_lock( 10, 'word_association' )['reason'], 'no current user (cron): still paced by the child role' );
$GLOBALS['fake']['current'] = 1; mfsd_ordering_reset_cache();
t_eq( 'schedule', mfsd_get_task_lock( 10, 'word_association' )['reason'], 'admin logged in: the child is still paced' );
t_eq( 'available', mfsd_get_task_status( 1, 'solution_lens' ), 'admin checked: never paced' );
fake_now( '2027-01-06 07:00' );
t_eq( 'available', mfsd_get_task_status( 10, 'word_association' ), 'paced: opens at 07:00' );

// Locked-message wording for each reason.
fake_now( '2027-01-06 06:00' );
$m = mfsd_ordering_locked_message( 'word_association', 10 );
t_true( strpos( $m, 'This activity opens on <strong>Wednesday 6 January at 7am</strong>. Steve will see you then.' ) !== false, 'message: this task waiting for its date' );
$m = mfsd_ordering_locked_message( 'super_strengths', 10 );
t_true( strpos( $m, 'Your next activity, <strong>Word Association</strong>, opens on <strong>Wednesday 6 January at 7am</strong>.' ) !== false, 'message: next task waiting for its date, clicked further ahead' );
fake_now( '2027-01-07 09:00' );
$m = mfsd_ordering_locked_message( 'super_strengths', 10 );
t_true( strpos( $m, 'You need to complete <strong>Word Association</strong> before you can start this activity.' ) !== false, 'message: next task open → finish it first' );
fake_migrated( 1 );
$m = mfsd_ordering_locked_message( 'solution_lens', 10 );
t_true( strpos( $m, "Your course hasn't got a start date yet." ) !== false, 'message: no start date' );
t_eq( 'no_start_date', mfsd_get_task_lock( 10, 'solution_lens' )['reason'], 'paced child with no enrolment locked' );
fake_enrol( 10, null, 'off' );
t_eq( 'available', mfsd_get_task_status( 10, 'solution_lens' ), 'test family with no start date: not locked' );

// ── Start-date preview (review S4) ─────────────────────────
fake_migrated( 1 );
fake_enrol( 10, '2027-01-11' );          // starts next week
fake_now( '2027-01-10 09:00' );          // Sunday: Wed and Sat dates of a 4 Jan start have both passed
fake_done( 10, 'solution_lens' );
$p = mfsd_preview_start_date_change( 10, 1, '2027-01-04' );
t_eq( [ 'Word Association' ], $p['unlock'], 'preview lists only tasks that would really open (order respected)' );
t_eq( [], $p['relock'], 'nothing re-locks' );
$GLOBALS['wpdb']->enrolments[ array_key_last( $GLOBALS['wpdb']->enrolments ) ]['start_date'] = '2027-01-04'; mfsd_ordering_reset_cache();
$p = mfsd_preview_start_date_change( 10, 1, '2027-01-18' );
t_eq( [ 'Word Association' ], $p['relock'], 'moving later re-locks the open, untouched task' );

// ── mfsd_enrol_student (3.7, S6) ────────────────────────────
fake_migrated( 1 );
t_eq( 'not_monday', mfsd_enrol_student( 10, 1, '2027-01-05' )->get_error_code(), 'non-Monday refused' );
t_eq( 'not_student', mfsd_enrol_student( 20, 1, '2027-01-04' )->get_error_code(), 'non-student refused' );
t_true( mfsd_enrol_student( 10, 1, '2027-01-04' ) === true, 'Monday enrol works' );
t_eq( 'already_enrolled', mfsd_enrol_student( 10, 1, '2027-01-11' )->get_error_code(), 're-enrol refused (S6)' );
t_eq( '2027-01-04', mfsd_ordering_pacing_context( 10, 1 )['start_date'], 're-enrol did not move the start date' );
t_eq( 'enrol', end( $GLOBALS['fake']['log'] )['action'], 'enrol logged' );

// ── mfsd_set_start_date (3.7) ───────────────────────────────
t_eq( 'forbidden', mfsd_set_start_date( 10, 1, '2027-01-11' )->get_error_code(), 'non-admin cannot change a start date' );
$GLOBALS['fake']['caps'] = [ 'manage_options' ];
t_eq( 'not_monday', mfsd_set_start_date( 10, 1, '2027-01-12' )->get_error_code(), 'admin still needs a Monday' );
t_true( mfsd_set_start_date( 10, 1, '2027-01-11' ) === true, 'admin change works' );
$last = end( $GLOBALS['fake']['log'] );
t_eq( [ 'start_date', '2027-01-04', '2027-01-11' ], [ $last['action'], $last['old_value'], $last['new_value'] ], 'change logged with old and new' );

// ── Test family (3.5) ───────────────────────────────────────
t_true( mfsd_set_pacing_override( 10, 1, 'off', 20, 'Mark test' ) === true, 'test family on' );
t_eq( false, mfsd_ordering_pacing_context( 10, 1 )['paced'], 'test family child not paced' );
t_true( mfsd_set_pacing_override( 10, 1, 'none' ) === true, 'test family off' );
t_true( mfsd_ordering_pacing_context( 10, 1 )['paced'], 'paced again' );
$GLOBALS['fake']['caps'] = [];
t_eq( 'forbidden', mfsd_set_pacing_override( 10, 1, 'off' )->get_error_code(), 'non-admin cannot set a test family' );

unset( $GLOBALS['mfsd_ordering_now_override'] );

// ── Task page addresses (section 6) ────────────────────────
fake_migrated( 0 );
$wpdb->page_urls = [ 'dream_life' => '/foundation/dream-life/' ];
t_eq( 'https://academy.test/foundation/dream-life/', mfsd_get_task_page_url( 'dream_life', '/foundation/week-2/dream-life/' ), 'Task Order page address wins' );
t_eq( 'https://academy.test/foundation/dream-life/?student_id=10', mfsd_get_task_page_url( 'dream_life', '', 10 ), 'with student_id for parent links' );
t_eq( 'https://academy.test/foundation/week-2/wider-interests/', mfsd_get_task_page_url( 'wider_interests', '/foundation/week-2/wider-interests/' ), 'no page address yet: the plugin fallback' );
t_eq( '', mfsd_get_task_page_url( 'unknown' ), 'nothing known: empty' );
$wpdb->page_urls['who_inspired'] = 'https://academy.test/foundation/who-inspired/';
t_eq( [ 'dream_life' => 'https://academy.test/foundation/dream-life/', 'who_inspired' => 'https://academy.test/foundation/who-inspired/' ], mfsd_get_task_page_urls(), 'every task with a page address, absolute' );

// ── A moved page: old address remembered, Task Order follows ──
fake_migrated( 0 );
$wpdb->page_urls = [ 'dream_life' => '/foundation/week-2/dream-life/' ];
$before = (object) [ 'ID' => 147, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'dream-life', 'post_parent' => 20 ];
$after  = (object) [ 'ID' => 147, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'dream-life', 'post_parent' => 1 ];
$GLOBALS['fake']['permalinks'] = [ 'obj:dream-life:20' => 'https://academy.test/foundation/week-2/dream-life/', 147 => 'https://academy.test/foundation/dream-life/' ];
mfsd_ordering_page_moved( 147, $after, $before );
t_eq( [ '/foundation/week-2/dream-life/' => 147 ], get_option( 'mfsd_ordering_moved_pages' ), 'old address remembered' );
t_eq( '/foundation/dream-life/', $wpdb->page_urls['dream_life'], 'Task Order page address follows the move' );
$wpdb->page_urls['wider'] = '/elsewhere/';
mfsd_ordering_page_moved( 147, $after, $after );
t_eq( 1, count( get_option( 'mfsd_ordering_moved_pages' ) ), 'saved without moving: nothing recorded' );
$post = (object) [ 'ID' => 5, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'x', 'post_parent' => 0 ];
mfsd_ordering_page_moved( 5, $post, (object) [ 'ID' => 5, 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'y', 'post_parent' => 0 ] );
t_eq( 1, count( get_option( 'mfsd_ordering_moved_pages' ) ), 'blog posts ignored' );

// ── Redirects (review S3) ──────────────────────────────────
function try_redirect( $uri ) { $_SERVER['REQUEST_URI'] = $uri; $GLOBALS['fake']['redirect'] = null; try { mfsd_ordering_redirect_moved(); } catch ( Redirected $e ) {} return $GLOBALS['fake']['redirect']; }
update_option( 'mfsd_ordering_moved_pages', [ '/foundation/week-2/dream-life/' => 147 ] );
$GLOBALS['fake']['permalinks'][147] = 'https://academy.test/foundation/dream-life/';
$GLOBALS['fake']['is_404'] = true;
t_eq( [ 'https://academy.test/foundation/dream-life/?student_id=10', 301 ], try_redirect( '/foundation/week-2/dream-life/?student_id=10' ), 'old address 301s to the page, query kept' );
t_eq( [ 'https://academy.test/foundation/dream-life/', 301 ], try_redirect( '/foundation/week-2/dream-life' ), 'without a trailing slash too' );
t_eq( null, try_redirect( '/foundation/other/' ), 'unknown address: no redirect' );
$GLOBALS['fake']['post_status'][147] = 'draft';
t_eq( null, try_redirect( '/foundation/week-2/dream-life/' ), 'page no longer published: no redirect' );
$GLOBALS['fake']['post_status'][147] = 'publish';
$GLOBALS['fake']['is_404'] = false;
t_eq( null, try_redirect( '/foundation/week-2/dream-life/' ), 'the old address is in use again (not a 404): no redirect' );
$GLOBALS['fake']['is_404'] = false;

// ── Page address list: active rows only, one query per request (review S2 / minor) ──
fake_migrated( 0 );
$wpdb->page_urls = [ 'dream_life' => '/foundation/dream-life/', 'old_task' => '/foundation/old/' ];
$wpdb->inactive = [ 'old_task' ];
mfsd_ordering_reset_cache();
t_eq( [ 'dream_life' => 'https://academy.test/foundation/dream-life/' ], mfsd_get_task_page_urls(), 'inactive rows left out' );
$wpdb->queries = 0;
for ( $i = 0; $i < 8; $i++ ) mfsd_get_task_page_urls();
t_eq( 0, $wpdb->queries, 'eight calls in one request: no extra queries' );

// A parent page moves: its children's old addresses are remembered too.
fake_migrated( 0 );
$wpdb->page_urls = [ 'rag_week_2' => '/foundation/week-2/week-2-rag/' ];
$pb = (object) [ 'ID' => 20, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'week-2', 'post_parent' => 1 ];
$pa = (object) [ 'ID' => 20, 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'week-2-old', 'post_parent' => 1 ];
$GLOBALS['fake']['permalinks'] = [ 'obj:week-2:1' => 'https://academy.test/foundation/week-2/', 20 => 'https://academy.test/foundation/week-2-old/', 30 => 'https://academy.test/foundation/week-2-old/week-2-rag/' ];
$GLOBALS['fake']['children'][20] = [ (object) [ 'ID' => 30 ] ];
mfsd_ordering_page_moved( 20, $pa, $pb );
$map = get_option( 'mfsd_ordering_moved_pages' );
t_eq( 30, $map['/foundation/week-2/week-2-rag/'] ?? null, 'child page old address remembered' );
t_eq( '/foundation/week-2-old/week-2-rag/', $wpdb->page_urls['rag_week_2'], 'child task page address follows' );
