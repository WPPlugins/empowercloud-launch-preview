<?php
/**
 * Removes Empowercloud Launch Preview's settings when the plugin is deleted.
 * Pages, menus and the home page are left exactly as they are.
 *
 * @package Empowercloud_Launch_Preview
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$empowercloud_launch_preview_options = array( 'empowercloud_launch_preview_settings', 'empowercloud_launch_preview_last_launch' );

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $empowercloud_launch_preview_site ) {
		switch_to_blog( $empowercloud_launch_preview_site );
		foreach ( $empowercloud_launch_preview_options as $empowercloud_launch_preview_option ) {
			delete_option( $empowercloud_launch_preview_option );
		}
		restore_current_blog();
	}
} else {
	foreach ( $empowercloud_launch_preview_options as $empowercloud_launch_preview_option ) {
		delete_option( $empowercloud_launch_preview_option );
	}
}
