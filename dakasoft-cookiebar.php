<?php
/**
 * Plugin Name:       Dakasoft Cookiebar
 * Plugin URI:        https://cookiebar.eu/
 * Description:       Cookie consent banner by Cookiebar. Blocks analytics and marketing scripts until the visitor agrees and passes the choice to Google Consent Mode v2 and the WP Consent API.
 * Version:           1.2.0
 * Requires at least: 5.7
 * Requires PHP:      7.4
 * Author:            DAKA Soft s. r. o.
 * Author URI:        https://www.dakasoft.sk/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dakasoft-cookiebar
 *
 * @package Dakasoft_Cookiebar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cookiebar for WordPress.
 *
 * The banner script is printed first in <head>, synchronously, so that it can block analytics and marketing
 * scripts of the theme and other plugins until the visitor agrees. The plugin turns the banner on by itself as
 * soon as the website is set up in Cookiebar: without its settings the banner would keep those scripts blocked.
 * Cookiebar is contacted only after the administrator opens the plugin settings.
 */
final class Dakasoft_Cookiebar {

	const VERSION = '1.2.0';
	const OPTION  = 'dakasoft_cookiebar';
	const PAGE    = 'dakasoft-cookiebar';
	const CRON    = 'dakasoft_cookiebar_check';
	const LANGS   = array( 'sk', 'cs', 'en', 'de', 'pl', 'hu', 'uk', 'fr', 'es', 'it' );

	/**
	 * Known analytics and marketing services - the same rules as in the banner (client/lista.js, RULES).
	 * The banner stops them from running, but the browser may download a script from the page HTML before that.
	 * Scripts printed by WordPress are therefore sent already blocked: type="text/plain" data-src="…".
	 */
	const RULES = array(
		array( 'googletagmanager\.com\/gtag\/js\?(?:[^#]*&)?id=(?:AW|DC|GT)-', 'marketing' ),
		array( 'googletagmanager\.com\/gtag\/js\?(?:[^#]*&)?id=G-', 'analytics' ),
		array( 'googletagmanager\.com\/(?:gtag\/js|gtm\.js)', 'any' ),
		array( 'google-analytics\.com\/', 'analytics' ),
		array( '(?:^|\/\/)[^/]*clarity\.ms\/', 'analytics' ),
		array( '(?:static|script)\.hotjar\.com\/', 'analytics' ),
		array( 'googleadservices\.com\/|doubleclick\.net\/', 'marketing' ),
		array( 'connect\.facebook\.net\/', 'marketing' ),
		array( 'analytics\.tiktok\.com\/', 'marketing' ),
		array( 'snap\.licdn\.com\/|px\.ads\.linkedin\.com\/', 'marketing' ),
		array( '(?:youtube\.com|youtube-nocookie\.com)\/embed\/', 'marketing' ),
		array( 'player\.vimeo\.com\/video\/', 'marketing' ),
		array( 'postback\.affiliateport\.eu\/|\.scaletrk\.com\/', 'marketing' ),
		array( '\/\/(?:www\.)?(?:kdukvh|emjcd|anrdoezrs|jdoqocy|tkqlhce|dpbolvw|qksrv|apmebf)\.(?:com|net)\/', 'marketing' ),
	);

