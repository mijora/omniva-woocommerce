<?php

/** Synchronizes an account's event stream in bounded, replayable pages. */
class OmnivaLt_Tracking_Sync
{
  const HOOK = 'omnivalt_tracking_sync';
  const GROUP = 'omnivalt_tracking';
  const LINKS_HOOK = 'omnivalt_tracking_fill_links';
  const RETRY_ORDER_HOOK = 'omnivalt_tracking_retry_order_links';
  const QUEUE_CLEANUP_HOOK = 'omnivalt_tracking_cleanup_queue';
  const DEFAULT_HISTORY_RETENTION = '90';
  const HISTORY_RETENTION_VALUES = array('30', '60', self::DEFAULT_HISTORY_RETENTION, 'unlimited');
  private const LINKS_OPTION = 'omnivalt_tracking_links_v1';
  private const LINK_RECOVERY_OPTION = 'omnivalt_tracking_link_recovery';
  private const RETRY_GENERATION_OPTION = 'omnivalt_tracking_retry_generation';
  private const STATE_OPTION_PREFIX = 'omnivalt_tracking_sync_';
  private const QUEUE_CLEANUP_PAGE_SIZE = 20;
  private const LINK_RECOVERY_FAILURE_LIMIT = 3;
  private const LINKS_BATCH_SIZE = 100;
  private const ORDER_RETRY_DELAYS = array(1, 5, 30, 60);
  private const SCHEDULE_CHECK_TRANSIENT = 'omnivalt_tracking_schedule_check';

  public static function account()
  {
    $settings = OmnivaLt_Core::get_settings();
    if ( ! is_array($settings) || empty($settings['api_user']) || empty($settings['api_pass'])
      || ! is_string($settings['api_user']) || ! is_string($settings['api_pass']) ) {
      return false;
    }
    $user = trim($settings['api_user']);
    if ( '' === $user ) {
      return false;
    }
    $environment = defined('_OMNIVA_API_USE_TEST_OMX_') && _OMNIVA_API_USE_TEST_OMX_ ? 'test' : 'live';
    return array('id' => hash('sha256', $environment . "\0" . $user), 'user' => $user, 'password' => $settings['api_pass']);
  }

  public static function activate()
  {
    if ( get_option(self::LINKS_OPTION, array()) ) {
      // A rollback can register address cards without tracking links while leaving the index progress intact.
      update_option(self::LINK_RECOVERY_OPTION, wp_generate_uuid4(), false);
    }
    self::ensure_scheduled();
  }

  public static function initialize_schedule()
  {
    if ( OMNIVALT_VERSION === get_transient(self::SCHEDULE_CHECK_TRANSIENT) ) {
      return;
    }
    self::ensure_scheduled();
  }

