<?php
/** Pure pacing logic tests (spec #27 v1.5.0 sections 3.1–3.8). */

$tz = new DateTimeZone( 'Europe/London' );
$P  = 'MFSD_Pacing';

// ── effective_days: NULL inheritance (3.3) ─────────────────
$rows = [
    [ 'slug' => 'a', 'unlock_day' => null, 'active' => 1 ], // first row NULL → 0
    [ 'slug' => 'b', 'unlock_day' => 2,    'active' => 1 ],
    [ 'slug' => 'c', 'unlock_day' => 5,    'active' => 1 ],
    [ 'slug' => 'wheel', 'unlock_day' => 28, 'active' => 1 ],
    [ 'slug' => 'debate', 'unlock_day' => null, 'active' => 1 ], // opens with the Wheel
    [ 'slug' => 'ladder', 'unlock_day' => 30, 'active' => 0 ],   // inactive still passes its day on
    [ 'slug' => 'rag5', 'unlock_day' => null, 'active' => 1 ],
];
$eff = $P::effective_days( $rows );
t_eq( 0,  $eff['a'],      'first row NULL defaults to 0' );
t_eq( 2,  $eff['b'],      'explicit day kept' );
t_eq( 28, $eff['debate'], 'Debate NULL inherits the Wheel day' );
t_eq( 30, $eff['rag5'],   'inactive row passes its day on' );

// ── default schedule (3.2) ─────────────────────────────────
t_eq( 0,  $P::default_day( 1, 1, false ), 'W1 task 1 Monday' );
t_eq( 2,  $P::default_day( 1, 2, false ), 'W1 task 2 Wednesday' );
t_eq( 5,  $P::default_day( 1, 3, true ),  'W1 RAG Saturday' );
t_eq( 30, $P::default_day( 5, 2, false ), 'W5 task 2' );
t_eq( 40, $P::default_day( 6, 9, true ),  'W6 RAG Saturday whatever its task number' );

// ── unlock_at: calendar days, 07:00 local across BST (3.3) ──
$u = $P::unlock_at( '2027-03-22', 7, '07:00:00', $tz ); // clocks go forward 28 Mar 2027
t_eq( '2027-03-29 07:00:00', $u->format( 'Y-m-d H:i:s' ), 'unlock stays 07:00 local across BST start' );
t_eq( '+01:00', $u->format( 'P' ), 'BST offset applied' );
$u2 = $P::unlock_at( '2027-11-01', 0, '07:00:00', $tz );
t_eq( '+00:00', $u2->format( 'P' ), 'GMT offset in winter' );

// ── Monday rules (3.7) ─────────────────────────────────────
t_true( $P::is_monday( '2027-01-04', $tz ), '4 Jan 2027 is a Monday' );
t_eq( false, $P::is_monday( '2027-01-05', $tz ), 'Tuesday refused' );
t_eq( false, $P::is_monday( 'not-a-date', $tz ), 'junk refused' );
t_eq( false, $P::is_monday( '2027-02-31', $tz ), 'impossible date refused' );
t_eq( '2027-01-04', $P::next_monday( new DateTimeImmutable( '2027-01-04 15:00', $tz ) ), 'Monday is today' );
t_eq( '2027-01-11', $P::next_monday( new DateTimeImmutable( '2027-01-05 09:00', $tz ) ), 'Tuesday → next Monday' );
t_eq( '2027-01-11', $P::next_monday( new DateTimeImmutable( '2027-01-10 23:30', $tz ) ), 'Sunday night → next day' );

// ── course_week (3.8) ──────────────────────────────────────
$start = '2027-01-04';
t_eq( 0, $P::course_week( $start, new DateTimeImmutable( '2027-01-03 12:00', $tz ), 6, $tz ), 'before start → 0' );
t_eq( 1, $P::course_week( $start, new DateTimeImmutable( '2027-01-04 00:00', $tz ), 6, $tz ), 'start Monday 00:00 → 1' );
t_eq( 1, $P::course_week( $start, new DateTimeImmutable( '2027-01-10 23:59', $tz ), 6, $tz ), 'Sunday night → still 1' );
t_eq( 2, $P::course_week( $start, new DateTimeImmutable( '2027-01-11 00:00', $tz ), 6, $tz ), 'next Monday → 2' );
t_eq( 6, $P::course_week( $start, new DateTimeImmutable( '2027-06-01 10:00', $tz ), 6, $tz ), 'after the end → length' );

// ── decide: lock reasons (3.3) ─────────────────────────────
$now   = new DateTimeImmutable( '2027-01-06 06:59', $tz ); // Wed before 07:00
$after = new DateTimeImmutable( '2027-01-06 07:00', $tz );
$base  = [ 'progress' => '', 'sequence_blocked' => false, 'paced' => true, 'start_date' => '2027-01-04', 'day' => 2, 'unlock_time' => '07:00:00' ];

