<?php
require_once __DIR__ . '/wp-stubs.php';

use Acato\RevisionRetention\Admin\Assets;
use Acato\RevisionRetention\Includes\Cleaner;
use Acato\RevisionRetention\Includes\CronHealth;
use Acato\RevisionRetention\Includes\Log;
use Acato\RevisionRetention\Includes\Plugin;
use Acato\RevisionRetention\Admin\RatingNotice;
use Acato\RevisionRetention\Admin\Tour;
use Acato\RevisionRetention\Includes\Scheduler;
use Acato\RevisionRetention\Includes\SweepResult;
use Acato\RevisionRetention\Includes\Policy;
use Acato\RevisionRetention\Includes\RetentionRule;
use Acato\RevisionRetention\Includes\Settings;
use Acato\RevisionRetention\Includes\Tally;
use Acato\RevisionRetention\Includes\Upgrade;

$pass = 0;
$fail = 0;

function check( string $label, $actual, $expected ): void {
	global $pass, $fail;
	if ( $actual === $expected ) {
		++$pass;
		echo "  ok   $label\n";
		return;
	}
	++$fail;
	echo "  FAIL $label\n       expected: " . var_export( $expected, true ) . "\n       actual:   " . var_export( $actual, true ) . "\n";
}

function reset_state(): void {
	$GLOBALS['t_options']      = array();
	$GLOBALS['t_site_options'] = array();
	$GLOBALS['t_multisite']    = false;
	$GLOBALS['t_caps']         = array( 'manage_options', 'manage_network_options', 'activate_plugins' );
	$GLOBALS['t_deleted']      = array();
	$GLOBALS['t_cron']         = array();
	$GLOBALS['t_transients']   = array();
	$GLOBALS['t_user_meta']    = array();
	$GLOBALS['t_sites']        = array();
	$GLOBALS['wpdb']->updates  = array();
	$GLOBALS['wpdb']->row      = null;
	Policy::flush();
}

/* ---------------------------------------------------------------- 1. Rule */
echo "\nRetention_Rule\n";
reset_state();
check( 'unlimited keep is never sweepable', ( new RetentionRule( -1, 30 ) )->is_sweepable(), false );
check( 'no age threshold is never sweepable', ( new RetentionRule( 5, 0 ) )->is_sweepable(), false );
check( 'keep plus age is sweepable', ( new RetentionRule( 5, 30 ) )->is_sweepable(), true );
check( 'unlimited keep has no cutoff', ( new RetentionRule( -1, 30 ) )->cutoff_gmt(), '' );

/* ------------------------------------------------- 2. Single site policy */
echo "\nPolicy, single site\n";
reset_state();
update_option( Settings::OPTION, array( 'keep' => 3, 'max_age_days' => 100, 'post_types' => array( 'page' => array( 'keep' => 20 ) ) ) );
check( 'post falls back to the site wide numbers', [ Policy::for_post_type( 'post' )->keep, Policy::for_post_type( 'post' )->max_age_days ], [ 3, 100 ] );
check( 'page overrides keep only, age inherits', [ Policy::for_post_type( 'page' )->keep, Policy::for_post_type( 'page' )->max_age_days ], [ 20, 100 ] );

reset_state();
check( 'unset options use the defaults', [ (int) Settings::get( 'keep' ), (int) Settings::get( 'max_age_days' ) ], [ 5, 365 ] );
check( 'the sweep defaults to once a week', [ (string) Settings::get( 'cron_interval' ), Settings::interval_seconds() ], [ 'weekly', WEEK_IN_SECONDS ] );

/* ---------------------------------------------------- 3. Multisite merge */
echo "\nPolicy, multisite\n";
reset_state();
$GLOBALS['t_multisite'] = true;
update_site_option( Settings::NETWORK_OPTION, array( 'keep' => 5, 'max_age_days' => 365, 'allow_site_override' => true, 'post_types' => array( 'page' => array( 'max_age_days' => 90 ) ) ) );
update_option( Settings::OPTION, array( 'keep' => 20 ) );
Policy::flush();
check( 'site overrides keep, inherits age', [ Policy::for_post_type( 'post' )->keep, Policy::for_post_type( 'post' )->max_age_days ], [ 20, 365 ] );
check( 'network per post type rule survives the merge', Policy::for_post_type( 'page' )->max_age_days, 90 );

$GLOBALS['t_site_options'][ Settings::NETWORK_OPTION ]['allow_site_override'] = false;
Policy::flush();
check( 'site override ignored when the network forbids it', Policy::for_post_type( 'post' )->keep, 5 );

$GLOBALS['t_site_options'][ Settings::NETWORK_OPTION ]['allow_site_override'] = true;
update_option( Settings::OPTION, array( 'keep' => 20, 'post_types' => array( 'page' => array( 'keep' => 1 ) ) ) );
Policy::flush();
check( 'site per post type rule layers over the network one', [ Policy::for_post_type( 'page' )->keep, Policy::for_post_type( 'page' )->max_age_days ], [ 1, 90 ] );

/* --------------------------------------------------- 4. Eligibility */
echo "\nPost_Types::eligible\n";
reset_state();
$eligible = array_keys( Acato\RevisionRetention\Includes\PostTypes::eligible() );
check( 'a post type with an editor is offered', in_array( 'product', $eligible, true ), true );
check( 'a post type with nothing to revise is left out', in_array( 'ledger', $eligible, true ), false );
check( 'the revision post type itself is never offered', in_array( 'revision', $eligible, true ), false );

/* ----------------------------------- 5. Who may sweep a locked down site */
echo "\nSettings::may_sweep\n";
reset_state();
check( 'a single site always may', Settings::may_sweep(), true );

$GLOBALS['t_multisite'] = true;
update_site_option( Settings::NETWORK_OPTION, array( 'allow_site_override' => true ) );
$GLOBALS['t_caps'] = array( 'manage_options' );
check( 'a site administrator may while the network allows overrides', Settings::may_sweep(), true );

// With the policy locked, deleting belongs to whoever set the policy. Otherwise
// a network could switch the sweep off and a site could still press the button.
update_site_option( Settings::NETWORK_OPTION, array( 'allow_site_override' => false ) );
check( 'a site administrator may not once the policy is locked', Settings::may_sweep(), false );

$GLOBALS['t_caps'] = array( 'manage_options', 'manage_network_options' );
check( 'a network administrator still may', Settings::may_sweep(), true );

/* ------------------------------------- 6. Promoting a site to the network */
echo "\nSettings::promote_to_network\n";
reset_state();
$GLOBALS['t_multisite'] = true;
update_site_option( Settings::NETWORK_OPTION, array( 'keep' => 5, 'max_age_days' => 365, 'allow_site_override' => true ) );
update_option( Settings::OPTION, array( 'keep' => 20 ) );
Policy::flush();

// The site overrides keep and inherits the age. Both must land on the network.
Settings::promote_to_network();
Policy::flush();
check( 'the overridden value becomes the network default', (int) Settings::network()['keep'], 20 );
check( 'the inherited value is carried up unchanged', (int) Settings::network()['max_age_days'], 365 );
check( 'the site keeps nothing of its own', get_option( Settings::OPTION, 'gone' ), array() );
check( 'and so ends up with exactly what it had', [ (int) Settings::get( 'keep' ), (int) Settings::get( 'max_age_days' ) ], [ 20, 365 ] );
check( 'the network keeps deciding who may override', Settings::allows_site_override(), true );

// A site cannot hand that decision upwards along with everything else.
reset_state();
$GLOBALS['t_multisite'] = true;
update_site_option( Settings::NETWORK_OPTION, array( 'keep' => 5, 'allow_site_override' => false ) );
update_option( Settings::OPTION, array( 'keep' => 99 ) );
Policy::flush();
Settings::promote_to_network();
check( 'the override switch survives a promotion', Settings::allows_site_override(), false );
check( 'and a site that could not override promoted nothing', (int) Settings::network()['keep'], 5 );