  public static function ensure_scheduled()
  {
    if ( ! wp_next_scheduled(self::QUEUE_CLEANUP_HOOK) ) {
      wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::QUEUE_CLEANUP_HOOK);
    }
    if ( ! function_exists('as_get_scheduled_actions') || ! function_exists('as_schedule_single_action') ) {
      return;
    }
    set_transient(self::SCHEDULE_CHECK_TRANSIENT, OMNIVALT_VERSION, 5 * MINUTE_IN_SECONDS);
    if ( ! self::account() ) {
      return;
    }
    $hook = self::links_ready() ? self::HOOK : self::LINKS_HOOK;
    try {
      if ( empty(self::pending_actions($hook)) ) {
        as_schedule_single_action(time() + (self::HOOK === $hook ? MINUTE_IN_SECONDS : 0), $hook, array(), self::GROUP, true);
      }
    } catch ( \Throwable $e ) {
      // The next queue check can retry without interrupting the current request.
    }
  }

  public static function links_ready()
  {
    $progress = get_option(self::LINKS_OPTION, array());
    return true === ($progress['complete'] ?? false);
  }

  public static function fill_links()
  {
    global $wpdb;
    if ( self::links_ready() ) {
      self::ensure_scheduled();
      return;
    }
    $lock = 'omnivalt-links-' . substr(hash('sha256', $wpdb->prefix), 0, 32);
    try {
      self::storage()->with_lock($lock, 0, function() {
        if ( ! self::links_ready() ) {
          self::fill_links_batch();
        }
      });
    } finally {
      // The locked callback can finish the backfill and update its stored marker.
      // @phpstan-ignore if.alwaysFalse
      if ( self::links_ready() ) {
        self::schedule(time());
      } else {
        as_schedule_single_action(time() + MINUTE_IN_SECONDS, self::LINKS_HOOK, array(), self::GROUP);
      }
    }
  }

  private static function fill_links_batch()
  {
    global $wpdb;
    $progress = get_option(self::LINKS_OPTION, array());
    if ( ! isset($progress['through'], $progress['from'], $progress['after_order_id'])
      || ! is_int($progress['through']) || ! is_int($progress['from'])
      || ! is_int($progress['after_order_id']) || $progress['after_order_id'] < 0 ) {
      $now = time();
      $progress = array('through' => $now, 'from' => $now - 10 * DAY_IN_SECONDS, 'after_order_id' => 0);
      update_option(self::LINKS_OPTION, $progress, false);
      if ( get_option(self::LINKS_OPTION) !== $progress ) {
        return;
      }
    }
    $storage = self::storage();
    if ( ! $storage->exists() && ! $storage->install() ) {
      return;
    }
    $keys = OmnivaLt_Core::get_configs('meta_keys');
    if ( empty($keys['barcodes']) || ! is_string($keys['barcodes']) ) {
      return;
    }
    // Keep the UTC date range fixed and use IDs for both sorting and pagination.
    $query = array(
      'type' => 'shop_order',
      'status' => array_keys(wc_get_order_statuses()),
      'date_created' => $progress['from'] . '...' . $progress['through'],
      'orderby' => 'ID',
      'order' => 'ASC',
      'limit' => self::LINKS_BATCH_SIZE,
      'return' => 'ids',
    );
    if ( OmnivaLt_Wc::is_using_hpos() ) {
      $query['field_query'] = array(array('field' => 'id', 'value' => $progress['after_order_id'], 'compare' => '>'));
    } else {
      $query['omnivalt_tracking_after_order_id'] = $progress['after_order_id'];
    }
    // WooCommerce returns IDs for return => ids; the stub models the default object query.
    /** @var mixed $order_ids */
    $order_ids = wc_get_orders($query);
    if ( ! is_array($order_ids) || '' !== $wpdb->last_error ) {
      return;
    }
    foreach ( $order_ids as $order_id ) {
      if ( ! is_int($order_id) && (! is_string($order_id) || ! ctype_digit($order_id)) ) {
        return;
      }
      $id = (int) $order_id;
      if ( $id <= $progress['after_order_id'] || ! self::with_order_lock($id, function() use ($storage, $keys, $id, $progress) {
        return self::index_order($storage, $id, $keys['barcodes'], $progress['from'], $progress['through']);
      }) ) {
        return;
      }
      $progress['after_order_id'] = $id;
    }
    if ( count($order_ids) < self::LINKS_BATCH_SIZE ) {
      $progress = array('complete' => true);
    }
    update_option(self::LINKS_OPTION, $progress, false);
  }

  private static function index_order( $storage, $id, $meta_key, $from, $through )
  {
    global $wpdb;
    $order = wc_get_order($id);
    if ( '' !== $wpdb->last_error ) {
      return false;
    }
    if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
      return true;
    }
    $date = $order->get_date_created();
    if ( ! $date || $date->getTimestamp() < $from || $date->getTimestamp() > $through ) {
      return true;
    }
    $barcodes = self::read_barcode_meta($order, $meta_key);
    if ( false === $barcodes ) {
      return false;
    }
    foreach ( $barcodes as $barcode ) {
      if ( OmnivaLt_Tracking_Storage::valid_barcode($barcode) && ! $storage->link($id, $barcode) ) {
        return false;
      }
    }
    return true;
  }

  public static function fill_links_cpt_where( $where, $query )
  {
    global $wpdb;
    $after = $query->get('omnivalt_tracking_after_order_id');
    if ( ! is_int($after) || $after < 1 || 'shop_order' !== $query->get('post_type') ) {
      return $where;
    }
    $posts_table = OmnivaLt_Tracking_Storage::sql_identifier($wpdb->posts);
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The core posts table name is quoted above.
    return $where . $wpdb->prepare(" AND {$posts_table}.ID > %d", $after);
  }

  /** Read the account state directly from the database rather than from this request's option cache. */
  public static function read_state( $account_id )
  {
    $key = self::STATE_OPTION_PREFIX . $account_id;
    self::flush_option_cache($key);
    $state = get_option($key, array());
    return is_array($state) ? $state : array();
  }

  /**
   * Apply a change to the latest stored account state under a state-only lock.
   *
   * Every writer must express its change against the fresh state passed to the mutator so concurrent
   * sync, registration, and alert jobs cannot overwrite each other's queued actions or cursors.
   *
   * @return array|false The stored state, or false when the lock, mutator, or write fails.
   */
  public static function update_state( $account_id, $mutator )
  {
    global $wpdb;
    if ( ! is_string($account_id) || '' === $account_id || ! is_callable($mutator) ) {
      return false;
    }
    $key = self::STATE_OPTION_PREFIX . $account_id;
    $lock = 'omnivalt-tracking-state-' . substr(hash('sha256', $wpdb->prefix . $account_id), 0, 32);
    // The lock is never held while another lock is requested, so waiting for it cannot deadlock.
    return self::storage()->with_lock($lock, 5, function() use ($account_id, $key, $mutator) {
      $current = self::read_state($account_id);
      $next = call_user_func($mutator, $current);
      if ( ! is_array($next) ) {
        return false;
      }
      if ( $next === $current ) {
        return $current;
      }
      update_option($key, $next, false);
      self::flush_option_cache($key);
      return get_option($key) === $next ? $next : false;
    });
  }

  private static function flush_option_cache( $key )
  {
    wp_cache_delete($key, 'options');
    $missing = wp_cache_get('notoptions', 'options');
    if ( is_array($missing) && isset($missing[$key]) ) {
      unset($missing[$key]);
      wp_cache_set('notoptions', $missing, 'options');
    }
  }

  public static function manual_retry_after( $state )
  {
    $last_update = max((int) ($state['last_success'] ?? 0), (int) ($state['last_manual'] ?? 0));
    return max(0, $last_update + MINUTE_IN_SECONDS - time());
  }

  public static function run( $manual = false )
  {
    $account = self::account();
    if ( ! $account || ! self::links_ready() ) {
      return false;
    }
    $acquired = null;
    $completed = self::with_sync_lock($account['id'], function() use ($account, $manual) {
      try {
        if ( true === $manual ) {
          $throttled = false;
          $state = self::update_state($account['id'], function( $state ) use ( &$throttled ) {
            if ( self::manual_retry_after($state) > 0 ) {
              $throttled = true;
              return $state;
            }
            $state['last_manual'] = time();
            return $state;
          });
          if ( false === $state ) {
            throw new \RuntimeException('Manual tracking synchronization could not be recorded.');
          }
          if ( $throttled ) {
            return true;
          }
        }
        self::run_locked($account, true === $manual);
      } catch ( \Throwable $e ) {
        self::record_failure($account['id']);
        self::schedule(time() + HOUR_IN_SECONDS, false);
      }
      return true;
    }, $acquired);
    if ( ! $completed ) {
      if ( null === $acquired ) {
        self::record_failure($account['id'], 'storage');
      }
      self::schedule(time() + 60, false);
    }
    return $completed;
  }

  private static function with_sync_lock( $account_id, $operation, &$acquired = null )
  {
    global $wpdb;
    $lock = 'omnivalt-tracking-' . substr(hash('sha256', $wpdb->prefix . $account_id), 0, 32);
    return self::storage()->with_lock($lock, 0, $operation, $acquired);
  }

  public static function deactivate()
  {
    delete_transient(self::SCHEDULE_CHECK_TRANSIENT);
    if ( function_exists('as_unschedule_all_actions') ) {
      as_unschedule_all_actions('', array(), self::GROUP);
    }
    wp_unschedule_hook(self::RETRY_ORDER_HOOK);
    wp_unschedule_hook(self::QUEUE_CLEANUP_HOOK);
  }

  /** Run independent maintenance pages even when no OMX account is configured. */
  public static function run_queue_cleanup( $after = '', $history_after = array() )
  {
    if ( is_array($history_after) && ('' === $after || false === $after) ) {
      self::cleanup_history($history_after);
    }
    if ( is_string($after) ) {
      self::cleanup_account_queues($after);
    }
  }

  private static function cleanup_history( $after )
  {
    $settings = OmnivaLt_Core::get_settings();
    $retention = $settings['tracking_history_retention'] ?? self::DEFAULT_HISTORY_RETENTION;
    if ( 'unlimited' === $retention || ! in_array($retention, self::HISTORY_RETENTION_VALUES, true) ) {
      return;
    }
    $storage = self::storage();
    if ( ! $storage->exists() ) {
      return;
    }
    $next = $storage->compact_history_page((int) $retention, $after);
    if ( ! empty($next) ) {
      wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::QUEUE_CLEANUP_HOOK, array(false, $next));
    }
  }

  private static function cleanup_account_queues( $after )
  {
    global $wpdb;
    if ( '' !== $after && 0 !== strpos($after, self::STATE_OPTION_PREFIX) ) {
      return;
    }
    // The Options API cannot list keys by prefix. Fetch a fresh page of names without reading their values.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $names = $wpdb->get_col($wpdb->prepare(
      "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name LIMIT %d",
      $wpdb->esc_like(self::STATE_OPTION_PREFIX) . '%',
      $after,
      self::QUEUE_CLEANUP_PAGE_SIZE + 1
    ));
    if ( '' !== $wpdb->last_error || empty($names) ) {
      return;
    }
    $page = array_slice($names, 0, self::QUEUE_CLEANUP_PAGE_SIZE);
    foreach ( $page as $option_name ) {
      $account_id = substr($option_name, strlen(self::STATE_OPTION_PREFIX));
      if ( 1 === preg_match('/^[a-f0-9]{64}$/D', $account_id) ) {
        self::with_sync_lock($account_id, function() use ( $account_id ) {
          return OmnivaLt_Tracking_Automations::cleanup_queue($account_id);
        });
      }
    }
    if ( count($names) > count($page) ) {
      wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::QUEUE_CLEANUP_HOOK, array(end($page), false));
    }
  }

  private static function run_locked( $account, $manual )
  {
    global $wpdb;
    $storage = new OmnivaLt_Tracking_Storage($wpdb);
    if ( ! $storage->exists() && ! $storage->install() ) {
      self::record_failure($account['id'], 'storage');
      self::schedule(time() + HOUR_IN_SECONDS, false);
      return;
    }
    $barcodes = $storage->linked_pending_barcodes($account['id']);
    if ( false === $barcodes ) {
      throw new \RuntimeException('Tracking storage unavailable.');
    }
    foreach ( $barcodes as $barcode ) {
      self::apply_pending_barcode($storage, $account['id'], $barcode);
    }
    $sync = self::read_state($account['id']);
    OmnivaLt_Tracking_Automations::schedule_pending_alerts($sync);
    $status_budget = null;
    OmnivaLt_Tracking_Automations::process_pending_status_actions($storage, $account['id'], $sync, null, array(), $status_budget);
    // Persist before querying: an API failure must not hide the data gap.
    $gap_state = self::update_state($account['id'], function( $state ) {
      if ( ! empty($state['last_success']) && $state['last_success'] < time() - 30 * DAY_IN_SECONDS && ($state['gap_seen'] ?? 0) !== $state['last_success'] ) {
        $state['gap'] = true;
        $state['gap_seen'] = $state['last_success'];
        $state['gap_id'] = hash('sha256', 'last_success:' . $state['last_success']);
      }
      return $state;
    });
    if ( false !== $gap_state ) {
      $sync = $gap_state;
    }
    if ( empty($sync['start']) || (empty($sync['cursor']) && strtotime($sync['start'] . ' UTC') < time() - 29 * DAY_IN_SECONDS) ) {
      $start_state = self::update_state($account['id'], function( $state ) {
        if ( ! empty($state['start']) && (! empty($state['cursor']) || strtotime($state['start'] . ' UTC') >= time() - 29 * DAY_IN_SECONDS) ) {
          return $state;
        }
        if ( ! empty($state['start']) ) {
          $state['gap'] = true;
          $state['gap_id'] = hash('sha256', 'start:' . $state['start']);
        }
        $state['start'] = gmdate('Y-m-d\TH:i:s', time() - 10 * DAY_IN_SECONDS);
        return $state;
      });
      if ( false === $start_state ) {
        self::record_failure($account['id'], 'storage');
        self::schedule(time() + HOUR_IN_SECONDS, false);
        return;
      }
      $sync = $start_state;
    }
    $api = new OmnivaLt_Api_Omx_Tracking($account['user'], $account['password']);
    $result = ! empty($sync['cursor']) ? $api->get_events_since_id($sync['cursor']) : $api->get_events_since_time($sync['start']);
    if ( empty($result['ok']) ) {
      self::record_failure($account['id'], $result['error'] ?? 'unknown', $result['http_status'] ?? 0);
      self::schedule(time() + HOUR_IN_SECONDS, false);
      return;
    }
    $revisions = array();
    $load = function( $barcode ) use ($storage, $account, &$revisions) {
      $linked = $storage->has_link($barcode);
      if ( true !== $linked ) {
        return $linked;
      }
      $row = $storage->read($account['id'], $barcode);
      if ( false === $row ) {
        return false;
      }
      $revisions[$barcode] = null === $row ? null : $row['revision'];
      $state = null === $row ? array() : $row['state'];
      $events = $storage->pending($account['id'], $barcode);
      if ( false === $events ) {
        return false;
      }
      return self::state_with_events($state, $events);
    };
    $write_conflict = false;
    $save = function( $barcode, $state ) use ($storage, $account, &$revisions, &$write_conflict) {
      $result = self::save_page_state($storage, $account['id'], $barcode, $state, $revisions[$barcode]);
      $write_conflict = null === $result;
      return true === $result;
    };
    $advance = function( $cursor ) use ($account, &$sync) {
      $state = self::update_state($account['id'], function( $state ) use ( $cursor ) {
        $state['cursor'] = $cursor;
        return $state;
      });
      if ( false === $state ) {
        return false;
      }
      $sync = $state;
      return true;
    };
    $pending = function( $event ) use ($storage, $account) { return $storage->save_pending($account['id'], $event); };
    $queue_transitions = function( $transitions ) use ($account, &$sync) {
      return OmnivaLt_Tracking_Automations::queue_transitions($account['id'], $transitions, $sync);
    };
    if ( ! OmnivaLt_Tracking_Sync::process_page($result['data']['content'], $load, $save, $advance, $pending, $queue_transitions) ) {
      self::record_failure($account['id'], $write_conflict ? 'write_conflict' : 'storage');
      self::schedule(time() + ($write_conflict ? MINUTE_IN_SECONDS : HOUR_IN_SECONDS), $write_conflict);
      return;
    }
    $last_page = $result['data']['last'];
    $page_state = self::update_state($account['id'], function( $state ) use ( $last_page ) {
      $state['in_progress'] = ! $last_page;
      unset($state['failed_since'], $state['last_failure']);
      if ( $last_page ) {
        // No ID exists for an empty feed; retain a rolling overlap for bootstrap.
        if ( empty($state['cursor']) ) {
          $state['start'] = gmdate('Y-m-d\TH:i:s', time() - 10 * DAY_IN_SECONDS);
        }
        $state['last_success'] = time();
      }
      return $state;
    });
    if ( false === $page_state ) {
      self::record_failure($account['id'], 'storage');
      self::schedule(time() + HOUR_IN_SECONDS, false);
      return;
    }
    $sync = $page_state;
    $status_available = OmnivaLt_Tracking_Automations::process_pending_status_actions($storage, $account['id'], $sync, null, array(), $status_budget);
    if ( ! $last_page ) {
      self::schedule(time() + MINUTE_IN_SECONDS);
      return;
    }
    OmnivaLt_Tracking_Automations::queue_pending_alert_batches($storage, $account['id'], $sync);
    OmnivaLt_Tracking_Automations::schedule_pending_alerts($sync);

    // The OMX page is committed. Recovery failures must not mark it as failed.
    $recovery_saved = true;
    try {
      $previous_recovery = $sync['link_recovery'] ?? null;
      $recovering = self::recover_pending_links($storage, $account['id'], $sync, $manual);
      $recovery = $sync['link_recovery'] ?? null;
      if ( $previous_recovery !== $recovery ) {
        // Recovery can queue actions while it runs; persist only its own progress.
        $recovery_state = self::update_state($account['id'], function( $state ) use ( $recovery ) {
          $state['link_recovery'] = $recovery;
          return $state;
        });
        $recovery_saved = false !== $recovery_state;
        if ( $recovery_saved ) {
          $sync = $recovery_state;
        }
      }
    } catch ( \Throwable $e ) {
      $recovering = false;
      $recovery_saved = false;
    }

    if ( $recovery_saved && ! $recovering ) {
      $storage->purge_pending(time() - 7 * DAY_IN_SECONDS);
    }
    $status_backlog = $status_available && ! empty($status_budget['has_more']) && ! empty($status_budget['made_progress']);
    self::schedule(time() + (($status_backlog || ($recovery_saved && $recovering)) ? MINUTE_IN_SECONDS : HOUR_IN_SECONDS));
  }

  private static function apply_pending_barcode( $storage, $account, $barcode )
  {
    $events = $storage->pending($account, $barcode);
    if ( false === $events ) {
      throw new \RuntimeException('Tracking pending events could not be read.');
    }
    if ( empty($events) ) {
      return;
    }
    $merged = self::merge_stored_history($storage, $account, $barcode, $events);
    if ( false === $merged ) {
      throw new \RuntimeException('Tracking state could not be saved.');
    }
    if ( true === $merged ) {
      $last = end($events);
      if ( ! $storage->delete_pending_through($account, $barcode, $last['eventId']) ) {
        throw new \RuntimeException('Tracking pending events could not be saved.');
      }
    }
  }

  /** Return whether recovery warrants another sync in one minute. */
  private static function recover_pending_links( $storage, $account, &$sync, $defer )
  {
    $activation = get_option(self::LINK_RECOVERY_OPTION, '');
    if ( ! is_string($activation) || '' === $activation ) {
      return false;
    }
    $progress = $sync['link_recovery'] ?? array();
    if ( $activation !== ($progress['activation'] ?? null) ) {
      // Limit the scan to events already received when recovery starts.
      $progress = array('activation' => $activation, 'through' => time(), 'after' => '');
    } elseif ( ! empty($progress['complete']) ) {
      return false;
    }
    if ( $defer ) {
      $sync['link_recovery'] = $progress;
      return ($progress['failures'] ?? 0) < self::LINK_RECOVERY_FAILURE_LIMIT;
    }
    try {
      if ( ! isset($progress['after'], $progress['through']) || ! is_int($progress['through']) ) {
        throw new \RuntimeException('Tracking recovery has invalid saved progress.');
      }
      $barcodes = $storage->unlinked_pending_barcodes($account, $progress['after'], $progress['through'], self::LINKS_BATCH_SIZE);
      if ( false === $barcodes ) {
        throw new \RuntimeException('Tracking recovery candidates could not be read.');
      }
      if ( ! empty($barcodes) ) {
        self::link_pending_to_orders($storage, $account, $barcodes);
        $progress['after'] = end($barcodes);
      }
    } catch ( \Throwable $e ) {
      $failures = max(0, (int) ($progress['failures'] ?? 0));
      $progress['failures'] = $failures < self::LINK_RECOVERY_FAILURE_LIMIT ? $failures + 1 : self::LINK_RECOVERY_FAILURE_LIMIT;
      $sync['link_recovery'] = $progress;
      return $progress['failures'] < self::LINK_RECOVERY_FAILURE_LIMIT;
    }
    unset($progress['failures']);
    $progress['complete'] = count($barcodes) < self::LINKS_BATCH_SIZE;
    $sync['link_recovery'] = $progress;
    return ! $progress['complete'];
  }

  private static function link_pending_to_orders( $storage, $account, $barcodes )
  {
    global $wpdb;
    $keys = OmnivaLt_Core::get_configs('meta_keys');
    $meta_key = $keys['barcodes'] ?? '';
    if ( ! is_string($meta_key) || '' === $meta_key ) {
      throw new \RuntimeException('Tracking barcode metadata is unavailable.');
    }
    $orders = $storage->order_candidates_for_barcodes($barcodes, $meta_key, OmnivaLt_Wc::is_using_hpos());
    if ( false === $orders ) {
      throw new \RuntimeException('Tracking recovery orders could not be queried.');
    }
    foreach ( $orders as $order_id ) {
      if ( ! self::with_order_lock((int) $order_id, function() use ($storage, $order_id, $meta_key, $barcodes, $wpdb) {
        $order = wc_get_order((int) $order_id);
        if ( '' !== $wpdb->last_error ) {
          return false;
        }
        if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
          return true;
        }
        $stored = self::read_barcode_meta($order, $meta_key);
        if ( false === $stored ) {
          return false;
        }
        $matches = array_intersect($barcodes, array_map(array('OmnivaLt_Tracking_Storage', 'normalize_barcode'), $stored));
        foreach ( $matches as $barcode ) {
          if ( ! $storage->link((int) $order_id, $barcode) ) {
            return false;
          }
        }
        return true;
      }) ) {
        throw new \RuntimeException('Tracking recovery links could not be saved.');
      }
    }
    foreach ( $barcodes as $barcode ) {
      $linked = $storage->has_link($barcode);
      if ( false === $linked ) {
        throw new \RuntimeException('Tracking recovery links could not be read.');
      }
      if ( true === $linked ) {
        self::apply_pending_barcode($storage, $account, $barcode);
      }
    }
  }

  private static function record_failure( $account_id, $code = 'unknown', $http_status = 0 )
  {
    $supported_codes = array('transport', 'http', 'invalid_response', 'invalid_cursor_response', 'unordered_events',
      'invalid_cursor', 'invalid_timestamp', 'missing_credentials', 'storage', 'write_conflict');
    $code = in_array($code, $supported_codes, true) ? $code : 'unknown';
    $failure = array('code' => $code);
    if ( is_string($http_status) && 1 === preg_match('/^[1-5][0-9]{2}$/D', $http_status) ) {
      $http_status = (int) $http_status;
    }
    if ( 'http' === $code && is_int($http_status) && $http_status >= 100 && $http_status <= 599 ) {
      $failure['http_status'] = $http_status;
    }
    self::update_state($account_id, function( $state ) use ( $failure ) {
      if ( empty($state['failed_since']) ) {
        $state['failed_since'] = time();
      }
      $state['last_failure'] = $failure;
      return $state;
    });
  }

  public static function schedule( $timestamp, $replace = true )
  {
    if ( ! function_exists('as_schedule_single_action') ) {
      return;
    }
    try {
      $pending = self::pending_actions(self::HOOK, $replace);
      if ( ! $replace && ! empty($pending) ) {
        return;
      }
      $action_id = (int) as_schedule_single_action($timestamp, self::HOOK, array(), self::GROUP, false);
      // Older scheduler versions may expose the scheduling function without a callable store.
      // @phpstan-ignore booleanNot.alwaysFalse
      if ( $action_id < 1 || empty($pending) || ! is_callable(array('ActionScheduler', 'store')) ) {
        return;
      }
      // Cancel only actions observed before insertion, leaving concurrent enqueues intact.
      $store = ActionScheduler::store();
      foreach ( $pending as $old_id ) {
        if ( (int) $old_id !== $action_id && 'pending' === $store->get_status($old_id) && ! $store->get_claim_id($old_id) ) {
          $store->cancel_action($old_id);
        }
      }
    } catch ( \Throwable $e ) {
      // Keep existing actions available and let the queue runner recover missing work.
    }
  }

  private static function pending_actions( $hook, $replace = false )
  {
    if ( ! function_exists('as_get_scheduled_actions') ) {
      return array();
    }
    $query = array('hook' => $hook, 'args' => array(), 'group' => self::GROUP, 'status' => 'pending', 'per_page' => $replace ? -1 : 1);
    if ( $replace ) {
      $query['claimed'] = false;
    }
    return as_get_scheduled_actions($query, 'ids');
  }

  public static function storage()
  {
    global $wpdb;
    return new OmnivaLt_Tracking_Storage($wpdb);
  }

  public static function status_labels()
  {
    return array(
      'registered' => __('Registered', 'omnivalt'),
      'processing' => __('Processing', 'omnivalt'),
      'parcel_machine' => __('In parcel machine', 'omnivalt'),
      'post_office' => __('At post office', 'omnivalt'),
      'pickup' => __('Ready for pickup', 'omnivalt'),
      'delivered' => __('Delivered', 'omnivalt'),
      'returning' => __('Returning', 'omnivalt'),
      'returned' => __('Returned', 'omnivalt'),
      'cancelled' => __('Cancelled', 'omnivalt'),
    );
  }

  public static function registered( $order_id, $barcodes, $apply_status = false )
  {
    $account = self::account();
    $order_id = (int) $order_id;
    if ( $order_id < 1 || ! is_array($barcodes) || empty($barcodes) ) {
      return;
    }
    $barcodes = array_filter(array_map(array('OmnivaLt_Tracking_Storage', 'normalize_barcode'), $barcodes), 'is_string');
    $registration_dates = $account ? array_fill_keys($barcodes, gmdate('Y-m-d\TH:i:s\Z')) : array();
    $restored = self::refresh_order_links($order_id, $account, $registration_dates);
    if ( $restored && $account && $apply_status && ! empty($barcodes) ) {
      // Take the sync lock after releasing the link lock. A busy sync can drain the durable queue.
      self::with_sync_lock($account['id'], function() use ($account, $order_id, $barcodes) {
        $sync = self::read_state($account['id']);
        return OmnivaLt_Tracking_Automations::process_pending_status_actions(
          self::storage(), $account['id'], $sync, $order_id, $barcodes
        );
      });
    }
  }

  public static function reconcile_order_barcodes( $order_id )
  {
    $order_id = (int) $order_id;
    if ( $order_id > 0 ) {
      self::refresh_order_links($order_id, self::account());
    }
  }

  private static function refresh_order_links( $order_id, $account, $registration_dates = array() )
  {
    $restored = false;
    try {
      $restored = self::with_order_lock($order_id, function() use ($account, $order_id, $registration_dates) {
        return self::restore_order_links($account, $order_id, $registration_dates);
      });
    } catch ( \Throwable $e ) {
      // The order metadata is already saved. Retry its index operation separately.
    }
    if ( ! $restored ) {
      $registration = $account && ! empty($registration_dates)
        ? array('account' => $account['id'], 'dates' => $registration_dates)
        : array();
      if ( ! self::schedule_order_retry($order_id, 0, false, $registration) ) {
        throw new \RuntimeException('Tracking order recovery could not be scheduled.');
      }
    }
    return $restored;
  }

  public static function retry_order_links( $order_id, $attempt, $deleted = false, $wp_cron = false, $registration = array() )
  {
    if ( ! is_int($order_id) || $order_id < 1 || ! is_int($attempt) || ! isset(self::ORDER_RETRY_DELAYS[$attempt]) ) {
      return;
    }
    $registration = is_array($registration) ? $registration : array();
    $generation = $registration['generation'] ?? null;
    if ( null !== $generation && (! is_string($generation) || '' === $generation || $generation !== get_option(self::RETRY_GENERATION_OPTION)) ) {
      return;
    }
    if ( null === $generation ) {
      // Older jobs may refresh links from the order, but cannot replay a saved registration after uninstall.
      $registration = array();
    }
    try {
      $account = true === $deleted ? false : self::account();
      // Only retry registration for the original account and barcodes still present on the order.
      $registration_dates = null !== $generation && $account && $account['id'] === ($registration['account'] ?? null) && is_array($registration['dates'] ?? null)
        ? $registration['dates']
        : array();
      if ( self::with_order_lock($order_id, function() use ($account, $order_id, $deleted, $registration_dates) {
        return true === $deleted ? self::remove_order_links($order_id) : self::restore_order_links($account, $order_id, $registration_dates);
      }) ) {
        return;
      }
    } catch ( \Throwable $e ) {
      // Queue retries without recording exception messages that can contain database details.
    }
    // An exception from native WP-Cron would also interrupt unrelated cron events.
    if ( ! self::schedule_order_retry($order_id, $attempt + 1, $deleted, $registration) && true !== $wp_cron ) {
      throw new \RuntimeException('Tracking order links could not be restored.');
    }
  }

  private static function restore_order_links( $account, $order_id, $registration_dates = array() )
  {
    global $wpdb;
    $order = wc_get_order($order_id);
    if ( '' !== $wpdb->last_error ) {
      return false;
    }
    if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
      return true;
    }
    $keys = OmnivaLt_Core::get_configs('meta_keys');
    $barcodes = self::read_barcode_meta($order, $keys['barcodes'], true);
    if ( false === $barcodes ) {
      return false;
    }
    $barcodes = array_map(array('OmnivaLt_Tracking_Storage', 'normalize_barcode'), $barcodes);
    if ( in_array(false, $barcodes, true) ) {
      return false;
    }
    $storage = self::storage();
    $will_record_registration = ! empty($registration_dates) && ! empty($barcodes);
    if ( ! $storage->exists($will_record_registration) ) {
      // @phpstan-ignore notIdentical.alwaysFalse (The table query in exists() can update wpdb::$last_error.)
      if ( '' !== $wpdb->last_error ) {
        return false;
      }
      if ( (empty($barcodes) || ! $account) && ! $storage->links_exist() ) {
        return '' === $wpdb->last_error;
      }
      // @phpstan-ignore notIdentical.alwaysFalse (The separate links_exist() query can update wpdb::$last_error.)
      if ( '' !== $wpdb->last_error || ! $storage->install() ) {
        return false;
      }
    }
    $previous = $storage->order_barcodes($order_id);
    // Reconcile every indexed barcode against the authoritative metadata under the lock.
    return false !== $previous && self::reconcile_links($storage, $account['id'] ?? null, $order_id, $barcodes, $previous, $registration_dates);
  }

  private static function read_barcode_meta( $order, $meta_key, $require_valid = false )
  {
    global $wpdb;
    // Force a fresh metadata read after taking the order lock.
    $order->read_meta_data(true);
    $barcodes = $order->get_meta($meta_key, true, 'edit');
    if ( '' !== $wpdb->last_error ) {
      return false;
    }
    if ( is_array($barcodes) || OmnivaLt_Tracking_Storage::valid_barcode($barcodes) ) {
      return (array) $barcodes;
    }
    // Only the canonical empty value can authorize unlinking every barcode.
    return $require_valid && '' !== $barcodes ? false : array();
  }

  private static function with_order_lock( $order_id, $operation )
  {
    global $wpdb;
    $lock = 'omnivalt-order-links-' . substr(hash('sha256', $wpdb->prefix . ':' . $order_id), 0, 32);
    return self::storage()->with_lock($lock, 1, $operation);
  }

  private static function schedule_order_retry( $order_id, $attempt, $deleted = false, $registration = array() )
  {
    if ( ! isset(self::ORDER_RETRY_DELAYS[$attempt]) ) {
      return false;
    }
    $args = true === $deleted ? array($order_id, $attempt, true) : array($order_id, $attempt);
    $cron_args = array($order_id, $attempt, true === $deleted, true);
    if ( ! empty($registration) ) {
      $generation = $registration['generation'] ?? get_option(self::RETRY_GENERATION_OPTION);
      if ( ! is_string($generation) || '' === $generation ) {
        add_option(self::RETRY_GENERATION_OPTION, wp_generate_uuid4(), '', false);
        $generation = get_option(self::RETRY_GENERATION_OPTION);
        if ( ! is_string($generation) || '' === $generation ) {
          return false;
        }
      }
      $registration['generation'] = $generation;
      $args = array($order_id, $attempt, true === $deleted, false, $registration);
      $cron_args[] = $registration;
    }
    $when = time() + self::ORDER_RETRY_DELAYS[$attempt] * MINUTE_IN_SECONDS;
    if ( wp_next_scheduled(self::RETRY_ORDER_HOOK, $cron_args) ) {
      return true;
    }
    try {
      // Older Action Scheduler versions enforce uniqueness by hook and group, across all orders.
      if ( (function_exists('as_next_scheduled_action') && as_next_scheduled_action(self::RETRY_ORDER_HOOK, $args, self::GROUP))
        || (function_exists('as_schedule_single_action') && as_schedule_single_action($when, self::RETRY_ORDER_HOOK, $args, self::GROUP)) ) {
        return true;
      }
    } catch ( \Throwable $e ) {
      // WordPress persists a fallback event separately from Action Scheduler.
    }
    if ( wp_schedule_single_event($when, self::RETRY_ORDER_HOOK, $cron_args) ) {
      return true;
    }
    // A concurrent enqueue can win after the initial check.
    return (bool) wp_next_scheduled(self::RETRY_ORDER_HOOK, $cron_args);
  }

  private static function reconcile_links( $storage, $account_id, $order_id, $barcodes, $previous_barcodes, $registration_dates )
  {
    if ( empty($barcodes) ) {
      return empty($previous_barcodes) || $storage->delete_order($order_id);
    }
    $all_linked = true;
    foreach ( $barcodes as $barcode ) {
      if ( ! $storage->link($order_id, $barcode) ) {
        $all_linked = false;
        continue;
      }
      if ( null === $account_id || ! is_string($registration_dates[$barcode] ?? null) ) {
        continue;
      }
      $row = $storage->read($account_id, $barcode);
      if ( false === $row ) {
        $all_linked = false;
        continue;
      }
      if ( null === $row ) {
        $state = array('registered_locally' => true, 'shipment_status' => 'registered', 'events' => array(), 'registered_at' => $registration_dates[$barcode]);
        $transition = array(array(
          'barcode' => $barcode,
          'registration_order_id' => $order_id,
          'event_id' => 'local-' . substr(hash('sha256', $account_id . ':' . $order_id . ':' . $barcode), 0, 32),
          'before' => array('shipment_status' => '', 'warnings' => array('missing' => false, 'stopped' => false)),
          'after' => array('shipment_status' => 'registered', 'warnings' => array('missing' => false, 'stopped' => false)),
        ));
        $sync = null;
        if ( ! OmnivaLt_Tracking_Automations::queue_transitions($account_id, $transition, $sync) ) {
          $all_linked = false;
          continue;
        }
        if ( true !== $storage->write_result($account_id, $barcode, $state, null) ) {
          $all_linked = false;
          continue;
        }
      }
      $pending = $storage->pending($account_id, $barcode);
      if ( false === $pending || (! empty($pending) && true !== self::merge_stored_history($storage, $account_id, $barcode, $pending)) ) {
        $all_linked = false;
      }
    }
    $unlinked = $storage->unlink_replaced_barcodes($order_id, $previous_barcodes, $barcodes);
    return $all_linked && $unlinked;
  }

  public static function delete_order( $order_id )
  {
    $order_id = (int) $order_id;
    if ( $order_id < 1 ) {
      return;
    }
    try {
      if ( self::with_order_lock($order_id, function() use ($order_id) {
        return self::remove_order_links($order_id);
      }) ) {
        return;
      }
    } catch ( \Throwable $e ) {
      // The deletion hook runs after the order is gone.
    }
    self::schedule_order_retry($order_id, 0, true);
  }

  private static function remove_order_links( $order_id )
  {
    global $wpdb;
    $storage = self::storage();
    return $storage->exists() ? $storage->delete_order($order_id) : '' === $wpdb->last_error;
  }

  public static function delete_legacy_order( $order_id, $post )
  {
    if ( ! $post instanceof WP_Post || 'shop_order' !== $post->post_type || OmnivaLt_Wc::is_using_hpos() ) {
      return;
    }
    self::delete_order($order_id);
  }

  private static function merge_stored_history( $storage, $account, $barcode, $events )
  {
    for ( $attempt = 0; $attempt < 3; $attempt++ ) {
      $row = $storage->read($account, $barcode);
      if ( false === $row ) {
        return false;
      }
      $transitions = array();
      $state = self::state_with_events($row['state'] ?? array(), $events, $transitions);
      if ( false === $state ) {
        return false;
      }
      if ( ! empty($transitions) ) {
        foreach ( $transitions as &$transition ) {
          $transition['barcode'] = $barcode;
        }
        unset($transition);
        $sync = null;
        if ( ! OmnivaLt_Tracking_Automations::queue_transitions($account, $transitions, $sync) ) {
          return false;
        }
      }
      $result = $storage->write_result($account, $barcode, $state, null === $row ? null : $row['revision']);
      if ( null !== $result ) {
        return $result;
      }
      if ( null === $storage->has_link($barcode) ) {
        // The linked-pending scan can be stale. Leave its events in pending.
        return null;
      }
    }
    return false;
  }

  private static function save_page_state( $storage, $account, $barcode, $state, $revision )
  {
    $events = $state['events'];
    for ( $attempt = 0; $attempt < 3; $attempt++ ) {
      if ( $attempt > 0 ) {
        $row = $storage->read($account, $barcode);
        if ( ! is_array($row) ) {
          return $row;
        }
        $revision = $row['revision'];
        $state = self::state_with_normalized_events($row['state'], $events);
        if ( false === $state ) {
          return false;
        }
      }
      $result = $storage->write_result($account, $barcode, $state, $revision);
      if ( null !== $result ) {
        return $result;
      }
    }
    return null;
  }

  private static function state_with_events( $state, $events, &$transitions = null )
  {
    if ( null !== $transitions ) {
      $transitions = array();
    }
    if ( empty($events) ) {
      return $state;
    }
    $normalized_events = array();
    foreach ( $events as $event ) {
      $normalized = self::normalize_event($event);
      if ( false === $normalized ) {
        return false;
      }
      $normalized_events[] = $normalized;
    }
    return self::state_with_normalized_events($state, $normalized_events, $transitions);
  }

  private static function state_with_normalized_events( $state, $events, &$transitions = null )
  {
    $stored = $state['events'] ?? array();
    if ( ! is_array($stored) ) {
      return false;
    }
    $history = array();
    $new_event_ids = array();
    $base = $state['history_base'] ?? null;
    $base_id = self::event_id($base['event']['event_id'] ?? null);
    if ( null !== $base && (false === $base_id || ! is_string($base['shipment_status'] ?? null)) ) {
      return false;
    }
    foreach ( $stored as $event ) {
      if ( ! is_array($event) || ! isset($event['event_id'], $event['event_code'])
        || ! is_string($event['event_id']) || false === self::event_id($event['event_id'])
        || ! is_string($event['event_code']) || '' === $event['event_code'] ) {
        return false;
      }
      $history[$event['event_id']] = $event;
    }
    foreach ( $events as $event ) {
      if ( false !== $base_id && self::compare_ids($event['event_id'], $base_id) <= 0 ) {
        continue;
      }
      if ( ! isset($history[$event['event_id']]) ) {
        $history[$event['event_id']] = $event;
        $new_event_ids[$event['event_id']] = true;
      }
    }
    $history = array_values($history);
    usort($history, function( $left, $right ) {
      return self::compare_ids($left['event_id'], $right['event_id']);
    });

    // Replay in ID order so an older pending event can change the latest status and warnings.
    $summary = ! empty($state['registered_locally']) ? array('registered_locally' => true, 'shipment_status' => 'registered') : array();
    if ( null !== $base ) {
      $summary['shipment_status'] = $base['shipment_status'];
    }
    foreach ( $history as $event ) {
      $before = self::state_change_snapshot($summary);
      $summary = self::reduce_event($summary, $event['event_code']);
      $after = self::state_change_snapshot($summary);
      if ( null !== $transitions && isset($new_event_ids[$event['event_id']]) && $before !== $after ) {
        $transitions[] = array(
          'event_id' => $event['event_id'],
          'before' => $before,
          'after' => $after,
        );
      }
    }
    $summary['events'] = $history;
    if ( null !== $base ) {
      $summary['history_base'] = $base;
    }
    if ( ! empty($new_event_ids) ) {
      $summary['history_imported_at'] = time();
    } elseif ( isset($state['history_imported_at']) ) {
      $summary['history_imported_at'] = $state['history_imported_at'];
    }
    return $summary;
  }

  private static function state_change_snapshot( $state )
  {
    $warnings = isset($state['warnings']) && is_array($state['warnings']) ? $state['warnings'] : array();
    return array(
      'shipment_status' => isset($state['shipment_status']) && is_string($state['shipment_status']) ? $state['shipment_status'] : '',
      'warnings' => array(
        'missing' => ! empty($warnings['missing']),
        'stopped' => ! empty($warnings['stopped']),
      ),
    );
  }

  private static function normalize_event( $event )
  {
    if ( ! is_array($event) || ! isset($event['eventId'], $event['eventCode']) ) {
      return false;
    }
    $id = self::event_id($event['eventId']);
    if ( false === $id || ! is_string($event['eventCode']) || '' === $event['eventCode'] ) {
      return false;
    }
    $normalized = array(
      'event_id' => $id,
      'event_code' => $event['eventCode'],
      'event_date' => isset($event['eventDate']) && is_string($event['eventDate']) ? $event['eventDate'] : '',
      'location_name' => isset($event['location']['locationName']) && is_string($event['location']['locationName']) ? $event['location']['locationName'] : '',
    );
    if ( ! self::is_known_event_code($event['eventCode']) ) {
      $normalized['event_name'] = isset($event['eventName']) && is_string($event['eventName']) ? $event['eventName'] : '';
    }
    return $normalized;
  }

  private static function event_catalog(): array
  {
    // Resolve translations only when displaying an event in the current locale.
    static $labels = null;
    if ( null === $labels ) {
      $labels = array(
        'CARGO_SHIPMENT_ARRIVED_TO_CUSTOMS_CLEARANCE_HUB' => static fn() => __('Shipment arrived to custom clearance hub', 'omnivalt'),
        'CARGO_SHIPMENT_ARRIVED_TO_TRANSIT_HUB' => static fn() => __('Shipment arrived to transit hub', 'omnivalt'),
        'CARGO_SHIPMENT_ARRIVING_TO_DESTINATION_COUNTRY' => static fn() => __('Shipment arriving to destination country', 'omnivalt'),
        'CARGO_SHIPMENT_DEPARTED_FROM_TRANSIT_HUB' => static fn() => __('Shipment has left the transit hub and is moving forward', 'omnivalt'),
        'CARGO_SHIPMENT_HANDED_TO_LAST_MILE' => static fn() => __('Shipment handed over to last mile', 'omnivalt'),
        'CARGO_SHIPMENT_HANDOVER_FROM_LINEHAUL_EVENT' => static fn() => __('Shipment handover from linehaul', 'omnivalt'),
        'CARGO_SHIPMENT_IN_TRANSIT_TO_DESTINATION_COUNTRY' => static fn() => __('Shipment in transit to destination country', 'omnivalt'),
        'CARGO_SHIPMENT_NOT_ARRIVED_IN_BAG_EVENT' => static fn() => __('Shipment not arrived in bag', 'omnivalt'),
        'TRT_COURIER_CALLED_TO_RECEIVER' => static fn() => __('Courier has reached out to the recipient for delivery', 'omnivalt'),
        'TRT_COURIER_PRE_DELIVERY_RECIPIENT_NOTIFICATION' => static fn() => __('A notification of courier arrival has been sent', 'omnivalt'),
        'TRT_SHIPMENT_ARRIVAL_CUSTOMS_NOTIFICATION' => static fn() => __('A notification of shipment arrival to customs has been sent', 'omnivalt'),
        'TRT_SHIPMENT_ARRIVAL_PM_NOTIFICATION' => static fn() => __('A notification of shipment arrival has been sent', 'omnivalt'),
        'TRT_SHIPMENT_ARRIVAL_PO_NOTIFICATION' => static fn() => __('Notification of shipment arrival has been sent', 'omnivalt'),
        'TRT_SHIPMENT_ARRIVED_TO_FINAL_PO' => static fn() => __('Shipment is ready for pickup at the post office', 'omnivalt'),
        'TRT_SHIPMENT_ARRIVED_TO_PO' => static fn() => __('Shipment has arrived at a postal facility for further processing', 'omnivalt'),
        'TRT_SHIPMENT_CANCELLED' => static fn() => __('Shipment has been cancelled', 'omnivalt'),
        'TRT_SHIPMENT_CD_ADD_PAYMENT_NOTIFICATION' => static fn() => __('A notification of additional payment for customs declaration has been sent', 'omnivalt'),
        'TRT_SHIPMENT_CD_ADD_PAYMENT_REMINDER_NOTIFICATION' => static fn() => __('Reminder of additional payment for a customs declaration', 'omnivalt'),
        'TRT_SHIPMENT_CD_REMINDER_NOTIFICATION' => static fn() => __('Customs notification has been resent', 'omnivalt'),
        'TRT_SHIPMENT_COURIER_DELIVERY_CANCELLED' => static fn() => __('Courier delivery has been cancelled', 'omnivalt'),
        'TRT_SHIPMENT_COURIER_DELIVERY_STARTED' => static fn() => __('The shipment has been handed over to the courier', 'omnivalt'),
        'TRT_SHIPMENT_DECLARATION_CANCELLED' => static fn() => __('Shipment declaration has been cancelled', 'omnivalt'),
        'TRT_SHIPMENT_DELIVERED' => static fn() => __('Shipment delivered', 'omnivalt'),
        'TRT_SHIPMENT_DELIVERY_PARTNER_BARCODE_ASSIGNED' => static fn() => __('Delivery partner barcode assigned to shipment', 'omnivalt'),
        'TRT_SHIPMENT_DEPARTED_FROM_PM' => static fn() => __('Shipment departed from parcel machine', 'omnivalt'),
        'TRT_SHIPMENT_DOC_RETURN_SENDER' => static fn() => __('Shipment document returned to sender', 'omnivalt'),
        'TRT_SHIPMENT_EDA' => static fn() => __('Held at inward Office of Exchange', 'omnivalt'),
        'TRT_SHIPMENT_EDB' => static fn() => __('Shipment is under customs review', 'omnivalt'),
        'TRT_SHIPMENT_EDC' => static fn() => __('Shipment released from the customs and is moving forward', 'omnivalt'),
        'TRT_SHIPMENT_EDD' => static fn() => __('Shipment is being processed at sorting center', 'omnivalt'),
        'TRT_SHIPMENT_EDE' => static fn() => __('Item out of sorting centre', 'omnivalt'),
        'TRT_SHIPMENT_EDF' => static fn() => __('Shipment is on hold at the delivery depot', 'omnivalt'),
        'TRT_SHIPMENT_EDG' => static fn() => __('Shipment is on its way for final delivery', 'omnivalt'),
        'TRT_SHIPMENT_EDH' => static fn() => __('Shipment is ready for pickup at the post office', 'omnivalt'),
        'TRT_SHIPMENT_EDX' => static fn() => __('Import process terminated', 'omnivalt'),
        'TRT_SHIPMENT_EMA' => static fn() => __('Shipment has been posted by the sender or collected by the postal service', 'omnivalt'),
        'TRT_SHIPMENT_EMB' => static fn() => __('Arrival at outward Office of Exchange', 'omnivalt'),
        'TRT_SHIPMENT_EMC' => static fn() => __('Shipment is on the way to the destination country', 'omnivalt'),
        'TRT_SHIPMENT_EMD' => static fn() => __('Arrival to destination country', 'omnivalt'),
        'TRT_SHIPMENT_EME' => static fn() => __('Shipment is being held by customs for further inspection', 'omnivalt'),
        'TRT_SHIPMENT_EMF' => static fn() => __('Departure from inward Office of Exchange', 'omnivalt'),
        'TRT_SHIPMENT_EMG' => static fn() => __('Shipment has reached the postal facility for further sorting', 'omnivalt'),
        'TRT_SHIPMENT_EMH' => static fn() => __('Delivery attempt failed', 'omnivalt'),
        'TRT_SHIPMENT_EMI' => static fn() => __('Shipment delivered', 'omnivalt'),
        'TRT_SHIPMENT_EMJ' => static fn() => __('Shipment has reached the transit processing center', 'omnivalt'),
        'TRT_SHIPMENT_EXX' => static fn() => __('Export cancellation', 'omnivalt'),
        'TRT_SHIPMENT_FAILED_DELIVERY_ATTEMPT' => static fn() => __('Delivery attempt made', 'omnivalt'),
        'TRT_SHIPMENT_HANDOVER_TO_PM' => static fn() => __('Sender has placed the shipment in the parcel machine', 'omnivalt'),
        'TRT_SHIPMENT_HANDOVER_TO_PO' => static fn() => __('Shipment has been handed over to the post office for processing', 'omnivalt'),
        'TRT_SHIPMENT_MEASURED' => static fn() => __('Shipment measured', 'omnivalt'),
        'TRT_SHIPMENT_MISSING_IN_PM' => static fn() => __('Shipment is missing from the parcel machine, please check with support', 'omnivalt'),
        'TRT_SHIPMENT_MOVEMENT_RESTORED' => static fn() => __('Shipment movement restored', 'omnivalt'),
        'TRT_SHIPMENT_MOVEMENT_STOPPED' => static fn() => __('Shipment movement stopped', 'omnivalt'),
        'TRT_SHIPMENT_PICKED_UP_BY_COURIER' => static fn() => __('The courier has picked up the shipment', 'omnivalt'),
        'TRT_SHIPMENT_PREDECLARED_MISSING' => static fn() => __('Predeclared shipment is missing', 'omnivalt'),
        'TRT_SHIPMENT_RECIPIENT_CONTACT_UPDATED' => static fn() => __('Recipient contact details updated', 'omnivalt'),
        'TRT_SHIPMENT_RECIPIENT_NOTIFICATION_EVENT' => static fn() => __('Recipient has been notified', 'omnivalt'),
        'TRT_SHIPMENT_REDIRECTION' => static fn() => __('Shipment has been redirected to a different location', 'omnivalt'),
        'TRT_SHIPMENT_REGISTERED' => static fn() => __('Shipment registered. Shipment has not been handed over to Omniva', 'omnivalt'),
        'TRT_SHIPMENT_REGISTERED_IN_OMNIVA' => static fn() => __('Shipment registered', 'omnivalt'),
        'TRT_SHIPMENT_RELEASED_FROM_CUSTOMS' => static fn() => __('Shipment released from the customs and is on the way', 'omnivalt'),
        'TRT_SHIPMENT_REMINDER_PM_NOTIFICATION' => static fn() => __('A notification of shipment arrival has been resent', 'omnivalt'),
        'TRT_SHIPMENT_REMINDER_PO_NOTIFICATION' => static fn() => __('A notification of shipment arrival has been resent', 'omnivalt'),
        'TRT_SHIPMENT_RETURN' => static fn() => __('Shipment is being returned to the sender', 'omnivalt'),
        'TRT_SHIPMENT_RETURN_CANCELLED' => static fn() => __('Shipment return has been cancelled', 'omnivalt'),
        'TRT_SHIPMENT_RETURNED_BY_CUSTOMER' => static fn() => __('Shipment is being returned via Omniva', 'omnivalt'),
        'TRT_SHIPMENT_STORED_IN_PM' => static fn() => __('Shipment is ready for collection from the parcel machine', 'omnivalt'),
        'TRT_SHIPMENT_TAKEN_TO_CUSTOMS' => static fn() => __('Shipment has been sent for customs clearance', 'omnivalt'),
      );
    }
    return $labels;
  }

  public static function is_known_event_code( string $code ): bool
  {
    return isset(self::event_catalog()[$code]);
  }

  public static function event_label( $code ): ?string
  {
    if ( ! is_string($code) ) {
      return null;
    }
    $translate = self::event_catalog()[$code] ?? null;
    return null === $translate ? null : $translate();
  }

  private static function reduce_event( $state, $code )
  {
    $status = $state['shipment_status'] ?? '';
    if ( ! isset($state['warnings']) || ! is_array($state['warnings']) ) {
      $state['warnings'] = array();
    }

    if ( in_array($code, array('TRT_SHIPMENT_PICKED_UP_BY_COURIER', 'TRT_SHIPMENT_DEPARTED_FROM_PM', 'TRT_SHIPMENT_ARRIVED_TO_PO', 'TRT_SHIPMENT_COURIER_DELIVERY_STARTED'), true) ) {
      unset($state['warnings']['missing']);
    }

    if ( in_array($code, array('TRT_SHIPMENT_RETURN', 'TRT_SHIPMENT_RETURNED_BY_CUSTOMER'), true) ) {
      if ( empty($state['returning']) ) {
        $restorable_statuses = array('registered', 'processing', 'parcel_machine', 'post_office', 'pickup', 'delivered');
        $state['status_before_return'] = in_array($status, $restorable_statuses, true) ? $status : 'processing';
      }
      $state['returning'] = true;
      $state['shipment_status'] = 'returning';
      $state['warnings'] = array();
    } elseif ( in_array($code, array('TRT_SHIPMENT_DELIVERED', 'TRT_SHIPMENT_EMI'), true) ) {
      // Multiple delivery scans can confirm the same completed return.
      $state['shipment_status'] = ! empty($state['returning']) || 'returned' === $status ? 'returned' : 'delivered';
      unset($state['returning'], $state['status_before_return']);
      $state['warnings'] = array();
    } elseif ( 'TRT_SHIPMENT_RETURN_CANCELLED' === $code ) {
      if ( ! empty($state['returning']) ) {
        $state['shipment_status'] = $state['status_before_return'] ?? 'processing';
        unset($state['returning'], $state['status_before_return']);
        $state['warnings'] = array();
      } elseif ( '' === $status ) {
        $state['shipment_status'] = 'processing';
      }
    } elseif ( 'TRT_SHIPMENT_CANCELLED' === $code ) {
      $state['shipment_status'] = 'cancelled';
      unset($state['returning'], $state['status_before_return']);
      $state['warnings'] = array();
    } elseif ( 'TRT_SHIPMENT_MOVEMENT_STOPPED' === $code ) {
      if ( empty($state['shipment_status']) ) { $state['shipment_status'] = 'processing'; }
      $state['warnings']['stopped'] = true;
    } elseif ( 'TRT_SHIPMENT_MOVEMENT_RESTORED' === $code ) {
      unset($state['warnings']['stopped']);
    } elseif ( 'TRT_SHIPMENT_MISSING_IN_PM' === $code ) {
      if ( empty($state['shipment_status']) ) { $state['shipment_status'] = 'processing'; }
      $state['warnings']['missing'] = true;
    } elseif ( ! empty($state['returning']) || 'returned' === $status ) {
      // Later movement scans do not undo an active or completed return.
    } elseif ( 'TRT_SHIPMENT_REGISTERED' === $code ) {
      $state['shipment_status'] = 'registered';
    } elseif ( 'TRT_SHIPMENT_STORED_IN_PM' === $code ) {
      $state['shipment_status'] = 'parcel_machine';
      unset($state['warnings']['missing']);
    } elseif ( 'TRT_SHIPMENT_ARRIVED_TO_FINAL_PO' === $code ) {
      $state['shipment_status'] = 'post_office';
      unset($state['warnings']['missing']);
    } elseif ( 'TRT_SHIPMENT_EDH' === $code ) {
      $state['shipment_status'] = 'pickup';
      unset($state['warnings']['missing']);
    } elseif ( in_array($code, array(
      'TRT_SHIPMENT_HANDOVER_TO_PM', 'TRT_SHIPMENT_PICKED_UP_BY_COURIER',
      'TRT_SHIPMENT_HANDOVER_TO_PO', 'TRT_SHIPMENT_DEPARTED_FROM_PM',
      'TRT_SHIPMENT_ARRIVED_TO_PO', 'TRT_SHIPMENT_COURIER_DELIVERY_STARTED',
      'TRT_SHIPMENT_REGISTERED_IN_OMNIVA',
      'TRT_SHIPMENT_EDA', 'TRT_SHIPMENT_EDB', 'TRT_SHIPMENT_EDC',
      'TRT_SHIPMENT_EDD', 'TRT_SHIPMENT_EDF', 'TRT_SHIPMENT_EDG',
      'TRT_SHIPMENT_EMA', 'TRT_SHIPMENT_EMB', 'TRT_SHIPMENT_EMC',
      'TRT_SHIPMENT_EMD', 'TRT_SHIPMENT_EMF', 'TRT_SHIPMENT_EMG',
      'TRT_SHIPMENT_EMJ',
    ), true) ) {
      $state['shipment_status'] = 'processing';
      unset($state['warnings']['missing']);
    }
    return $state;
  }

  public static function event_id( $value )
  {
    if ( ! is_string($value) && ! is_int($value) ) {
      return false;
    }
    $value = (string) $value;
    if ( ! preg_match('/^[0-9]{1,32}$/D', $value) ) {
      return false;
    }
    $value = ltrim($value, '0');
    return '' === $value ? '0' : $value;
  }

  public static function compare_ids( $left, $right )
  {
    if ( strlen($left) !== strlen($right) ) {
      return strlen($left) < strlen($right) ? -1 : 1;
    }
    return strcmp($left, $right);
  }


  public static function process_page( $events, $load_state, $save_state, $save_cursor, $save_unmatched = null, $on_transitions = null )
  {
    if ( ! is_array($events) || ! is_callable($load_state) || ! is_callable($save_state) || ! is_callable($save_cursor)
      || (null !== $on_transitions && ! is_callable($on_transitions)) ) {
      return false;
    }
    $states = array();
    $by_barcode = array();
    $previous = false;
    foreach ( $events as $event ) {
      $id = self::event_id(is_array($event) ? ($event['eventId'] ?? null) : null);
      if ( false === $id ) {
        continue;
      }
      if ( false !== $previous && self::compare_ids($id, $previous) <= 0 ) {
        return false;
      }
      // A usable ID can advance the cursor even when its shipment data is malformed.
      $previous = $id;
      $barcode = OmnivaLt_Tracking_Storage::normalize_barcode($event['shipmentBarcode'] ?? null);
      if ( false === $barcode || ! isset($event['eventCode']) || ! is_string($event['eventCode']) || '' === trim($event['eventCode']) ) {
        continue;
      }
      if ( ! array_key_exists($barcode, $states) ) {
        // Null means the barcode is not owned by this shop; false indicates failure.
        $state = call_user_func($load_state, $barcode);
        if ( false === $state || ( null !== $state && ! is_array($state) ) ) {
          return false;
        }
        $states[$barcode] = $state;
      }
      if ( null !== $states[$barcode] ) {
        $by_barcode[$barcode][] = $event;
      } elseif ( null !== $save_unmatched && ( ! is_callable($save_unmatched) || true !== call_user_func($save_unmatched, $event) ) ) {
        return false;
      }
    }

    $next_states = array();
    $state_transitions = array();
    foreach ( $by_barcode as $barcode => $shipment_events ) {
      $transitions = array();
      $state = self::state_with_events($states[$barcode], $shipment_events, $transitions);
      if ( false === $state ) {
        return false;
      }
      $next_states[$barcode] = $state;
      foreach ( $transitions as $transition ) {
        $transition['barcode'] = (string) $barcode;
        $state_transitions[] = $transition;
      }
    }
    if ( ! empty($state_transitions) ) {
      usort($state_transitions, function( $left, $right ) {
        $event_order = self::compare_ids($left['event_id'], $right['event_id']);
        return 0 !== $event_order ? $event_order : strcmp($left['barcode'], $right['barcode']);
      });
      if ( null !== $on_transitions && true !== call_user_func($on_transitions, $state_transitions) ) {
        return false;
      }
    }
    foreach ( $next_states as $barcode => $state ) {
      if ( true !== call_user_func($save_state, (string) $barcode, $state) ) {
        return false;
      }
    }
    return empty($events) || (false !== $previous && true === call_user_func($save_cursor, $previous));
  }
}
