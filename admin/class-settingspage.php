<?php
/**
 * The settings screens.
 *
 * @package RevisionRetention
 */

declare( strict_types=1 );

namespace Acato\RevisionRetention\Admin;

use Acato\RevisionRetention\Includes\Cleaner;
use Acato\RevisionRetention\Includes\CronHealth;
use Acato\RevisionRetention\Includes\Log;
use Acato\RevisionRetention\Includes\Plugin;
use Acato\RevisionRetention\Includes\Policy;
use Acato\RevisionRetention\Includes\PostTypes;
use Acato\RevisionRetention\Includes\Scheduler;
use Acato\RevisionRetention\Includes\Settings;
use Acato\RevisionRetention\Includes\Singleton;
use Acato\RevisionRetention\Includes\SweepResult;
use Acato\RevisionRetention\Includes\Tally;

defined( 'ABSPATH' ) || exit;

/**
 * Renders and saves the settings, wherever they live on this install.
 *
 * There are three shapes of this screen. A single site gets one form holding
 * the whole policy. A multisite network gets the same form in the network
 * admin, plus the switch deciding whether its sites may override anything. And
 * a site on that network gets either an override form, where an empty field
 * inherits the network value shown behind it, or a read only summary when the
 * network keeps the policy to itself.
 *
 * @author Paul van Impelen <paul@acato.nl>
 */
class SettingsPage extends Singleton {

	/**
	 * Slug of the settings screen.
	 *
	 * @var string
	 */
	public const PAGE_SLUG = 'revision-retention';

	/**
	 * Action a site's settings form posts to.
	 *
	 * @var string
	 */
	private const SAVE_ACTION = 'rvrt_save_settings';

	/**
	 * Action the network settings form posts to.
	 *
	 * @var string
	 */
	private const NETWORK_ACTION = 'rvrt_save_network_settings';

	/**
	 * Field naming the button that promotes a site's settings to the network.
	 *
	 * @var string
	 */
	private const PROMOTE_FIELD = 'rvrt-promote';

	/**
	 * Action the sweep buttons post to.
	 *
	 * @var string
	 */
	private const RUN_ACTION = 'rvrt_run_sweep';

	/**
	 * Action the network sweep button posts to.
	 *
	 * @var string
	 */
	private const NETWORK_RUN_ACTION = 'rvrt_run_network_sweep';

	/**
	 * Nonce action for booking a sweep on every site, kept apart from the one
	 * the AJAX sweep runs on, so a nonce for one cannot be used for the other.
	 *
	 * @var string
	 */
	private const NETWORK_BOOK_NONCE = 'rvrt_book_network_sweep';

	/**
	 * Hook the screens into WordPress.
	 *
	 * @return void
	 */
	protected function init(): void {
		$basename = plugin_basename( RVRT_PLUGIN_FILE );

		add_filter( 'plugin_action_links_' . $basename, [ $this, 'add_action_link' ] );
		add_filter( 'network_admin_plugin_action_links_' . $basename, [ $this, 'add_action_link' ] );

		add_action( 'admin_post_' . self::SAVE_ACTION, [ $this, 'save_settings' ] );
		add_action( 'admin_post_' . self::RUN_ACTION, [ $this, 'run_sweep' ] );
		add_action( 'wp_ajax_' . self::RUN_ACTION, [ $this, 'ajax_sweep_batch' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_filter( 'admin_body_class', [ $this, 'body_class' ] );

		add_action( 'admin_menu', [ $this, 'add_page' ] );

		if ( is_multisite() ) {
			add_action( 'network_admin_menu', [ $this, 'add_network_page' ] );
			add_action( 'network_admin_edit_' . self::NETWORK_ACTION, [ $this, 'save_network_settings' ] );
			add_action( 'network_admin_edit_' . self::NETWORK_RUN_ACTION, [ $this, 'sweep_network' ] );
			add_action( 'wp_ajax_' . self::NETWORK_RUN_ACTION, [ $this, 'ajax_network_sweep_batch' ] );
		}
	}

	/**
	 * Mark the plugin's own screen, so the dark scheme can paint all of it,
	 * WordPress's parts included, and not only the plugin's cards.
	 *
	 * Left untyped on purpose, like the other filter callbacks in this file.
	 *
	 * @param mixed $classes Space separated body classes.
	 *
	 * @return mixed
	 */
	public function body_class( $classes ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! is_string( $classes ) || null === $screen || ! str_contains( $screen->id, self::PAGE_SLUG ) ) {
			return $classes;
		}

		return $classes . ' rvrt-page';
	}

	/**
	 * Add the screen below Settings in a site's admin.
	 *
	 * @return void
	 */
	public function add_page(): void {
		// Somebody who may only read the log still needs a way in, so the page
		// asks no more of them than being logged in; render_page() decides
		// what they get to see. Anybody else meets WordPress's own refusal.
		$capability = ! current_user_can( Settings::capability() ) && Settings::may_view_log() ? 'read' : Settings::capability();

		add_options_page(
			_x( 'Revision Retention', 'admin menu and page title', 'revision-retention' ),
			_x( 'Revision Retention', 'admin menu and page title', 'revision-retention' ),
			$capability,
			self::PAGE_SLUG,
			[ $this, 'render_page' ]
		);
	}

	/**
	 * Add the screen below Settings in the network admin.
	 *
	 * @return void
	 */
	public function add_network_page(): void {
		add_submenu_page(
			'settings.php',
			_x( 'Revision Retention', 'admin menu and page title', 'revision-retention' ),
			_x( 'Revision Retention', 'admin menu and page title', 'revision-retention' ),
			Settings::capability( true ),
			self::PAGE_SLUG,
			[ $this, 'render_page' ]
		);
	}

	/**
	 * Load the screen's stylesheet and script.
	 *
	 * @param string $hook_suffix Screen the hook fired for.
	 *
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ): void {
		if ( ! is_string( $hook_suffix ) || ! str_contains( $hook_suffix, self::PAGE_SLUG ) ) {
			return;
		}

		$style  = Assets::url( 'src/settings.css' );
		$script = Assets::url( 'src/settings.js' );

		// Assets::url() falls back to the sources when nothing was built, so
		// this only comes up empty when the files are missing altogether. The
		// screen still works then, unstyled and without the script.
		if ( null !== $style ) {
			wp_enqueue_style( 'rvrt-settings', $style, [], null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- The hash in the built file name, or the ver on a source, is the version.
		}

		if ( null !== $script ) {
			wp_enqueue_script( 'rvrt-settings', $script, array_merge( [ 'wp-a11y', 'wp-i18n' ], TabSync::dependency() ), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- The hash in the built file name, or the ver on a source, is the version.
			wp_set_script_translations( 'rvrt-settings', 'revision-retention' );
		}

		// The Logs tab's chart, with its tooltips.
		$chart = Assets::url( 'src/chart.js' );

		if ( null !== $chart ) {
			wp_enqueue_script( 'rvrt-chart', $chart, [], null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- The hash in the built file name, or the ver on a source, is the version.
		}
	}

	/**
	 * Put a link to the settings screen on the plugin's row.
	 *
	 * Left untyped on purpose: this is a filter callback in a file under
	 * strict_types, so a loosely typed value from a third party would
	 * otherwise be fatal.
	 *
	 * @param mixed $links Action links of this plugin.
	 *
	 * @return mixed
	 */
	public function add_action_link( $links ) {
		$is_network = is_network_admin();

		if ( ! is_array( $links ) || ! current_user_can( Settings::capability( $is_network ) ) ) {
			return $links;
		}

		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( self::page_url( $is_network ) ),
				esc_html_x( 'Settings', 'plugin action link', 'revision-retention' )
			)
		);