reset_state();
Settings::promote_to_network();
check( 'promoting does nothing on a single site', get_option( Settings::NETWORK_OPTION, 'none' ), 'none' );

/* --------------------------------------------------- 6. The keep floor */
echo "\nCleaner: the keep floor beats the age threshold\n";
reset_state();
update_option( Settings::OPTION, array( 'keep' => 5, 'max_age_days' => 365 ) );

// A post edited only long ago: forty revisions, every one of them older than
// the threshold. The floor must still save the newest five.
$revisions = array();
for ( $i = 1; $i <= 40; $i++ ) {
	$revisions[] = array( 'ID' => 1000 + $i, 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( ( 400 + ( 40 - $i ) * 10 ) * DAY_IN_SECONDS ) ) );
}
usort( $revisions, fn( $a, $b ) => strcmp( $b['post_date_gmt'], $a['post_date_gmt'] ) );

$GLOBALS['wpdb']->candidates = array( array( 'parent_id' => 7, 'post_type' => 'post' ) );
$GLOBALS['wpdb']->revisions  = array( 7 => $revisions );

$result = ( new Cleaner() )->sweep( 100, false );
check( 'dormant post keeps its newest five', $result->revisions, 35 );
check( 'the five survivors are the newest', count( array_intersect( $GLOBALS['t_deleted'], array_column( array_slice( $revisions, 0, 5 ), 'ID' ) ) ), 0 );
check( 'deletions actually happened', count( $GLOBALS['t_deleted'] ), 35 );
// What the list shows a tester: 35 going, 5 staying, which is the floor made visible.
check( 'the list reports what goes', $result->items[0]['revisions'], 35 );
check( 'and what the floor keeps back', $result->items[0]['kept'], 5 );

/* ------------------------------------------------------------ 5. Dry run */
echo "\nCleaner: dry run\n";
$GLOBALS['t_deleted'] = array();
$dry = ( new Cleaner() )->sweep( 100, true );
check( 'dry run reports the same number', $dry->revisions, 35 );
check( 'dry run deletes nothing', count( $GLOBALS['t_deleted'] ), 0 );

/* ------------------------------------------------ 6. Recent history kept */
echo "\nCleaner: recent history is left alone\n";
reset_state();
update_option( Settings::OPTION, array( 'keep' => 5, 'max_age_days' => 365 ) );
$recent = array();
for ( $i = 1; $i <= 30; $i++ ) {
	$recent[] = array( 'ID' => 2000 + $i, 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( $i * DAY_IN_SECONDS ) ) );
}
$GLOBALS['wpdb']->candidates = array( array( 'parent_id' => 9, 'post_type' => 'post' ) );
$GLOBALS['wpdb']->revisions  = array( 9 => $recent );
check( 'nothing under the age threshold is removed', ( new Cleaner() )->sweep( 100, false )->revisions, 0 );

/* --------------------------------------------------------- 7. Exclusions */
echo "\nCleaner: exclusions and unlimited keep\n";
reset_state();
update_option( Settings::OPTION, array( 'keep' => 5, 'max_age_days' => 365 ) );
$GLOBALS['wpdb']->candidates = array( array( 'parent_id' => 7, 'post_type' => 'post' ) );
$GLOBALS['wpdb']->revisions  = array( 7 => $revisions );
add_filter( 'revision_retention_excluded_posts', fn( $ids ) => array( 7 ) );
check( 'an excluded post is skipped entirely', ( new Cleaner() )->sweep( 100, false )->revisions, 0 );
$GLOBALS['t_filters'] = array();

reset_state();
update_option( Settings::OPTION, array( 'keep' => -1, 'max_age_days' => 365 ) );
$GLOBALS['wpdb']->candidates = array( array( 'parent_id' => 7, 'post_type' => 'post' ) );
$GLOBALS['wpdb']->revisions  = array( 7 => $revisions );
check( 'unlimited keep purges nothing at all', ( new Cleaner() )->sweep( 100, false )->revisions, 0 );

/* ------------------------------------------------------------ 8. Batching */
echo "\nCleaner: batching and the cursor\n";
reset_state();
update_option( Settings::OPTION, array( 'keep' => 0, 'max_age_days' => 365 ) );
$old = array( array( 'ID' => 3001, 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( 800 * DAY_IN_SECONDS ) ) ) );
$GLOBALS['wpdb']->candidates = array();
$GLOBALS['wpdb']->revisions  = array();
foreach ( range( 1, 5 ) as $n ) {
	$GLOBALS['wpdb']->candidates[]      = array( 'parent_id' => $n * 10, 'post_type' => 'post' );
	$GLOBALS['wpdb']->revisions[ $n * 10 ] = $old;
}
$first = ( new Cleaner() )->sweep( 2, false );
check( 'a full batch is not the end', $first->finished, false );
check( 'the cursor follows the last post seen', $first->cursor, 20 );
$second = ( new Cleaner() )->sweep( 2, false, $first->cursor );
check( 'the next batch resumes after the cursor', $second->cursor, 40 );
$third = ( new Cleaner() )->sweep( 2, false, $second->cursor );
check( 'a short batch ends the sweep', $third->finished, true );
check( 'every post was visited exactly once', count( $GLOBALS['t_deleted'] ), 5 );

/* ------------------------------------------------- 9. The deletion cap */
echo "\nCleaner: the cap on revisions per batch\n";
reset_state();
update_option( Settings::OPTION, array( 'keep' => 0, 'max_age_days' => 365 ) );
$ten = array();
for ( $i = 1; $i <= 10; $i++ ) {
	$ten[] = array( 'ID' => 4000 + $i, 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( 800 * DAY_IN_SECONDS ) ) );
}
$GLOBALS['wpdb']->candidates = array();
$GLOBALS['wpdb']->revisions  = array();
foreach ( range( 1, 5 ) as $n ) {
	$GLOBALS['wpdb']->candidates[]         = array( 'parent_id' => $n * 10, 'post_type' => 'post' );
	$GLOBALS['wpdb']->revisions[ $n * 10 ] = $ten;
}

// Five posts of ten old revisions each. A cap of 25 must stop after the third
// post rather than part way through it, so nothing is left half cleaned.
$capped = ( new Cleaner() )->sweep( 100, false, 0, array(), 25 );
check( 'each swept post reports nothing left behind', array_unique( array_column( $capped->items, 'kept' ) ), array( 0 ) );
check( 'the cap stops the batch at a post boundary', $capped->revisions, 30 );
check( 'only whole posts were processed', $capped->posts, 3 );
check( 'a capped batch is never reported as finished', $capped->finished, false );
check( 'the cursor is the last post finished', $capped->cursor, 30 );

// And the next batch picks up the rest.
$rest = ( new Cleaner() )->sweep( 100, false, $capped->cursor, array(), 25 );
check( 'the next batch takes what is left', $rest->revisions, 20 );
check( 'and that batch does finish', $rest->finished, true );
check( 'every revision went exactly once', count( $GLOBALS['t_deleted'] ), 50 );

reset_state();
update_option( Settings::OPTION, array( 'keep' => 0, 'max_age_days' => 365 ) );
check( 'no cap means the whole batch runs', ( new Cleaner() )->sweep( 100, false, 0, array(), 0 )->revisions, 50 );

/* ------------------------------------------- 10. The list of affected posts */
echo "\nCleaner: naming the posts a batch touches\n";
reset_state();
update_option( Settings::OPTION, array( 'keep' => 0, 'max_age_days' => 365 ) );
$GLOBALS['wpdb']->candidates = array(
	array( 'parent_id' => 11, 'post_type' => 'post' ),
	array( 'parent_id' => 12, 'post_type' => 'post' ),
);
$old_one = array( array( 'ID' => 5001, 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( 800 * DAY_IN_SECONDS ) ) ) );
$recent  = array( array( 'ID' => 5002, 'post_date_gmt' => gmdate( 'Y-m-d H:i:s' ) ) );
$GLOBALS['wpdb']->revisions = array( 11 => $old_one, 12 => $recent );

