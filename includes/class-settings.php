<?php
/**
 * Stored settings, and how a site's effective settings are resolved.
 *
 * @package RevisionRetention
 */

declare( strict_types=1 );

namespace Acato\RevisionRetention\Includes;

use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's options.
 *
 * On a single site install there is one option and it is the policy. On
 * multisite there are two: the network sets the defaults, and every site may
 * override them field by field when the network allows it. A site field left
 * empty inherits, which is why the stored site values are nullable.
 *
 * @author Paul van Impelen <paul@acato.nl>
 */
class Settings {

	/**
	 * Option holding a single site's settings, or its overrides on multisite.
	 *
	 * @var string
	 */
	public const OPTION = 'rvrt_settings';

	/**
	 * Site option holding the network wide defaults.
	 *
	 * @var string
	 */
	public const NETWORK_OPTION = 'rvrt_network_settings';

	/**
	 * The role that always sees the log, and can never be unticked.
	 *
	 * @var string
	 */
	public const ADMIN_ROLE = 'administrator';

	/**
	 * How often a full sweep may be scheduled.
	 *
	 * @var array<string, int>
	 */
	private const INTERVALS = [
		'hourly'      => HOUR_IN_SECONDS,
		'four_hourly' => 4 * HOUR_IN_SECONDS,
		'twicedaily'  => 12 * HOUR_IN_SECONDS,
		'daily'       => DAY_IN_SECONDS,
		'weekly'      => WEEK_IN_SECONDS,
		'fortnightly' => 2 * WEEK_IN_SECONDS,
		'monthly'     => MONTH_IN_SECONDS,
	];

	/**
	 * The interval that runs on chosen days of the week rather than after a
	 * fixed gap.
	 *
	 * @var string
	 */
	public const WEEKDAYS = 'weekdays';

	/**
	 * Days a sweep on chosen days runs on unless a site says otherwise.
	 *
	 * Numbered the way PHP's "w" format and WP_Locale number them, 0 being
	 * Sunday. Monday alone is the weekly default moved to a fixed day.
	 *
	 * @var array<int, int>
	 */
	private const DEFAULT_DAYS = [ 1 ];

	/**
	 * Time of day a sweep on chosen days starts unless a site says otherwise,
	 * in minutes after midnight.
	 *
	 * 03:00, the middle of the night, when a site is quietest.
	 *
	 * @var int
	 */
	private const DEFAULT_TIME = 180;

	/**
	 * Hours between runs on a chosen day, 0 being once at the chosen time.
	 *
	 * @var int
	 */
	private const DEFAULT_REPEAT = 0;

	/**
	 * How often a sweep runs unless a site says otherwise.
	 *
	 * Weekly rather than daily: a sweep only has work when revisions have aged
	 * past the threshold, which is a slow thing to happen, and a weekly run on
	 * a quiet site costs almost nothing while still keeping up.
	 *
	 * @var string
	 */
	private const DEFAULT_INTERVAL = 'weekly';

	/**
	 * How long a log entry may be kept, in days.
	 *
	 * @var array<string, int>
	 */
	private const LOG_RETENTION = [
		'week'      => 7,
		'month'     => 30,
		'quarter'   => 90,
		'half_year' => 180,
		'year'      => 365,
	];

	/**
	 * How long log entries are kept unless a site says otherwise.
	 *
	 * Long enough to answer "what happened to the history of this page last
	 * month", short enough that the table never becomes a thing of its own.
	 *
	 * @var string
	 */
	private const DEFAULT_LOG_RETENTION = 'quarter';

	/**
	 * How long the revision counts may be reused, in seconds.
	 *
	 * @var array<string, int>
	 */
	private const COUNTS_CACHE = [
		'5m'  => 5 * MINUTE_IN_SECONDS,
		'10m' => 10 * MINUTE_IN_SECONDS,
		'15m' => 15 * MINUTE_IN_SECONDS,
		'30m' => 30 * MINUTE_IN_SECONDS,
		'1h'  => HOUR_IN_SECONDS,
		'3h'  => 3 * HOUR_IN_SECONDS,
		'6h'  => 6 * HOUR_IN_SECONDS,
		'12h' => 12 * HOUR_IN_SECONDS,
		'1d'  => DAY_IN_SECONDS,
		'3d'  => 3 * DAY_IN_SECONDS,
		'1w'  => WEEK_IN_SECONDS,
	];