	/** Initialize hooks. */
	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'print_banner' ), -10000 );
		add_action( 'template_redirect', array( __CLASS__, 'start_blocking' ) );
		add_shortcode( 'cookiebar_settings', array( __CLASS__, 'shortcode_settings' ) );
		add_shortcode( 'cookiebar_policy', array( __CLASS__, 'shortcode_policy' ) );
		add_action( self::CRON, array( __CLASS__, 'refresh_status' ) );

		// WP Consent API (https://wordpress.org/plugins/wp-consent-api/): other plugins ask it for consent.
		add_filter( 'wp_consent_api_registered_' . plugin_basename( __FILE__ ), '__return_true' );
		add_filter( 'wp_get_consent_type', array( __CLASS__, 'consent_type' ) );

		// Optimization plugins must not delay, defer or combine the banner, or it could not block scripts in time.
		add_filter( 'rocket_exclude_js', array( __CLASS__, 'exclude_from_optimization' ) );
		add_filter( 'rocket_exclude_defer_js', array( __CLASS__, 'exclude_from_optimization' ) );
		add_filter( 'rocket_delay_js_exclusions', array( __CLASS__, 'exclude_from_optimization' ) );
		add_filter( 'autoptimize_filter_js_exclude', array( __CLASS__, 'exclude_from_autoptimize' ) );

		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
			add_action( 'admin_init', array( __CLASS__, 'admin_init' ) );
			add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );
		}
	}

	/** Plugin deactivation: stop the scheduled check. */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
	}

	// ---------------------------------------------------------------------------------------------
	// Settings and status.
	// ---------------------------------------------------------------------------------------------

	/**
	 * Saved settings, validated and merged with defaults.
	 *
	 * Keys: site (website in Cookiebar), server (sk|eu), mode (basic|advanced|off), enabled (null = not set up
	 * yet, true/false), status (active|inactive|unknown|error, '' = not checked yet), checked (time of the last check).
	 *
	 * @return array
	 */
	public static function options() {
		$saved = get_option( self::OPTION, null );
		if ( null === $saved ) {
			$saved = self::migrate();
		}
		return self::clean_options( $saved );
	}

	/**
	 * Validate settings: only the known keys, each with an allowed value.
	 *
	 * @param mixed $opts Settings.
	 * @return array
	 */
	public static function clean_options( $opts ) {
		$opts = array_merge(
			array(
				'site'    => '',
				'server'  => 'sk',
				'mode'    => 'basic',
				'enabled' => null,
				'status'  => '',
				'checked' => 0,
			),
			is_array( $opts ) ? $opts : array()
		);
		$site = is_string( $opts['site'] ) ? self::clean_site( $opts['site'] ) : '';
		return array(
			'site'    => '' !== $site ? $site : self::default_site(),
			'server'  => 'eu' === $opts['server'] ? 'eu' : 'sk',
			'mode'    => in_array( $opts['mode'], array( 'advanced', 'off' ), true ) ? $opts['mode'] : 'basic',
			'enabled' => null === $opts['enabled'] ? null : (bool) $opts['enabled'],
			'status'  => in_array( $opts['status'], array( 'active', 'inactive', 'unknown', 'error' ), true ) ? $opts['status'] : '',
			'checked' => is_numeric( $opts['checked'] ) ? max( 0, (int) $opts['checked'] ) : 0,
		);
	}

	/**
	 * Move the settings of version 1.1 (published on cookiebar.eu as "Cookiebar Consent") once.
	 *
	 * @return array|null The moved settings.
	 */
	private static function migrate() {
		$old = get_option( 'cookiebar_consent', null );
		if ( ! is_array( $old ) ) {
			return null;
		}
		$opts = self::clean_options( $old );
		update_option( self::OPTION, $opts );
		delete_option( 'cookiebar_consent' );
		wp_clear_scheduled_hook( 'cookiebar_consent_check' );
		return $opts;
	}

	/**
	 * Save settings.
	 *
	 * @param array $opts Settings.
	 */
	private static function save( $opts ) {
		update_option( self::OPTION, self::clean_options( $opts ) );
	}

	/** Website of this WordPress: domain of the home URL without "www.". */
	public static function default_site() {
		return self::clean_site( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Clean a website name: domain only, lower case, without scheme, path or "www.".
	 *
	 * @param string $value Entered value.
	 * @return string Empty when the value is not a domain.
	 */
	public static function clean_site( $value ) {
		$value = strtolower( trim( (string) $value ) );
		$value = preg_replace( '#^[a-z]+://#', '', $value );
		$value = preg_replace( '#[/?\#:].*$#', '', $value );
		$value = preg_replace( '#^www\.#', '', $value );
		return preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $value ) && strlen( $value ) <= 253 ? $value : '';
	}

	/**
	 * Base URL of the Cookiebar server.
	 *
	 * @param array $opts Settings.
	 * @return string
	 */
	public static function base_url( $opts ) {
		return 'eu' === $opts['server'] ? 'https://cookiebar.eu' : 'https://cookiebar.sk';
	}

	/**
	 * Is the banner printed on the website?
	 *
	 * @param array|null $opts Settings.
	 * @return bool
	 */
	public static function is_on( $opts = null ) {
		$opts = $opts ? $opts : self::options();
		return '' !== $opts['site'] && true === $opts['enabled'];
	}

	/**
	 * Ask Cookiebar whether the website is set up. The request is sent as the website itself (Origin), so the
	 * banner settings are found even before Cookiebar verifies the website.
	 *
	 * @param array $opts Settings.
	 * @return string active|inactive|unknown|error
	 */
	public static function check_status( $opts ) {
		if ( '' === $opts['site'] ) {
			return 'unknown';
		}
		$home = wp_parse_url( home_url() );
		$res  = wp_remote_get(
			self::base_url( $opts ) . '/v1/config/' . rawurlencode( $opts['site'] ) . '.json',
			array(
				'timeout' => 8,
				'headers' => array( 'Origin' => ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . ( isset( $home['host'] ) ? $home['host'] : '' ) ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return 'error';
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 === $code ) {
			return 'active';
		}
		if ( 402 === $code ) {
			return 'inactive';
		}
		return 404 === $code ? 'unknown' : 'error';
	}

	/**
	 * Check the website in Cookiebar and store the result. The first time the website is active the banner is
	 * turned on; later it stays on even when the subscription ends, so that scripts never run without consent.
	 *
	 * @param array|null $opts Settings to check (default: saved settings).
	 * @return array Updated settings.
	 */
	public static function refresh_status( $opts = null ) {
		$opts   = is_array( $opts ) ? $opts : self::options();
		$status = self::check_status( $opts );
		if ( 'error' !== $status || '' === $opts['status'] ) {
			$opts['status'] = $status;
		}
		if ( null === $opts['enabled'] && 'active' === $status ) {
			$opts['enabled'] = true;
		}
		$opts['checked'] = time();
		self::save( $opts );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 12 * HOUR_IN_SECONDS, 'twicedaily', self::CRON );
		}
		return $opts;
	}

	// ---------------------------------------------------------------------------------------------
	// Website.
	// ---------------------------------------------------------------------------------------------

	/**
	 * Should the banner be left out of this request (page builder editors, Customizer, AMP)?
	 *
	 * @return bool
	 */
	private static function skip_request() {
		if ( is_admin() || is_feed() || is_customize_preview() || ( function_exists( 'amp_is_request' ) && amp_is_request() ) ) {
			return true;
		}
		// Only detects editor previews, nothing from the request is used.
		foreach ( array( 'elementor-preview', 'et_fb', 'fl_builder', 'ct_builder', 'bricks', 'vc_editable', 'breakdance' ) as $param ) {
			if ( isset( $_GET[ $param ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return true;
			}
		}
		return false;
	}

	/** Print the banner script first in <head>. */
	public static function print_banner() {
		$opts  = self::options();
		$print = self::is_on( $opts ) && ! self::skip_request();
		/**
		 * Filters whether the Cookiebar banner is printed on this page.
		 *
		 * @param bool  $print Print the banner.
		 * @param array $opts  Plugin settings.
		 */
		if ( ! apply_filters( 'dakasoft_cookiebar_print', $print, $opts ) ) {
			return;
		}
		wp_print_script_tag(
			array(
				// Cloudflare Rocket Loader, LiteSpeed, NitroPack and PageSpeed leave the banner as it is.
				'data-cfasync'            => 'false',
				// The banner with the website settings inside: no second request, shown sooner.
				'src'                     => self::base_url( $opts ) . '/v1/lista.js?site=' . rawurlencode( $opts['site'] ),
				'data-site'               => $opts['site'],
				// Google Consent Mode: advanced = Google tags are not blocked, off = no consent mode commands.
				'data-consent-mode'       => 'basic' === $opts['mode'] ? false : $opts['mode'],
				'data-no-optimize'        => '1',
				'data-no-defer'           => '1',
				'data-pagespeed-no-defer' => true,
				'nitro-exclude'           => true,
			)
		);
		if ( function_exists( 'wp_has_consent' ) ) {
			wp_print_inline_script_tag(
				self::consent_api_bridge(),
				array(
					'data-cfasync'     => 'false',
					'data-no-optimize' => '1',
					'data-no-defer'    => '1',
				)
			);
		}
	}

	/**
	 * Send known services in the page head and footer already blocked (enqueued scripts and scripts printed
	 * directly by themes and plugins). The banner runs them after consent.
	 */
	public static function start_blocking() {
		$on = self::is_on() && ! self::skip_request();
		/**
		 * Filters whether scripts of known services are sent blocked (type="text/plain") until consent.
		 *
		 * @param bool $on Block the scripts.
		 */
		if ( ! apply_filters( 'dakasoft_cookiebar_block_scripts', $on ) ) {
			return;
		}
		add_filter( 'script_loader_tag', array( __CLASS__, 'block_tags' ), 1000 );
		foreach ( array( 'wp_head', 'wp_footer' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'buffer_start' ), -9999 );
			add_action( $hook, array( __CLASS__, 'buffer_end' ), PHP_INT_MAX );
		}
	}

	/** Start buffering the output of wp_head / wp_footer. */
	public static function buffer_start() {
		ob_start();
	}

	/** Print the buffered output of wp_head / wp_footer with known services blocked. */
	public static function buffer_end() {
		if ( ob_get_level() > 0 ) {
			echo self::block_tags( ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the page's own HTML, only script tags of known services are changed.
		}
	}

	/**
	 * Category of a script URL by the rules of the banner.
	 *
	 * @param string $url Script URL.
	 * @return string analytics|marketing|any, or empty for other scripts.
	 */
	public static function category( $url ) {
		// Advanced consent mode: rules 0-3 and 6 (Google tags) are not blocked, they send cookieless pings until consent.
		$advanced = 'advanced' === self::options()['mode'];
		foreach ( self::RULES as $i => $rule ) {
			if ( preg_match( '~' . $rule[0] . '~i', $url ) ) {
				return $advanced && ( $i < 4 || 6 === $i ) ? '' : $rule[1];
			}
		}
		return '';
	}

	/**
	 * Change <script src="…"> of known services to <script type="text/plain" data-cookiebar="…" data-src="…">.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function block_tags( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<script' ) ) {
			return $html;
		}
		return preg_replace_callback(
			'~<script\b([^>]*?)\ssrc\s*=\s*(["\'])([^"\']+)\2([^>]*)>~i',
			function ( $m ) {
				$attrs = $m[1] . $m[4];
				$cat   = self::category( html_entity_decode( $m[3] ) );
				if ( '' === $cat || preg_match( '~\stype\s*=\s*["\']?text/plain~i', $attrs ) || preg_match( '~\sdata-(?:cookiebar|daka-category|cookieconsent|cookieyes)\b~i', $attrs ) ) {
					return $m[0];
				}
				$attrs = preg_replace( '~\stype\s*=\s*(["\'])[^"\']*\1~i', '', $attrs );
				return '<script type="text/plain" data-cookiebar="' . $cat . '" data-src="' . $m[3] . '"' . $attrs . '>';
			},
			$html
		);
	}

	/**
	 * JavaScript that passes every choice to the WP Consent API (wp_set_consent), so that plugins using it
	 * (e.g. Site Kit by Google, WooCommerce order attribution) follow the visitor's choice. Cookiebar has
	 * the categories analytics and marketing; preferences follow analytics.
	 *
	 * @return string
	 */
	private static function consent_api_bridge() {
		return "(function(w,d){var q=null;function s(){if(!q||typeof w.wp_set_consent!=='function')return;"
			. "var a=q.analytics?'allow':'deny',m=q.marketing?'allow':'deny';"
			. "w.wp_set_consent('functional','allow');w.wp_set_consent('preferences',a);w.wp_set_consent('statistics',a);"
			. "w.wp_set_consent('statistics-anonymous',a);w.wp_set_consent('marketing',m);q=null;}"
			. "if(w.Cookiebar)w.Cookiebar.onChange(function(c){q=c;s();});"
			. "d.addEventListener('DOMContentLoaded',s);w.addEventListener('load',s);})(window,document);";
	}

	/**
	 * WP Consent API: visitors must opt in.
	 *
	 * @param string $type Consent type.
	 * @return string
	 */
	public static function consent_type( $type ) {
		return self::is_on() ? 'optin' : $type;
	}

	/**
	 * Exclude the banner from WP Rocket (minify, defer, delay).
	 *
	 * @param array $list Excluded scripts.
	 * @return array
	 */
	public static function exclude_from_optimization( $list ) {
		$list   = is_array( $list ) ? $list : array();
		$list[] = '/v1/lista.js';
		$list[] = 'wp_set_consent';
		return $list;
	}

	/**
	 * Exclude the banner from Autoptimize (comma-separated list).
	 *
	 * @param string $list Excluded scripts.
	 * @return string
	 */
	public static function exclude_from_autoptimize( $list ) {
		return ltrim( (string) $list . ', /v1/lista.js, wp_set_consent', ', ' );
	}

	/**
	 * [cookiebar_settings] - link that opens the cookie settings, e.g. in the footer.
	 *
	 * @param array|string $atts Attributes: text.
	 * @return string
	 */
	public static function shortcode_settings( $atts ) {
		$atts = shortcode_atts( array( 'text' => __( 'Cookie settings', 'dakasoft-cookiebar' ) ), $atts, 'cookiebar_settings' );
		return '<a href="#cookiebar" class="cookiebar-settings-link" data-cookiebar-open>' . esc_html( $atts['text'] ) . '</a>';
	}

	/**
	 * [cookiebar_policy] - the cookie policy (categories, tools, cookies), filled in by the banner.
	 *
	 * @return string
	 */
	public static function shortcode_policy() {
		return '<div data-cookiebar-policy></div>';
	}

	// ---------------------------------------------------------------------------------------------
	// Administration.
	// ---------------------------------------------------------------------------------------------

	/** Settings → Cookiebar. */
	public static function admin_menu() {
		add_options_page( 'Cookiebar', 'Cookiebar', 'manage_options', self::PAGE, array( __CLASS__, 'render_page' ) );
	}

	/** Register the option and the suggested text for the privacy policy. */
	public static function admin_init() {
		register_setting(
			self::PAGE,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				'Cookiebar',
				'<p>' . esc_html__( 'This website asks for consent to cookies with Cookiebar (DAKA Soft s. r. o., Slovakia). Analytics and marketing tools run only after you agree. Your choice is stored in the cookie “cookiebar” for 12 months. As a proof of consent, Cookiebar records a random consent ID, the chosen categories, the time, the language and a shortened browser name for 3 years, without your IP address.', 'dakasoft-cookiebar' ) . '</p>'
			);
		}
	}

	/**
	 * Sanitize the submitted settings and check the website right away.
	 *
	 * @param mixed $input Submitted values.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		// Saved by the plugin itself (status check), or the settings API calling the callback a second time when the
		// option is saved for the first time: validate every field, without a new check.
		if ( ! isset( $input['form'] ) ) {
			return self::clean_options( $input );
		}
		$old   = self::options();
		$entry = isset( $input['site'] ) && is_string( $input['site'] ) ? trim( $input['site'] ) : '';
		$site  = self::clean_site( $entry );
		$opts  = array(
			'site'    => '' !== $site ? $site : $old['site'],
			'server'  => isset( $input['server'] ) && 'eu' === $input['server'] ? 'eu' : 'sk',
			'mode'    => isset( $input['mode'] ) && in_array( $input['mode'], array( 'advanced', 'off' ), true ) ? $input['mode'] : 'basic',
			'enabled' => ! empty( $input['enabled'] ),
			'status'  => $old['site'] === $site ? $old['status'] : '',
			'checked' => 0,
		);
		// Not set up yet (the box was shown unchecked only because the website was not active): stay automatic.
		if ( null === $old['enabled'] && ! $opts['enabled'] ) {
			$opts['enabled'] = null;
		}
		if ( '' === $site && '' !== $entry ) {
			add_settings_error( self::OPTION, 'site', __( 'Enter the website as a domain, e.g. example.com.', 'dakasoft-cookiebar' ) );
		}
		$status          = self::check_status( $opts );
		$opts['status']  = 'error' === $status && '' !== $opts['status'] ? $opts['status'] : $status;
		$opts['checked'] = time();
		if ( null === $opts['enabled'] && 'active' === $status ) {
			$opts['enabled'] = true;
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 12 * HOUR_IN_SECONDS, 'twicedaily', self::CRON );
		}
		return self::clean_options( $opts );
	}

	/**
	 * Link to the settings on the Plugins screen.
	 *
	 * @param array $links Action links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Settings', 'dakasoft-cookiebar' ) . '</a>' );
		return $links;
	}

	/** URL of the settings page. */
	private static function settings_url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/** Notice on the Dashboard and Plugins screens while the banner is not working. */
	public static function admin_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! current_user_can( 'manage_options' ) || ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) {
			return;
		}
		$opts = self::options();
		if ( ! self::is_on( $opts ) ) {
			$text = __( 'Cookiebar is installed, but the cookie banner is not shown on your website yet.', 'dakasoft-cookiebar' );
			$link = __( 'Finish the setup', 'dakasoft-cookiebar' );
		} elseif ( in_array( $opts['status'], array( 'inactive', 'unknown' ), true ) ) {
			$text = self::status_text( $opts )[1];
			$link = __( 'Cookiebar settings', 'dakasoft-cookiebar' );
		} else {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html( $text ),
			esc_url( self::settings_url() ),
			esc_html( $link )
		);
	}

	/**
	 * Status for the settings page.
	 *
	 * @param array $opts Settings.
	 * @return array [ notice type, text ]
	 */
	private static function status_text( $opts ) {
		switch ( $opts['status'] ) {
			case 'active':
				return array( 'success', __( 'The website is active in Cookiebar.', 'dakasoft-cookiebar' ) );
			case 'inactive':
				return array( 'error', __( 'The Cookiebar subscription of this website is not active. The banner is not shown and analytics and marketing scripts stay blocked. Renew it in the Cookiebar administration.', 'dakasoft-cookiebar' ) );
			case 'unknown':
				return array( 'warning', __( 'This website is not in Cookiebar yet. Create an account (14 days free) and add the website, then come back here.', 'dakasoft-cookiebar' ) );
			default:
				return array( 'warning', __( 'Cookiebar could not be reached from your server. Try again later.', 'dakasoft-cookiebar' ) );
		}
	}

	/** Language of the WordPress administration for links to Cookiebar. */
	private static function admin_lang() {
		$lang = substr( get_user_locale(), 0, 2 );
		return in_array( $lang, self::LANGS, true ) ? $lang : 'en';
	}

	/** Settings page. */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Fresh status when the page is opened: always until the website is active, then every 10 minutes.
		$opts = self::options();
		if ( 'active' !== $opts['status'] || time() - (int) $opts['checked'] > 10 * MINUTE_IN_SECONDS ) {
			$opts = self::refresh_status( $opts );
		}
		list( $type, $text ) = self::status_text( $opts );
		$base                = self::base_url( $opts );
		$name                = self::OPTION;
		$lang                = self::admin_lang();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Cookiebar - cookie banner', 'dakasoft-cookiebar' ); ?></h1>
			<?php settings_errors( self::OPTION ); ?>
			<div class="notice notice-<?php echo esc_attr( $type ); ?> inline"><p>
				<strong><?php echo esc_html( $opts['site'] ); ?>:</strong> <?php echo esc_html( $text ); ?>
				<?php if ( self::is_on( $opts ) ) : ?>
					<?php esc_html_e( 'The banner is shown on the website.', 'dakasoft-cookiebar' ); ?>
				<?php endif; ?>
			</p><p>
				<?php if ( 'unknown' === $opts['status'] ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( $base . '/registracia?lang=' . $lang ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Create a Cookiebar account', 'dakasoft-cookiebar' ); ?></a>
					<a class="button" href="<?php echo esc_url( $base . '/prihlasenie?lang=' . $lang ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'I already have an account', 'dakasoft-cookiebar' ); ?></a>
				<?php else : ?>
					<a href="<?php echo esc_url( $base . '/admin?lang=' . $lang ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Texts, colors and cookies are set in the Cookiebar administration', 'dakasoft-cookiebar' ); ?> ↗</a>
				<?php endif; ?>
			</p></div>
			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>[form]" value="1">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Cookie banner', 'dakasoft-cookiebar' ); ?></th>
						<td>
							<label><input name="<?php echo esc_attr( $name ); ?>[enabled]" type="checkbox" value="1" <?php checked( self::is_on( $opts ) ); ?>> <?php esc_html_e( 'Show the cookie banner on the website', 'dakasoft-cookiebar' ); ?></label>
							<p class="description"><?php esc_html_e( 'Turned on by itself as soon as the website is active in Cookiebar. The banner blocks analytics and marketing scripts of the theme and other plugins until the visitor agrees, and passes the choice to Google Consent Mode v2, Meta Pixel and Microsoft Clarity.', 'dakasoft-cookiebar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cookiebar-site"><?php esc_html_e( 'Website in Cookiebar', 'dakasoft-cookiebar' ); ?></label></th>
						<td>
							<input name="<?php echo esc_attr( $name ); ?>[site]" id="cookiebar-site" type="text" class="regular-text" value="<?php echo esc_attr( $opts['site'] ); ?>">
							<p class="description"><?php esc_html_e( 'Exactly as added in the Cookiebar administration, e.g. example.com.', 'dakasoft-cookiebar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cookiebar-server"><?php esc_html_e( 'Server', 'dakasoft-cookiebar' ); ?></label></th>
						<td>
							<select name="<?php echo esc_attr( $name ); ?>[server]" id="cookiebar-server">
								<option value="sk" <?php selected( $opts['server'], 'sk' ); ?>>cookiebar.sk</option>
								<option value="eu" <?php selected( $opts['server'], 'eu' ); ?>>cookiebar.eu</option>
							</select>
							<p class="description"><?php esc_html_e( 'Both serve the same banner.', 'dakasoft-cookiebar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cookiebar-mode"><?php esc_html_e( 'Google Consent Mode', 'dakasoft-cookiebar' ); ?></label></th>
						<td>
							<select name="<?php echo esc_attr( $name ); ?>[mode]" id="cookiebar-mode">
								<option value="basic" <?php selected( $opts['mode'], 'basic' ); ?>><?php esc_html_e( 'Basic (recommended) - Google tags run after consent', 'dakasoft-cookiebar' ); ?></option>
								<option value="advanced" <?php selected( $opts['mode'], 'advanced' ); ?>><?php esc_html_e( 'Advanced - Google tags send cookieless pings until consent', 'dakasoft-cookiebar' ); ?></option>
								<option value="off" <?php selected( $opts['mode'], 'off' ); ?>><?php esc_html_e( 'Off - no consent mode commands, Google tags wait for consent', 'dakasoft-cookiebar' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Basic consent mode blocks Google tags before consent. Advanced consent mode lets them load with denied consent; whether it complies with the GDPR on your website is your assessment.', 'dakasoft-cookiebar' ); ?> <a href="https://cookiebar.eu/google-consent-mode/dokumentacia" target="_blank" rel="noopener"><?php esc_html_e( 'Guide', 'dakasoft-cookiebar' ); ?></a></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save and check', 'dakasoft-cookiebar' ) ); ?>
			</form>
			<h2><?php esc_html_e( 'Cookie settings link and cookie policy', 'dakasoft-cookiebar' ); ?></h2>
			<p><?php esc_html_e( 'Visitors must be able to change their choice at any time. Add a link to the footer or the menu:', 'dakasoft-cookiebar' ); ?></p>
			<ul class="ul-disc">
				<li><?php esc_html_e( 'shortcode', 'dakasoft-cookiebar' ); ?> <code>[cookiebar_settings]</code> <?php esc_html_e( 'or', 'dakasoft-cookiebar' ); ?> <code>[cookiebar_settings text="…"]</code></li>
				<li><?php esc_html_e( 'menu item “Custom link” with the URL', 'dakasoft-cookiebar' ); ?> <code>#cookiebar</code></li>
				<li><?php esc_html_e( 'the cookie policy with all categories, tools and cookies on any page:', 'dakasoft-cookiebar' ); ?> <code>[cookiebar_policy]</code></li>
			</ul>
			<?php if ( function_exists( 'wp_has_consent' ) ) : ?>
				<p class="description"><?php esc_html_e( 'WP Consent API is active: plugins that use it follow the visitor’s choice.', 'dakasoft-cookiebar' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}
}

register_deactivation_hook( __FILE__, array( 'Dakasoft_Cookiebar', 'deactivate' ) );
Dakasoft_Cookiebar::init();