$listed = ( new Cleaner() )->sweep( 100, true );
check( 'only posts that actually lose something are listed', count( $listed->items ), 1 );
check( 'two posts were scanned', $listed->posts, 2 );
check( 'but only one is reported as affected', $listed->affected, 1 );
check( 'the listed post is the one with old revisions', $listed->items[0]['id'], 11 );
check( 'it reports how many it would lose', $listed->items[0]['revisions'], 1 );
check( 'and how many it would keep', $listed->items[0]['kept'], 0 );
check( 'it carries a title to show, entities decoded', $listed->items[0]['title'], "Post \xe2\x80\x93 11" );

// The screen puts the edit link into an href, so a hostile filter on
// get_edit_post_link() must not be able to smuggle a script in.
$GLOBALS['t_edit_link'] = 'javascript:alert(1)';
$GLOBALS['wpdb']->revisions = array( 11 => $old_one, 12 => $recent );
$hostile = ( new Cleaner() )->sweep( 100, true );
check( 'a javascript: edit link is dropped', $hostile->items[0]['editUrl'], '' );
unset( $GLOBALS['t_edit_link'] );

/* ------------------------------------------------ 11. Autosaves are spared */
echo "\nCleaner: autosaves are excluded in SQL\n";
reset_state();
update_option( Settings::OPTION, array( 'keep' => 0, 'max_age_days' => 365 ) );
$GLOBALS['wpdb']->queries    = array();
$GLOBALS['wpdb']->candidates = array( array( 'parent_id' => 11, 'post_type' => 'post' ) );
$GLOBALS['wpdb']->revisions  = array( 11 => $old_one );
( new Cleaner() )->sweep( 10, true );

// The exclusion lives in the WHERE clause, so this guards the clause itself:
// a fixture cannot run SQL, but it can insist the predicate is still written.
$looked_for_parents = false;
$looked_for_one     = false;
foreach ( $GLOBALS['wpdb']->queries as $q ) {
	$excludes = str_contains( $q['query'], 'post_name NOT LIKE %s' )
		&& in_array( '%-autosave-v1', $q['args'], true );

	if ( str_contains( $q['query'], 'GROUP BY r.post_parent' ) && $excludes ) {
		$looked_for_parents = true;
	}
	if ( str_contains( $q['query'], 'post_parent IN' ) && $excludes ) {
		$looked_for_one = true;
	}
}
check( 'the candidate query excludes autosaves', $looked_for_parents, true );
check( 'the batch revisions query excludes autosaves', $looked_for_one, true );
check( 'and the counts query does too', str_contains( Cleaner::counts() === array() ? implode( '', array_column( $GLOBALS['wpdb']->queries, 'query' ) ) : implode( '', array_column( $GLOBALS['wpdb']->queries, 'query' ) ), 'post_name NOT LIKE %s' ), true );

echo "\nCleaner::counts cache\n";
reset_state();
Cleaner::flush_counts();
Cleaner::counts();
check( 'the counts are kept in a transient', is_array( $GLOBALS['t_transients'][ Cleaner::COUNTS_TRANSIENT ] ?? null ), true );
Cleaner::flush_counts();
check( 'flushing drops the transient', isset( $GLOBALS['t_transients'][ Cleaner::COUNTS_TRANSIENT ] ), false );
$GLOBALS['t_transients'][ Cleaner::COUNTS_TRANSIENT ] = array( 'at' => time() - 60, 'counts' => array( 'page' => '7' ) );
$GLOBALS['wpdb']->queries = array();
check( 'a later request reads them from the transient', Cleaner::counts(), array( 'page' => 7 ) );
check( 'without querying the revisions again', count( $GLOBALS['wpdb']->queries ), 0 );

Cleaner::flush_counts();
$GLOBALS['t_transients'][ Cleaner::COUNTS_TRANSIENT ] = array( 'at' => time() - 2 * HOUR_IN_SECONDS, 'counts' => array( 'page' => '7' ) );
$GLOBALS['wpdb']->queries = array();
Cleaner::counts();
check( 'counts older than the setting allows are counted again', count( $GLOBALS['wpdb']->queries ) > 0, true );

update_option( Settings::OPTION, array( 'counts_cache' => '1d' ) );
Policy::flush();
Cleaner::flush_counts();
$GLOBALS['t_transients'][ Cleaner::COUNTS_TRANSIENT ] = array( 'at' => time() - 2 * HOUR_IN_SECONDS, 'counts' => array( 'page' => '7' ) );
check( 'a longer setting keeps them for longer', Cleaner::counts(), array( 'page' => 7 ) );
reset_state();
check( 'the counts cache defaults to five minutes', Settings::counts_cache_seconds(), 300 );
check( 'an unknown counts cache falls back to five minutes', Settings::sanitize( array( 'counts_cache' => 'forever' ) )['counts_cache'], '5m' );
check( 'a known counts cache is kept', Settings::sanitize( array( 'counts_cache' => '3d' ) )['counts_cache'], '3d' );
update_option( Settings::OPTION, array( 'counts_cache' => '1w' ) );
Policy::flush();
check( 'a week is a week in seconds', Settings::counts_cache_seconds(), WEEK_IN_SECONDS );

reset_state();
Cleaner::flush_counts();
Cleaner::counts();

update_option( Settings::OPTION, array( 'keep' => 5, 'max_age_days' => 365 ) );
$GLOBALS['wpdb']->candidates = array( array( 'parent_id' => 7, 'post_type' => 'post' ) );
$GLOBALS['wpdb']->revisions  = array( 7 => $revisions );
$GLOBALS['t_actions'] = array();
( new Cleaner() )->sweep( 100, true );
check( 'a dry run leaves the counts alone', isset( $GLOBALS['t_transients'][ Cleaner::COUNTS_TRANSIENT ] ), true );
check( 'a dry run announces nothing', $GLOBALS['t_actions'], array() );
$GLOBALS['t_sweeping_seen'] = array();
$GLOBALS['t_on_delete'] = fn() => $GLOBALS['t_sweeping_seen'][] = Cleaner::is_sweeping();
( new Cleaner() )->sweep( 100, false );
unset( $GLOBALS['t_on_delete'] );
check( 'a sweep that removed revisions drops them', isset( $GLOBALS['t_transients'][ Cleaner::COUNTS_TRANSIENT ] ), false );
check( 'every deletion sees that a sweep is running', array_unique( $GLOBALS['t_sweeping_seen'] ), array( true ) );
check( 'and the flag is down once the batch is done', Cleaner::is_sweeping(), false );
$GLOBALS['t_transients'][ Cleaner::COUNTS_TRANSIENT ] = array( 'at' => time(), 'counts' => array() );
$GLOBALS['wpdb']->candidates = array();
( new Cleaner() )->sweep( 100, false, 7 );
check( 'the end of a sweep counts again, even with nothing removed', isset( $GLOBALS['t_transients'][ Cleaner::COUNTS_TRANSIENT ] ), false );
$GLOBALS['t_actions'] = array_slice( $GLOBALS['t_actions'], 0, 1 );
check( 'the batch announces its removals once', $GLOBALS['t_actions'], array( array( 'revision_retention_revisions_removed', array( 35, array( 7 ) ) ) ) );