	/**
	 * How long the revision counts are reused unless a site says otherwise.
	 *
	 * @var string
	 */
	private const DEFAULT_COUNTS_CACHE = '5m';

	/**
	 * Smallest and largest number of posts one batch may work through.
	 *
	 * @var int
	 */
	private const MIN_BATCH_SIZE = 10;

	/**
	 * Upper bound on the batch size.
	 *
	 * @var int
	 */
	private const MAX_BATCH_SIZE = 5000;

	/**
	 * Upper bound on how many revisions one run may remove.
	 *
	 * @var int
	 */
	private const MAX_DELETIONS = 100000;

	/**
	 * Every setting and the value it falls back to.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			'keep'                     => 5,
			'max_age_days'             => 365,
			'post_types'               => [],
			'enable_revisions'         => [],
			'cron_enabled'             => true,
			'cron_interval'            => self::DEFAULT_INTERVAL,
			'cron_days'                => self::DEFAULT_DAYS,
			'cron_time'                => self::DEFAULT_TIME,
			'cron_repeat'              => self::DEFAULT_REPEAT,
			'batch_size'               => 200,
			'max_deletions'            => 1000,
			'log_enabled'              => true,
			'log_retention'            => self::DEFAULT_LOG_RETENTION,
			'counts_cache'             => self::DEFAULT_COUNTS_CACHE,
			'remove_data_on_uninstall' => false,
			'dashboard_widget'         => false,
			'widget_roles'             => [],
			'walkthrough'              => true,
		];
	}

	/**
	 * The network defaults, which add one setting of their own.
	 *
	 * @return array<string, mixed>
	 */
	public static function network_defaults(): array {
		return self::defaults() + [ 'allow_site_override' => true ];
	}

	/**
	 * The keys a site may override, and the type each one holds.
	 *
	 * `enable_revisions` and `widget_roles` are deliberately absent: they are
	 * merged as a union rather than overridden, so a network can switch
	 * revisions on, or let a role see the log, everywhere without stopping a
	 * site from adding post types or roles of its own.
	 *
	 * `cron_days`, `cron_time` and `cron_repeat` belong to the interval: a site that inherits
	 * the interval inherits them along with it, see self::sanitize().
	 *
	 * @return array<string, string>
	 */
	public static function overridable(): array {
		return [
			'keep'                     => 'int',
			'max_age_days'             => 'int',
			'cron_enabled'             => 'bool',
			'cron_interval'            => 'enum',
			'cron_days'                => 'days',
			'cron_time'                => 'time',
			'cron_repeat'              => 'repeat',
			'batch_size'               => 'int',
			'max_deletions'            => 'int',
			'log_enabled'              => 'bool',
			'log_retention'            => 'enum',
			'counts_cache'             => 'enum',
			'remove_data_on_uninstall' => 'bool',
			'dashboard_widget'         => 'bool',
			'walkthrough'              => 'bool',
		];
	}

	/**
	 * The intervals a full sweep can be scheduled at, labelled for the screen.
	 *
	 * @return array<string, string>
	 */
	public static function intervals(): array {
		return [
			'hourly'       => _x( 'Every hour', 'sweep interval', 'revision-retention' ),
			'four_hourly'  => _x( 'Every 4 hours', 'sweep interval', 'revision-retention' ),
			'twicedaily'   => _x( 'Every 12 hours (twice a day)', 'sweep interval', 'revision-retention' ),
			'daily'        => _x( 'Once a day', 'sweep interval', 'revision-retention' ),
			'weekly'       => _x( 'Once a week', 'sweep interval', 'revision-retention' ),
			'fortnightly'  => _x( 'Every 14 days', 'sweep interval', 'revision-retention' ),
			'monthly'      => _x( 'Once a month', 'sweep interval', 'revision-retention' ),
			self::WEEKDAYS => _x( 'On chosen days of the week', 'sweep interval', 'revision-retention' ),
		];
	}

