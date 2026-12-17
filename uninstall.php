<?php
/**
 * Uninstall: removes the plugin's options (calendar, holidays, settings).
 *
 * Order meta (_jpds_delivery_*) is never removed; it is part of the order records.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Deletes the options of the current site.
 */
function jpds_uninstall_site() {
	foreach ( array( 'jpds_settings', 'jpds_schedule', 'jpds_holidays', 'jpds_holidays_imported', 'jpds_version' ) as $option ) {
		delete_option( $option );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $jpds_site_id ) {
		switch_to_blog( $jpds_site_id );
		jpds_uninstall_site();
		restore_current_blog();
	}
} else {
	jpds_uninstall_site();
}
