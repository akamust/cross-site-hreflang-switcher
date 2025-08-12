<?php
/**
 * Uninstall routine for Cross-Site Hreflang Switcher.
 * This file is triggered when the user uninstalls the plugin.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Delete main options
delete_option('cshs_options');

// Delete post meta for all posts
global $wpdb;
$wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_cshs_exclude_hreflang'");

// Delete flags folder
$upload_dir = wp_upload_dir();
$flags_dir = trailingslashit($upload_dir['basedir']) . 'cshs-flags';

if (is_dir($flags_dir)) {
    // A simple recursive removal
    function cshs_recursive_rmdir($dir) {
        if (!file_exists($dir)) {
            return true;
        }
        if (!is_dir($dir)) {
            return unlink($dir);
        }
        foreach (scandir($dir) as $item) {
            if ($item == '.' || $item == '..') {
                continue;
            }
            if (!cshs_recursive_rmdir($dir . DIRECTORY_SEPARATOR . $item)) {
                return false;
            }
        }
        return rmdir($dir);
    }
    cshs_recursive_rmdir($flags_dir);
}