/* --------------------------------------------------------- 12. Sanitizing */
echo "\nSettings::sanitize\n";
reset_state();
$s = Settings::sanitize( array( 'keep' => '-9', 'max_age_days' => '-5', 'batch_size' => '99999', 'cron_interval' => 'nonsense' ) );
check( 'keep is normalised to unlimited', $s['keep'], -1 );
check( 'a negative age becomes no threshold', $s['max_age_days'], 0 );
check( 'batch size is clamped', $s['batch_size'], 5000 );
check( 'the deletion cap is clamped', Settings::sanitize( array( 'max_deletions' => '999999' ) )['max_deletions'], 100000 );
check( 'the deletion cap may be lifted with zero', Settings::sanitize( array( 'max_deletions' => '0' ) )['max_deletions'], 0 );
check( 'the deletion cap defaults per batch', (int) Settings::get( 'max_deletions' ), 1000 );
check( 'an unknown interval falls back to the default', $s['cron_interval'], 'weekly' );
foreach ( array( 'four_hourly' => 4 * HOUR_IN_SECONDS, 'twicedaily' => 12 * HOUR_IN_SECONDS, 'fortnightly' => 2 * WEEK_IN_SECONDS ) as $interval => $seconds ) {
	update_option( Settings::OPTION, Settings::sanitize( array( 'cron_interval' => $interval ) ) );
	check( "the $interval interval is kept and timed", array( (string) Settings::get( 'cron_interval' ), Settings::interval_seconds() ), array( $interval, $seconds ) );
}
check( 'every interval is labelled for the screen', array_keys( Settings::intervals() ), array( 'hourly', 'four_hourly', 'twicedaily', 'daily', 'weekly', 'fortnightly', 'monthly', 'weekdays' ) );

// Chosen days of the week: Monday and Wednesday at 03:00 in the site's zone.
reset_state();
$s = Settings::sanitize( array( 'cron_interval' => 'weekdays', 'cron_days' => array( '3', '1', '1', '9', 'x' ), 'cron_time' => '25:00' ) );
check( 'chosen days are kept, sorted, and stray values dropped', $s['cron_days'], array( 1, 3 ) );
check( 'a time that is not a time falls back to 03:00', $s['cron_time'], 180 );
check( 'a time is stored in minutes after midnight', Settings::sanitize( array( 'cron_time' => '03:25' ) )['cron_time'], 205 );
check( 'seconds from a time field are dropped', Settings::sanitize( array( 'cron_time' => '23:59:30' ) )['cron_time'], 1439 );
check( 'minutes as a number are accepted and clamped', Settings::sanitize( array( 'cron_time' => '5000' ) )['cron_time'], 1439 );
check( 'a time is written back as HH:MM', Settings::time_string( 205 ), '03:25' );
check( 'no day ticked falls back to Monday', Settings::sanitize( array( 'cron_interval' => 'weekdays' ) )['cron_days'], array( 1 ) );
check( 'the days default to Monday at 03:00', array( Settings::days(), (int) Settings::get( 'cron_time' ) ), array( array( 1 ), 180 ) );

update_option( Settings::OPTION, Settings::sanitize( array( 'cron_interval' => 'weekdays', 'cron_days' => array( '1', '3' ), 'cron_time' => '03:00' ) ) );
$GLOBALS['t_timezone'] = 'Europe/Amsterdam';
$at = static fn ( string $when ): int => ( new DateTimeImmutable( $when, new DateTimeZone( 'Europe/Amsterdam' ) ) )->getTimestamp();
// 2026-10-26 is a Monday; the clocks went back the day before.
check( 'before the hour on a chosen day, the same day', Settings::next_run( $at( '2026-10-26 01:00' ) ), $at( '2026-10-26 03:00' ) );
check( 'at the hour itself, the next chosen day', Settings::next_run( $at( '2026-10-26 03:00' ) ), $at( '2026-10-28 03:00' ) );
check( 'after Wednesday, the Monday after', Settings::next_run( $at( '2026-10-28 03:20' ) ), $at( '2026-11-02 03:00' ) );
check( 'the hour is the site\'s, across a clock change', Settings::next_run( $at( '2026-10-24 12:00' ) ), $at( '2026-10-26 03:00' ) );
update_option( Settings::OPTION, Settings::sanitize( array( 'cron_interval' => 'weekdays', 'cron_days' => array( '1' ), 'cron_time' => '03:00' ) ) );
check( 'one day a week waits the whole week', Settings::next_run( $at( '2026-10-26 04:00' ) ), $at( '2026-11-02 03:00' ) );

// Repeating on a chosen day: from the chosen hour until midnight.
check( 'the repeat defaults to once', Settings::sanitize( array( 'cron_interval' => 'weekdays' ) )['cron_repeat'], 0 );
check( 'every hour is stored as 1', Settings::sanitize( array( 'cron_repeat' => array( 'mode' => 'hourly', 'hours' => '6' ) ) )['cron_repeat'], 1 );
check( 'every few hours keeps the number', Settings::sanitize( array( 'cron_repeat' => array( 'mode' => 'hours', 'hours' => '3' ) ) )['cron_repeat'], 3 );
check( 'every few hours is at least two', Settings::sanitize( array( 'cron_repeat' => array( 'mode' => 'hours', 'hours' => '1' ) ) )['cron_repeat'], 2 );
check( 'once ignores the number of hours', Settings::sanitize( array( 'cron_repeat' => array( 'mode' => 'once', 'hours' => '3' ) ) )['cron_repeat'], 0 );
check( 'a bare number of hours is accepted and clamped', Settings::sanitize( array( 'cron_repeat' => '99' ) )['cron_repeat'], 23 );

update_option( Settings::OPTION, Settings::sanitize( array( 'cron_interval' => 'weekdays', 'cron_days' => array( '1', '3' ), 'cron_time' => '09:25', 'cron_repeat' => array( 'mode' => 'hours', 'hours' => '3' ) ) ) );
check( 'every 3 hours from 09:25, before the first slot', Settings::next_run( $at( '2026-10-26 09:24' ) ), $at( '2026-10-26 09:25' ) );
check( 'every 3 hours from 09:25, the next slot that day', Settings::next_run( $at( '2026-10-26 12:25' ) ), $at( '2026-10-26 15:25' ) );
check( 'after the last slot of the day, the next chosen day', Settings::next_run( $at( '2026-10-26 21:25' ) ), $at( '2026-10-28 09:25' ) );
check( 'a day that is not chosen has no slots', Settings::next_run( $at( '2026-10-27 10:00' ) ), $at( '2026-10-28 09:25' ) );
update_option( Settings::OPTION, Settings::sanitize( array( 'cron_interval' => 'weekdays', 'cron_days' => array( '1' ), 'cron_time' => '00:00', 'cron_repeat' => array( 'mode' => 'hourly' ) ) ) );
check( 'every hour, on the hour', Settings::next_run( $at( '2026-10-26 13:20' ) ), $at( '2026-10-26 14:00' ) );
check( 'every hour, until the last hour of the day', Settings::next_run( $at( '2026-10-26 23:00' ) ), $at( '2026-11-02 00:00' ) );

// Every hour runs all day at the minutes chosen, whatever hour the time field held.
$s = Settings::sanitize( array( 'cron_repeat' => array( 'mode' => 'hourly' ), 'cron_time' => array( 'time' => '10:06', 'minute' => '15' ) ) );
check( 'every hour takes the minutes and keeps the hour', $s['cron_time'], 10 * 60 + 15 );
$s = Settings::sanitize( array( 'cron_repeat' => array( 'mode' => 'once' ), 'cron_time' => array( 'time' => '03:25', 'minute' => '15' ) ) );
check( 'once takes the time field', $s['cron_time'], 205 );
update_option( Settings::OPTION, Settings::sanitize( array( 'cron_interval' => 'weekdays', 'cron_days' => array( '1' ), 'cron_repeat' => array( 'mode' => 'hourly' ), 'cron_time' => array( 'time' => '10:06', 'minute' => '6' ) ) ) );
check( 'every hour at :06 starts at midnight, not at 10:06', Settings::next_run( $at( '2026-10-26 00:00' ) ), $at( '2026-10-26 00:06' ) );
check( 'every hour at :06, the next hour', Settings::next_run( $at( '2026-10-26 13:06' ) ), $at( '2026-10-26 14:06' ) );
check( 'every hour at :06, the last run of the day', Settings::next_run( $at( '2026-10-26 23:00' ) ), $at( '2026-10-26 23:06' ) );
unset( $GLOBALS['t_timezone'] );
check( 'a fixed interval adds its gap', ( static function (): int {
	update_option( Settings::OPTION, array( 'cron_interval' => 'twicedaily' ) );
	return Settings::next_run( 1000 );
} )(), 1000 + 12 * HOUR_IN_SECONDS );

