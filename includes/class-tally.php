<?php
/**
 * How many revisions the plugin has removed since it was installed.
 *
 * @package RevisionRetention
 */

declare( strict_types=1 );

namespace Acato\RevisionRetention\Includes;

defined( 'ABSPATH' ) || exit;

/**
 * A running total of every revision a real sweep removed, per site and, on a
 * multisite, for the whole network.
 *
 * The log cannot answer this: it can be switched off, and it forgets entries
 * past their retention. The totals are counted where the revisions go, in the
 * sweep, whatever the log does, and kept in an option per site and a network
 * option.
 *
 * Both are raised with a single UPDATE that adds to the stored number, rather
 * than read, added to and written back. Sites on a network sweep at the same
 * time, each under its own lock, and a read and a write would let one of them
 * overwrite what the other just added.
 *
 * A site that ran the plugin before the totals existed starts from what its
 * log still holds: the best there is, and never more than was removed.
 *
 * @author Paul van Impelen <paul@acato.nl>
 */
final class Tally {

	/**
	 * Option holding how many revisions were removed on this site.
	 *
	 * @var string
	 */
	public const SITE_OPTION = 'rvrt_removed_total';

	/**
	 * Network option holding how many revisions were removed on every site.
	 *
	 * @var string
	 */
	public const NETWORK_OPTION = 'rvrt_network_removed_total';

	/**
	 * Revisions removed on this site since the plugin was installed.
	 *
	 * A site that has no total yet, because the upgrade that starts it has
	 * not run, gets one from its log the first time it is asked. That is a
	 * read of the log once, not on every view: it leaves the option behind.
	 *
	 * @return int
	 */
	public static function site(): int {
		$total = get_option( self::SITE_OPTION );

		if ( false === $total ) {
			$total = Log::totals()['revisions'];

			update_option( self::SITE_OPTION, $total, false );
		}

		return max( 0, (int) $total );
	}

	/**
	 * Revisions removed on every site of the network since the plugin was installed.
	 *
	 * On a single site, the same as site(). Started from every site's log
	 * when the network has no total yet, like site().
	 *
	 * @return int
	 */
	public static function network(): int {
		if ( ! is_multisite() ) {
			return self::site();
		}

		$total = get_site_option( self::NETWORK_OPTION );

		if ( false === $total ) {
			$total = Log::totals( true )['revisions'];

			update_site_option( self::NETWORK_OPTION, $total );
		}

		return max( 0, (int) $total );
	}

	/**
	 * Add what a batch removed to the totals.
	 *
	 * A total that is not there yet, on a site the upgrade has not reached,
	 * such as one a network sweep gets to first, starts from the log. The
	 * batch is added on top: the log only hears of it after this.
	 *
	 * @param int $removed Revisions the batch removed.
	 *
	 * @return void
	 */
	public static function add( int $removed ): void {
		if ( $removed < 1 ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic add, which update_option() cannot do; the cached copy is dropped below.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = CAST( option_value AS UNSIGNED ) + %d WHERE option_name = %s', $wpdb->options, $removed, self::SITE_OPTION ) );

		wp_cache_delete( self::SITE_OPTION, 'options' );

		if ( 1 !== (int) $updated ) {
			add_option( self::SITE_OPTION, Log::totals()['revisions'] + $removed, '', false );
		}

		if ( ! is_multisite() ) {
			return;
		}

		$network_id = get_current_network_id();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic add, which update_site_option() cannot do; the cached copy is dropped below.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = CAST( meta_value AS UNSIGNED ) + %d WHERE meta_key = %s AND site_id = %d', $wpdb->sitemeta, $removed, self::NETWORK_OPTION, $network_id ) );

		wp_cache_delete( $network_id . ':' . self::NETWORK_OPTION, 'site-options' );

		if ( 1 !== (int) $updated ) {
			add_site_option( self::NETWORK_OPTION, Log::totals( true )['revisions'] + $removed );
		}
	}

	/**
	 * Start an empty total from what the log holds.
	 *
	 * Run once per version, by the upgrade, so a site that has been sweeping
	 * for a while does not start counting from nothing. A total of 0 counts
	 * as empty: every logged sweep since the total existed has raised it, so
	 * with 0 stored, anything in the log predates it.
	 *
	 * @return void
	 */
	public static function seed(): void {
		// Only the log screens read the totals, so they stay out of the
		// autoloaded options.
		if ( self::site() < 1 ) {
			update_option( self::SITE_OPTION, Log::totals()['revisions'], false );
		}

		if ( is_multisite() && self::network() < 1 ) {
			update_site_option( self::NETWORK_OPTION, Log::totals( true )['revisions'] );
		}
	}

	/**
	 * Remove this site's total.
	 *
	 * @return void
	 */
	public static function uninstall(): void {
		delete_option( self::SITE_OPTION );
	}

	/**
	 * Remove the network's total.
	 *
	 * @return void
	 */
	public static function uninstall_network(): void {
		delete_site_option( self::NETWORK_OPTION );
	}
}
