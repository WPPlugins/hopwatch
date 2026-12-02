<?php
/**
 * Removes the plugin's settings when the plugin is deleted.
 *
 * @package Hopwatch
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'hopwatch_settings' );
