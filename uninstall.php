<?php
/**
 * Plugin removal: delete the settings and the scheduled check.
 *
 * @package Cookiebar_Consent
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'cookiebar_consent' );
wp_clear_scheduled_hook( 'cookiebar_consent_check' );
