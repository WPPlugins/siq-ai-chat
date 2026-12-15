<?php
/**
 * Removes the plugin's settings, taught facts and cache when the plugin is deleted.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
delete_option( 'siqai_settings' );
delete_option( 'siqai_facts' );
delete_option( 'siqai_last_error' );
delete_option( 'siqai_usage' );
delete_option( 'siqai_missed' );
delete_transient( 'siqai_chunks' );