	/**
	 * How long log entries can be kept, labelled for the screen.
	 *
	 * @return array<string, string>
	 */
	public static function log_retentions(): array {
		return [
			'week'      => _x( 'One week', 'log retention', 'revision-retention' ),
			'month'     => _x( 'One month', 'log retention', 'revision-retention' ),
			'quarter'   => _x( 'Three months', 'log retention', 'revision-retention' ),
			'half_year' => _x( 'Six months', 'log retention', 'revision-retention' ),
			'year'      => _x( 'One year', 'log retention', 'revision-retention' ),
		];
	}

	/**
	 * Days a log entry is kept, for the retention currently configured.
	 *
	 * @param string $retention A retention to look up instead, such as the network's.
	 *
	 * @return int
	 */
	public static function log_retention_days( string $retention = '' ): int {
		$retention = '' !== $retention ? $retention : (string) self::get( 'log_retention' );

		return self::LOG_RETENTION[ $retention ] ?? self::LOG_RETENTION[ self::DEFAULT_LOG_RETENTION ];
	}

	/**
	 * How long the revision counts can be reused, labelled for the screen.
	 *
	 * @return array<string, string>
	 */
	public static function counts_caches(): array {
		return [
			'5m'  => _x( '5 minutes', 'counts cache', 'revision-retention' ),
			'10m' => _x( '10 minutes', 'counts cache', 'revision-retention' ),
			'15m' => _x( '15 minutes', 'counts cache', 'revision-retention' ),
			'30m' => _x( '30 minutes', 'counts cache', 'revision-retention' ),
			'1h'  => _x( '1 hour', 'counts cache', 'revision-retention' ),
			'3h'  => _x( '3 hours', 'counts cache', 'revision-retention' ),
			'6h'  => _x( '6 hours', 'counts cache', 'revision-retention' ),
			'12h' => _x( '12 hours', 'counts cache', 'revision-retention' ),
			'1d'  => _x( '1 day', 'counts cache', 'revision-retention' ),
			'3d'  => _x( '3 days', 'counts cache', 'revision-retention' ),
			'1w'  => _x( '1 week', 'counts cache', 'revision-retention' ),
		];
	}

	/**
	 * Seconds the revision counts may be reused, for the choice currently configured.
	 *
	 * @return int
	 */
	public static function counts_cache_seconds(): int {
		return self::COUNTS_CACHE[ (string) self::get( 'counts_cache' ) ] ?? self::COUNTS_CACHE[ self::DEFAULT_COUNTS_CACHE ];
	}

	/**
	 * The ages the screen offers, in days, labelled.
	 *
	 * A retention threshold is a duration rather than an arbitrary number, so
	 * the screen offers the ones people actually reach for. Anything else a
	 * site already has stored, or that a filter or WP-CLI sets, still works:
	 * the value is kept in days and nothing here narrows what is accepted.
	 *
	 * @return array<int, string>
	 */
	public static function age_choices(): array {
		return [
			0    => _x( 'Never', 'age threshold', 'revision-retention' ),
			7    => _x( '7 days', 'age threshold', 'revision-retention' ),
			14   => _x( '14 days', 'age threshold', 'revision-retention' ),
			30   => _x( '30 days', 'age threshold', 'revision-retention' ),
			60   => _x( '60 days', 'age threshold', 'revision-retention' ),
			90   => _x( '90 days', 'age threshold', 'revision-retention' ),
			180  => _x( '180 days', 'age threshold', 'revision-retention' ),
			365  => _x( '1 year', 'age threshold', 'revision-retention' ),
			730  => _x( '2 years', 'age threshold', 'revision-retention' ),
			1095 => _x( '3 years', 'age threshold', 'revision-retention' ),
			1825 => _x( '5 years', 'age threshold', 'revision-retention' ),
		];
	}

