<?php
/**
 * Plugin removal: delete the settings and the scheduled check (also those of version 1.1).
 *
 * @package Dakasoft_Cookiebar
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'dakasoft_cookiebar' );
delete_option( 'cookiebar_consent' );
wp_clear_scheduled_hook( 'dakasoft_cookiebar_check' );
wp_clear_scheduled_hook( 'cookiebar_consent_check' );
