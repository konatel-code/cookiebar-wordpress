# Dakasoft Cookiebar - WordPress plugin

Until version 1.1 the plugin was called *Cookiebar Consent*. Version 1.2 keeps its settings.

Cookie consent banner [Cookiebar](https://cookiebar.eu/) for WordPress and WooCommerce. It blocks analytics
and marketing scripts until the visitor agrees and supports **Google Consent Mode v2** and the
**[WP Consent API](https://wordpress.org/plugins/wp-consent-api/)**.

## What the plugin does

- Prints the Cookiebar banner first in the page head, so it can block scripts of the theme and other plugins
  (Google Analytics, Google Ads, Meta Pixel, Microsoft Clarity, Hotjar, TikTok …) until the visitor agrees.
- Scripts of known services printed by WordPress are sent already blocked (`type="text/plain"`).
- **Google Consent Mode v2:** the default command (all four types `ad_storage`, `analytics_storage`,
  `ad_user_data`, `ad_personalization` denied) runs before any Google tag, and an update command after every
  choice. Basic and advanced consent mode can be switched in the Cookiebar administration.
- **WP Consent API:** the plugin registers itself and sets the consent categories (`functional`, `preferences`, `statistics`,
  `statistics-anonymous`, `marketing`), so plugins that use the API - for example Site Kit by Google or WooCommerce order
  attribution - follow the visitor's choice.
- Turns the banner on by itself as soon as the website is active in Cookiebar - no code to copy.
- Shortcodes `[cookiebar_settings]` (link to change the choice) and `[cookiebar_policy]` (cookie policy).
- Works with WP Rocket, LiteSpeed Cache, Autoptimize, NitroPack and Cloudflare Rocket Loader.
- Banner in 10 languages; plugin administration in English, translations from translate.wordpress.org.

## Installation

1. Download the plugin: <https://cookiebar.eu/static/dakasoft-cookiebar.zip>
   (or **Code → Download ZIP** here and rename the folder inside to `dakasoft-cookiebar`).
2. WordPress: **Plugins → Add New → Upload Plugin**, choose the ZIP file and activate the plugin.
3. Go to **Settings → Cookiebar**. If the website is not in Cookiebar yet, create an account and add the
   website (14-day free trial). The banner then turns on by itself.
4. Optional: install the [WP Consent API](https://wordpress.org/plugins/wp-consent-api/) plugin, so other
   plugins follow the visitor's choice.

Step-by-step guide: <https://cookiebar.eu/integracie/wordpress?lang=en>  
Google Consent Mode documentation: <https://cookiebar.eu/google-consent-mode/dokumentacia?lang=en>

## Requirements

WordPress 5.7 or newer, PHP 7.4 or newer, a website added in the Cookiebar administration.

## Support

- Email: info@cookiebar.eu (first reply within one business day)
- Bugs and feature requests: [GitHub issues](https://github.com/konatel-code/cookiebar-wordpress/issues)

Cookiebar is operated by DAKA Soft s. r. o., Cintorínska 333/1, 900 43 Hamuliakovo, Slovakia.

## License

GPLv2 or later, see [LICENSE](LICENSE).