	/**
	 * Put an age in days into the words the screen uses for it.
	 *
	 * @param int $days Age threshold in days.
	 *
	 * @return string
	 */
	public static function describe_age( int $days ): string {
		$choices = self::age_choices();

		if ( isset( $choices[ $days ] ) ) {
			return $choices[ $days ];
		}

		/* translators: %s: number of days. */
		return sprintf( _nx( '%s day', '%s days', $days, 'age threshold', 'revision-retention' ), number_format_i18n( $days ) );
	}

	/**
	 * Seconds between two full sweeps, for the interval currently configured.
	 *
	 * @return int
	 */
	public static function interval_seconds(): int {
		$interval = (string) self::get( 'cron_interval' );

		return self::INTERVALS[ $interval ] ?? self::INTERVALS[ self::DEFAULT_INTERVAL ];
	}

	/**
	 * The days of the week a sweep on chosen days runs on.
	 *
	 * @return array<int, int> Day numbers, 0 being Sunday.
	 */
	public static function days(): array {
		$days = self::get( 'cron_days' );

		return is_array( $days ) && [] !== $days ? array_map( 'intval', $days ) : self::DEFAULT_DAYS;
	}

	/**
	 * The site's time format, with a colon between the hours and the minutes.
	 *
	 * Some locales write 12.26, Dutch among them, or 12 h 26, French, where the
	 * plugin wants 12:26 so a time can never be read as a number. Twelve or twenty-four hours is
	 * still the site's to choose.
	 *
	 * @return string A date() format.
	 */
	public static function time_format(): string {
		$format = (string) get_option( 'time_format', 'H:i' );

		return (string) preg_replace( '/([GHgh])\s*(?:\.|\\\\h)\s*(i)/', '$1:$2', '' !== $format ? $format : 'H:i' );
	}

	/**
	 * A time of day in minutes after midnight, as the 24 hour "HH:MM" that a
	 * time field takes.
	 *
	 * @param int $minutes Minutes after midnight.
	 *
	 * @return string
	 */
	public static function time_string( int $minutes ): string {
		return sprintf( '%02d:%02d', intdiv( $minutes, 60 ), $minutes % 60 );
	}

	/**
	 * When the next full sweep falls due, counting from a given moment.
	 *
	 * A fixed interval simply adds its gap. On chosen days it is the first
	 * slot on one of those days, in the site's own timezone, that comes
	 * strictly after the moment. A day's slots are the chosen hour and, when
	 * the sweep repeats, every so many hours after it until midnight, so a
	 * sweep that finishes after the last of them waits for the next chosen day.
	 *
	 * @param int $after Unix timestamp to count from.
	 *
	 * @return int Unix timestamp.
	 */
	public static function next_run( int $after ): int {
		if ( self::WEEKDAYS !== (string) self::get( 'cron_interval' ) ) {
			return $after + self::interval_seconds();
		}

		$days   = self::days();
		$repeat = (int) self::get( 'cron_repeat' );
		$first  = (int) self::get( 'cron_time' );

		// Every hour runs all day, at the chosen minutes past each hour.
		$first = 1 === $repeat ? $first % 60 : $first;
		$step  = ( $repeat > 0 ? $repeat : 24 ) * 60;
		$start = ( new DateTimeImmutable( '@' . $after ) )->setTimezone( wp_timezone() );

		// Today counts too, as long as one of its slots has not passed yet,
		// which is why this looks eight days ahead rather than seven.
		for ( $offset = 0; $offset <= 7; $offset++ ) {
			$day = $start->modify( '+' . $offset . ' days' );

			if ( ! in_array( (int) $day->format( 'w' ), $days, true ) ) {
				continue;
			}

			for ( $minute = $first; $minute < 24 * 60; $minute += $step ) {
				$slot = $day->setTime( intdiv( $minute, 60 ), $minute % 60 )->getTimestamp();

				if ( $slot > $after ) {
					return $slot;
				}
			}
		}

		return $after + WEEK_IN_SECONDS;
	}

