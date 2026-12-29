<?php
/**
 * MFSD_Pacing — pure pacing logic for the course time gate (#27 spec v1.5.0).
 * No WordPress calls here, so every rule is unit-tested (tests/test-pacing.php).
 * All dates use DateTimeImmutable in the site time zone; days are calendar days.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class MFSD_Pacing {

    const DAY_TASK_1 = 0; // Monday
    const DAY_TASK_2 = 2; // Wednesday
    const DAY_RAG    = 5; // Saturday

    /**
     * Effective unlock day per slug. Rows in sequence order; NULL inherits the
     * nearest earlier row's effective day (inactive rows count). First NULL = 0.
     *
     * @param array $rows [ ['slug'=>, 'unlock_day'=>int|null, 'active'=>0|1], ... ]
     * @return array [ slug => int ]
     */
    public static function effective_days( array $rows ): array {
        $out  = [];
        $prev = 0;
        foreach ( $rows as $r ) {
            $day = ( $r['unlock_day'] === null || $r['unlock_day'] === '' ) ? $prev : max( 0, (int) $r['unlock_day'] );
            $out[ (string) $r['slug'] ] = $day;
            $prev = $day;
        }
        return $out;
    }

    /** Default schedule: task 1 Monday, task 2 Wednesday, RAG Saturday of week N. */
    public static function default_day( int $week, int $task_no, bool $is_rag ): int {
        $base = ( max( 1, $week ) - 1 ) * 7;
        if ( $is_rag )        return $base + self::DAY_RAG;
        if ( $task_no >= 2 )  return $base + self::DAY_TASK_2;
        return $base + self::DAY_TASK_1;
    }

    /** start_date + N calendar days at the unlock time, in $tz. */
    public static function unlock_at( string $start_date, int $day, string $time, DateTimeZone $tz ): DateTimeImmutable {
        $t = preg_match( '/^\d{2}:\d{2}(:\d{2})?$/', $time ) ? $time : '07:00:00';
        $d = new DateTimeImmutable( $start_date . ' 00:00:00', $tz );
        if ( $day > 0 ) $d = $d->modify( '+' . $day . ' days' );
        [ $h, $m ] = array_map( 'intval', explode( ':', $t ) );
        return $d->setTime( $h, $m, 0 );
    }

    /** True if $ymd is a real date that falls on a Monday in $tz. */
    public static function is_monday( string $ymd, DateTimeZone $tz ): bool {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd ) ) return false;
        $d = DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, $tz );
        if ( ! $d || $d->format( 'Y-m-d' ) !== $ymd ) return false;
        return $d->format( 'N' ) === '1';
    }

    /** The Monday on or after $now (a Monday is today). Returns Y-m-d. */
    public static function next_monday( DateTimeImmutable $now ): string {
        $dow = (int) $now->format( 'N' );
        return $dow === 1 ? $now->format( 'Y-m-d' ) : $now->modify( '+' . ( 8 - $dow ) . ' days' )->format( 'Y-m-d' );
    }

    /** Calendar course week from the start date: 0 before it, capped at $length after the end. */
    public static function course_week( string $start_date, DateTimeImmutable $now, int $length, DateTimeZone $tz ): int {
        $start = new DateTimeImmutable( $start_date . ' 00:00:00', $tz );
        $today = new DateTimeImmutable( $now->setTimezone( $tz )->format( 'Y-m-d' ) . ' 00:00:00', $tz );
        if ( $today < $start ) return 0;
        $days = (int) $start->diff( $today )->days;
        return min( max( 1, $length ), intdiv( $days, 7 ) + 1 );
    }

    /**
     * Whether a child is paced. $roles are the roles of the student ID being checked
     * (never the logged-in user). $override is the enrolment's pacing_override, or
     * null when there is no enrolment (still paced → no_start_date).
     */
    public static function is_paced( array $roles, bool $course_pacing, bool $schema_ok, ?string $override ): bool {
        if ( ! $schema_ok || ! $course_pacing ) return false;
        if ( ! in_array( 'student', $roles, true ) ) return false;
        return $override !== 'off';
    }

    /**
     * Lock decision for one task.
     * $in: progress ('', 'in_progress', 'completed'), sequence_blocked, paced,
     *      start_date (Y-m-d|null), day (effective unlock day), unlock_time.
     * Returns [ 'reason' => null|'no_start_date'|'sequence'|'schedule', 'unlock_at' => 'Y-m-d H:i:s'|null ].
     */
    public static function decide( array $in, DateTimeImmutable $now, DateTimeZone $tz ): array {
        $open = [ 'reason' => null, 'unlock_at' => null ];
        if ( in_array( $in['progress'] ?? '', [ 'in_progress', 'completed' ], true ) ) return $open;

        $at = null;
        if ( ! empty( $in['paced'] ) ) {
            if ( empty( $in['start_date'] ) ) return [ 'reason' => 'no_start_date', 'unlock_at' => null ];
            $at = self::unlock_at( (string) $in['start_date'], (int) ( $in['day'] ?? 0 ), (string) ( $in['unlock_time'] ?? '07:00:00' ), $tz );
        }
        $at_s = $at ? $at->format( 'Y-m-d H:i:s' ) : null;

        if ( ! empty( $in['sequence_blocked'] ) ) return [ 'reason' => 'sequence', 'unlock_at' => $at_s ];
        if ( $at && $now->setTimezone( $tz ) < $at ) return [ 'reason' => 'schedule', 'unlock_at' => $at_s ];
        return [ 'reason' => null, 'unlock_at' => $at_s ];
    }

    /**
     * What the locked message should point at: the child's first unfinished task.
     * $tasks in sequence order: [ slug, name, progress, unlock_at (Y-m-d H:i:s|null) ].
     * Returns [ 'slug', 'name', 'kind' => 'date'|'finish', 'unlock_at' ] or null.
     */
    public static function message_target( array $tasks, string $now_local ): ?array {
        foreach ( $tasks as $t ) {
            if ( ( $t['progress'] ?? '' ) === 'completed' ) continue;
            $waiting = ! empty( $t['unlock_at'] ) && $now_local < $t['unlock_at'];
            return [ 'slug' => $t['slug'], 'name' => $t['name'], 'kind' => $waiting ? 'date' : 'finish', 'unlock_at' => $t['unlock_at'] ?? null ];
        }
        return null;
    }

    /** Columns from $wanted (name => definition) not in $existing (case-insensitive). */
    public static function missing_columns( array $existing, array $wanted ): array {
        $have = array_map( 'strtolower', $existing );
        $out  = [];
        foreach ( $wanted as $col => $def ) {
            if ( ! in_array( strtolower( $col ), $have, true ) ) $out[ $col ] = $def;
        }
        return $out;
    }

    /** Unfinished tasks sequenced before the child's highest completed task. */
    public static function out_of_order( array $planned_slugs, array $completed_slugs ): array {
        $done = array_flip( $completed_slugs );
        $last = -1;
        foreach ( $planned_slugs as $i => $s ) if ( isset( $done[ $s ] ) ) $last = $i;
        $out = [];
        for ( $i = 0; $i < $last; $i++ ) {
            if ( ! isset( $done[ $planned_slugs[ $i ] ] ) ) $out[] = $planned_slugs[ $i ];
        }
        return $out;
    }

    /**
     * Parse a planned order: one "slug, week, task_no" per line.
     * Returns [ 'rows' => [ [slug, week, task_no], ... ], 'errors' => [ string, ... ] ].
     */
    public static function parse_plan( string $text ): array {
        $rows = []; $errors = []; $seen = [];
        foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $n => $line ) {
            $line = trim( $line );
            if ( $line === '' ) continue;
            $p = array_map( 'trim', explode( ',', $line ) );
            $ln = $n + 1;
            if ( count( $p ) !== 3 ) { $errors[] = "Line $ln: needs slug, week, task number"; continue; }
            [ $slug, $w, $tn ] = $p;
            if ( ! preg_match( '/^[a-z0-9_]+$/', $slug ) )        { $errors[] = "Line $ln: bad slug"; continue; }
            if ( ! ctype_digit( $w ) || (int) $w < 1 )             { $errors[] = "Line $ln: bad week"; continue; }
            if ( ! ctype_digit( $tn ) || (int) $tn < 1 )           { $errors[] = "Line $ln: bad task number"; continue; }
            if ( isset( $seen[ $slug ] ) )                         { $errors[] = "Line $ln: $slug listed twice"; continue; }
            $seen[ $slug ] = true;
            $rows[] = [ 'slug' => $slug, 'week' => (int) $w, 'task_no' => (int) $tn ];
        }
        return [ 'rows' => $rows, 'errors' => $errors ];
    }
}
