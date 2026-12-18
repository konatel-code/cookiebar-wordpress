<?php
/**
 * Plugin Name:       Cookiebar Consent
 * Plugin URI:        https://cookiebar.eu/
 * Description:       Cookie consent banner by Cookiebar. Blocks analytics and marketing scripts until the visitor agrees and passes the choice to Google Consent Mode v2 and the WP Consent API.
 * Version:           1.1.0
 * Requires at least: 5.7
 * Requires PHP:      7.4
 * Author:            DAKA Soft s. r. o.
 * Author URI:        https://www.dakasoft.sk/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cookiebar-consent
 * Domain Path:       /languages
 *
 * @package Cookiebar_Consent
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
final class Cookiebar_Consent {

	const VERSION = '1.1.0';
	const OPTION  = 'cookiebar_consent';
	const PAGE    = 'cookiebar-consent';
	const CRON    = 'cookiebar_consent_check';
	const LANGS   = array( 'sk', 'cs', 'en', 'de', 'pl', 'hu', 'uk', 'fr', 'es', 'it' );

	/**
	 * Known analytics and marketing services – the same rules as in the banner (client/lista.js, RULES).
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
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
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

	/** Load the translations bundled with the plugin (translate.wordpress.org takes precedence). */
	public static function load_textdomain() {
		load_plugin_textdomain( 'cookiebar-consent', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}

	/** Plugin deactivation: stop the scheduled check. */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
	}

	// ---------------------------------------------------------------------------------------------
	// Settings and status.
	// ---------------------------------------------------------------------------------------------

	/**
	 * Saved settings merged with defaults.
	 *
	 * Keys: site (website in Cookiebar), server (sk|eu), enabled (null = not set up yet, true/false),
	 * status (active|inactive|unknown|error, '' = not checked yet), checked (time of the last check).
	 *
	 * @return array
	 */
	public static function options() {
		$saved = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'site'    => self::default_site(),
				'server'  => 'sk',
				'mode'    => 'basic',
				'enabled' => null,
				'status'  => '',
				'checked' => 0,
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/**
	 * Save settings.
	 *
	 * @param array $opts Settings.
	 */
	private static function save( $opts ) {
		update_option( self::OPTION, array_intersect_key( $opts, array_flip( array( 'site', 'server', 'mode', 'enabled', 'status', 'checked' ) ) ) );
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
		if ( ! apply_filters( 'cookiebar_consent_print', $print, $opts ) ) {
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
		if ( ! apply_filters( 'cookiebar_consent_block_scripts', $on ) ) {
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
		// Advanced consent mode: rules 0–3 and 6 (Google tags) are not blocked, they send cookieless pings until consent.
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
	 * [cookiebar_settings] – link that opens the cookie settings, e.g. in the footer.
	 *
	 * @param array|string $atts Attributes: text.
	 * @return string
	 */
	public static function shortcode_settings( $atts ) {
		$atts = shortcode_atts( array( 'text' => __( 'Cookie settings', 'cookiebar-consent' ) ), $atts, 'cookiebar_settings' );
		return '<a href="#cookiebar" class="cookiebar-settings-link" data-cookiebar-open>' . esc_html( $atts['text'] ) . '</a>';
	}

	/**
	 * [cookiebar_policy] – the cookie policy (categories, tools, cookies), filled in by the banner.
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
				'<p>' . esc_html__( 'This website asks for consent to cookies with Cookiebar (DAKA Soft s. r. o., Slovakia). Analytics and marketing tools run only after you agree. Your choice is stored in the cookie “cookiebar” for 12 months. As a proof of consent, Cookiebar records a random consent ID, the chosen categories, the time, the language and a shortened browser name for 3 years, without your IP address.', 'cookiebar-consent' ) . '</p>'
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
		$old   = self::options();
		// The settings API calls the callback again when the option is saved for the first time.
		if ( isset( $input['checked'] ) && ! isset( $input['form'] ) ) {
			return $input;
		}
		$site = isset( $input['site'] ) ? self::clean_site( $input['site'] ) : '';
		$opts = array(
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
		if ( isset( $input['site'] ) && '' === $site && '' !== trim( (string) $input['site'] ) ) {
			add_settings_error( self::OPTION, 'site', __( 'Enter the website as a domain, e.g. example.com.', 'cookiebar-consent' ) );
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
		return $opts;
	}

	/**
	 * Link to the settings on the Plugins screen.
	 *
	 * @param array $links Action links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Settings', 'cookiebar-consent' ) . '</a>' );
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
			$text = __( 'Cookiebar is installed, but the cookie banner is not shown on your website yet.', 'cookiebar-consent' );
			$link = __( 'Finish the setup', 'cookiebar-consent' );
		} elseif ( in_array( $opts['status'], array( 'inactive', 'unknown' ), true ) ) {
			$text = self::status_text( $opts )[1];
			$link = __( 'Cookiebar settings', 'cookiebar-consent' );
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
				return array( 'success', __( 'The website is active in Cookiebar.', 'cookiebar-consent' ) );
			case 'inactive':
				return array( 'error', __( 'The Cookiebar subscription of this website is not active. The banner is not shown and analytics and marketing scripts stay blocked. Renew it in the Cookiebar administration.', 'cookiebar-consent' ) );
			case 'unknown':
				return array( 'warning', __( 'This website is not in Cookiebar yet. Create an account (14 days free) and add the website, then come back here.', 'cookiebar-consent' ) );
			default:
				return array( 'warning', __( 'Cookiebar could not be reached from your server. Try again later.', 'cookiebar-consent' ) );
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
			<h1><?php esc_html_e( 'Cookiebar – cookie banner', 'cookiebar-consent' ); ?></h1>
			<?php settings_errors( self::OPTION ); ?>
			<div class="notice notice-<?php echo esc_attr( $type ); ?> inline"><p>
				<strong><?php echo esc_html( $opts['site'] ); ?>:</strong> <?php echo esc_html( $text ); ?>
				<?php if ( self::is_on( $opts ) ) : ?>
					<?php esc_html_e( 'The banner is shown on the website.', 'cookiebar-consent' ); ?>
				<?php endif; ?>
			</p><p>
				<?php if ( 'unknown' === $opts['status'] ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( $base . '/registracia?lang=' . $lang ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Create a Cookiebar account', 'cookiebar-consent' ); ?></a>
					<a class="button" href="<?php echo esc_url( $base . '/prihlasenie?lang=' . $lang ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'I already have an account', 'cookiebar-consent' ); ?></a>
				<?php else : ?>
					<a href="<?php echo esc_url( $base . '/admin?lang=' . $lang ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Texts, colors and cookies are set in the Cookiebar administration', 'cookiebar-consent' ); ?> ↗</a>
				<?php endif; ?>
			</p></div>
			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>[form]" value="1">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Cookie banner', 'cookiebar-consent' ); ?></th>
						<td>
							<label><input name="<?php echo esc_attr( $name ); ?>[enabled]" type="checkbox" value="1" <?php checked( self::is_on( $opts ) ); ?>> <?php esc_html_e( 'Show the cookie banner on the website', 'cookiebar-consent' ); ?></label>
							<p class="description"><?php esc_html_e( 'Turned on by itself as soon as the website is active in Cookiebar. The banner blocks analytics and marketing scripts of the theme and other plugins until the visitor agrees, and passes the choice to Google Consent Mode v2, Meta Pixel and Microsoft Clarity.', 'cookiebar-consent' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cookiebar-site"><?php esc_html_e( 'Website in Cookiebar', 'cookiebar-consent' ); ?></label></th>
						<td>
							<input name="<?php echo esc_attr( $name ); ?>[site]" id="cookiebar-site" type="text" class="regular-text" value="<?php echo esc_attr( $opts['site'] ); ?>">
							<p class="description"><?php esc_html_e( 'Exactly as added in the Cookiebar administration, e.g. example.com.', 'cookiebar-consent' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cookiebar-server"><?php esc_html_e( 'Server', 'cookiebar-consent' ); ?></label></th>
						<td>
							<select name="<?php echo esc_attr( $name ); ?>[server]" id="cookiebar-server">
								<option value="sk" <?php selected( $opts['server'], 'sk' ); ?>>cookiebar.sk</option>
								<option value="eu" <?php selected( $opts['server'], 'eu' ); ?>>cookiebar.eu</option>
							</select>
							<p class="description"><?php esc_html_e( 'Both serve the same banner.', 'cookiebar-consent' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cookiebar-mode"><?php esc_html_e( 'Google Consent Mode', 'cookiebar-consent' ); ?></label></th>
						<td>
							<select name="<?php echo esc_attr( $name ); ?>[mode]" id="cookiebar-mode">
								<option value="basic" <?php selected( $opts['mode'], 'basic' ); ?>><?php esc_html_e( 'Basic (recommended) – Google tags run after consent', 'cookiebar-consent' ); ?></option>
								<option value="advanced" <?php selected( $opts['mode'], 'advanced' ); ?>><?php esc_html_e( 'Advanced – Google tags send cookieless pings until consent', 'cookiebar-consent' ); ?></option>
								<option value="off" <?php selected( $opts['mode'], 'off' ); ?>><?php esc_html_e( 'Off – no consent mode commands, Google tags wait for consent', 'cookiebar-consent' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Basic consent mode blocks Google tags before consent. Advanced consent mode lets them load with denied consent; whether it complies with the GDPR on your website is your assessment.', 'cookiebar-consent' ); ?> <a href="https://cookiebar.eu/google-consent-mode/dokumentacia" target="_blank" rel="noopener"><?php esc_html_e( 'Guide', 'cookiebar-consent' ); ?></a></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save and check', 'cookiebar-consent' ) ); ?>
			</form>
			<h2><?php esc_html_e( 'Cookie settings link and cookie policy', 'cookiebar-consent' ); ?></h2>
			<p><?php esc_html_e( 'Visitors must be able to change their choice at any time. Add a link to the footer or the menu:', 'cookiebar-consent' ); ?></p>
			<ul class="ul-disc">
				<li><?php esc_html_e( 'shortcode', 'cookiebar-consent' ); ?> <code>[cookiebar_settings]</code> <?php esc_html_e( 'or', 'cookiebar-consent' ); ?> <code>[cookiebar_settings text="…"]</code></li>
				<li><?php esc_html_e( 'menu item “Custom link” with the URL', 'cookiebar-consent' ); ?> <code>#cookiebar</code></li>
				<li><?php esc_html_e( 'the cookie policy with all categories, tools and cookies on any page:', 'cookiebar-consent' ); ?> <code>[cookiebar_policy]</code></li>
			</ul>
			<?php if ( function_exists( 'wp_has_consent' ) ) : ?>
				<p class="description"><?php esc_html_e( 'WP Consent API is active: plugins that use it follow the visitor’s choice.', 'cookiebar-consent' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}
}

register_deactivation_hook( __FILE__, array( 'Cookiebar_Consent', 'deactivate' ) );
Cookiebar_Consent::init();