	/**
	 * The network defaults as stored, filled out with the fallbacks.
	 *
	 * @return array<string, mixed>
	 */
	public static function network(): array {
		$stored = is_multisite() ? get_site_option( self::NETWORK_OPTION, [] ) : [];

		return self::fill( is_array( $stored ) ? $stored : [], self::network_defaults() );
	}

	/**
	 * This site's own stored values, untouched.
	 *
	 * On multisite a null means "inherit from the network", so this array is
	 * only useful for rendering the override form. Everything else should read
	 * from self::resolved().
	 *
	 * @return array<string, mixed>
	 */
	public static function site(): array {
		$stored = get_option( self::OPTION, [] );

		return is_array( $stored ) ? $stored : [];
	}

	/**
	 * Whether the network lets its sites override the defaults.
	 *
	 * @return bool
	 */
	public static function allows_site_override(): bool {
		if ( ! is_multisite() ) {
			return true;
		}

		return ! empty( self::network()['allow_site_override'] );
	}

	/**
	 * The settings actually in effect on this site.
	 *
	 * @return array<string, mixed>
	 */
	public static function resolved(): array {
		if ( ! is_multisite() ) {
			return self::fill( self::site(), self::defaults() );
		}

		$network  = self::network();
		$resolved = self::fill( [], $network );

		if ( ! self::allows_site_override() ) {
			return $resolved;
		}

		$site = self::site();

		foreach ( array_keys( self::overridable() ) as $key ) {
			if ( isset( $site[ $key ] ) ) {
				$resolved[ $key ] = $site[ $key ];
			}
		}

		$resolved['post_types'] = self::merge_post_types(
			is_array( $network['post_types'] ) ? $network['post_types'] : [],
			isset( $site['post_types'] ) && is_array( $site['post_types'] ) ? $site['post_types'] : []
		);
		foreach ( [ 'enable_revisions', 'widget_roles' ] as $key ) {
			$resolved[ $key ] = array_values(
				array_unique(
					array_merge(
						is_array( $network[ $key ] ?? null ) ? $network[ $key ] : [],
						isset( $site[ $key ] ) && is_array( $site[ $key ] ) ? $site[ $key ] : []
					)
				)
			);
		}

		return $resolved;
	}

	/**
	 * Read one effective setting.
	 *
	 * @param string $key Key of the setting, see self::defaults().
	 *
	 * @return mixed
	 */
	public static function get( string $key ) {
		$resolved = self::resolved();

		return $resolved[ $key ] ?? null;
	}

	/**
	 * Store this site's settings.
	 *
	 * @param array<string, mixed> $settings Sanitized settings.
	 *
	 * @return void
	 */
	public static function update_site( array $settings ): void {
		update_option( self::OPTION, $settings, true );
	}

	/**
	 * Store the network defaults.
	 *
	 * @param array<string, mixed> $settings Sanitized settings.
	 *
	 * @return void
	 */
	public static function update_network( array $settings ): void {
		update_site_option( self::NETWORK_OPTION, $settings );
	}

	/**
	 * Make this site's settings the defaults for the whole network.
	 *
	 * What gets promoted is the effective policy, so a field this site left
	 * inheriting keeps the value it was inheriting rather than falling back to
	 * a plugin default. The site's own overrides are dropped afterwards: the
	 * values now live on the network, so the site inherits exactly what it had
	 * a moment ago and nothing about it changes.
	 *
	 * Sites that have settings of their own keep them. Only the defaults
	 * underneath move.
	 *
	 * @return void
	 */
	public static function promote_to_network(): void {
		if ( ! is_multisite() ) {
			return;
		}

		$promoted = self::resolved();

		// Whether sites may override at all is the network's own setting and
		// is not something a site can hand upwards.
		$promoted['allow_site_override'] = ! empty( self::network()['allow_site_override'] );

		self::update_network( $promoted );

		// Emptied rather than deleted: the option is read on every request, and
		// one that is missing costs a query each time, where an autoloaded one
		// comes with the rest.
		self::update_site( [] );
	}