		return $links;
	}

	/**
	 * URL of the settings screen in one of the two admins.
	 *
	 * @param bool $network Whether the network screen is meant.
	 *
	 * @return string
	 */
	public static function page_url( bool $network = false ): string {
		return $network
			? network_admin_url( 'settings.php?page=' . self::PAGE_SLUG )
			: admin_url( 'options-general.php?page=' . self::PAGE_SLUG );
	}

	/**
	 * URL of one tab of this site's screen.
	 *
	 * @param string $tab Tab slug.
	 *
	 * @return string
	 */
	private static function tab_url( string $tab ): string {
		return add_query_arg( 'rvrt-tab', $tab, self::page_url() );
	}

	/**
	 * Render whichever shape of the screen applies here.
	 *
	 * @return void
	 */
	public function render_page(): void {
		$is_network = is_network_admin();

		if ( ! current_user_can( Settings::capability( $is_network ) ) ) {
			if ( ! $is_network && Settings::may_view_log() ) {
				$this->render_log_only();
			}

			return;
		}

		$read_only = ! $is_network && is_multisite() && ! Settings::allows_site_override();
		$tabs      = self::tabs( $is_network, $read_only );
		$current   = self::current_tab( $tabs );
		?>
		<div class="wrap rvrt-settings"<?php echo TabSync::channels_attribute( $is_network ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in channels_attribute(). ?>>
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<?php
			$this->render_notice();
			TabSync::render_head( [ $is_network ? 'network' : 'site' => $is_network ] );
			$this->render_intro( $is_network, $read_only );

			if ( ! $is_network ) {
				$this->render_network_link( $read_only );
				$this->render_stats();
			}

			$this->render_tab_nav( $tabs, $current );

			if ( $read_only ) {
				$this->render_panel( 'policy', $current, [ $this, 'render_summary' ] );
				$this->render_sweep_form( $current );
				$this->render_panel(
					'logs',
					$current,
					function () {
						( new LogView( self::tab_url( 'logs' ) ) )->render();
					}
				);

				// The wrapper is closed here too, since this branch leaves early.
				echo '</div>';

				return;
			}

			$this->render_form( $is_network, $current );

			if ( $is_network ) {
				$this->render_network_sweep_form( $current );
			} else {
				$this->render_sweep_form( $current );
			}
			?>
		</div>
		<?php
	}

	/**
	 * The screen for somebody who may read the log but not change anything.
	 *
	 * The tabs stay in view, so the screen reads the same as it does for an
	 * administrator, but only Logs can be opened. The log's own settings are
	 * left out; the totals at the top are information, not settings, and stay.
	 *
	 * @return void
	 */
	private function render_log_only(): void {
		$tabs = self::tabs( false, false );
		?>
		<div class="wrap rvrt-settings"<?php echo TabSync::channels_attribute( false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in channels_attribute(). ?>>
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php
			TabSync::render_head( [ 'site' => false ] );
			$this->render_stats();
			$this->render_tab_nav( $tabs, 'logs', array_diff( array_keys( $tabs ), [ 'logs' ] ) );
			$this->render_panel(
				'logs',
				'logs',
				function () {
					( new LogView( self::tab_url( 'logs' ) ) )->render();
				}
			);
			?>
		</div>
		<?php
	}

	/**
	 * The sections this screen is split into, in order.
	 *
	 * @param bool $is_network Whether the network screen is being rendered.
	 * @param bool $read_only  Whether this site may not override anything.
	 *
	 * @return array<string, string> Labels keyed by tab slug.
	 */
	private static function tabs( bool $is_network, bool $read_only ): array {
		if ( $read_only ) {
			return [
				'policy' => _x( 'Policy', 'settings tab', 'revision-retention' ),
				'sweep'  => _x( 'Sweep now', 'settings tab', 'revision-retention' ),
				'logs'   => _x( 'Logs', 'settings tab', 'revision-retention' ),
			];
		}

		$tabs = [
			'policy'     => _x( 'Policy', 'settings tab', 'revision-retention' ),
			'post-types' => _x( 'Post types', 'settings tab', 'revision-retention' ),
			'schedule'   => _x( 'Schedule', 'settings tab', 'revision-retention' ),
		];

		if ( $is_network ) {
			$tabs['sites'] = _x( 'Sites', 'settings tab', 'revision-retention' );
		}

		$tabs['sweep']    = _x( 'Sweep now', 'settings tab', 'revision-retention' );
		$tabs['logs']     = _x( 'Logs', 'settings tab', 'revision-retention' );
		$tabs['advanced'] = _x( 'Advanced', 'settings tab', 'revision-retention' );

		return $tabs;
	}

	/**
	 * The section being shown.
	 *
	 * @param array<string, string> $tabs Available tabs.
	 *
	 * @return string
	 */
	private static function current_tab( array $tabs ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only, and validated against the known tabs below.
		$requested = isset( $_GET['rvrt-tab'] ) ? sanitize_key( wp_unslash( $_GET['rvrt-tab'] ) ) : '';

		return isset( $tabs[ $requested ] ) ? $requested : (string) array_key_first( $tabs );
	}

	/**
	 * Render the row of tabs.
	 *
	 * The tabs are links carrying the section in the URL, so the screen works
	 * without JavaScript and a save comes back to the section it was made in.
	 * The script upgrades them to switch panels in place, which also keeps
	 * unsaved changes in the other sections from being thrown away.
	 *
	 * @param array<string, string> $tabs    Available tabs.
	 * @param string                $current  Tab being shown.
	 * @param array<int, string>    $disabled Tabs shown but not to be opened.
	 *
	 * @return void
	 */
	private function render_tab_nav( array $tabs, string $current, array $disabled = [] ): void {
		echo '<nav class="nav-tab-wrapper rvrt-tabs" role="tablist">';

		foreach ( $tabs as $slug => $label ) {
			$active = $slug === $current;

			// Not a link, so there is nothing to follow, and left out of the
			// keyboard order the script gives the tabs.
			if ( in_array( $slug, $disabled, true ) ) {
				printf(
					'<span class="nav-tab rvrt-tab-disabled" role="tab" aria-disabled="true" aria-selected="false">%s</span>',
					esc_html( $label )
				);

				continue;
			}

			printf(
				'<a href="%1$s" class="nav-tab%2$s" id="rvrt-tab-%3$s" role="tab" aria-controls="rvrt-panel-%3$s" aria-selected="%4$s" tabindex="%5$s">%6$s</a>',
				esc_url( add_query_arg( 'rvrt-tab', $slug, self::page_url( is_network_admin() ) ) ),
				$active ? ' nav-tab-active' : '',
				esc_attr( $slug ),
				$active ? 'true' : 'false',
				$active ? '0' : '-1',
				esc_html( $label )
			);
		}

		echo '</nav>';
	}

	/**
	 * Wrap one section in its panel.
	 *
	 * @param string   $slug     Tab this section belongs to.
	 * @param string   $current  Tab being shown.
	 * @param callable $contents Renders the section.
	 *
	 * @return void
	 */
	private function render_panel( string $slug, string $current, callable $contents ): void {
		printf(
			'<div class="rvrt-panel" id="rvrt-panel-%1$s" role="tabpanel" aria-labelledby="rvrt-tab-%1$s" data-tab="%1$s"%2$s%3$s>',
			esc_attr( $slug ),
			$slug === $current ? '' : ' hidden',
			// The log is brought up to date in place after a sweep; see src/channel.js.
			'logs' === $slug ? ' data-rvrt-region="logs"' : ''
		);

		$contents();

		echo '</div>';
	}

	/**
	 * A line of numbers above the tabs, so the screen opens with the answer to
	 * the question people came with: how much is stored, and what would go.
	 *
	 * @return void
	 */
	private function render_stats(): void {
		$counts = Cleaner::counts();
		$total  = array_sum( $counts );
		$types  = count( array_filter( $counts ) );
		$next   = (int) wp_next_scheduled( Scheduler::HOOK );
		?>
		<ul class="rvrt-stats" data-rvrt-region="stats">
			<?php // First and highlighted: the one number that says what the plugin has done for the site so far. It leads to the log, where the sweeps behind it are. ?>
			<li class="rvrt-stat-highlight">
				<a class="rvrt-stat-link" href="<?php echo esc_url( self::tab_url( 'logs' ) ); ?>" data-rvrt-goto="logs">
					<span class="rvrt-stat-value"><?php echo esc_html( number_format_i18n( Tally::site() ) ); ?></span>
					<span class="rvrt-stat-label"><?php echo esc_html_x( 'Removed since installation', 'statistic label', 'revision-retention' ); ?></span>
				</a>
			</li>
			<li>
				<span class="rvrt-stat-value"><?php echo esc_html( number_format_i18n( $total ) ); ?></span>
				<span class="rvrt-stat-label"><?php echo esc_html_x( 'Revisions stored', 'statistic label', 'revision-retention' ); ?></span>
			</li>
			<li>
				<span class="rvrt-stat-value"><?php echo esc_html( number_format_i18n( $types ) ); ?></span>
				<span class="rvrt-stat-label"><?php echo esc_html_x( 'Post types holding them', 'statistic label', 'revision-retention' ); ?></span>
			</li>
			<li>
				<span class="rvrt-stat-value"><?php echo esc_html( self::describe_keep( (int) Settings::get( 'keep' ) ) ); ?></span>
				<span class="rvrt-stat-label"><?php echo esc_html_x( 'Always kept per post', 'statistic label', 'revision-retention' ); ?></span>
			</li>
			<li>
				<span class="rvrt-stat-value"><?php echo esc_html( Settings::describe_age( (int) Settings::get( 'max_age_days' ) ) ); ?></span>
				<span class="rvrt-stat-label"><?php echo esc_html_x( 'Removed when older than', 'statistic label', 'revision-retention' ); ?></span>
			</li>
			<li>
				<span class="rvrt-stat-value">
					<?php
					if ( $next < 1 ) {
						echo '<span class="rvrt-none">' . esc_html_x( 'Not booked', 'cron event state', 'revision-retention' ) . '</span>';
					} else {
						self::render_countdown(
							$next,
							'%s',
							_x( 'Due now', 'next sweep statistic', 'revision-retention' )
						);
					}
					?>
				</span>
				<span class="rvrt-stat-label"><?php echo esc_html_x( 'Until the next sweep', 'statistic label', 'revision-retention' ); ?></span>
			</li>
		</ul>
		<?php
	}

	/**
	 * Explain, in a sentence, what this screen decides.
	 *
	 * @param bool $is_network Whether the network screen is being rendered.
	 * @param bool $read_only  Whether this site may not override anything.
	 *
	 * @return void
	 */
	private function render_intro( bool $is_network, bool $read_only ): void {
		if ( $is_network ) {
			$text = _x( 'These are the defaults for every site on this network. Sites may override them only while the switch at the bottom allows it.', 'screen introduction', 'revision-retention' );
		} elseif ( $read_only ) {
			$text = _x( 'The retention policy for this site is set network wide and cannot be changed here.', 'screen introduction', 'revision-retention' );
		} elseif ( is_multisite() ) {
			$text = _x( 'These settings override the network defaults for this site. Leave a field empty to inherit the value shown behind it.', 'screen introduction', 'revision-retention' );
		} else {
			$text = _x( 'Revisions are kept per post: the newest few are always retained, and anything older than the threshold is removed by a scheduled sweep.', 'screen introduction', 'revision-retention' );
		}

		printf( '<p class="rvrt-intro">%s</p>', esc_html( $text ) );
	}

	/**
	 * Point a site on a network at the screen its defaults come from.
	 *
	 * Only a network administrator can open that screen, so anybody else is
	 * told where the policy comes from rather than handed a link they would be
	 * turned away from.
	 *
	 * @param bool $read_only Whether this site may not override anything.
	 *
	 * @return void
	 */
	private function render_network_link( bool $read_only ): void {
		if ( ! is_multisite() ) {
			return;
		}

		if ( ! current_user_can( Settings::capability( true ) ) ) {
			if ( $read_only ) {
				printf(
					'<div class="notice notice-info inline rvrt-network-link"><p>%s</p></div>',
					esc_html_x( 'This policy is set for the whole network. Only a network administrator can change it.', 'network notice', 'revision-retention' )
				);
			}

			return;
		}

		printf(
			'<div class="notice notice-info inline rvrt-network-link"><p><span>%s</span> <a class="button" href="%s">%s</a></p></div>',
			esc_html(
				$read_only
					? _x( 'This site follows the network policy and cannot override it.', 'network notice', 'revision-retention' )
					: _x( 'This site starts from the network defaults and overrides what it sets here.', 'network notice', 'revision-retention' )
			),
			esc_url( self::page_url( true ) ),
			esc_html_x( 'Network settings', 'button label', 'revision-retention' )
		);
	}

	/**
	 * Show the outcome of the last thing this screen did.
	 *
	 * @return void
	 */
	private function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only flags set by our own redirect after a nonce checked request.
		$notice = isset( $_GET['rvrt-notice'] ) ? sanitize_key( wp_unslash( $_GET['rvrt-notice'] ) ) : '';

		if ( '' === $notice ) {
			return;
		}

		$booked    = isset( $_GET['rvrt-booked'] ) ? absint( wp_unslash( $_GET['rvrt-booked'] ) ) : 0;
		$skipped   = isset( $_GET['rvrt-skipped'] ) ? absint( wp_unslash( $_GET['rvrt-skipped'] ) ) : 0;
		$revisions = isset( $_GET['rvrt-revisions'] ) ? absint( wp_unslash( $_GET['rvrt-revisions'] ) ) : 0;
		$posts     = isset( $_GET['rvrt-posts'] ) ? absint( wp_unslash( $_GET['rvrt-posts'] ) ) : 0;
		$finished  = isset( $_GET['rvrt-finished'] ) && '1' === $_GET['rvrt-finished'];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$message = match ( $notice ) {
			'saved' => _x( 'Settings saved.', 'admin notice', 'revision-retention' ),
			'promoted' => _x( 'Saved, and these settings are now the defaults for every site on the network. This site has no settings of its own any more and follows those defaults, which is what it was already doing.', 'admin notice', 'revision-retention' ),
			'booked' => sprintf(
				/* translators: %s: number of sites. */
				_nx( 'A sweep is booked on %s site.', 'A sweep is booked on %s sites.', $booked, 'admin notice', 'revision-retention' ),
				number_format_i18n( $booked )
			),
			'preview' => sprintf(
				/* translators: 1: number of revisions, e.g. "3 revisions", 2: number of posts, e.g. "2 posts". */
				_x( '%1$s would be removed from %2$s. Nothing has been deleted.', 'sweep result', 'revision-retention' ),
				self::count_revisions( $revisions ),
				self::count_posts( $posts )
			),
			'swept' => sprintf(
				/* translators: 1: number of revisions, e.g. "3 revisions", 2: number of posts, e.g. "2 posts". */
				_x( '%1$s removed from %2$s.', 'sweep result', 'revision-retention' ),
				self::count_revisions( $revisions ),
				self::count_posts( $posts )
			),
			default => '',
		};

		if ( '' === $message ) {
			return;
		}

		if ( 'booked' === $notice && $skipped > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %s: number of sites. */
				_nx( '%s site has the scheduled sweep switched off and was left alone.', '%s sites have the scheduled sweep switched off and were left alone.', $skipped, 'admin notice', 'revision-retention' ),
				number_format_i18n( $skipped )
			);
		}

		if ( 'swept' === $notice && ! $finished ) {
			$message .= ' ' . _x( 'There is more to do; the rest continues in the background.', 'admin notice', 'revision-retention' );
		}

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html( $message )
		);
	}

	/**
	 * A number of revisions in the plural it asks for.
	 *
	 * Sentences with two counts take them as finished phrases, since a single
	 * string cannot agree with two numbers at once. The screen's script builds
	 * the same phrases from the same strings.
	 *
	 * @param int $value The count.
	 *
	 * @return string
	 */
	private static function count_revisions( int $value ): string {
		/* translators: %s: number of revisions. */
		return sprintf( _nx( '%s revision', '%s revisions', $value, 'sweep count', 'revision-retention' ), number_format_i18n( $value ) );
	}

	/**
	 * A number of posts in the plural it asks for.
	 *
	 * @param int $value The count.
	 *
	 * @return string
	 */
	private static function count_posts( int $value ): string {
		/* translators: %s: number of posts. */
		return sprintf( _nx( '%s post', '%s posts', $value, 'sweep count', 'revision-retention' ), number_format_i18n( $value ) );
	}

	/**
	 * Render the network policy as plain text, for a site that cannot change it.
	 *
	 * @return void
	 */
	private function render_summary(): void {
		$counts = Cleaner::counts();
		?>
		<table class="widefat rvrt-table rvrt-summary">
			<thead>
				<tr>
					<th scope="col"><?php echo esc_html_x( 'Post type', 'column heading', 'revision-retention' ); ?></th>
					<th scope="col"><?php echo esc_html_x( 'Revisions', 'column heading', 'revision-retention' ); ?></th>
					<th scope="col"><?php echo esc_html_x( 'Keep', 'column heading', 'revision-retention' ); ?></th>
					<th scope="col"><?php echo esc_html_x( 'Remove older than', 'field label', 'revision-retention' ); ?></th>
					<th scope="col"><?php echo esc_html_x( 'Stored now', 'column heading', 'revision-retention' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( PostTypes::eligible() as $post_type => $label ) { ?>
				<?php $rule = Policy::for_post_type( $post_type ); ?>
				<tr>
					<th scope="row"><?php echo esc_html( $label ); ?></th>
					<td><?php echo esc_html( PostTypes::supports_revisions( $post_type ) ? _x( 'On', 'revision support state', 'revision-retention' ) : _x( 'Off', 'revision support state', 'revision-retention' ) ); ?></td>
					<td><?php echo esc_html( self::describe_keep( $rule->keep ) ); ?></td>
					<td><?php echo esc_html( Settings::describe_age( $rule->max_age_days ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $counts[ $post_type ] ?? 0 ) ); ?></td>
				</tr>
			<?php } ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the settings form.
	 *
	 * Every section sits in the one form, whichever of them is on screen, so a
	 * single Save covers the whole policy rather than only the tab in view.
	 *
	 * @param bool   $is_network Whether the network screen is being rendered.
	 * @param string $current    Tab being shown.
	 *
	 * @return void
	 */
	private function render_form( bool $is_network, string $current ): void {
		$inheritable = ! $is_network && is_multisite();
		$stored      = $is_network ? Settings::network() : ( $inheritable ? Settings::site() : Settings::resolved() );
		$inherited   = Settings::network();
		$action      = $is_network
			? network_admin_url( 'edit.php?action=' . self::NETWORK_ACTION )
			: admin_url( 'admin-post.php' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only flag set by our own redirect after a nonce checked save.
		$notice = isset( $_GET['rvrt-notice'] ) ? sanitize_key( wp_unslash( $_GET['rvrt-notice'] ) ) : '';
		?>
		<form
			method="post"
			action="<?php echo esc_url( $action ); ?>"
			class="rvrt-form"
			data-channel="<?php echo esc_attr( TabSync::channel( $is_network ) ); ?>"
			data-stamp="<?php echo esc_attr( TabSync::stamp( $stored ) ); ?>"
			<?php
			// The page a save lands on tells the other tabs what it now holds.
			if ( in_array( $notice, [ 'saved', 'promoted' ], true ) ) {
				echo ' data-saved';
			}

			// A promotion rewrote the network's settings too.
			if ( 'promoted' === $notice ) {
				printf(
					' data-promoted-channel="%s" data-promoted-stamp="%s"',
					esc_attr( TabSync::channel( true ) ),
					esc_attr( TabSync::stamp( $inherited ) )
				);
			}
			?>
		>
			<div class="rvrt-changed-elsewhere notice notice-warning inline" hidden>
				<p>
					<?php echo esc_html_x( 'These settings were saved in another tab since this page was loaded. Saving here would put the older values back, so reload first.', 'admin notice', 'revision-retention' ); ?>
					<button type="button" class="button-link rvrt-reload"><?php echo esc_html_x( 'Reload', 'button label', 'revision-retention' ); ?></button>
				</p>
			</div>
			<?php
			wp_nonce_field( $is_network ? self::NETWORK_ACTION : self::SAVE_ACTION );

			if ( ! $is_network ) {
				printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::SAVE_ACTION ) );
			}

			// Every section is submitted together, whichever one is on screen,
			// so one Save covers the whole policy.
			printf( '<input type="hidden" name="rvrt-tab" value="%s" class="rvrt-current-tab" />', esc_attr( $current ) );

			$this->render_panel(
				'policy',
				$current,
				function () use ( $stored, $inherited, $inheritable ) {
					$this->render_policy_section( $stored, $inherited, $inheritable );
				}
			);

			$this->render_panel(
				'post-types',
				$current,
				function () use ( $stored, $is_network ) {
					?>
					<p class="description rvrt-panel-intro">
						<?php echo esc_html_x( 'Leave a field empty to use the policy above. Switching revisions on for a post type that does not store them applies from the next time such a post is saved.', 'field description', 'revision-retention' ); ?>
					</p>
					<?php
					$this->render_post_types_table( $stored, ! $is_network );
				}
			);

			$this->render_panel(
				'schedule',
				$current,
				function () use ( $stored, $inherited, $inheritable, $is_network ) {
					$this->render_schedule_section( $stored, $inherited, $inheritable, $is_network );
				}
			);

		if ( $is_network ) {
			$this->render_panel(
				'sites',
				$current,
				function () use ( $stored ) {
					$this->render_sites_section( $stored );
				}
			);
		}

			$this->render_panel(
				'logs',
				$current,
				function () use ( $stored, $inherited, $inheritable, $is_network ) {
					$this->render_log_section( $stored, $inherited, $inheritable, $is_network );
				}
			);

			$this->render_panel(
				'advanced',
				$current,
				function () use ( $stored, $inherited, $inheritable, $is_network ) {
					$this->render_advanced_section( $stored, $inherited, $inheritable, $is_network );
				}
			);

			// The Save button belongs to this form, which the sweep section is not
			// part of, so it steps aside there.
			printf( '<div class="rvrt-submit"%s><p class="submit">', 'sweep' === $current ? ' hidden' : '' );

			submit_button( _x( 'Save changes', 'button label', 'revision-retention' ), 'primary', 'submit', false );

		if ( $this->can_promote( $is_network ) ) {
			echo ' ';

			submit_button(
				_x( 'Save as network default', 'button label', 'revision-retention' ),
				'secondary',
				self::PROMOTE_FIELD,
				false,
				[
					'data-confirm'       => _x( 'This makes the settings on this screen the defaults for every site on the network. Sites with settings of their own keep them.', 'confirmation', 'revision-retention' ),
					'data-confirm-title' => _x( 'Make these the network defaults?', 'confirmation title', 'revision-retention' ),
				]
			);
		}

			echo '</p></div>';
		?>
		</form>
		<?php
	}

	/**
	 * Whether this screen may hand its settings up to the network.
	 *
	 * Only from a site, only on a network, and only for somebody who could
	 * have edited those defaults directly: a site administrator changing what
	 * every other site starts from would be a surprise nobody asked for.
	 *
	 * @param bool $is_network Whether the network screen is being rendered.
	 *
	 * @return bool
	 */
	private function can_promote( bool $is_network ): bool {
		return ! $is_network && is_multisite() && current_user_can( Settings::capability( true ) );
	}

	/**
	 * The two numbers the whole plugin turns on.
	 *
	 * @param array<string, mixed> $stored      Values as stored for this screen.
	 * @param array<string, mixed> $inherited   Network values to fall back to.
	 * @param bool                 $inheritable Whether an empty field inherits.
	 *
	 * @return void
	 */
	private function render_policy_section( array $stored, array $inherited, bool $inheritable ): void {
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="rvrt-keep"><?php echo esc_html_x( 'Always keep', 'field label', 'revision-retention' ); ?></label>
				</th>
				<td>
					<?php $this->render_number( 'keep', 'rvrt-keep', $stored, $inherited, $inheritable, -1 ); ?>
					<p class="description">
						<?php echo esc_html_x( 'The newest revisions of every post, which are never removed however old they get. Use 0 to keep none, or -1 to keep every revision and never purge anything.', 'field description', 'revision-retention' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="rvrt-max-age-days"><?php echo esc_html_x( 'Remove older than', 'field label', 'revision-retention' ); ?></label>
				</th>
				<td>
					<?php
					self::render_age_select(
						[
							'name'        => 'rvrt_settings[max_age_days]',
							'id'          => 'rvrt-max-age-days',
							'value'       => isset( $stored['max_age_days'] ) ? (int) $stored['max_age_days'] : null,
							'empty_label' => $inheritable
								? sprintf(
									/* translators: %s: the age inherited from the network. */
									_x( 'Inherit (%s)', 'inherited setting option', 'revision-retention' ),
									Settings::describe_age( (int) ( $inherited['max_age_days'] ?? 0 ) )
								)
								: '',
						]
					);
					?>
					<p class="description">
						<?php echo esc_html_x( 'Revisions past this age are removed by the sweep, except for the newest ones above. Choose Never to switch the age threshold off and only cap the count.', 'field description', 'revision-retention' ); ?>
					</p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * When the sweep runs, and how much it does at a time.
	 *
	 * @param array<string, mixed> $stored      Values as stored for this screen.
	 * @param array<string, mixed> $inherited   Network values to fall back to.
	 * @param bool                 $inheritable Whether an empty field inherits.
	 * @param bool                 $is_network  Whether the network screen is being rendered.
	 *
	 * @return void
	 */
	private function render_schedule_section( array $stored, array $inherited, bool $inheritable, bool $is_network ): void {
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php echo esc_html_x( 'Run automatically', 'field label', 'revision-retention' ); ?></th>
				<td>
					<?php $this->render_bool( 'cron_enabled', 'rvrt-cron-enabled', _x( 'Sweep old revisions in the background', 'checkbox label', 'revision-retention' ), $stored, $inherited, $inheritable ); ?>
					<p class="description"><?php echo esc_html_x( 'Each run works through the site in batches and books the next batch itself, so a large site is cleaned up over several runs instead of one long one.', 'field description', 'revision-retention' ); ?></p>
					<?php $this->render_cron_health( $is_network ); ?>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="rvrt-cron-interval"><?php echo esc_html_x( 'How often', 'field label', 'revision-retention' ); ?></label>
				</th>
				<td><?php $this->render_choice( 'cron_interval', 'rvrt-cron-interval', Settings::intervals(), $stored, $inherited, $inheritable ); ?></td>
			</tr>
			<?php $this->render_weekday_rows( $stored, $inherited, $inheritable, $is_network ); ?>
			<tr>
				<th scope="row">
					<label for="rvrt-batch-size"><?php echo esc_html_x( 'Posts per batch', 'field label', 'revision-retention' ); ?></label>
				</th>
				<td>
					<?php $this->render_number( 'batch_size', 'rvrt-batch-size', $stored, $inherited, $inheritable, 10 ); ?>
					<p class="description"><?php echo esc_html_x( 'How many posts one batch looks at. Lower this if a sweep is too heavy for the server, raise it to get through a large site sooner.', 'field description', 'revision-retention' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="rvrt-max-deletions"><?php echo esc_html_x( 'Revisions per batch', 'field label', 'revision-retention' ); ?></label>
				</th>
				<td>
					<?php $this->render_number( 'max_deletions', 'rvrt-max-deletions', $stored, $inherited, $inheritable, 0 ); ?>
					<p class="description">
						<?php echo esc_html_x( 'The most a single batch may delete. It stops once it gets there and carries on next time, which keeps one post with thousands of revisions from turning a batch into a long job. The post being worked on is always finished first, so the count can overshoot a little. Use 0 for no cap.', 'field description', 'revision-retention' ); ?>
					</p>
				</td>
			</tr>
		</table>
		<?php
		// Cron is per site, so the network screen has no events of its own to show.
		if ( ! $is_network ) {
			$this->render_crontrol_section();
		}
	}

	/**
	 * The days and the times a sweep on chosen days runs at.
	 *
	 * Hidden by the screen's script unless the interval is, or inherits, the
	 * chosen days. A site that has not chosen days of its own yet starts from
	 * the network's, so switching to them begins from something sensible.
	 *
	 * @param array<string, mixed> $stored      Values as stored for this screen.
	 * @param array<string, mixed> $inherited   Network values to fall back to.
	 * @param bool                 $inheritable Whether the site inherits from the network.
	 * @param bool                 $is_network  Whether the network screen is being rendered.
	 *
	 * @return void
	 */
	private function render_weekday_rows( array $stored, array $inherited, bool $inheritable, bool $is_network ): void {
		global $wp_locale;

		$source = $inheritable && ! isset( $stored['cron_interval'] ) ? $inherited : $stored;
		$days   = is_array( $source['cron_days'] ?? null ) ? array_map( 'intval', $source['cron_days'] ) : [];
		$time   = (int) ( $source['cron_time'] ?? 180 );
		$repeat = (int) ( $source['cron_repeat'] ?? 0 );
		$mode   = $repeat > 1 ? 'hours' : ( 1 === $repeat ? 'hourly' : 'once' );
		$first  = (int) get_option( 'start_of_week', 1 );
		?>
		<tr class="rvrt-weekdays-row">
			<th scope="row"><?php echo esc_html_x( 'On these days', 'field label', 'revision-retention' ); ?></th>
			<td>
				<fieldset id="rvrt-cron-days" class="rvrt-weekdays">
					<legend class="screen-reader-text"><?php echo esc_html_x( 'On these days', 'field label', 'revision-retention' ); ?></legend>
					<?php
					// In the order the site's week starts with.
					for ( $offset = 0; $offset < 7; $offset++ ) {
						$day = ( $first + $offset ) % 7;
						?>
						<label>
							<input type="checkbox" name="rvrt_settings[cron_days][]" value="<?php echo esc_attr( (string) $day ); ?>" <?php checked( in_array( $day, $days, true ) ); ?> />
							<?php echo esc_html( $wp_locale->get_weekday( $day ) ); ?>
						</label>
					<?php } ?>
				</fieldset>
				<p class="description"><?php echo esc_html_x( 'With no day ticked, the sweep runs on Mondays.', 'field description', 'revision-retention' ); ?></p>
			</td>
		</tr>
		<tr class="rvrt-weekdays-row">
			<th scope="row">
				<label for="rvrt-cron-repeat"><?php echo esc_html_x( 'Times', 'field label', 'revision-retention' ); ?></label>
			</th>
			<td class="rvrt-times">
				<select id="rvrt-cron-repeat" name="rvrt_settings[cron_repeat][mode]">
					<option value="once" <?php selected( 'once', $mode ); ?>><?php echo esc_html_x( 'Once', 'sweep repeat', 'revision-retention' ); ?></option>
					<option value="hourly" <?php selected( 'hourly', $mode ); ?>><?php echo esc_html_x( 'Every hour', 'sweep repeat', 'revision-retention' ); ?></option>
					<option value="hours" <?php selected( 'hours', $mode ); ?>><?php echo esc_html_x( 'Every few hours', 'sweep repeat', 'revision-retention' ); ?></option>
				</select>
				<span class="rvrt-repeat-hours" data-repeat="hours">
					<label for="rvrt-cron-repeat-hours" class="screen-reader-text"><?php echo esc_html_x( 'Hours between runs', 'field label', 'revision-retention' ); ?></label>
					<?php echo esc_html_x( 'every', 'sweep repeat, before the number of hours', 'revision-retention' ); ?>
					<input type="number" min="2" max="23" step="1" class="small-text" id="rvrt-cron-repeat-hours" name="rvrt_settings[cron_repeat][hours]" value="<?php echo esc_attr( (string) max( 2, $repeat ) ); ?>" />
					<?php echo esc_html_x( 'hours', 'sweep repeat, after the number of hours', 'revision-retention' ); ?>
				</span>
				<span data-repeat="once hourly"><?php echo esc_html_x( 'at', 'sweep repeat, before the time', 'revision-retention' ); ?></span>
				<span data-repeat="hours"><?php echo esc_html_x( 'from', 'sweep repeat, before the first time', 'revision-retention' ); ?></span>
				<span data-repeat="once hours">
					<label for="rvrt-cron-time" class="screen-reader-text"><?php echo esc_html_x( 'Time', 'field label', 'revision-retention' ); ?></label>
					<input type="time" step="60" id="rvrt-cron-time" name="rvrt_settings[cron_time][time]" value="<?php echo esc_attr( Settings::time_string( $time ) ); ?>" />
				</span>
				<span data-repeat="hourly">
					<label for="rvrt-cron-minute" class="screen-reader-text"><?php echo esc_html_x( 'Minutes past the hour', 'field label', 'revision-retention' ); ?></label>
					<select id="rvrt-cron-minute" name="rvrt_settings[cron_time][minute]">
						<?php for ( $minute = 0; $minute < 60; $minute++ ) { ?>
							<option value="<?php echo esc_attr( (string) $minute ); ?>" <?php selected( $minute, $time % 60 ); ?>><?php echo esc_html( sprintf( ':%02d', $minute ) ); ?></option>
						<?php } ?>
					</select>
				</span>
				<p class="description">
					<?php
					echo esc_html(
						$is_network
							? _x( 'Every hour runs all day at the minutes chosen. Every few hours starts at the time chosen and stops at midnight: every 3 hours from 09:25 runs at 09:25, 12:25, 15:25, 18:25 and 21:25. Times are in each site\'s own timezone. A large site may take several batches, a minute apart, to finish.', 'field description', 'revision-retention' )
							: _x( 'Every hour runs all day at the minutes chosen. Every few hours starts at the time chosen and stops at midnight: every 3 hours from 09:25 runs at 09:25, 12:25, 15:25, 18:25 and 21:25. Times are in the site\'s timezone, set under Settings, General. A large site may take several batches, a minute apart, to finish.', 'field description', 'revision-retention' )
					);
					?>
				</p>
			</td>
		</tr>
		<?php
	}

	/**
	 * This plugin's cron events, with a way into WP Crontrol for each.
	 *
	 * Only shown while WP Crontrol is active: it is where an administrator can
	 * see an event's next run, run it now or remove it, and without it there
	 * is nowhere to send them.
	 *
	 * @return void
	 */
	private function render_crontrol_section(): void {
		$all = CronHealth::crontrol_url( 'rvrt_' );

		if ( null === $all ) {
			return;
		}

		$events = [
			Scheduler::HOOK => _x( 'Sweeps the next batch, or starts the next full sweep.', 'cron event description', 'revision-retention' ),
			Log::PRUNE_HOOK => _x( 'Deletes log entries older than the retention, once a day.', 'cron event description', 'revision-retention' ),
		];
		?>
		<div class="rvrt-events">
			<h2 class="rvrt-events-title"><?php echo esc_html_x( 'Cron events', 'section heading', 'revision-retention' ); ?></h2>
			<p class="description">
				<?php echo esc_html_x( 'WP Crontrol is active, so these events can be inspected, run straight away or removed from its Cron Events screen.', 'section description', 'revision-retention' ); ?>
			</p>

			<table class="widefat rvrt-table rvrt-events-table">
				<thead>
					<tr>
						<th scope="col"><?php echo esc_html_x( 'Event', 'column heading', 'revision-retention' ); ?></th>
						<th scope="col"><?php echo esc_html_x( 'Next run', 'column heading', 'revision-retention' ); ?></th>
						<th scope="col"><span class="screen-reader-text"><?php echo esc_html_x( 'Actions', 'column heading', 'revision-retention' ); ?></span></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $events as $hook => $description ) {
						$next = (int) wp_next_scheduled( $hook );
						?>
						<tr>
							<th scope="row">
								<code><?php echo esc_html( $hook ); ?></code>
								<span class="rvrt-events-description"><?php echo esc_html( $description ); ?></span>
							</th>
							<td><?php self::render_event_state( $next ); ?></td>
							<td class="rvrt-events-action">
								<a href="<?php echo esc_url( (string) CronHealth::crontrol_url( $hook ) ); ?>">
									<?php echo esc_html_x( 'View in WP Crontrol', 'link label', 'revision-retention' ); ?>
								</a>
							</td>
						</tr>
					<?php } ?>
				</tbody>
			</table>

			<p>
				<a class="button" href="<?php echo esc_url( $all ); ?>">
					<?php echo esc_html_x( 'Open all in WP Crontrol', 'button label', 'revision-retention' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * When a cron event runs next, counting down, or that it is not booked.
	 *
	 * @param int $next Unix timestamp the event is booked for, or 0.
	 *
	 * @return void
	 */
	private static function render_event_state( int $next ): void {
		if ( $next < 1 ) {
			echo '<span class="rvrt-none">' . esc_html_x( 'Not booked', 'cron event state', 'revision-retention' ) . '</span>';

			return;
		}

		self::render_countdown(
			$next,
			/* translators: %s: time until the event runs, e.g. "5 minutes". */
			_x( 'In %s', 'cron event state', 'revision-retention' ),
			/* translators: %s: how long ago the event was due, e.g. "3 hours". */
			_x( 'Overdue by %s', 'cron event state', 'revision-retention' )
		);
	}

	/**
	 * Say whether anything actually runs the schedule, under the switch for it.
	 *
	 * Switching the sweep on books it, but WP-Cron still has to fire. A site
	 * with `DISABLE_WP_CRON` and no server job behind it books sweeps forever
	 * and never runs one, and nothing else on the screen would show that.
	 *
	 * The switch itself is left alone. Whether cron runs is a guess from the
	 * queue and can be wrong for a while, on a freshly copied database for
	 * one, and a booked sweep does no harm: it simply waits for cron to come
	 * back. Turning the setting off here would outlive the problem.
	 *
	 * @param bool $is_network Whether the network screen is being rendered.
	 *
	 * @return void
	 */
	private function render_cron_health( bool $is_network ): void {
		$health = CronHealth::check();

		if ( CronHealth::STALLED === $health['status'] ) {
			$kind    = 'warning';
			$message = sprintf(
				/* translators: %s: how long the oldest scheduled event has been waiting, e.g. "3 hours". */
				_x( 'WP-Cron does not seem to be running: scheduled events are %s overdue, so scheduled sweeps will not happen either.', 'cron health', 'revision-retention' ),
				human_time_diff( time() - $health['overdue'] )
			) . ' ' . ( $health['visits']
				? _x( 'WP-Cron is started by visits to the site, so a site nobody visits, or a server that blocks requests to itself, holds it up. A server cron job that calls wp-cron.php, or runs "wp cron event run --due-now", fixes both.', 'cron health', 'revision-retention' )
				: _x( 'DISABLE_WP_CRON is set, so visits do not start WP-Cron and a server cron job has to. Add one that calls wp-cron.php, or runs "wp cron event run --due-now", every few minutes.', 'cron health', 'revision-retention' ) );
		} elseif ( CronHealth::SYSTEM === $health['status'] ) {
			$kind    = 'ok';
			$message = _x( 'WP-Cron is running. DISABLE_WP_CRON is set, so it is started by a server cron job rather than by visits, and nothing in the schedule is overdue.', 'cron health', 'revision-retention' );
		} else {
			$kind    = 'ok';
			$message = _x( 'WP-Cron is running. It is started by visits to the site, and nothing in the schedule is overdue.', 'cron health', 'revision-retention' );
		}

		// The network screen has no sweep of its own to report on.
		$ran = $is_network ? 0 : Scheduler::last_run();

		if ( $ran > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %s: how long ago, e.g. "2 hours". */
				_x( 'The scheduled sweep last ran %s ago.', 'cron health', 'revision-retention' ),
				human_time_diff( $ran )
			);
		}

		// A problem gets a notice of its own; a working schedule is just a
		// line of description, like the rest of the row.
		if ( 'warning' === $kind ) {
			printf( '<div class="notice notice-warning inline rvrt-cron-health"><p>%s</p></div>', esc_html( $message ) );

			return;
		}

		printf( '<p class="description rvrt-cron-health">%s</p>', esc_html( $message ) );
	}

	/**
	 * Whether sweeps are logged and for how long, then the log itself.
	 *
	 * @param array<string, mixed> $stored      Values as stored for this screen.
	 * @param array<string, mixed> $inherited   Network values to fall back to.
	 * @param bool                 $inheritable Whether an empty field inherits.
	 * @param bool                 $is_network  Whether the network screen is being rendered.
	 *
	 * @return void
	 */
	private function render_log_section( array $stored, array $inherited, bool $inheritable, bool $is_network ): void {
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php echo esc_html_x( 'Log', 'field label', 'revision-retention' ); ?></th>
				<td>
					<?php $this->render_bool( 'log_enabled', 'rvrt-log-enabled', _x( 'Keep a log of every sweep that removes revisions', 'checkbox label', 'revision-retention' ), $stored, $inherited, $inheritable ); ?>
					<p class="description"><?php echo esc_html_x( 'Records who or what ran each sweep, the schedule, somebody on this screen or WP-CLI, and how many revisions it removed. Previews are never logged.', 'field description', 'revision-retention' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="rvrt-log-retention"><?php echo esc_html_x( 'Keep entries for', 'field label', 'revision-retention' ); ?></label>
				</th>
				<td>
					<?php $this->render_choice( 'log_retention', 'rvrt-log-retention', Settings::log_retentions(), $stored, $inherited, $inheritable ); ?>
					<p class="description"><?php echo esc_html_x( 'Older entries are deleted once a day.', 'field description', 'revision-retention' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
		if ( $is_network ) {
			printf(
				'<p class="description rvrt-panel-intro">%s</p>',
				esc_html_x( 'Each site keeps its own log, next to its own revisions. Below are the logs of every site together; a site\'s own screen shows just that site.', 'field description', 'revision-retention' )
			);

			( new LogView( add_query_arg( 'rvrt-tab', 'logs', self::page_url( true ) ), true ) )->render();

			return;
		}

		( new LogView( self::tab_url( 'logs' ) ) )->render();
	}

	/**
	 * Whether the sites on a network may go their own way.
	 *
	 * @param array<string, mixed> $stored Values as stored for this screen.
	 *
	 * @return void
	 */
	private function render_sites_section( array $stored ): void {
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php echo esc_html_x( 'Overrides', 'field label', 'revision-retention' ); ?></th>
				<td>
					<label for="rvrt-allow-site-override">
						<input type="checkbox" id="rvrt-allow-site-override" name="rvrt_settings[allow_site_override]" value="1" <?php checked( ! empty( $stored['allow_site_override'] ) ); ?> />
						<?php echo esc_html_x( 'Let each site override these defaults', 'checkbox label', 'revision-retention' ); ?>
					</label>
					<p class="description"><?php echo esc_html_x( 'With this off, every site follows the policy above and its own screen only reports it. Overrides a site saved earlier are kept and take effect again when this is switched back on.', 'field description', 'revision-retention' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * What happens when the plugin is removed.
	 *
	 * @param array<string, mixed> $stored      Values as stored for this screen.
	 * @param array<string, mixed> $inherited   Network values to fall back to.
	 * @param bool                 $inheritable Whether an empty field inherits.
	 *
	 * @param bool                 $is_network  Whether the network screen is being rendered.
	 *
	 * @return void
	 */
	private function render_advanced_section( array $stored, array $inherited, bool $inheritable, bool $is_network ): void {
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php echo esc_html_x( 'Dashboard widget', 'field label', 'revision-retention' ); ?></th>
				<td>
					<?php $this->render_bool( 'dashboard_widget', 'rvrt-dashboard-widget', _x( 'Enable dashboard widget', 'checkbox label', 'revision-retention' ), $stored, $inherited, $inheritable ); ?>
					<p class="description">
						<?php
						echo esc_html(
							$is_network
								? _x( 'Shows the sweeps of the last two weeks, totals and a bar per day, on the Dashboard of every site that does not switch it off, and the sweeps of every site on the network Dashboard.', 'field description', 'revision-retention' )
								: _x( 'Shows the sweeps of the last two weeks, totals and a bar per day, on the Dashboard, with a link to the Logs tab.', 'field description', 'revision-retention' )
						);
						?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php echo esc_html_x( 'Who sees it', 'field label', 'revision-retention' ); ?></th>
				<td><?php $this->render_widget_roles( $stored, $inheritable ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php echo esc_html_x( 'Walkthrough', 'field label', 'revision-retention' ); ?></th>
				<td>
					<?php $this->render_bool( 'walkthrough', 'rvrt-walkthrough', _x( 'Offer the walkthrough of this screen', 'checkbox label', 'revision-retention' ), $stored, $inherited, $inheritable ); ?>
					<p class="description">
						<?php
						echo esc_html(
							$is_network
								? _x( 'Adds a Start walkthrough link to the plugin on the Plugins screen, and at the foot of this screen, on the network and on every site that does not switch it off. It never starts by itself.', 'field description', 'revision-retention' )
								: _x( 'Adds a Start walkthrough link to the plugin on the Plugins screen, and at the foot of this screen. It never starts by itself.', 'field description', 'revision-retention' )
						);
						?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="rvrt-counts-cache"><?php echo esc_html_x( 'Reuse revision counts for', 'field label', 'revision-retention' ); ?></label>
				</th>
				<td>
					<?php $this->render_choice( 'counts_cache', 'rvrt-counts-cache', Settings::counts_caches(), $stored, $inherited, $inheritable ); ?>
					<p class="description"><?php echo esc_html_x( 'Counting every revision is a heavy query, so the numbers on this screen, in WP-CLI and in the abilities are reused for this long. They are counted again after every sweep, so a quiet site can keep them for days.', 'field description', 'revision-retention' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php echo esc_html_x( 'On removal', 'field label', 'revision-retention' ); ?></th>
				<td>
					<?php $this->render_bool( 'remove_data_on_uninstall', 'rvrt-remove-data', _x( 'Remove all data of this plugin when it is uninstalled', 'checkbox label', 'revision-retention' ), $stored, $inherited, $inheritable ); ?>
					<p class="description"><?php echo esc_html_x( 'Deletes these settings. Revisions already removed cannot be brought back either way.', 'field description', 'revision-retention' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Render a checkbox per role that may see the widget and the log.
	 *
	 * Administrators, and network administrators on a network, always do, so
	 * their boxes are ticked and cannot be unticked. On a site, the roles the
	 * network ticked are locked the same way: the two lists add up rather than
	 * one replacing the other.
	 *
	 * @param array<string, mixed> $stored      Values as stored for this screen.
	 * @param bool                 $inheritable Whether this site adds to network defaults.
	 *
	 * @return void
	 */
	private function render_widget_roles( array $stored, bool $inheritable ): void {
		$own     = isset( $stored['widget_roles'] ) && is_array( $stored['widget_roles'] ) ? $stored['widget_roles'] : [];
		$network = $inheritable && is_array( Settings::network()['widget_roles'] ?? null ) ? Settings::network()['widget_roles'] : [];
		$locked  = [];

		if ( is_multisite() ) {
			$locked['rvrt-network-admin'] = _x( 'Network administrator', 'user role', 'revision-retention' );
		}
		?>
		<fieldset id="rvrt-widget-roles" class="rvrt-roles">
			<legend class="screen-reader-text"><?php echo esc_html_x( 'Roles that see the dashboard widget and the log', 'accessibility label', 'revision-retention' ); ?></legend>
			<?php foreach ( $locked as $key => $label ) { ?>
				<label class="rvrt-role is-locked">
					<input type="checkbox" checked disabled />
					<?php echo esc_html( $label ); ?>
				</label>
			<?php } ?>
			<?php
			foreach ( wp_roles()->get_names() as $role => $name ) {
				$always  = Settings::ADMIN_ROLE === $role;
				$from_up = in_array( $role, $network, true );
				?>
				<label class="rvrt-role<?php echo $always || $from_up ? ' is-locked' : ''; ?>">
					<?php if ( $always || $from_up ) { ?>
						<input type="checkbox" checked disabled />
					<?php } else { ?>
						<input type="checkbox" name="rvrt_settings[widget_roles][]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, $own, true ) ); ?> />
					<?php } ?>
					<?php echo esc_html( translate_user_role( $name ) ); ?>
					<?php if ( $from_up && ! $always ) { ?>
						<span class="rvrt-role-note"><?php echo esc_html_x( '(set by the network)', 'user role note', 'revision-retention' ); ?></span>
					<?php } ?>
				</label>
			<?php } ?>
		</fieldset>
		<p class="description">
			<?php echo esc_html_x( 'Besides the widget, these roles may open the Logs tab, read only, without seeing any of the settings. Administrators always can. Nothing is shown to anybody while the widget is switched off.', 'field description', 'revision-retention' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the per post type table.
	 *
	 * @param array<string, mixed> $stored      Values as stored for this screen.
	 * @param bool                 $show_counts Whether to report what is stored right now.
	 *
	 * @return void
	 */
	private function render_post_types_table( array $stored, bool $show_counts ): void {
		// A network screen has no single site to count revisions on, so the
		// column would report the main site's numbers as if they were everyone's.
		$counts    = $show_counts ? Cleaner::counts() : [];
		$enabled   = isset( $stored['enable_revisions'] ) && is_array( $stored['enable_revisions'] ) ? $stored['enable_revisions'] : [];
		$overrides = isset( $stored['post_types'] ) && is_array( $stored['post_types'] ) ? $stored['post_types'] : [];
		$rows      = self::order_post_types( $counts );
		$quiet     = 0;

		foreach ( $rows as $post_type => $label ) {
			if ( self::is_quiet( $post_type, $counts, $enabled, $overrides ) ) {
				++$quiet;
			}
		}
		?>
		<table class="widefat rvrt-table rvrt-post-types">
			<thead>
				<tr>
					<th scope="col" class="rvrt-col-type"><?php echo esc_html_x( 'Post type', 'column heading', 'revision-retention' ); ?></th>
					<?php if ( $show_counts ) { ?>
						<th scope="col" class="rvrt-col-number"><?php echo esc_html_x( 'Stored', 'column heading', 'revision-retention' ); ?></th>
					<?php } ?>
					<th scope="col" class="rvrt-col-support"><?php echo esc_html_x( 'Revisions', 'column heading', 'revision-retention' ); ?></th>
					<th scope="col" class="rvrt-col-field"><?php echo esc_html_x( 'Always keep', 'field label', 'revision-retention' ); ?></th>
					<th scope="col" class="rvrt-col-field"><?php echo esc_html_x( 'Remove older than', 'field label', 'revision-retention' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php
			foreach ( $rows as $post_type => $label ) {
				$native   = PostTypes::supports_revisions( $post_type ) && ! in_array( $post_type, $enabled, true );
				$rule     = Policy::for_post_type( $post_type );
				$override = isset( $overrides[ $post_type ] ) && is_array( $overrides[ $post_type ] ) ? $overrides[ $post_type ] : [];
				$stored_n = $counts[ $post_type ] ?? 0;
				?>
				<tr<?php echo self::is_quiet( $post_type, $counts, $enabled, $overrides ) ? ' class="rvrt-quiet"' : ''; ?>>
					<th scope="row" class="rvrt-col-type">
						<span class="rvrt-label"><?php echo esc_html( $label ); ?></span>
						<code><?php echo esc_html( $post_type ); ?></code>
					</th>
					<?php if ( $show_counts ) { ?>
						<td class="rvrt-col-number">
							<?php if ( $stored_n > 0 ) { ?>
								<strong><?php echo esc_html( number_format_i18n( $stored_n ) ); ?></strong>
							<?php } else { ?>
								<span class="rvrt-none" aria-hidden="true">&mdash;</span>
								<span class="screen-reader-text"><?php echo esc_html_x( 'None', 'stored revision count', 'revision-retention' ); ?></span>
							<?php } ?>
						</td>
					<?php } ?>
					<td class="rvrt-col-support">
						<?php if ( $native ) { ?>
							<span class="rvrt-native"><?php echo esc_html_x( 'On', 'revision support state', 'revision-retention' ); ?></span>
						<?php } else { ?>
							<label>
								<input type="checkbox" name="rvrt_settings[enable_revisions][]" value="<?php echo esc_attr( $post_type ); ?>" <?php checked( in_array( $post_type, $enabled, true ) ); ?> />
								<span class="screen-reader-text">
									<?php
									printf(
										/* translators: %s: post type label. */
										esc_html_x( 'Store revisions for %s', 'accessibility label', 'revision-retention' ),
										esc_html( $label )
									);
									?>
								</span>
								<span aria-hidden="true"><?php echo esc_html_x( 'Enable', 'checkbox label', 'revision-retention' ); ?></span>
							</label>
						<?php } ?>
					</td>
					<td class="rvrt-col-field">
						<input
							type="number"
							min="-1"
							step="1"
							class="small-text"
							name="rvrt_settings[post_types][<?php echo esc_attr( $post_type ); ?>][keep]"
							value="<?php echo esc_attr( isset( $override['keep'] ) ? (string) $override['keep'] : '' ); ?>"
							placeholder="<?php echo esc_attr( (string) $rule->keep ); ?>"
							aria-label="<?php echo esc_attr( sprintf( /* translators: %s: post type label. */ _x( 'Revisions to always keep for %s', 'accessibility label', 'revision-retention' ), $label ) ); ?>"
						/>
					</td>
					<td class="rvrt-col-field">
						<?php
						self::render_age_select(
							[
								'name'        => 'rvrt_settings[post_types][' . $post_type . '][max_age_days]',
								'value'       => isset( $override['max_age_days'] ) ? (int) $override['max_age_days'] : null,
								'empty_label' => sprintf(
									/* translators: %s: the age set for the whole site. */
									_x( 'Policy above (%s)', 'inherited setting option', 'revision-retention' ),
									Settings::describe_age( $rule->max_age_days )
								),
								'aria_label'  => sprintf(
									/* translators: %s: post type label. */
									_x( 'Age after which revisions of %s are removed', 'accessibility label', 'revision-retention' ),
									$label
								),
							]
						);
						?>
					</td>
				</tr>
			<?php } ?>
			</tbody>
		</table>

		<?php if ( $quiet > 0 ) { ?>
			<?php // Every row is shown without the script; the script folds the quiet ones away and brings in the button. ?>
			<p class="rvrt-toggle-wrap" hidden>
				<button type="button" class="button-link rvrt-toggle" data-shown="0"
					data-show="<?php echo esc_attr( sprintf( /* translators: %s: number of post types. */ _nx( 'Show %s post type without revisions', 'Show %s post types without revisions', $quiet, 'button label', 'revision-retention' ), number_format_i18n( $quiet ) ) ); ?>"
					data-hide="<?php echo esc_attr_x( 'Hide the post types without revisions', 'button label', 'revision-retention' ); ?>">
					<?php
					printf(
						/* translators: %s: number of post types. */
						esc_html( _nx( 'Show %s post type without revisions', 'Show %s post types without revisions', $quiet, 'button label', 'revision-retention' ) ),
						esc_html( number_format_i18n( $quiet ) )
					);
					?>
				</button>
			</p>
		<?php } ?>
		<?php
	}

	/**
	 * Eligible post types, the ones worth looking at first.
	 *
	 * Most sites register a long tail of post types that hold nothing. Sorting
	 * on what is actually stored puts the rows an administrator came here for
	 * at the top instead of wherever WordPress happened to register them.
	 *
	 * @param array<string, int> $counts Stored revisions per post type.
	 *
	 * @return array<string, string> Labels keyed by post type slug.
	 */
	private static function order_post_types( array $counts ): array {
		$rows = PostTypes::eligible();

		uksort(
			$rows,
			static function ( string $a, string $b ) use ( $counts, $rows ): int {
				$difference = ( $counts[ $b ] ?? 0 ) <=> ( $counts[ $a ] ?? 0 );

				return 0 !== $difference ? $difference : strcasecmp( $rows[ $a ], $rows[ $b ] );
			}
		);

		return $rows;
	}

	/**
	 * Whether a row can start out folded away.
	 *
	 * A post type with nothing stored, no revisions being kept for it and no
	 * rule of its own is noise on a screen about cleaning revisions up. It is
	 * still rendered, just behind a toggle.
	 *
	 * @param string               $post_type Post type slug.
	 * @param array<string, int>   $counts    Stored revisions per post type.
	 * @param array<int, string>   $enabled   Post types revisions were switched on for.
	 * @param array<string, mixed> $overrides Per post type rules.
	 *
	 * @return bool
	 */
	private static function is_quiet( string $post_type, array $counts, array $enabled, array $overrides ): bool {
		if ( ! empty( $counts[ $post_type ] ) ) {
			return false;
		}

		if ( in_array( $post_type, $enabled, true ) || isset( $overrides[ $post_type ] ) ) {
			return false;
		}

		return ! PostTypes::supports_revisions( $post_type );
	}

	/**
	 * Render how long until a moment, or how long it is overdue, as a sentence
	 * the settings script keeps counting down.
	 *
	 * The distance human_time_diff() gives runs either way, so a moment that has
	 * already passed would otherwise read as one still to come; each side has
	 * a sentence of its own. Both go along with the seconds left, so the
	 * script can switch to the late one when the countdown runs out, and it
	 * counts from when the page arrived rather than from the visitor's clock.
	 * Without the script, the sentence simply stays as rendered.
	 *
	 * @param int    $at     Timestamp of the moment.
	 * @param string $ahead  Sentence while it is still to come, with %s for the time left.
	 * @param string $behind Sentence once it has passed, with %s for how long ago.
	 *
	 * @return void
	 */
	private static function render_countdown( int $at, string $ahead, string $behind ): void {
		$left = $at - time();

		printf(
			'<span class="rvrt-countdown" data-left="%1$d" data-ahead="%2$s" data-behind="%3$s">%4$s</span>',
			(int) $left,
			esc_attr( $ahead ),
			esc_attr( $behind ),
			esc_html( sprintf( $left > 0 ? $ahead : $behind, human_time_diff( $at ) ) )
		);
	}

	/**
	 * Render the preview and run buttons, plus what the last sweep did.
	 *
	 * @param string $current Tab being shown.
	 *
	 * @return void
	 */
	private function render_sweep_form( string $current ): void {
		$state = Scheduler::state();
		$next  = wp_next_scheduled( Scheduler::HOOK );

		$this->render_panel(
			'sweep',
			$current,
			function () use ( $state, $next ) {
				?>
		<form
			method="post"
			action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			class="rvrt-sweep"
			data-scope="site"
			data-channel="<?php echo esc_attr( TabSync::channel( false ) ); ?>"
			data-request="<?php echo esc_attr( self::RUN_ACTION ); ?>"
			data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( self::RUN_ACTION ) ); ?>"
		>
				<?php wp_nonce_field( self::RUN_ACTION ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::RUN_ACTION ); ?>" />

			<p class="rvrt-sweep-status" data-rvrt-region="sweep-status">
				<?php
				echo esc_html( self::describe_sweep_state( $state ) );

				if ( $next ) {
					echo ' ';

					self::render_countdown(
						(int) $next,
						/* translators: %s: time until the next scheduled sweep. */
						_x( 'The next one is due in %s.', 'sweep status', 'revision-retention' ),
						/* translators: %s: how long ago the next scheduled sweep was due, e.g. "2 minutes". */
						_x( 'The next one was due %s ago and runs as soon as WP-Cron does.', 'sweep status', 'revision-retention' )
					);
				}
				?>
			</p>

			<div class="rvrt-sweep-buttons">
				<button type="submit" name="mode" value="preview" class="button">
					<?php echo esc_html_x( 'Preview', 'button label', 'revision-retention' ); ?>
				</button>
				<?php if ( Settings::may_sweep() ) { ?>
					<button type="submit" name="mode" value="run" class="button button-primary">
						<?php echo esc_html_x( 'Run now', 'button label', 'revision-retention' ); ?>
					</button>
				<?php } ?>
				<button type="button" class="button rvrt-stop" hidden>
					<?php echo esc_html_x( 'Stop', 'button label', 'revision-retention' ); ?>
				</button>
			</div>

				<?php TabSync::render_elsewhere_notice(); ?>

			<div class="rvrt-progress" hidden>
				<div
					class="rvrt-progress-bar"
					role="progressbar"
					aria-valuemin="0"
					aria-valuemax="100"
					aria-valuenow="0"
					aria-label="<?php echo esc_attr_x( 'Sweep progress', 'accessibility label', 'revision-retention' ); ?>"
				><span class="rvrt-progress-fill"></span></div>
				<p class="rvrt-progress-text"></p>
			</div>

			<div class="rvrt-sweep-result notice inline" hidden><p></p></div>

			<div class="rvrt-affected" hidden>
				<div class="rvrt-affected-scroll">
					<table class="widefat rvrt-table">
						<thead>
							<tr>
								<th scope="col"><?php echo esc_html_x( 'Post', 'column heading', 'revision-retention' ); ?></th>
								<th scope="col"><?php echo esc_html_x( 'Type', 'column heading', 'revision-retention' ); ?></th>
								<th scope="col" class="rvrt-col-number"><?php echo esc_html_x( 'Removing', 'column heading', 'revision-retention' ); ?></th>
								<th scope="col" class="rvrt-col-number"><?php echo esc_html_x( 'Remaining', 'column heading', 'revision-retention' ); ?></th>
							</tr>
						</thead>
						<tbody></tbody>
					</table>
				</div>
				<p class="rvrt-affected-more description" hidden></p>
			</div>

			<p class="description">
				<?php echo esc_html_x( 'Preview goes through the whole site and reports what the policy would remove, without deleting anything. Run now does the same and deletes as it goes, batch after batch, until the site is clean. Either one can be stopped, and the schedule picks up whatever is left.', 'field description', 'revision-retention' ); ?>
				<?php
				if ( ! Settings::may_sweep() ) {
					echo ' ';
					echo esc_html_x( 'This network keeps the retention policy to itself, so only a network administrator can sweep this site. The scheduled sweep still runs if the network has it switched on.', 'field description', 'revision-retention' );
				}
				?>
			</p>
		</form>
				<?php
			}
		);
	}

	/**
	 * Where this site's sweep stands, in a sentence.
	 *
	 * @param array{cursor: int, finished: int, removed: int} $state See Scheduler::state().
	 *
	 * @return string
	 */
	private static function describe_sweep_state( array $state ): string {
		if ( $state['cursor'] > 0 ) {
			return _x( 'A sweep is part way through this site and continues from where it stopped.', 'sweep status', 'revision-retention' );
		}

		if ( $state['finished'] < 1 ) {
			return _x( 'No sweep has finished on this site yet.', 'sweep status', 'revision-retention' );
		}

		return sprintf(
			/* translators: 1: how long ago the last sweep finished, 2: number of revisions it removed. */
			_nx( 'The last sweep finished %1$s ago and removed %2$s revision.', 'The last sweep finished %1$s ago and removed %2$s revisions.', $state['removed'], 'sweep status', 'revision-retention' ),
			human_time_diff( $state['finished'] ),
			number_format_i18n( $state['removed'] )
		);
	}

	/**
	 * Run one batch and report where it got to.
	 *
	 * The plain form posts one batch and reloads, which is all the screen can
	 * do without JavaScript. With it, the script calls this for batch after
	 * batch until the site is clean, so a preview covers the whole site rather
	 * than the first two hundred posts of it, and progress is visible while it
	 * happens.
	 *
	 * @return void
	 */
	public function ajax_sweep_batch(): void {
		if ( ! current_user_can( Settings::capability() ) ) {
			self::send_json( [ 'message' => _x( 'You are not allowed to do this.', 'permission error', 'revision-retention' ) ], false, 403 );
		}

		check_ajax_referer( self::RUN_ACTION );

		$dry_run = ! isset( $_POST['mode'] ) || 'run' !== sanitize_key( wp_unslash( $_POST['mode'] ) );

		if ( ! $dry_run && ! Settings::may_sweep() ) {
			self::send_json(
				[ 'message' => _x( 'The retention policy for this site is set network wide, so only a network administrator can sweep it.', 'permission error', 'revision-retention' ) ],
				false,
				403
			);
		}

		$cursor = isset( $_POST['cursor'] ) ? absint( wp_unslash( $_POST['cursor'] ) ) : 0;
		$result = $this->batch( $dry_run, $cursor );

		if ( null === $result ) {
			self::send_json( [ 'message' => self::busy_message() ], false, 409 );
		}

		self::send_json(
			[
				'cursor'    => $result->cursor,
				'posts'     => $result->posts,
				'revisions' => $result->revisions,
				'finished'  => $result->finished,
				'items'     => $result->items,
				'affected'  => $result->affected,
				'progress'  => $result->finished ? 100 : min( 99, (int) floor( Cleaner::progress( $result->cursor ) * 100 ) ),
			]
		);
	}

	/**
	 * Sweep one batch on one site of the network, then say where to go next.
	 *
	 * A network sweep walks the sites in turn, a batch at a time, so the
	 * browser drives it and no single request has to carry a whole network. A
	 * real run deletes and logs on each site exactly as that site's own Run now
	 * would, and passes over the sites that have switched the sweep off, the
	 * same ones booking a sweep leaves alone.
	 *
	 * @return void
	 */
	public function ajax_network_sweep_batch(): void {
		if ( ! is_multisite() || ! current_user_can( Settings::capability( true ) ) ) {
			self::send_json( [ 'message' => _x( 'You are not allowed to do this.', 'permission error', 'revision-retention' ) ], false, 403 );
		}

		check_ajax_referer( self::NETWORK_RUN_ACTION );

		$dry_run   = ! isset( $_POST['mode'] ) || 'run' !== sanitize_key( wp_unslash( $_POST['mode'] ) );
		$requested = isset( $_POST['site'] ) ? absint( wp_unslash( $_POST['site'] ) ) : 0;
		$cursor    = isset( $_POST['cursor'] ) ? absint( wp_unslash( $_POST['cursor'] ) ) : 0;

		// The first batch of a sweep looks the sites up again; the rest of the
		// sweep goes by that list rather than reading every site per batch.
		$sites = Plugin::sites( 0 === $requested && 0 === $cursor );

		if ( [] === $sites ) {
			self::send_json(
				[
					'site'      => 0,
					'cursor'    => 0,
					'posts'     => 0,
					'affected'  => 0,
					'revisions' => 0,
					'items'     => [],
					'finished'  => true,
					'progress'  => 100,
				]
			);
		}

		$index = 0 === $requested ? 0 : array_search( $requested, $sites, true );

		if ( false === $index ) {
			$index  = 0;
			$cursor = 0;
		}

		$site_id = $sites[ $index ];

		switch_to_blog( $site_id );

		// Another site means other post types, other plugins and another policy.
		Policy::flush();
		PostTypes::flush();

		// A site that switched the sweep off is not overruled from here, the
		// same as when a sweep is booked, and counts as done straight away.
		$skipped = ! $dry_run && empty( Settings::get( 'cron_enabled' ) );

		$result = $skipped ? new SweepResult( 0, 0, 0, true, false ) : $this->batch( $dry_run, $cursor );

		if ( null === $result ) {
			restore_current_blog();
			Policy::flush();
			PostTypes::flush();

			self::send_json( [ 'message' => self::busy_message() ], false, 409 );
		}

		// How far through this site, measured while still on it.
		$share = $result->finished ? 1.0 : Cleaner::progress( $result->cursor );
		$name  = get_bloginfo( 'name' );
		$items = array_map(
			static function ( array $item ) use ( $name ): array {
				$item['site'] = $name;

				return $item;
			},
			$result->items
		);

		restore_current_blog();
		Policy::flush();
		PostTypes::flush();

		// A finished site hands over to the next one; the last one ends the run.
		$next_index = $result->finished ? $index + 1 : $index;
		$finished   = $next_index >= count( $sites );

		self::send_json(
			[
				'site'      => $finished ? 0 : $sites[ $next_index ],
				'cursor'    => $result->finished ? 0 : $result->cursor,
				'posts'     => $result->posts,
				'affected'  => $result->affected,
				'revisions' => $result->revisions,
				'items'     => $items,
				'finished'  => $finished,
				// The sites already done, plus how far this one has got, so the bar
				// moves while a large site is being worked through.
				'progress'  => $finished ? 100 : min( 99, (int) floor( ( $index + $share ) / count( $sites ) * 100 ) ),
			]
		);
	}

	/**
	 * Answer with JSON and nothing else.
	 *
	 * A notice or warning printed by anything else loaded on the request lands
	 * in front of the response and turns valid JSON into something the screen
	 * cannot read. Whatever has been buffered is dropped here so the endpoint
	 * answers cleanly; the site's own error log still has it.
	 *
	 * @param array<string, mixed> $data   Payload to send.
	 * @param bool                 $success Whether the batch succeeded.
	 * @param int                  $status  HTTP status code.
	 *
	 * @return void
	 */
	private static function send_json( array $data, bool $success = true, int $status = 200 ): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		if ( $success ) {
			wp_send_json_success( $data, $status );
		}

		wp_send_json_error( $data, $status );
	}

	/**
	 * Run one batch on the current site: a preview from where the screen got
	 * to, or a real one from where the sweep got to. Scheduler::run_batch()
	 * holds the rules, shared with the run-sweep ability.
	 *
	 * @param bool $dry_run Count instead of delete.
	 * @param int  $cursor  Where the browser's previous batch stopped, or 0.
	 *
	 * @return SweepResult|null Null when another request is sweeping this site.
	 */
	private function batch( bool $dry_run, int $cursor ): ?SweepResult {
		return Scheduler::run_batch( Log::SOURCE_SCREEN, $dry_run, $cursor );
	}

	/**
	 * What to say when another request holds the sweep.
	 *
	 * @return string
	 */
	private static function busy_message(): string {
		return _x( 'Another sweep is running on this site right now, from the schedule, WP-CLI or an earlier batch that is still being finished. Wait a minute and try again.', 'sweep error', 'revision-retention' );
	}

	/**
	 * Render the network sweep, which runs or books a sweep on each site.
	 *
	 * A network screen has no database of its own to clean. Sweeping now walks
	 * the sites from the browser a batch at a time, so a network of any size
	 * stays out of a single request. Booking leaves each site to WP-Cron,
	 * which is per site, to clean itself in batches the way it always does.
	 *
	 * @param string $current Tab being shown.
	 *
	 * @return void
	 */
	private function render_network_sweep_form( string $current ): void {
		$sites = count( Plugin::sites() );

		$this->render_panel(
			'sweep',
			$current,
			function () use ( $sites ) {
				?>
				<form
					method="post"
					action="<?php echo esc_url( network_admin_url( 'edit.php?action=' . self::NETWORK_RUN_ACTION ) ); ?>"
					class="rvrt-sweep"
					data-scope="network"
					data-channel="<?php echo esc_attr( TabSync::channel( true ) ); ?>"
					data-request="<?php echo esc_attr( self::NETWORK_RUN_ACTION ); ?>"
					data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
					data-nonce="<?php echo esc_attr( wp_create_nonce( self::NETWORK_RUN_ACTION ) ); ?>"
				>
					<?php wp_nonce_field( self::NETWORK_BOOK_NONCE ); ?>

					<p class="rvrt-sweep-status" data-rvrt-region="sweep-status">
						<?php
						printf(
							/* translators: %s: number of sites on the network the plugin is active on. */
							esc_html( _nx( 'Revision Retention is active on %s site.', 'Revision Retention is active on %s sites.', $sites, 'sweep status', 'revision-retention' ) ),
							esc_html( number_format_i18n( $sites ) )
						);
						?>
						<?php echo esc_html_x( 'Revisions live in each site\'s own database, so a sweep belongs to the site rather than to the network.', 'sweep status', 'revision-retention' ); ?>
					</p>

					<div class="rvrt-sweep-buttons">
						<?php // Walking the sites takes the script, so these two only appear once it runs. Scheduling works without it. ?>
						<button type="button" name="mode" value="preview" class="button rvrt-needs-script" hidden>
							<?php echo esc_html_x( 'Preview every site', 'button label', 'revision-retention' ); ?>
						</button>
						<button
							type="button"
							name="mode"
							value="run"
							class="button button-primary rvrt-needs-script"
							hidden
							data-confirm="<?php echo esc_attr_x( 'This permanently deletes revisions on every site on the network that has the sweep switched on, under each site\'s own policy. It cannot be undone.', 'confirmation', 'revision-retention' ); ?>"
							data-confirm-title="<?php echo esc_attr_x( 'Sweep every site now?', 'confirmation title', 'revision-retention' ); ?>"
							data-confirm-danger="1"
						>
							<?php echo esc_html_x( 'Sweep every site now', 'button label', 'revision-retention' ); ?>
						</button>
						<button type="submit" class="button">
							<?php echo esc_html_x( 'Schedule a sweep on every site', 'button label', 'revision-retention' ); ?>
						</button>
						<button type="button" class="button rvrt-stop" hidden>
							<?php echo esc_html_x( 'Stop', 'button label', 'revision-retention' ); ?>
						</button>
					</div>

					<?php TabSync::render_elsewhere_notice(); ?>

					<div class="rvrt-progress" hidden>
						<div
							class="rvrt-progress-bar"
							role="progressbar"
							aria-valuemin="0"
							aria-valuemax="100"
							aria-valuenow="0"
							aria-label="<?php echo esc_attr_x( 'Sweep progress', 'accessibility label', 'revision-retention' ); ?>"
						><span class="rvrt-progress-fill"></span></div>
						<p class="rvrt-progress-text"></p>
					</div>

					<div class="rvrt-sweep-result notice inline" hidden><p></p></div>

					<div class="rvrt-affected" hidden>
						<div class="rvrt-affected-scroll">
							<table class="widefat rvrt-table">
								<thead>
									<tr>
										<th scope="col"><?php echo esc_html_x( 'Post', 'column heading', 'revision-retention' ); ?></th>
										<th scope="col" class="rvrt-col-site"><?php echo esc_html_x( 'Site', 'column heading', 'revision-retention' ); ?></th>
										<th scope="col"><?php echo esc_html_x( 'Type', 'column heading', 'revision-retention' ); ?></th>
										<th scope="col" class="rvrt-col-number"><?php echo esc_html_x( 'Removing', 'column heading', 'revision-retention' ); ?></th>
								<th scope="col" class="rvrt-col-number"><?php echo esc_html_x( 'Remaining', 'column heading', 'revision-retention' ); ?></th>
									</tr>
								</thead>
								<tbody></tbody>
							</table>
						</div>
						<p class="rvrt-affected-more description" hidden></p>
					</div>

					<p class="description">
						<?php echo esc_html_x( 'Preview every site walks the whole network and reports what the policy would remove, without deleting anything. Sweep every site now does the same and deletes as it goes, site after site, and logs what it removed on each one. It can be stopped, and the schedule picks up whatever is left. Schedule a sweep on every site leaves the work to WP-Cron instead, starting each site within the next few minutes. Both pass over the sites that have switched the sweep off.', 'field description', 'revision-retention' ); ?>
					</p>
				</form>
				<?php
			}
		);
	}

	/**
	 * Book a sweep on every site that wants one.
	 *
	 * @return void
	 */
	public function sweep_network(): void {
		if ( ! current_user_can( Settings::capability( true ) ) ) {
			wp_die( esc_html_x( 'You are not allowed to do this.', 'permission error', 'revision-retention' ) );
		}

		check_admin_referer( self::NETWORK_BOOK_NONCE );

		$booked  = 0;
		$skipped = 0;
		$stagger = 0;

		// Only the sites the plugin is active on; see Plugin::sites().
		foreach ( Plugin::sites( true ) as $site_id ) {
			switch_to_blog( $site_id );

			// A site that switched the sweep off is not overruled from here;
			// Scheduler::reschedule() would refuse anyway, so it is asked
			// first and counted honestly.
			if ( empty( Settings::get( 'cron_enabled' ) ) ) {
				++$skipped;
			} else {
				// Spread the runs out so a network with a system cron does
				// not start every site in the same minute.
				$stagger += 10;

				Scheduler::reschedule( min( $stagger, 15 * MINUTE_IN_SECONDS ) );
				++$booked;
			}

			restore_current_blog();
			Policy::flush();
		}

		$this->redirect(
			[
				'rvrt-notice'  => 'booked',
				'rvrt-booked'  => (string) $booked,
				'rvrt-skipped' => (string) $skipped,
				'rvrt-tab'     => 'sweep',
			],
			true
		);
	}

	/**
	 * Render one numeric field.
	 *
	 * @param string               $key         Setting key.
	 * @param string               $id          HTML id.
	 * @param array<string, mixed> $stored      Values as stored for this screen.
	 * @param array<string, mixed> $inherited   Network values to show behind an empty field.
	 * @param bool                 $inheritable Whether an empty field inherits.
	 * @param int                  $min         Lowest value the field accepts.
	 *
	 * @return void
	 */
	private function render_number( string $key, string $id, array $stored, array $inherited, bool $inheritable, int $min ): void {
		$value = isset( $stored[ $key ] ) ? (string) $stored[ $key ] : '';

		printf(
			'<input type="number" min="%1$s" step="1" class="small-text" id="%2$s" name="rvrt_settings[%3$s]" value="%4$s"%5$s />',
			esc_attr( (string) $min ),
			esc_attr( $id ),
			esc_attr( $key ),
			esc_attr( $value ),
			$inheritable
				? sprintf( ' placeholder="%s"', esc_attr( (string) ( $inherited[ $key ] ?? '' ) ) )
				: ''
		);
	}

	/**
	 * Render the age threshold as a list of the durations people reach for.
	 *
	 * A value a site already has that is not one of those durations is added to
	 * the list rather than dropped, so opening this screen and saving it cannot
	 * quietly change a policy that was set from a filter or from WP-CLI.
	 *
	 * @param array{name: string, value: int|null, empty_label: string, id?: string, aria_label?: string} $args Field arguments.
	 *
	 * @return void
	 */
	private static function render_age_select( array $args ): void {
		$value   = $args['value'];
		$choices = Settings::age_choices();

		if ( null !== $value && ! isset( $choices[ $value ] ) ) {
			$choices[ $value ] = Settings::describe_age( $value );
			ksort( $choices );
		}

		printf(
			'<select name="%s"%s%s>',
			esc_attr( $args['name'] ),
			isset( $args['id'] ) ? sprintf( ' id="%s"', esc_attr( $args['id'] ) ) : '',
			isset( $args['aria_label'] ) ? sprintf( ' aria-label="%s"', esc_attr( $args['aria_label'] ) ) : ''
		);

		if ( '' !== $args['empty_label'] ) {
			printf(
				'<option value=""%s>%s</option>',
				selected( null, $value, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns a fixed, safe attribute string.
				esc_html( $args['empty_label'] )
			);
		}

		foreach ( $choices as $days => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( (string) $days ),
				selected( $days, $value, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns a fixed, safe attribute string.
				esc_html( $label )
			);
		}

		echo '</select>';
	}

	/**
	 * Render one checkbox, or a three way choice when it can be inherited.
	 *
	 * @param string               $key         Setting key.
	 * @param string               $id          HTML id.
	 * @param string               $text        Label next to the control.
	 * @param array<string, mixed> $stored      Values as stored for this screen.
	 * @param array<string, mixed> $inherited   Network values to fall back to.
	 * @param bool                 $inheritable Whether an empty value inherits.
	 *
	 * @return void
	 */
	private function render_bool( string $key, string $id, string $text, array $stored, array $inherited, bool $inheritable ): void {
		if ( ! $inheritable ) {
			printf(
				'<label for="%1$s"><input type="checkbox" id="%1$s" name="rvrt_settings[%2$s]" value="1"%3$s /> %4$s</label>',
				esc_attr( $id ),
				esc_attr( $key ),
				checked( ! empty( $stored[ $key ] ), true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- checked() returns a fixed, safe attribute string.
				esc_html( $text )
			);

			return;
		}

		$value = isset( $stored[ $key ] ) ? ( $stored[ $key ] ? '1' : '0' ) : '';
		?>
		<label for="<?php echo esc_attr( $id ); ?>" class="rvrt-choice">
			<?php // What "Inherit" amounts to, for the script that dims the fields depending on this one. ?>
			<select id="<?php echo esc_attr( $id ); ?>" name="rvrt_settings[<?php echo esc_attr( $key ); ?>]" data-inherited="<?php echo empty( $inherited[ $key ] ) ? '0' : '1'; ?>">
				<option value="" <?php selected( '', $value ); ?>>
					<?php
					printf(
						/* translators: %s: the value inherited from the network. */
						esc_html_x( 'Inherit (%s)', 'inherited setting option', 'revision-retention' ),
						empty( $inherited[ $key ] ) ? esc_html_x( 'off', 'inherited boolean value', 'revision-retention' ) : esc_html_x( 'on', 'inherited boolean value', 'revision-retention' )
					);
					?>
				</option>
				<option value="1" <?php selected( '1', $value ); ?>><?php echo esc_html_x( 'On', 'revision support state', 'revision-retention' ); ?></option>
				<option value="0" <?php selected( '0', $value ); ?>><?php echo esc_html_x( 'Off', 'revision support state', 'revision-retention' ); ?></option>
			</select>
			<span class="rvrt-choice-text"><?php echo esc_html( $text ); ?></span>
		</label>
		<?php
	}

	/**
	 * Render a choice between a fixed set of values.
	 *
	 * @param string                $key         Setting key.
	 * @param string                $id          HTML id.
	 * @param array<string, string> $choices     Labels keyed by value.
	 * @param array<string, mixed>  $stored      Values as stored for this screen.
	 * @param array<string, mixed>  $inherited   Network values to fall back to.
	 * @param bool                  $inheritable Whether an empty value inherits.
	 *
	 * @return void
	 */
	private function render_choice( string $key, string $id, array $choices, array $stored, array $inherited, bool $inheritable ): void {
		$value = isset( $stored[ $key ] ) ? (string) $stored[ $key ] : '';
		?>
		<?php // What "Inherit" amounts to, for the script that shows the fields depending on this one. ?>
		<select id="<?php echo esc_attr( $id ); ?>" name="rvrt_settings[<?php echo esc_attr( $key ); ?>]" data-inherited="<?php echo esc_attr( (string) ( $inherited[ $key ] ?? '' ) ); ?>">
			<?php if ( $inheritable ) { ?>
				<option value="" <?php selected( '', $value ); ?>>
					<?php
					printf(
						/* translators: %s: the value inherited from the network. */
						esc_html_x( 'Inherit (%s)', 'inherited setting option', 'revision-retention' ),
						esc_html( $choices[ (string) ( $inherited[ $key ] ?? '' ) ] ?? '' )
					);
					?>
				</option>
			<?php } ?>
			<?php foreach ( $choices as $choice => $label ) { ?>
				<option value="<?php echo esc_attr( $choice ); ?>" <?php selected( $choice, $value ); ?>>
					<?php echo esc_html( $label ); ?>
				</option>
			<?php } ?>
		</select>
		<?php
	}

	/**
	 * Persist a site's settings form.
	 *
	 * @return void
	 */
	public function save_settings(): void {
		if ( ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html_x( 'You are not allowed to change these settings.', 'permission error', 'revision-retention' ) );
		}

		check_admin_referer( self::SAVE_ACTION );

		if ( is_multisite() && ! Settings::allows_site_override() ) {
			wp_die( esc_html_x( 'The retention policy for this site is set network wide.', 'permission error', 'revision-retention' ) );
		}

		Settings::update_site( Settings::sanitize( self::posted_settings() ) );
		Policy::flush();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
		$promote = isset( $_POST[ self::PROMOTE_FIELD ] ) && $this->can_promote( false );

		if ( $promote ) {
			// The site is saved first, so what moves up is what was submitted
			// rather than what was stored before it.
			Settings::promote_to_network();
			Policy::flush();
		}

		// Never pushes a booked sweep back, so saving part way through a sweep
		// leaves its continuation where it was.
		Scheduler::sync();

		$this->redirect( [ 'rvrt-notice' => $promote ? 'promoted' : 'saved' ] + self::posted_tab() );
	}

	/**
	 * Persist the network settings form.
	 *
	 * Network screens cannot post to options.php, so this handles the save.
	 *
	 * @return void
	 */
	public function save_network_settings(): void {
		if ( ! current_user_can( Settings::capability( true ) ) ) {
			wp_die( esc_html_x( 'You are not allowed to change these settings.', 'permission error', 'revision-retention' ) );
		}

		check_admin_referer( self::NETWORK_ACTION );

		Settings::update_network( Settings::sanitize( self::posted_settings(), true ) );
		Policy::flush();

		$this->redirect( [ 'rvrt-notice' => 'saved' ] + self::posted_tab(), true );
	}

	/**
	 * Run one batch, or report what one would do.
	 *
	 * @return void
	 */
	public function run_sweep(): void {
		if ( ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html_x( 'You are not allowed to do this.', 'permission error', 'revision-retention' ) );
		}

		check_admin_referer( self::RUN_ACTION );

		$dry_run = ! isset( $_POST['mode'] ) || 'run' !== sanitize_key( wp_unslash( $_POST['mode'] ) );

		if ( ! $dry_run && ! Settings::may_sweep() ) {
			wp_die( esc_html_x( 'The retention policy for this site is set network wide, so only a network administrator can sweep it.', 'permission error', 'revision-retention' ) );
		}

		$result = $this->batch( $dry_run, 0 );

		if ( null === $result ) {
			wp_die( esc_html( self::busy_message() ), '', [ 'back_link' => true ] );
		}

		$this->redirect(
			[
				'rvrt-notice'    => $dry_run ? 'preview' : 'swept',
				'rvrt-revisions' => (string) $result->revisions,
				'rvrt-posts'     => (string) $result->affected,
				'rvrt-finished'  => $result->finished ? '1' : '0',
				'rvrt-tab'       => 'sweep',
			]
		);
	}

	/**
	 * The settings as submitted, unslashed but not yet sanitized.
	 *
	 * @return array<string, mixed>
	 */
	private static function posted_settings(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Both callers check the nonce before getting here.
		if ( ! isset( $_POST['rvrt_settings'] ) || ! is_array( $_POST['rvrt_settings'] ) ) {
			return [];
		}

		// Settings::sanitize() reduces this to a fixed set of known keys and
		// scalar types, so the raw value never reaches the database.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked by both callers; sanitized by Settings::sanitize().
		return (array) wp_unslash( $_POST['rvrt_settings'] );
	}

	/**
	 * The section a form was submitted from, if it said.
	 *
	 * @return array<string, string>
	 */
	private static function posted_tab(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked by every caller; the value only decides which section is shown again.
		$tab = isset( $_POST['rvrt-tab'] ) ? sanitize_key( wp_unslash( $_POST['rvrt-tab'] ) ) : '';

		return '' === $tab ? [] : [ 'rvrt-tab' => $tab ];
	}

	/**
	 * Send the administrator back to the screen they came from.
	 *
	 * @param array<string, string> $arguments Query arguments carrying the outcome.
	 * @param bool                  $network   Whether to return to the network screen.
	 *
	 * @return void
	 */
	private function redirect( array $arguments, bool $network = false ): void {
		wp_safe_redirect( add_query_arg( $arguments, self::page_url( $network ) ) );

		exit;
	}

	/**
	 * Put a keep count into words.
	 *
	 * @param int $keep Number of revisions kept.
	 *
	 * @return string
	 */
	private static function describe_keep( int $keep ): string {
		if ( $keep < 0 ) {
			return _x( 'All', 'revisions kept', 'revision-retention' );
		}

		return 0 === $keep ? _x( 'None', 'stored revision count', 'revision-retention' ) : number_format_i18n( $keep );
	}
}