$GLOBALS['t_multisite'] = true;
$s = Settings::sanitize( array( 'cron_interval' => '', 'cron_days' => array( '5' ), 'cron_time' => '07:00' ) );
check( 'a site inheriting the interval inherits the days and times too', array( isset( $s['cron_days'] ), isset( $s['cron_time'] ), isset( $s['cron_repeat'] ) ), array( false, false, false ) );
$s = Settings::sanitize( array( 'cron_interval' => 'weekdays', 'cron_days' => array( '5' ), 'cron_time' => '07:00' ) );
check( 'a site choosing its own days stores them', array( $s['cron_days'], $s['cron_time'] ), array( array( 5 ), 420 ) );
update_site_option( Settings::NETWORK_OPTION, Settings::sanitize( array( 'cron_interval' => 'weekdays', 'cron_days' => array( '2', '4' ), 'cron_time' => '01:00' ), true ) );
update_option( Settings::OPTION, array() );
check( 'the network\'s days reach a site that inherits', array( Settings::days(), (int) Settings::get( 'cron_time' ) ), array( array( 2, 4 ), 60 ) );
$GLOBALS['t_multisite'] = false;

$s = Settings::sanitize( array( 'log_enabled' => '1', 'log_retention' => 'forever' ) );
check( 'the log can be switched on', $s['log_enabled'], true );
check( 'an unknown log retention falls back to three months', $s['log_retention'], 'quarter' );
check( 'a known log retention is kept', Settings::sanitize( array( 'log_retention' => 'year' ) )['log_retention'], 'year' );

reset_state();
check( 'the log is on until switched off', Settings::get( 'log_enabled' ), true );
update_option( Settings::OPTION, array( 'log_retention' => 'week' ) );
check( 'log retention resolves to days', Settings::log_retention_days(), 7 );
check( 'unknown post types are dropped', Settings::sanitize( array( 'enable_revisions' => array( 'product', 'bogus' ) ) )['enable_revisions'], array( 'product' ) );

// The screen offers a list of durations, but that list is an affordance: a
// value from a filter or from WP-CLI must survive being stored and read back.
check( 'an age outside the offered list is accepted', Settings::sanitize( array( 'max_age_days' => '45' ) )['max_age_days'], 45 );
check( 'an offered age is described with its label', Settings::describe_age( 365 ), '1 year' );
check( 'any other age is still described in days', Settings::describe_age( 45 ), '45 days' );

$GLOBALS['t_multisite'] = true;
$s = Settings::sanitize( array( 'keep' => '', 'max_age_days' => '30' ) );
check( 'an empty site field inherits rather than storing a default', isset( $s['keep'] ), false );
check( 'a filled site field is stored', $s['max_age_days'], 30 );

/* ------------------------------------------------- 13. Scheduler::sync */
echo "\nScheduler::sync\n";
reset_state();
Scheduler::sync();
$booked = (int) wp_next_scheduled( Scheduler::HOOK );
check( 'a fresh install books its first sweep an interval out, not in a minute', abs( $booked - ( time() + WEEK_IN_SECONDS ) ) <= 2, true );

reset_state();
Scheduler::on_activation();
$activated = (int) wp_next_scheduled( Scheduler::HOOK );
Scheduler::sync();
check( 'the first save after activation leaves the booking where it was', (int) wp_next_scheduled( Scheduler::HOOK ), $activated );

reset_state();
update_option( Scheduler::CURSOR_OPTION, array( 'cursor' => 40 ) );
$GLOBALS['t_cron'][ Scheduler::HOOK ] = time() + DAY_IN_SECONDS;
Scheduler::sync();
check( 'a sweep part way continues within the minute', (int) wp_next_scheduled( Scheduler::HOOK ) <= time() + MINUTE_IN_SECONDS, true );

reset_state();
$finished = time() - 2 * DAY_IN_SECONDS;
update_option( Scheduler::CURSOR_OPTION, array( 'finished' => $finished ) );
Scheduler::sync();
check( 'the next full sweep falls due an interval after the last one finished', (int) wp_next_scheduled( Scheduler::HOOK ), $finished + WEEK_IN_SECONDS );

$GLOBALS['t_multisite'] = true;
set_site_transient( Scheduler::NETWORK_TRANSIENT, array( 'next' => 1 ) );
Scheduler::reschedule();
check( 'booking a sweep drops what the network widget kept', get_site_transient( Scheduler::NETWORK_TRANSIENT ), false );
$GLOBALS['t_multisite'] = false;

$GLOBALS['t_cron'][ Scheduler::HOOK ] = time() + HOUR_IN_SECONDS;
Scheduler::sync();
check( 'a booking sooner than that stays', (int) wp_next_scheduled( Scheduler::HOOK ), time() + HOUR_IN_SECONDS );

update_option( Settings::OPTION, array( 'cron_enabled' => false ) );
Scheduler::sync();
check( 'switching the schedule off clears the booking', wp_next_scheduled( Scheduler::HOOK ), false );

reset_state();
update_option( Settings::OPTION, array( 'cron_interval' => 'weekdays', 'cron_days' => array( 1, 3 ), 'cron_time' => 180 ) );
update_option( Scheduler::CURSOR_OPTION, array( 'finished' => $finished ) );
Scheduler::sync();
check( 'on chosen days, the next full sweep is the first chosen slot after the last one', (int) wp_next_scheduled( Scheduler::HOOK ), max( time() + MINUTE_IN_SECONDS, Settings::next_run( $finished ) ) );
check( 'a chosen slot lands on a chosen day at the hour', array( in_array( (int) gmdate( 'w', Settings::next_run( time() ) ), array( 1, 3 ), true ), gmdate( 'H:i', Settings::next_run( time() ) ) ), array( true, '03:00' ) );

/* ---------------------------------------------- 14. Scheduler::advance */
echo "\nScheduler::advance\n";
reset_state();
update_option( Settings::OPTION, array( 'log_enabled' => false ) );
Scheduler::advance( Log::SOURCE_CLI, new SweepResult( 120, 4, 9, false, false ) );
$state = Scheduler::state();
check( 'a batch part way stores the cursor and the running totals', [ $state['cursor'], $state['revisions'], $state['finished'] ], [ 120, 9, 0 ] );

Scheduler::advance( Log::SOURCE_CLI, new SweepResult( 0, 2, 3, true, false ) );
$state = Scheduler::state();
check( 'the batch that finishes resets the cursor and reports the whole sweep', [ $state['cursor'], $state['removed'], $state['finished'] > 0 ], [ 0, 12, true ] );

/* -------------------------------------------- 15. A sweep given up on */
echo "\nLog::stop\n";
reset_state();
update_option( Log::DB_VERSION_OPTION, '1' );
update_option( Scheduler::CURSOR_OPTION, array( 'cursor' => 40, 'log' => 7 ) );
Scheduler::reset_cursor();
$update = $GLOBALS['wpdb']->updates[0] ?? array( array(), array() );
check( 'a restart marks the entry it leaves behind as stopped', [ $update[0]['finished'] ?? null, $update[1]['id'] ?? null ], [ 2, 7 ] );
check( 'and only while that entry is still open', $update[1]['finished'] ?? null, 0 );
check( 'the restart forgets the entry', Scheduler::state()['log'], 0 );

reset_state();
update_option( Log::DB_VERSION_OPTION, '1' );
update_option( Scheduler::CURSOR_OPTION, array( 'cursor' => 40, 'log' => 8 ) );
Scheduler::on_deactivation();
check( 'deactivation part way marks the entry as stopped too', $GLOBALS['wpdb']->updates[0][1]['id'] ?? null, 8 );