	/**
	 * Whether this site may be swept from its own screen.
	 *
	 * A network that keeps the policy to itself keeps the deleting to itself
	 * too. Otherwise a network administrator could switch the scheduled sweep
	 * off for the whole network, and a site administrator could still press
	 * the button and delete anyway, which is the opposite of what locking the
	 * policy was for.
	 *
	 * This is about deleting only. Previewing takes nothing away, and reading
	 * what the network's policy would do to your own site is worth having.
	 *
	 * @return bool
	 */
	public static function may_sweep(): bool {
		if ( ! is_multisite() || self::allows_site_override() ) {
			return true;
		}

		return current_user_can( self::capability( true ) );
	}


	/**
	 * Whether the current user may see the log without managing the plugin.
	 *
	 * Only while the dashboard widget is switched on: the roles ticked for it
	 * get the widget and a read only Logs tab, and switching the widget off
	 * takes both away again. Administrators always qualify, through the
	 * capability to manage the plugin.
	 *
	 * @param bool $network Whether the network is meant.
	 *
	 * @return bool
	 */
	public static function may_view_log( bool $network = false ): bool {
		if ( current_user_can( self::capability( $network ) ) ) {
			return true;
		}

		// The network admin is for network administrators only, and they
		// already passed above.
		if ( $network || empty( self::get( 'dashboard_widget' ) ) ) {
			return false;
		}

		$roles = (array) self::get( 'widget_roles' );
		$user  = wp_get_current_user();

		return [] !== array_intersect( $roles, (array) $user->roles );
	}

	/**
	 * Capability required to change the settings on the current screen.
	 *
	 * @param bool $network Whether the network screen is meant.
	 *
	 * @return string
	 */
	public static function capability( bool $network = false ): string {
		return $network ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Reduce submitted input to the known settings.
	 *
	 * Values are nullable only where they can be inherited, which is the site
	 * override form on a multisite install. Anywhere else an empty field falls
	 * back to the default rather than to null.
	 *
	 * @param mixed $input      Raw submitted value.
	 * @param bool  $is_network Whether the network screen was submitted.
	 *
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input, bool $is_network = false ): array {
		$input     = is_array( $input ) ? $input : [];
		$defaults  = $is_network ? self::network_defaults() : self::defaults();
		$nullable  = is_multisite() && ! $is_network;
		$sanitized = [];

		// Every hour reads only the minutes of the time, see sanitize_time().
		$repeat = $input['cron_repeat'] ?? null;
		$hourly = is_array( $repeat ) && 'hourly' === ( $repeat['mode'] ?? '' );

		foreach ( self::overridable() as $key => $type ) {
			$raw = $input[ $key ] ?? null;

			// The days and the times go with the interval they belong to, so a
			// site inheriting the interval inherits them as well, rather than
			// pinning the days the screen happened to show behind it.
			$inherits = in_array( $type, [ 'days', 'time', 'repeat' ], true )
				? ! isset( $sanitized['cron_interval'] )
				: null === $raw || '' === $raw;

			if ( $nullable && $inherits ) {
				continue;
			}

			$sanitized[ $key ] = match ( $type ) {
				'bool' => (bool) $raw,
				'enum' => self::sanitize_choice( $key, $raw, (string) $defaults[ $key ] ),
				'days' => self::sanitize_days( $raw ),
				'time' => self::sanitize_time( $raw, $hourly ),
				'repeat' => self::sanitize_repeat( $raw ),
				default => self::sanitize_number( $key, $raw, (int) $defaults[ $key ] ),
			};
		}

		$sanitized['post_types']       = self::sanitize_post_types( $input['post_types'] ?? null );
		$sanitized['enable_revisions'] = self::sanitize_post_type_list( $input['enable_revisions'] ?? null );
		$sanitized['widget_roles']     = self::sanitize_roles( $input['widget_roles'] ?? null );

		if ( $is_network ) {
			$sanitized['allow_site_override'] = ! empty( $input['allow_site_override'] );
		}

		return $sanitized;
	}

