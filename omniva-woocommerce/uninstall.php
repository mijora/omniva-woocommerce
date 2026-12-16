<?php

if ( ! defined('WP_UNINSTALL_PLUGIN') ) {
  exit;
}

$omnivalt_uninstall_site = static function() {
  global $wpdb;

  $settings = (static function() use ( $wpdb ) {
    // Cached options do not reset an error left by an earlier query.
    $wpdb->last_error = '';
    return get_option('woocommerce_omnivalt_settings', array());
  })();
  $settings_read = '' === $wpdb->last_error;
  $delete_tracking = $settings_read && is_array($settings) && 'yes' === ($settings['delete_tracking_data_on_uninstall'] ?? 'yes');
  $remove_option = static function( $option ) use ( $wpdb ) {
    if ( delete_option($option) ) {
      return true;
    }

    // A concurrent cleanup may already have removed the option. Verify absence before dropping tables.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $remaining = $wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $option));
    return null === $remaining && '' === $wpdb->last_error;
  };

  wp_unschedule_hook('omnivalt_tracking_retry_order_links');
  wp_unschedule_hook('omnivalt_tracking_cleanup_queue');
  if ( function_exists('as_unschedule_all_actions') ) {
    try {
      as_unschedule_all_actions('', array(), 'omnivalt_tracking');
    } catch ( \Throwable $exception ) {
      // The tracking data can be removed even when the scheduler store is unavailable.
    }
  }
  delete_transient('omnivalt_tracking_schedule_check');

  if ( ! $remove_option('omnivalt_whats_new_seen_version') || ! $settings_read ) {
    return false;
  }
  if ( ! $delete_tracking ) {
    return true;
  }

  // Clear the indexing flag and cursors before any table can be removed.
  $after = '';
  do {
    // Fetch only option names. delete_option() also invalidates the corresponding cache entries.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $options = $wpdb->get_col($wpdb->prepare(
      "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name LIMIT 100",
      $wpdb->esc_like('omnivalt_tracking_') . '%',
      $after
    ));
    if ( '' !== $wpdb->last_error || ! is_array($options) ) {
      return false;
    }
    if ( empty($options) ) {
      break;
    }
    foreach ( $options as $option ) {
      if ( ! $remove_option($option) ) {
        return false;
      }
    }
    $after = end($options);
  } while ( count($options) === 100 );

  foreach ( array('omnivalt_tracking_state', 'omnivalt_tracking_order', 'omnivalt_tracking_pending') as $suffix ) {
    $table = '`' . str_replace('`', '``', $wpdb->prefix . $suffix) . '`';
    // Drop only Omniva-owned tables with the current site's prefix.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    if ( false === $wpdb->query("DROP TABLE IF EXISTS {$table}") ) {
      return false;
    }
  }
  return true;
};

$omnivalt_uninstall_ok = true;
if ( is_multisite() ) {
  $omnivalt_site_offset = 0;
  do {
    $omnivalt_site_ids = get_sites(array(
      'fields' => 'ids',
      'number' => 100,
      'offset' => $omnivalt_site_offset,
      'orderby' => 'id',
      'order' => 'ASC',
    ));
    foreach ( $omnivalt_site_ids as $omnivalt_site_id ) {
      switch_to_blog((int) $omnivalt_site_id);
      try {
        $omnivalt_uninstall_ok = $omnivalt_uninstall_site();
      } finally {
        restore_current_blog();
      }
      if ( ! $omnivalt_uninstall_ok ) {
        break 2;
      }
    }
    $omnivalt_site_offset += count($omnivalt_site_ids);
  } while ( count($omnivalt_site_ids) === 100 );
} else {
  $omnivalt_uninstall_ok = $omnivalt_uninstall_site();
}

if ( ! $omnivalt_uninstall_ok ) {
  wp_die(esc_html__('Omniva Delivery could not finish removing its data. Please try deleting the plugin again.', 'omnivalt'));
}