$now = gmdate( 'Y-m-d H:i:s' );
check( 'a stopped entry reads as stopped straight away', Log::status( array( 'finished' => 2, 'ended_gmt' => $now ) ), 'stopped' );
check( 'a finished entry reads as finished', Log::status( array( 'finished' => 1, 'ended_gmt' => $now ) ), 'finished' );
check( 'an open entry with a recent batch reads as running', Log::status( array( 'finished' => 0, 'ended_gmt' => $now ) ), 'running' );

/* ------------------------------------------------------- 16. CronHealth */
echo "\nCron_Health\n";
reset_state();
check( 'an empty queue is never overdue', CronHealth::overdue(), 0 );
check( 'and cron counts as running', CronHealth::check()['status'], CronHealth::RUNNING );

$GLOBALS['t_cron']['rvrt_sweep'] = time() - 2 * HOUR_IN_SECONDS;
check( 'an event two hours late with nothing firing it is stalled', CronHealth::check()['status'], CronHealth::STALLED );

$GLOBALS['timestart'] = microtime( true );
set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) ) );
check( 'the visit that just woke a quiet site is not a false alarm', CronHealth::check()['status'], CronHealth::RUNNING );
check( 'asked again in the same request, the answer holds', CronHealth::check()['status'], CronHealth::RUNNING );

reset_state();
$late = time() - 3 * HOUR_IN_SECONDS;
$GLOBALS['t_cron']['rvrt_sweep'] = $late;
set_transient( CronHealth::EXCUSED, $late );
set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) ) );
check( 'the same event still late after it was excused once is stalled', CronHealth::check()['status'], CronHealth::STALLED );

reset_state();
$GLOBALS['t_cron']['rvrt_sweep'] = time() - 5 * HOUR_IN_SECONDS;
set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) - 300 ) );
check( 'a lock from an earlier request excuses nothing', CronHealth::check()['status'], CronHealth::STALLED );

/* ----------------------------------------------------- 17. RatingNotice */
echo "\nRating_Notice::is_due\n";
reset_state();
check( 'not before the plugin knows when it was installed', RatingNotice::is_due( false ), false );
$installed_option = ( new ReflectionClassConstant( RatingNotice::class, 'INSTALLED_OPTION' ) )->getValue();
$GLOBALS['t_site_options'] = array( $installed_option => time() - 10 * DAY_IN_SECONDS );
check( 'not within the first month', RatingNotice::is_due( false ), false );
$GLOBALS['t_site_options'][ $installed_option ] = time() - 40 * DAY_IN_SECONDS;
check( 'due a month after activation', RatingNotice::is_due( false ), true );
$GLOBALS['t_user_meta'][ RatingNotice::USER_META ] = (string) ( time() + DAY_IN_SECONDS );
check( 'not while "Maybe later" is running', RatingNotice::is_due( false ), false );
$GLOBALS['t_user_meta'][ RatingNotice::USER_META ] = (string) ( time() - 1 );
check( 'due again once it has run out', RatingNotice::is_due( false ), true );
$GLOBALS['t_user_meta'][ RatingNotice::USER_META ] = 'done';
check( 'never again after an answer', RatingNotice::is_due( false ), false );
$GLOBALS['t_caps'] = array();
$GLOBALS['t_user_meta'] = array();
check( 'never for a user who cannot change the settings', RatingNotice::is_due( false ), false );

echo "\nTour\n";
reset_state();
$tour_sinces = array_column( Tour::steps(), 'since' );
usort( $tour_sinces, 'version_compare' );
check( 'the version is the newest step\'s', Tour::version(), end( $tour_sinces ) );
check( 'every step names its version, target, title and text', array_filter( Tour::steps(), static fn( $s ) => '' === ( $s['since'] ?? '' ) || '' === ( $s['target'] ?? '' ) || '' === ( $s['title'] ?? '' ) || '' === ( $s['text'] ?? '' ) ), array() );
check( 'pending for somebody who never took it', Tour::is_pending( false ), true );
check( 'who never took it gets every step', count( Tour::steps_since( '' ) ), count( Tour::steps() ) );
$GLOBALS['t_user_meta'][ Tour::USER_META ] = '1.6.0';
check( 'pending after an update that added steps', Tour::is_pending( false ), true );
check( 'who took an older one gets only the newer steps', count( Tour::steps_since( '1.6.0' ) ), count( array_filter( Tour::steps(), static fn( $s ) => version_compare( $s['since'], '1.6.0', '>' ) ) ) );
$GLOBALS['t_user_meta'][ Tour::USER_META ] = Tour::version();
check( 'not pending once this version was taken', Tour::is_pending( false ), false );
check( 'and nothing left to show', Tour::steps_since( Tour::version() ), array() );
$GLOBALS['t_user_meta'] = array();
check( 'offered by default', Tour::is_enabled( false ), true );
$GLOBALS['t_options'][ Settings::OPTION ] = array( 'walkthrough' => false );
check( 'not offered once the site switches it off', Tour::is_enabled( false ), false );
check( 'and nothing pending then', Tour::is_pending( false ), false );
reset_state();
$GLOBALS['t_caps'] = array();
check( 'never for a user who cannot change the settings', Tour::is_pending( false ), false );

/* ------------------------------------------------------------ 18. Assets */
echo "\nAssets::url\n";
reset_state();
$built = is_readable( __DIR__ . '/../dist/manifest.json' );
$css   = (string) Assets::url( 'src/settings.css' );
check( 'the stylesheet resolves, built or not', '' !== $css, true );
check(
	$built ? 'with a build, the hashed file in dist/' : 'without a build, the source with its modification time',
	$built ? str_contains( $css, '/dist/settings-' ) : str_contains( $css, '/src/settings.css?ver=' ),
	true
);
check( 'a file that is neither built nor there is null', Assets::url( 'src/missing.js' ), null );

/* --------------------------------------------------------- 19. Plugin::sites */
echo "\nPlugin::sites\n";
reset_state();
$basename = plugin_basename( RVRT_PLUGIN_FILE );
$GLOBALS['t_sites'] = array(
	1 => array( 'active_plugins' => array( $basename ) ),
	2 => array( 'active_plugins' => array( 'other/other.php' ) ),
	3 => array( 'active_plugins' => array( 'other/other.php', $basename ) ),
);
$GLOBALS['t_multisite'] = true;
check( 'activated per site, only the sites that turned it on', Plugin::sites( true ), array( 1, 3 ) );

// Site 2 turns the plugin on without the list being told.
$GLOBALS['t_sites'][2]['active_plugins'][] = $basename;
check( 'the rest of a sweep goes by the list its first batch made', Plugin::sites(), array( 1, 3 ) );
check( 'the next sweep looks again', Plugin::sites( true ), array( 1, 2, 3 ) );

unset( $GLOBALS['t_sites'][3] );
check( 'a site deleted since drops out of the kept list', Plugin::sites(), array( 1, 2 ) );

$GLOBALS['t_sites'][2]['active_plugins'] = array();
Plugin::forget_sites();
check( 'activating or deactivating anywhere makes it look again', Plugin::sites(), array( 1 ) );

$GLOBALS['t_site_options']['active_sitewide_plugins'] = array( $basename => time() );
check( 'activated on the network, every site', Plugin::sites(), array( 1, 2 ) );

/* --------------------------------------------------- 20. Cleaner::progress */
echo "\nCleaner::progress\n";
reset_state();
$GLOBALS['wpdb']->queries = array();
$GLOBALS['wpdb']->row     = array( 'total' => 200, 'done' => 50 );
check( 'progress is the share of posts at or before the cursor', Cleaner::progress( 500 ), 0.25 );
$sql = (string) ( end( $GLOBALS['wpdb']->queries )['query'] ?? '' );
check( 'counted over posts, not posts with revisions, so a keep of 0 cannot empty both sides', str_contains( $sql, "'revision'" ), false );