	/**
	 * Clamp one of the numeric settings to the range it allows.
	 *
	 * @param string $key      Which setting is being sanitized.
	 * @param mixed  $value    Raw submitted value.
	 * @param int    $fallback Value to use when nothing usable was submitted.
	 *
	 * @return int
	 */
	private static function sanitize_number( string $key, $value, int $fallback ): int {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return $fallback;
		}

		$number = (int) $value;

		return match ( $key ) {
			// Anything below zero means the same thing, so it is normalised.
			'keep' => max( RetentionRule::UNLIMITED, $number ),
			'batch_size' => min( self::MAX_BATCH_SIZE, max( self::MIN_BATCH_SIZE, $number ) ),
			'max_deletions' => min( self::MAX_DELETIONS, max( 0, $number ) ),
			default => max( 0, $number ),
		};
	}

	/**
	 * Keep a choice to one this plugin knows what to do with.
	 *
	 * @param string $key      Which setting is being sanitized.
	 * @param mixed  $value    Raw submitted value.
	 * @param string $fallback Value to use when nothing usable was submitted.
	 *
	 * @return string
	 */
	private static function sanitize_choice( string $key, $value, string $fallback ): string {
		$value   = is_string( $value ) ? $value : '';
		$allowed = match ( $key ) {
			'log_retention' => self::LOG_RETENTION,
			'counts_cache' => self::COUNTS_CACHE,
			default => self::INTERVALS + [ self::WEEKDAYS => 0 ],
		};

		return isset( $allowed[ $value ] ) ? $value : $fallback;
	}

	/**
	 * Reduce a time of day to minutes after midnight.
	 *
	 * The screen sends a time field, "HH:MM" or "HH:MM:SS" in some browsers,
	 * and the minutes past the hour that running every hour uses. Every hour
	 * takes the minutes from the latter and keeps the hour of the former, so
	 * switching back to once a day finds the time it had. WP-CLI or a filter
	 * may send "HH:MM", or the minutes after midnight as a number, on its own.
	 *
	 * @param mixed $input  Raw submitted value.
	 * @param bool  $hourly Whether the sweep was set to run every hour.
	 *
	 * @return int
	 */
	private static function sanitize_time( $input, bool $hourly = false ): int {
		if ( is_array( $input ) ) {
			$time   = self::sanitize_time( $input['time'] ?? null );
			$minute = $input['minute'] ?? null;

			return $hourly && is_numeric( $minute )
				? intdiv( $time, 60 ) * 60 + min( 59, max( 0, (int) $minute ) )
				: $time;
		}

		if ( is_numeric( $input ) ) {
			return min( 24 * 60 - 1, max( 0, (int) $input ) );
		}

		if ( is_string( $input ) && preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', trim( $input ), $match ) ) {
			return (int) $match[1] * 60 + (int) $match[2];
		}

		return self::DEFAULT_TIME;
	}

	/**
	 * Reduce how often a chosen day repeats to hours between runs.
	 *
	 * The screen sends a mode and, for "every so many hours", the number of
	 * hours; anything else, WP-CLI or a filter for one, may send the number
	 * of hours on its own.
	 *
	 * @param mixed $input Raw submitted value.
	 *
	 * @return int Hours between runs, 0 for once at the chosen hour.
	 */
	private static function sanitize_repeat( $input ): int {
		if ( is_array( $input ) ) {
			$mode  = (string) ( $input['mode'] ?? '' );
			$input = match ( $mode ) {
				'hourly' => 1,
				'hours' => max( 2, is_numeric( $input['hours'] ?? null ) ? (int) $input['hours'] : 2 ),
				default => 0,
			};
		}

		return is_numeric( $input ) ? min( 23, max( 0, (int) $input ) ) : self::DEFAULT_REPEAT;
	}

	/**
	 * Reduce the chosen days of the week to day numbers.
	 *
	 * Nothing ticked falls back to the default day, so choosing to run on
	 * chosen days can never quietly mean never running at all.
	 *
	 * @param mixed $input Raw submitted value.
	 *
	 * @return array<int, int>
	 */
	private static function sanitize_days( $input ): array {
		$days = [];

		foreach ( is_array( $input ) ? $input : [] as $day ) {
			if ( is_numeric( $day ) && (int) $day >= 0 && (int) $day <= 6 ) {
				$days[] = (int) $day;
			}
		}

		$days = array_values( array_unique( $days ) );
		sort( $days );

		return [] !== $days ? $days : self::DEFAULT_DAYS;
	}

	/**
	 * Reduce the per post type overrides to registered post types and numbers.
	 *
	 * @param mixed $input Raw submitted value.
	 *
	 * @return array<string, array<string, int>>
	 */
	private static function sanitize_post_types( $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$eligible  = PostTypes::eligible();
		$sanitized = [];

		foreach ( $input as $post_type => $values ) {
			$post_type = (string) $post_type;

			if ( ! isset( $eligible[ $post_type ] ) || ! is_array( $values ) ) {
				continue;
			}

			$rule = [];

			foreach ( [ 'keep', 'max_age_days' ] as $key ) {
				$raw = $values[ $key ] ?? null;

				// A per post type field is always inheritable: left empty it
				// falls back to the site or network wide number.
				if ( null === $raw || '' === $raw || ! is_numeric( $raw ) ) {
					continue;
				}

				$rule[ $key ] = self::sanitize_number( $key, $raw, 0 );
			}

			if ( [] !== $rule ) {
				$sanitized[ $post_type ] = $rule;
			}
		}

		return $sanitized;
	}

	/**
	 * Reduce a submitted list of post types to registered, eligible ones.
	 *
	 * @param mixed $input Raw submitted value.
	 *
	 * @return array<int, string>
	 */
	private static function sanitize_post_type_list( $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$eligible = PostTypes::eligible();
		$list     = [];

		foreach ( $input as $post_type ) {
			$post_type = sanitize_key( (string) $post_type );

			if ( isset( $eligible[ $post_type ] ) ) {
				$list[] = $post_type;
			}
		}

		return array_values( array_unique( $list ) );
	}

	/**
	 * Keep the roles that exist on this site, administrators left out.
	 *
	 * Administrators always see the log, so storing the role would only
	 * suggest it could be taken away.
	 *
	 * @param mixed $input Raw submitted value.
	 *
	 * @return array<int, string>
	 */
	private static function sanitize_roles( $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$known = wp_roles()->get_names();
		$list  = [];

		foreach ( $input as $role ) {
			$role = sanitize_key( (string) $role );

			if ( isset( $known[ $role ] ) && self::ADMIN_ROLE !== $role ) {
				$list[] = $role;
			}
		}

		return array_values( array_unique( $list ) );
	}

	/**
	 * Lay stored values over a set of defaults, ignoring unknown keys.
	 *
	 * @param array<string, mixed> $stored   Stored values.
	 * @param array<string, mixed> $defaults Defaults to fall back to.
	 *
	 * @return array<string, mixed>
	 */
	private static function fill( array $stored, array $defaults ): array {
		$filled = $defaults;

		foreach ( $defaults as $key => $default ) {
			if ( ! isset( $stored[ $key ] ) ) {
				continue;
			}

			$filled[ $key ] = is_array( $default ) && ! is_array( $stored[ $key ] ) ? $default : $stored[ $key ];
		}

		return $filled;
	}

	/**
	 * Lay a site's per post type overrides over the network's.
	 *
	 * @param array<string, mixed> $network Network per post type rules.
	 * @param array<string, mixed> $site    Site per post type rules.
	 *
	 * @return array<string, array<string, int>>
	 */
	private static function merge_post_types( array $network, array $site ): array {
		$merged = [];

		foreach ( array_keys( $network + $site ) as $post_type ) {
			$rule = [];

			if ( isset( $network[ $post_type ] ) && is_array( $network[ $post_type ] ) ) {
				$rule = $network[ $post_type ];
			}

			if ( isset( $site[ $post_type ] ) && is_array( $site[ $post_type ] ) ) {
				$rule = array_merge( $rule, $site[ $post_type ] );
			}

			if ( [] !== $rule ) {
				$merged[ (string) $post_type ] = $rule;
			}
		}

		return $merged;
	}
}