t_eq( 'schedule', $P::decide( $base, $now, $tz )['reason'], 'before 07:00 Wed → schedule' );
t_eq( '2027-01-06 07:00:00', $P::decide( $base, $now, $tz )['unlock_at'], 'unlock_at given (site local)' );
t_eq( null, $P::decide( $base, $after, $tz )['reason'], 'at 07:00 → open' );
t_eq( 'sequence', $P::decide( [ 'sequence_blocked' => true ] + $base, $after, $tz )['reason'], 'sequence still locks' );
t_eq( 'sequence', $P::decide( [ 'sequence_blocked' => true ] + $base, $now, $tz )['reason'], 'sequence wins over schedule' );
t_eq( 'no_start_date', $P::decide( [ 'start_date' => null, 'sequence_blocked' => true ] + $base, $after, $tz )['reason'], 'paced with no start date → no_start_date first' );
t_eq( null, $P::decide( [ 'paced' => false, 'start_date' => null ] + $base, $now, $tz )['reason'], 'not paced → schedule ignored' );
t_eq( 'sequence', $P::decide( [ 'paced' => false, 'sequence_blocked' => true ] + $base, $now, $tz )['reason'], 'not paced → sequence only' );
t_eq( null, $P::decide( [ 'progress' => 'in_progress', 'start_date' => '2027-02-01' ] + $base, $now, $tz )['reason'], 'in_progress never re-locked' );
t_eq( null, $P::decide( [ 'progress' => 'completed', 'sequence_blocked' => true ] + $base, $now, $tz )['reason'], 'completed never re-locked' );
// catch-up: an overdue task opens (date passed long ago)
t_eq( null, $P::decide( [ 'day' => 0 ] + $base, new DateTimeImmutable( '2027-02-20 10:00', $tz ), $tz )['reason'], 'overdue task opens (catch-up)' );

// ── is_paced: student role of $student_id only (3.3, S1) ───
t_true( $P::is_paced( [ 'student' ], true, true, 'none' ), 'student, pacing on, schema ok → paced' );
t_eq( false, $P::is_paced( [ 'administrator' ], true, true, 'none' ), 'admin never paced' );
t_eq( false, $P::is_paced( [ 'parent' ], true, true, 'none' ), 'parent never paced' );
t_eq( false, $P::is_paced( [], true, true, 'none' ), 'no roles (no such user) never paced' );
t_eq( false, $P::is_paced( [ 'student' ], false, true, 'none' ), 'course pacing off' );
t_eq( false, $P::is_paced( [ 'student' ], true, false, 'none' ), 'schema not migrated → pacing off (M2)' );
t_eq( false, $P::is_paced( [ 'student' ], true, true, 'off' ), 'test family → not paced' );
t_true( $P::is_paced( [ 'student' ], true, true, null ), 'no enrolment still paced (then no_start_date)' );

// ── message target: first unfinished task waiting for its date (3.3) ──
$tasks = [
    [ 'slug' => 'a', 'name' => 'Solution Lens',    'progress' => 'completed', 'unlock_at' => '2027-01-04 07:00:00' ],
    [ 'slug' => 'b', 'name' => 'Word Association', 'progress' => '',          'unlock_at' => '2027-01-06 07:00:00' ],
    [ 'slug' => 'c', 'name' => 'RAG 1',            'progress' => '',          'unlock_at' => '2027-01-09 07:00:00' ],
];
$m = $P::message_target( $tasks, '2027-01-05 10:00:00' );
t_eq( 'b', $m['slug'], 'first unfinished task named' );
t_eq( 'date', $m['kind'], 'it is waiting for its date → date message' );
$m2 = $P::message_target( $tasks, '2027-01-07 10:00:00' );
t_eq( 'finish', $m2['kind'], 'first unfinished is open → finish message' );
t_eq( null, $P::message_target( [ [ 'slug' => 'a', 'name' => 'x', 'progress' => 'completed', 'unlock_at' => null ] ], '2027-01-07 10:00:00' ), 'all done → no target' );

// ── migration: missing columns, idempotent (3.1, M1/M2) ────
$want = [ 'start_date' => 'DATE NULL', 'pacing_override' => "VARCHAR(10) NOT NULL DEFAULT 'none'" ];
t_eq( [ 'start_date' => 'DATE NULL', 'pacing_override' => "VARCHAR(10) NOT NULL DEFAULT 'none'" ], $P::missing_columns( [ 'id', 'student_id' ], $want ), 'both missing' );
t_eq( [ 'pacing_override' => "VARCHAR(10) NOT NULL DEFAULT 'none'" ], $P::missing_columns( [ 'id', 'START_DATE' ], $want ), 'present column (any case) skipped' );
t_eq( [], $P::missing_columns( [ 'start_date', 'pacing_override' ], $want ), 'second run adds nothing' );

// ── pacing check / dry run (3.6, S4) ───────────────────────
$planned   = [ 'solution_lens', 'word_association', 'rag_week_1', 'personality_test_week_1', 'super_strengths', 'rag_week_2', 'junk_jobs' ];
$completed = [ 'solution_lens', 'word_association', 'super_strengths', 'rag_week_1', 'junk_jobs' ];
t_eq( [ 'personality_test_week_1', 'rag_week_2' ], $P::out_of_order( $planned, $completed ), 'unfinished tasks before the highest completed one' );
t_eq( [], $P::out_of_order( $planned, [] ), 'nothing done → nothing out of order' );
t_eq( [], $P::out_of_order( $planned, [ 'solution_lens', 'word_association' ] ), 'done in order → fine' );

// ── planned order parsing (3.6) ────────────────────────────
$parsed = $P::parse_plan( "solution_lens, 1, 1\n\n word_association ,1,2\nrag_week_1,1,3\n" );
t_eq( 3, count( $parsed['rows'] ), 'three rows parsed, blank line skipped' );
t_eq( [ 'slug' => 'word_association', 'week' => 1, 'task_no' => 2 ], $parsed['rows'][1], 'row trimmed and typed' );
t_eq( [], $parsed['errors'], 'no errors' );
$bad = $P::parse_plan( "a,1,1\na,2,1\nb,x,1\nc,1" );
t_eq( 3, count( $bad['errors'] ), 'duplicate slug, bad week, missing field all reported' );