/* -------------------------------------------- 20a. Settings::time_format */
echo "\nSettings::time_format\n";
reset_state();
$formats = array();
foreach ( array( 'H.i', 'G.i', 'H:i', 'g:i a', 'g.i A', 'H \\h i', '' ) as $format ) {
	update_option( 'time_format', $format );
	$formats[] = Settings::time_format();
}
check( 'a time always has a colon, in the site\'s 12 or 24 hours', $formats, array( 'H:i', 'G:i', 'H:i', 'g:i a', 'g:i A', 'H:i', 'H:i' ) );

/* ------------------------------------------------- 20b. Log::per_period */
echo "\nLog::per_period\n";
reset_state();
$today = new DateTimeImmutable( 'today', new DateTimeZone( 'UTC' ) );
$keys  = array_keys( Log::per_period( Log::PERIOD_DAY, 14 ) );
check( 'a bar per day ends today', array( count( $keys ), end( $keys ) ), array( 14, $today->format( 'Y-m-d' ) ) );
$keys = array_keys( Log::per_period( Log::PERIOD_WEEK, 12 ) );
$monday = $today->modify( '-' . ( ( (int) $today->format( 'w' ) + 6 ) % 7 ) . ' days' );
check( 'a bar per week starts on the first day of the week', array( count( $keys ), end( $keys ), $keys[0] ), array( 12, $monday->format( 'Y-m-d' ), $monday->modify( '-11 weeks' )->format( 'Y-m-d' ) ) );
update_option( 'start_of_week', 0 );
$keys   = array_keys( Log::per_period( Log::PERIOD_WEEK, 2 ) );
$sunday = $today->modify( '-' . (int) $today->format( 'w' ) . ' days' );
check( 'a week that starts on Sunday starts on Sunday', end( $keys ), $sunday->format( 'Y-m-d' ) );
$keys = array_keys( Log::per_period( Log::PERIOD_MONTH, 12 ) );
check( 'a bar per month starts on the first', array( count( $keys ), end( $keys ), $keys[0] ), array( 12, $today->format( 'Y-m-01' ), $today->modify( 'first day of this month' )->modify( '-11 months' )->format( 'Y-m-d' ) ) );
check( 'the totals start where the oldest bar does', Log::oldest( Log::PERIOD_MONTH, 12 )->format( 'Y-m-d' ), $keys[0] );

/* ------------------------------------------------------- 21. Uninstall */
echo "\nuninstall.php\n";
// Uninstall runs without the plugin's autoloader, so every class it names
// has to be required by hand, or it stops with a fatal half way.
$uninstall = (string) file_get_contents( __DIR__ . '/../uninstall.php' );
preg_match_all( '/\b([A-Z][A-Za-z]+)::/', $uninstall, $used );
preg_match_all( "#(?:admin|includes)/class-([a-z]+)\.php#", $uninstall, $loaded );
$missing = array_values( array_diff( array_map( 'strtolower', array_unique( $used[1] ) ), $loaded[1] ) );
check( 'every class uninstall.php uses is required by it', $missing, array() );

/* ------------------------------------------------------ 22. Sweep lock */
echo "\nScheduler: the sweep lock\n";
reset_state();
$GLOBALS['wpdb']->lock = null;
check( 'the first request gets the lock', Scheduler::lock(), true );
check( 'a second one does not', Scheduler::lock(), false );
Scheduler::unlock();
check( 'once let go, it can be had again', Scheduler::lock(), true );
Scheduler::unlock();
$GLOBALS['wpdb']->lock = ( time() - HOUR_IN_SECONDS ) . ':someone-else';
check( 'a lock left by a request that died is taken over', Scheduler::lock(), true );
check( 'and is then this request\'s own', (int) $GLOBALS['wpdb']->lock >= time() - 1 && ! str_ends_with( $GLOBALS['wpdb']->lock, ':someone-else' ), true );
// The request that died wakes up after all, and finds its lock taken.
$GLOBALS['wpdb']->lock = time() . ':the-new-owner';
check( 'a request whose lock was taken over learns it lost it', Scheduler::renew_lock(), false );
Scheduler::unlock();
check( 'and letting go leaves the new owner\'s lock alone', $GLOBALS['wpdb']->lock, time() . ':the-new-owner' );
check( 'deactivating leaves a running sweep\'s lock alone', ( static function () { Scheduler::on_deactivation(); return $GLOBALS['wpdb']->lock; } )(), time() . ':the-new-owner' );
$GLOBALS['wpdb']->lock = null;
$GLOBALS['wpdb']->lock_released_meanwhile = true;
check( 'a lock let go of while it was being looked at is tried for again', Scheduler::lock(), true );
Scheduler::unlock();

// A scheduled batch while the screen holds the lock deletes nothing, and
// still leaves the next batch booked.
update_option( Settings::OPTION, array( 'keep' => 0, 'max_age_days' => 30, 'cron_enabled' => true, 'log_enabled' => false ) );
$GLOBALS['wpdb']->candidates = array( array( 'parent_id' => 7, 'post_type' => 'post' ) );
$GLOBALS['wpdb']->revisions  = array( 7 => array( array( 'ID' => 70, 'post_date_gmt' => '2001-01-01 00:00:00' ) ) );
Policy::flush();
$GLOBALS['wpdb']->lock = time() . ':the-screen';
$locked = Scheduler::instance()->run();
check( 'a locked sweep deletes nothing', array( $locked->revisions, $GLOBALS['t_deleted'] ), array( 0, array() ) );
check( 'and books the next try', (int) wp_next_scheduled( Scheduler::HOOK ) > time(), true );
$GLOBALS['wpdb']->lock = null;
$unlocked = Scheduler::instance()->run();
check( 'without the lock held, the batch runs', $unlocked->revisions, 1 );
check( 'and lets go of the lock after', $GLOBALS['wpdb']->lock, null );

/* -------------------------------------------- 23. Failed deletes */
echo "\nCleaner: only what is gone is counted\n";
reset_state();
update_option( Settings::OPTION, array( 'keep' => 0, 'max_age_days' => 30 ) );
$GLOBALS['wpdb']->candidates = array( array( 'parent_id' => 8, 'post_type' => 'post' ) );
$GLOBALS['wpdb']->revisions  = array(
	8 => array(
		array( 'ID' => 81, 'post_date_gmt' => '2001-01-02 00:00:00' ),
		array( 'ID' => 82, 'post_date_gmt' => '2001-01-01 00:00:00' ),
	),
);
$GLOBALS['t_undeletable'] = array( 82 );
Policy::flush();
$partial = ( new Cleaner() )->sweep( 100, false );
check( 'a revision that could not be deleted is not counted', array( $partial->revisions, $partial->items[0]['kept'] ), array( 1, 1 ) );
$GLOBALS['t_undeletable'] = array();

// Revisions are read 25 posts at a time, and not at all past the cap.
reset_state();
update_option( Settings::OPTION, array( 'keep' => 0, 'max_age_days' => 30 ) );
$GLOBALS['wpdb']->candidates = array();
$GLOBALS['wpdb']->revisions  = array();
for ( $n = 1; $n <= 60; $n++ ) {
	$GLOBALS['wpdb']->candidates[]     = array( 'parent_id' => $n, 'post_type' => 'post' );
	$GLOBALS['wpdb']->revisions[ $n ] = array( array( 'ID' => 1000 + $n, 'post_date_gmt' => '2001-01-01 00:00:00' ) );
}
Policy::flush();
$reads = static fn(): int => count( array_filter( $GLOBALS['wpdb']->queries, static fn( $q ) => str_contains( $q['query'], 'post_parent IN' ) ) );
$GLOBALS['wpdb']->queries = array();
$all = ( new Cleaner() )->sweep( 100, true );
check( 'sixty posts take three revisions queries', array( $all->revisions, $reads() ), array( 60, 3 ) );
$GLOBALS['wpdb']->queries = array();
$capped = ( new Cleaner() )->sweep( 100, true, 0, array(), 10 );
check( 'and a cap reached in the first chunk reads no more', array( $capped->revisions, $reads() ), array( 10, 1 ) );

