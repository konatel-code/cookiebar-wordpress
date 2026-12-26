=== Dakasoft Cookiebar ===
Contributors: dakasoft
Tags: cookie banner, cookie consent, gdpr, consent mode, cookies
Requires at least: 5.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Cookie consent banner that blocks analytics and marketing scripts until visitors agree. Google Consent Mode v2, WP Consent API, 10 languages.

== Description ==

Cookiebar shows a cookie consent banner on your website and keeps analytics and marketing tools switched off until the visitor agrees - as required by the GDPR and the ePrivacy Directive.

This plugin connects your WordPress website with [Cookiebar](https://cookiebar.eu/), the cookie consent service of DAKA Soft s. r. o., the author of this plugin. Texts, colors, languages and the list of cookies are set in the Cookiebar administration; Cookiebar scans your website and fills in the tools and cookies it finds.

**What the plugin does**

* Adds the banner first in the page head, so it can block scripts of your theme and other plugins (Google Analytics, Google Ads, Meta Pixel, Microsoft Clarity, Hotjar, TikTok and more) until the visitor agrees.
* Scripts of known services printed by WordPress are sent already blocked, so the browser does not even download them before consent.
* Google Consent Mode v2: denied by default, updated after every choice (analytics_storage, ad_storage, ad_user_data, ad_personalization).
* WP Consent API: plugins that use it (for example Site Kit by Google or WooCommerce order attribution) follow the visitor's choice.
* Turns the banner on by itself as soon as the website is active in Cookiebar - no code to copy.
* Shortcodes `[cookiebar_settings]` (link to change the choice) and `[cookiebar_policy]` (cookie policy with all categories, tools and cookies).
* Works with caching and optimization plugins: the banner is excluded from deferring and delaying in WP Rocket, LiteSpeed Cache, Autoptimize, NitroPack and Cloudflare Rocket Loader.
* Banner in Slovak, Czech, English, German, Polish, Hungarian, Ukrainian, French, Spanish and Italian.

Cookiebar is a paid service with a 14-day free trial, no payment card needed.

== Installation ==

1. Install and activate the plugin.
2. Go to **Settings → Cookiebar**. The plugin checks whether your website is in Cookiebar.
3. If it is not, create a Cookiebar account and add your website (the trial is free for 14 days). Then open **Settings → Cookiebar** again - the banner turns on by itself.
4. Add a link to change the cookie choice to the footer or the menu: the shortcode `[cookiebar_settings]`, or a menu item “Custom link” with the URL `#cookiebar`.

If you use Google Tag Manager to load your tags, you can use the Cookiebar template for Google Tag Manager instead of this plugin.

== Frequently Asked Questions ==

= Do I have to change anything in Google Analytics or Google Tag Manager? =

Usually not. In the basic consent mode (the default), the banner blocks the Google tag (gtag.js) and the Google Tag Manager snippet in your pages until the visitor agrees, and passes the choice to Google Consent Mode v2. Google tags follow Google Consent Mode by themselves.

Google Tag Manager can also load other tags, for example Meta Pixel or Hotjar. The banner cannot block those, because Google Tag Manager adds them later. In each such tag set Consent Settings → Require additional consent: analytics_storage for analytics tags, ad_storage for marketing tags. Or load Cookiebar with the Cookiebar template for Google Tag Manager instead of this plugin.

= Some tool still runs before consent. =

Scripts added later by another script are not blocked automatically. If the tool is loaded by Google Tag Manager, set its consent settings as described above. Otherwise mark the script as described in the Cookiebar administration.

= What happens when the Cookiebar subscription ends? =

The banner is no longer shown and analytics and marketing scripts stay blocked, so that they never run without consent. The plugin shows a notice in the WordPress administration.

= Can I hide the banner on some pages? =

Yes, with the filter `dakasoft_cookiebar_print`:

`add_filter( 'dakasoft_cookiebar_print', function ( $print ) { return $print && ! is_page( 'landing' ); } );`

== Screenshots ==

1. Settings → Cookiebar: the banner turns on by itself as soon as the website is active in Cookiebar. You choose the server and the Google Consent Mode.
2. The cookie banner on the website: Accept all, Reject and Settings on the first screen.
3. Cookie settings: the visitor chooses the categories, with the tools and cookies of each category.
4. The cookie policy on any page with the shortcode `[cookiebar_policy]`.

== External services ==

This plugin connects your website to Cookiebar, a cookie consent service operated by DAKA Soft s. r. o., Cintorínska 333/1, 900 43 Hamuliakovo, Slovakia (cookiebar.sk, cookiebar.eu). Without the service the plugin does nothing.

* **Status check from your WordPress server** - when an administrator opens or saves Settings → Cookiebar, and then twice a day, the plugin asks Cookiebar whether the website is set up. It sends the website domain and the address of your WordPress website.
* **Banner in the visitor's browser** - when the banner is turned on, every page loads the banner script with the website settings from cookiebar.sk (or cookiebar.eu). When the visitor makes a choice, the banner sends a consent record to Cookiebar: a random consent ID, the website, the settings version, the chosen categories, the language, a shortened browser name and the time. The IP address is not stored. Cookiebar also counts how many times the banner was shown, without personal data. The choice is stored in the visitor's browser in the cookie “cookiebar” for 12 months.

Cookiebar processes the consent records as a processor for the website operator. Terms of service: https://cookiebar.eu/obchodne-podmienky. Privacy policy: https://cookiebar.eu/ochrana-osobnych-udajov. Data processing agreement: https://cookiebar.eu/zmluva-o-spracuvani

== Changelog ==

= 1.2.0 =
* New name: Dakasoft Cookiebar (before: Cookiebar Consent). The settings of version 1.1 are kept.
* Settings are validated every time they are saved.
* Translations come from translate.wordpress.org.
* Filters renamed to dakasoft_cookiebar_print and dakasoft_cookiebar_block_scripts.

= 1.1.0 =
* Google Consent Mode setting: basic (Google tags wait for consent), advanced (cookieless pings until consent) or off.
* Cookiebar's Google developer ID is set by the banner.

= 1.0.0 =
* First release.