/* ------------------------------------------------------ 24. Upgrade */
echo "\nUpgrade\n";
reset_state();
$GLOBALS['t_autoload'] = array();
Upgrade::run();
check( 'a site that never saved gets autoloaded, empty settings', array( get_option( Settings::OPTION ), $GLOBALS['t_autoload'][ Settings::OPTION ] ), array( array(), true ) );
check( 'and an autoloaded log version that reads as not installed', array( Log::installed(), $GLOBALS['t_autoload'][ Log::DB_VERSION_OPTION ] ), array( false, true ) );
check( 'the install time is backfilled', is_int( get_site_option( RatingNotice::INSTALLED_OPTION ) ), true );
check( 'and the version recorded', get_option( Upgrade::VERSION_OPTION ), RVRT_VERSION );
reset_state();
update_option( Settings::OPTION, array( 'keep' => 9 ) );
Upgrade::run();
check( 'saved settings are left alone', get_option( Settings::OPTION ), array( 'keep' => 9 ) );

/* ------------------------------------------- 24b. Running totals */
echo "\nTally\n";
reset_state();
update_option( Settings::OPTION, array( 'keep' => 5, 'max_age_days' => 365 ) );
$GLOBALS['wpdb']->candidates = array( array( 'parent_id' => 7, 'post_type' => 'post' ) );
$GLOBALS['wpdb']->revisions  = array( 7 => $revisions );
( new Cleaner() )->sweep( 100, true );
check( 'a dry run adds nothing to the total', get_option( Tally::SITE_OPTION ), false );
update_option( Log::DB_VERSION_OPTION, '1' );
$GLOBALS['wpdb']->row = array( 'runs' => 14, 'revisions' => 30349, 'posts' => 2600 );
check( 'a site without a total reads one from its log when asked', Tally::site(), 30349 );
$GLOBALS['wpdb']->row = array( 'runs' => 1, 'revisions' => 1, 'posts' => 1 );
check( 'and only that once', Tally::site(), 30349 );
delete_option( Log::DB_VERSION_OPTION );
delete_option( Tally::SITE_OPTION );
( new Cleaner() )->sweep( 100, false );
check( 'a real sweep starts the total, with the log off', Tally::site(), 35 );
Tally::add( 4 );
check( 'and later batches add to it', Tally::site(), 39 );
check( 'on a single site the network total is the site total', Tally::network(), 39 );
check( 'no network option is written outside a multisite', $GLOBALS['t_site_options'], array() );
Tally::add( 0 );
check( 'nothing removed adds nothing', Tally::site(), 39 );

reset_state();
// A site that swept before the totals existed: its log holds 120.
update_option( Log::DB_VERSION_OPTION, '1' );
$GLOBALS['wpdb']->row = array( 'runs' => 3, 'revisions' => 120, 'posts' => 9 );
Upgrade::run();
check( 'the upgrade starts an empty total from the log', Tally::site(), 120 );
$GLOBALS['wpdb']->row = array( 'runs' => 1, 'revisions' => 10, 'posts' => 1 );
Upgrade::run();
check( 'and leaves a total that is there alone', Tally::site(), 120 );
update_option( Tally::SITE_OPTION, 0 );
Upgrade::run();
check( 'a total of 0 counts as empty', Tally::site(), 10 );
Tally::add( 5 );
check( 'and is added to from there', Tally::site(), 15 );

reset_state();
// A site the upgrade has not reached yet, swept from the network first.
update_option( Log::DB_VERSION_OPTION, '1' );
$GLOBALS['wpdb']->row = array( 'runs' => 2, 'revisions' => 50, 'posts' => 4 );
Tally::add( 6 );
check( 'a missing total starts from the log, the batch on top', Tally::site(), 56 );

reset_state();
$GLOBALS['t_multisite'] = true;
Tally::add( 35 );
check( 'on a network, a batch counts for the site', Tally::site(), 35 );
check( 'and for the network', Tally::network(), 35 );
// Another site on the same network.
$GLOBALS['t_options'] = array();
Tally::add( 5 );
check( 'another site keeps its own total', Tally::site(), 5 );
check( 'while the network adds up both', Tally::network(), 40 );
reset_state();
$GLOBALS['t_multisite'] = true;
check( 'a network without a total reads one from every log when asked', array( Tally::network(), get_site_option( Tally::NETWORK_OPTION ) ), array( 0, 0 ) );
$GLOBALS['t_site_options'][ Tally::NETWORK_OPTION ] = 0;
$GLOBALS['t_options'] = array();
Upgrade::run();
check( 'the upgrade starts both from the log, when empty', array( Tally::site(), Tally::network() ), array( 0, 0 ) );
check( 'leaving options behind, so the next batch adds to them', array( get_option( Tally::SITE_OPTION ), get_site_option( Tally::NETWORK_OPTION ) ), array( 0, 0 ) );

/* ------------------------------------------ 25. Updating from 1.5.0 */
echo "\nUpdating a 1.5.0 site in place\n";
reset_state();
// What 1.5.0 left behind on a site that has been running for a while: saved
// settings, a log table, a sweep part way through, and no record of the
// version its data was brought up to.
$old_settings = array( 'keep' => 7, 'max_age_days' => 90, 'cron_enabled' => true );
$old_cursor   = array( 'cursor' => 420, 'revisions' => 12, 'posts' => 30, 'started' => time() - 600, 'finished' => 0, 'removed' => 0, 'log' => 3 );
update_option( Settings::OPTION, $old_settings );
update_option( Log::DB_VERSION_OPTION, '1' );
update_option( Scheduler::CURSOR_OPTION, $old_cursor );
update_site_option( RatingNotice::INSTALLED_OPTION, 1700000000 );

// The bootstrap, as WordPress loads it after the update.
function register_activation_hook( $file, $cb ) {}
function register_deactivation_hook( $file, $cb ) {}
function get_bloginfo( $what = '' ) { return 'version' === $what ? '6.8' : 'Test site'; }
require __DIR__ . '/../revision-retention.php';

check( 'the update brings the site up to this version', get_option( Upgrade::VERSION_OPTION ), RVRT_VERSION );
check( 'its saved settings are untouched', get_option( Settings::OPTION ), $old_settings );
check( 'its log table still counts as installed', Log::installed(), true );
check( 'the sweep part way through carries on where it was', Scheduler::state()['cursor'], 420 );
check( 'and the install date is not reset', get_site_option( RatingNotice::INSTALLED_OPTION ), 1700000000 );

// Code written against the 1.5.0 class names keeps working.
check( 'an old class name is the new class', class_exists( 'Acato\\RevisionRetention\\Settings' ) && is_a( 'Acato\\RevisionRetention\\Settings', Settings::class, true ), true );
check( 'and reads the same settings', \Acato\RevisionRetention\Settings::get( 'keep' ), 7 );
check( 'an old WordPress style name too', \Acato\RevisionRetention\Sweep_Result::class, 'Acato\\RevisionRetention\\Sweep_Result' );
check( 'which resolves to its new class', get_class( new \Acato\RevisionRetention\Sweep_Result( 0, 0, 0, true, true ) ), SweepResult::class );
check( 'the old Plugin::instance() is the one plugin', \Acato\RevisionRetention\Plugin::instance() === Plugin::instance(), true );
// A parameter type or instanceof never asks the autoloader, so the rule
// handed to the filter has to be the old class already.
add_filter( 'revision_retention_rule', static fn( \Acato\RevisionRetention\Retention_Rule $rule ): \Acato\RevisionRetention\Retention_Rule => $rule );
Policy::flush();
check( 'a filter typed against the 1.5.0 rule class still runs', Policy::for_post_type( 'post' )->keep, 7 );

echo "\n" . str_repeat( '-', 52 ) . "\n";
printf( "%d passed, %d failed\n", $pass, $fail );
exit( $fail > 0 ? 1 : 0 );
