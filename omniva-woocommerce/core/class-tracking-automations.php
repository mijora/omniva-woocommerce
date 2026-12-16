<?php
class OmnivaLt_Tracking_Automations
{
  const ACTIONS_KEY = 'tracking_actions';
  const ALERT_BATCHES_KEY = 'tracking_alert_batches';
  const ALERTS_HOOK = 'omnivalt_tracking_send_alerts';
  private const PROTECTED_ORDER_STATUSES = array('cancelled', 'refunded', 'failed');
  private const STATUS_RETRY_DELAYS = array(300, 1800, 7200);
  private const STATUS_ACTION_LIMIT = 50;
  private const STATUS_TIME_BUDGET = 20.0;
  private const STATUS_CURSOR_KEY = 'tracking_status_next_action';
  private const ALERT_RETRY_DELAYS = array(300, 1800, 7200, 21600);
  private const ALERT_SEND_LIMIT = 10;
  private const ALERT_TIME_BUDGET = 20;
  private const QUEUE_TTL = 14 * DAY_IN_SECONDS;

  public static function alerts_enabled( $settings )
  {
    if ( ! is_array($settings) ) {
      return false;
    }
    if ( array_key_exists('tracking_alerts_enabled', $settings) ) {
      return 'yes' === $settings['tracking_alerts_enabled'];
    }

    // Preserve existing alert selections until the master switch is saved.
    return 'yes' === ($settings['tracking_alert_returning'] ?? null)
      || 'yes' === ($settings['tracking_alert_missing'] ?? null)
      || 'yes' === ($settings['tracking_alert_stopped'] ?? null);
  }

  public static function default_rules()
  {
    $rules = array();
    foreach ( array_keys(OmnivaLt_Tracking_Sync::status_labels()) as $status ) {
      $rules[$status] = array('target' => '', 'scope' => 'delivered' === $status ? 'all' : 'any');
    }
    return $rules;
  }

  public static function registered_status_rule( $settings )
  {
    if ( ! is_array($settings) || 'yes' !== ($settings['tracking_auto_status_enabled'] ?? null) ) {
      return null;
    }
    $rules = self::normalize_rules($settings['tracking_status_rules'] ?? array());
    return '' === $rules['registered']['target'] ? null : $rules['registered'];
  }

  public static function normalize_rules( $value )
  {
    if ( is_string($value) ) {
      $decoded = json_decode($value, true);
      $value = is_array($decoded) ? $decoded : array();
    }
    if ( ! is_array($value) ) {
      $value = array();
    }

    $order_statuses = OmnivaLt_Wc_Order::get_all_statuses();
    $rules = self::default_rules();
    foreach ( $rules as $status => $default_rule ) {
      if ( ! isset($value[$status]) || ! is_array($value[$status]) ) {
        continue;
      }
      $rule = $value[$status];
      $target = isset($rule['target']) && is_string($rule['target']) ? sanitize_key($rule['target']) : '';
      $scope = isset($rule['scope']) && is_string($rule['scope']) ? sanitize_key($rule['scope']) : $default_rule['scope'];
      if ( '' !== $target && ! isset($order_statuses[$target]) ) {
        $target = '';
      }
      if ( ! in_array($scope, array('any', 'all'), true) ) {
        $scope = $default_rule['scope'];
      }
      $rules[$status] = array('target' => $target, 'scope' => $scope);
    }
    return $rules;
  }

  /** Queue actions before the corresponding tracking state is committed. */
  public static function queue_transitions( $account_id, $transitions, &$sync = null )
  {
    if ( ! is_string($account_id) || 1 !== preg_match('/^[a-f0-9]{64}$/D', $account_id) || ! is_array($transitions) ) {
      return false;
    }
    $settings = OmnivaLt_Core::get_settings();
    $settings = is_array($settings) ? $settings : array();
    $auto_enabled = isset($settings['tracking_auto_status_enabled']) && 'yes' === $settings['tracking_auto_status_enabled'];
    $alerts_enabled = self::alerts_enabled($settings);
    $rules = self::normalize_rules(isset($settings['tracking_status_rules']) ? $settings['tracking_status_rules'] : self::default_rules());
    $storage = OmnivaLt_Tracking_Sync::storage();
    $queued = array();
    $now = time();

    foreach ( $transitions as $transition ) {
      if ( ! is_array($transition) ) {
        continue;
      }
      $barcode = OmnivaLt_Tracking_Storage::normalize_barcode($transition['barcode'] ?? null);
      $event_id_value = $transition['event_id'] ?? null;
      $event_id = OmnivaLt_Tracking_Sync::event_id($event_id_value);
      $local_registration = false === $event_id && is_string($event_id_value) && 1 === preg_match('/^local-[a-f0-9]{32}$/D', $event_id_value);
      if ( $local_registration ) {
        $event_id = $event_id_value;
      }
      $before = isset($transition['before']) && is_array($transition['before']) ? $transition['before'] : array();
      $after = isset($transition['after']) && is_array($transition['after']) ? $transition['after'] : array();
      if ( false === $barcode || false === $event_id ) {
        continue;
      }

      $before_status = isset($before['shipment_status']) && is_string($before['shipment_status']) ? $before['shipment_status'] : '';
      $after_status = isset($after['shipment_status']) && is_string($after['shipment_status']) ? $after['shipment_status'] : '';
      $status_action = null;
      if ( $auto_enabled && $after_status !== $before_status && isset($rules[$after_status]) && '' !== $rules[$after_status]['target'] ) {
        $status_action = array(
          'source' => $after_status,
          'target' => $rules[$after_status]['target'],
          'scope' => $rules[$after_status]['scope'],
        );
      }

      $alert_types = $alerts_enabled ? self::transition_alerts($settings, $before, $after) : array();
      if ( null === $status_action && empty($alert_types) ) {
        continue;
      }

      $order_ids = $storage->order_ids_for_barcode($barcode);
      if ( false === $order_ids ) {
        return false;
      }
      foreach ( $order_ids as $order_id ) {
        $order_id = (int) $order_id;
        if ( $order_id < 1 || ($local_registration && $order_id !== ($transition['registration_order_id'] ?? null)) ) {
          continue;
        }
        $identity = array($order_id, $barcode, $event_id, $status_action, $alert_types);
        $action_key = hash('sha256', wp_json_encode($identity));
        $queued[$action_key] = array(
          'order_id' => $order_id,
          'barcode' => $barcode,
          'event_id' => $event_id,
          'queued_at' => $now,
          'status_action' => $status_action,
          'status_done' => null === $status_action,
          'alerts' => $alert_types,
          'alerts_queued' => empty($alert_types),
          'alerts_done' => empty($alert_types),
        );
      }
    }

    if ( empty($queued) ) {
      return true;
    }
    $state = OmnivaLt_Tracking_Sync::update_state($account_id, function( $state ) use ( $queued ) {
      if ( ! isset($state[self::ACTIONS_KEY]) || ! is_array($state[self::ACTIONS_KEY]) ) {
        $state[self::ACTIONS_KEY] = array();
      }
      foreach ( $queued as $action_key => $action ) {
        if ( ! isset($state[self::ACTIONS_KEY][$action_key]) ) {
          $state[self::ACTIONS_KEY][$action_key] = $action;
        }
      }
      return $state;
    });
    if ( false === $state ) {
      return false;
    }
    $sync = $state;
    return true;
  }

  /** @param array{remaining: int, seconds: float, has_more: bool, made_progress: bool}|null $budget Shared between passes of the same sync. */
  public static function process_pending_status_actions(
    $storage, $account_id, &$sync, ?int $registration_order_id = null, array $registration_barcodes = array(), ?array &$budget = null
  )
  {
    if ( ! $storage instanceof OmnivaLt_Tracking_Storage || ! is_string($account_id) || ! is_array($sync) ) {
      return false;
    }
    if ( empty($sync[self::ACTIONS_KEY]) || ! is_array($sync[self::ACTIONS_KEY]) ) {
      return true;
    }

    $budget = $budget ?? array(
      'remaining' => self::STATUS_ACTION_LIMIT,
      'seconds' => self::STATUS_TIME_BUDGET,
      'has_more' => false,
      'made_progress' => false,
    );
    $deadline = microtime(true) + $budget['seconds'];
    $settings = OmnivaLt_Core::get_settings();
    $auto_enabled = is_array($settings) && isset($settings['tracking_auto_status_enabled']) && 'yes' === $settings['tracking_auto_status_enabled'];
    $registered_rule = self::registered_status_rule($settings);
    $order_statuses = OmnivaLt_Wc_Order::get_all_statuses();
    $tracking_labels = OmnivaLt_Tracking_Sync::status_labels();
    $now = time();
    $updates = array();
    $registration_outcomes = array();
    $registration_failures = array();
    $available = true;
    $cursor = null === $registration_order_id ? ($sync[self::STATUS_CURSOR_KEY] ?? null) : null;
    $next_action = null;

    foreach ( self::status_action_order($sync[self::ACTIONS_KEY], $cursor) as $action_key => $action ) {
      if ( ! is_array($action) ) {
        continue;
      }
      if ( null !== $registration_order_id && (
        $registration_order_id !== (int) ($action['order_id'] ?? 0)
        || ! in_array($action['barcode'] ?? null, $registration_barcodes, true)
        || ! self::is_local_registered_action($action)
      ) ) {
        continue;
      }
      if ( self::queue_entry_expired($action, $now) ) {
        $updates[$action_key] = array('status_done' => true, 'alerts_done' => true);
        continue;
      }
      if ( ! empty($action['status_done']) || empty($action['status_action']) || ! is_array($action['status_action']) ) {
        continue;
      }
      if ( isset($action['status_retry_at']) && (int) $action['status_retry_at'] > $now ) {
        continue;
      }
      $outcome = 'done';
      if ( $auto_enabled ) {
        if ( $budget['remaining'] <= 0 || microtime(true) >= $deadline ) {
          $budget['has_more'] = true;
          $next_action = $action_key;
          break;
        }
        --$budget['remaining'];
        $outcome = self::run_status_action(
          $storage, $account_id, $action, $order_statuses, $tracking_labels, $registered_rule, $registration_outcomes
        );
      }
      if ( false === $outcome ) {
        // Tracking or order storage is unavailable; keep the progress made before this action.
        $available = false;
        break;
      }
      if ( 'done' === $outcome ) {
        $updates[$action_key] = array('status_done' => true);
      } elseif ( 'retry' === $outcome ) {
        $updates[$action_key] = self::status_retry_update($action, $now);
        if ( ! empty($updates[$action_key]['status_done']) ) {
          if ( self::is_local_registered_action($action) ) {
            $registration_failures[(int) $action['order_id']] = $action;
          } else {
            self::add_status_failure_note($action, $order_statuses);
          }
        }
      }
    }

    $write_cursor = null === $registration_order_id && $available && $cursor !== $next_action;
    if ( ! empty($updates) || $write_cursor ) {
      $made_progress = ! empty($updates);
      $failure_notes = self::prepare_registration_failure_notes($sync[self::ACTIONS_KEY], $registration_failures, $updates);
      $state = self::apply_action_updates($account_id, $updates, $write_cursor, $next_action);
      if ( false === $state ) {
        $budget['seconds'] = max(0.0, $deadline - microtime(true));
        return false;
      }
      $sync = $state;
      $budget['made_progress'] = $budget['made_progress'] || $made_progress;
      foreach ( $failure_notes as $action ) {
        self::add_status_failure_note($action, $order_statuses);
      }
    }
    $budget['seconds'] = max(0.0, $deadline - microtime(true));
    return $available;
  }

  /** Resume at the first deferred action, then visit the earlier entries without reordering alerts. */
  private static function status_action_order( $actions, $cursor )
  {
    $resume = is_string($cursor) && isset($actions[$cursor]);
    $skipping = $resume;
    foreach ( $actions as $key => $action ) {
      if ( $cursor === $key ) {
        $skipping = false;
      }
      if ( ! $skipping ) {
        yield $key => $action;
      }
    }
    if ( $resume ) {
      foreach ( $actions as $key => $action ) {
        if ( $cursor === $key ) {
          break;
        }
        yield $key => $action;
      }
    }
  }

  /** @return string|false done, retry, or wait; false when tracking or order storage is unavailable. */
  private static function run_status_action( $storage, $account_id, $action, $order_statuses, $tracking_labels, $registered_rule, &$registration_outcomes )
  {
    global $wpdb;
    $order_id = isset($action['order_id']) ? (int) $action['order_id'] : 0;
    $barcode = OmnivaLt_Tracking_Storage::normalize_barcode($action['barcode'] ?? null);
    $event_id = isset($action['event_id']) && is_string($action['event_id']) ? $action['event_id'] : '';
    $rule = $action['status_action'];
    $source = isset($rule['source']) && is_string($rule['source']) ? sanitize_key($rule['source']) : '';
    $target = isset($rule['target']) && is_string($rule['target']) ? sanitize_key($rule['target']) : '';
    $scope = isset($rule['scope']) && is_string($rule['scope']) ? sanitize_key($rule['scope']) : '';
    if ( $order_id < 1 || false === $barcode || ! self::is_transition_event_id($event_id)
      || ! isset($tracking_labels[$source]) || ! isset($order_statuses[$target]) || ! in_array($scope, array('any', 'all'), true) ) {
      return 'done';
    }
    // A queued Registered action must still match the rule that takes priority over the label setting.
    if ( 'registered' === $source && array('target' => $target, 'scope' => $scope) !== $registered_rule ) {
      return 'done';
    }

    $barcodes = $storage->order_barcodes($order_id);
    if ( false === $barcodes ) {
      return false;
    }
    $local_registration = 'registered' === $source && 0 === strpos($event_id, 'local-');
    if ( $local_registration ) {
      // Regeneration replaces the order metadata before the tracking index can be reconciled.
      $current_barcodes = array_map(array('OmnivaLt_Tracking_Storage', 'normalize_barcode'), (array) OmnivaLt_Omniva_Order::get_barcodes($order_id));
      if ( '' !== $wpdb->last_error ) {
        return false;
      }
      if ( ! in_array($barcode, $current_barcodes, true) ) {
        return 'done';
      }
      if ( in_array(false, $current_barcodes, true) || array_diff($current_barcodes, $barcodes) ) {
        return 'wait';
      }
      $barcodes = $current_barcodes;
    } elseif ( empty($barcodes) ) {
      return 'done';
    }

    $all_match = true;
    $any_match = false;
    $missing_state = false;
    $trigger_barcode_linked = false;
    $trigger_transition_committed = false;
    $trigger_event_code = null;
    foreach ( $barcodes as $linked_barcode ) {
      $linked_barcode = OmnivaLt_Tracking_Storage::normalize_barcode($linked_barcode);
      if ( false === $linked_barcode ) {
        $all_match = false;
        continue;
      }
      $row = $storage->read($account_id, $linked_barcode);
      if ( false === $row ) {
        // A malformed state row affects only this action; a database error affects every action.
        return '' !== $wpdb->last_error ? false : 'retry';
      }
      if ( $linked_barcode === $barcode ) {
        $trigger_barcode_linked = true;
        if ( is_array($row) ) {
          // Local actions come from a saved label registration. Its state row may have been created by OMX.
          $trigger_transition_committed = $local_registration
            || self::transition_is_committed($row['state'] ?? array(), $event_id, $trigger_event_code);
        }
      }
      $current_tracking_status = null === $row ? '' : (string) $row['shipment_status'];
      $missing_state = $missing_state || null === $row;
      $matches = $current_tracking_status === $source;
      $any_match = $any_match || $matches;
      $all_match = $all_match && $matches;
    }

    if ( ! $trigger_barcode_linked ) {
      return 'done';
    }
    if ( ! $trigger_transition_committed ) {
      // The action is queued before the state write so a failed write can be retried safely.
      return 'wait';
    }
    // Discard actions created under the old return-event mapping before they can change an order.
    if ( ('cancelled' === $source && 'TRT_SHIPMENT_RETURN_CANCELLED' === $trigger_event_code)
      || ('returned' === $source && 'TRT_SHIPMENT_RETURNED_BY_CUSTOMER' === $trigger_event_code) ) {
      return 'done';
    }

    $condition_met = 'all' === $scope ? $all_match : $any_match;
    if ( ! $condition_met ) {
      return $local_registration && $missing_state ? 'wait' : 'done';
    }
    if ( $local_registration && isset($registration_outcomes[$order_id]) ) {
      return $registration_outcomes[$order_id];
    }

    $target_slug = 0 === strpos($target, 'wc-') ? substr($target, 3) : $target;
    $target_label = isset($order_statuses[$target]) ? wp_strip_all_tags($order_statuses[$target]) : $target_slug;
    $source_label = wp_strip_all_tags($tracking_labels[$source]);
    $note = sprintf(
      __('Omniva tracking changed the order status to %1$s when shipment %2$s reached %3$s.', 'omnivalt'),
      $target_label,
      $barcode,
      $source_label
    );
    $result = OmnivaLt_Wc_Order::update_status_unless($order_id, $target, self::PROTECTED_ORDER_STATUSES, sanitize_text_field($note));
    if ( 'missing' === $result ) {
      return '' !== $wpdb->last_error ? false : 'done';
    }
    // A different status after a successful update was set by another actor and is respected.
    $outcome = 'failed' === $result ? 'retry' : 'done';
    if ( $local_registration ) {
      $registration_outcomes[$order_id] = $outcome;
    }
    return $outcome;
  }

  private static function status_retry_update( $action, $now )
  {
    $attempts = max(0, (int) ($action['status_attempts'] ?? 0)) + 1;
    if ( isset(self::STATUS_RETRY_DELAYS[$attempts - 1]) ) {
      return array('status_attempts' => $attempts, 'status_retry_at' => $now + self::STATUS_RETRY_DELAYS[$attempts - 1]);
    }
    return array('status_done' => true, 'status_attempts' => $attempts);
  }

  private static function add_status_failure_note( $action, $order_statuses )
  {
    $order_id = isset($action['order_id']) ? (int) $action['order_id'] : 0;
    $target = isset($action['status_action']['target']) && is_string($action['status_action']['target']) ? sanitize_key($action['status_action']['target']) : '';
    if ( $order_id > 0 && isset($order_statuses[$target]) ) {
      OmnivaLt_Wc_Order::add_note($order_id, sprintf(
        __('Omniva tracking could not change the order status to %s. Change it manually if needed.', 'omnivalt'),
        wp_strip_all_tags($order_statuses[$target])
      ));
    }
  }

  private static function is_local_registered_action( $action )
  {
    $event_id = $action['event_id'] ?? null;
    return 'registered' === ($action['status_action']['source'] ?? null) && is_string($event_id) && 0 === strpos($event_id, 'local-');
  }

  private static function prepare_registration_failure_notes( $actions, $failures, &$updates )
  {
    if ( empty($failures) ) {
      return array();
    }
    $noted = array();
    foreach ( $actions as $action_key => $action ) {
      $order_id = is_array($action) ? (int) ($action['order_id'] ?? 0) : 0;
      if ( ! isset($failures[$order_id]) || ! self::is_local_registered_action($action)
        || $action['status_action'] !== $failures[$order_id]['status_action'] ) {
        continue;
      }
      if ( ! empty($action['status_failure_noted']) ) {
        $noted[$order_id] = true;
      }
      // Keep other barcode actions eligible to retry if the first barcode is replaced or unlinked.
      $updates[$action_key]['status_failure_noted'] = true;
    }
    return array_diff_key($failures, $noted);
  }

  /** Merge per-action changes into the latest stored queue; actions removed meanwhile stay removed. */
  private static function apply_action_updates( $account_id, $updates, $write_cursor, $next_action )
  {
    return OmnivaLt_Tracking_Sync::update_state($account_id, function( $state ) use ( $updates, $write_cursor, $next_action ) {
      foreach ( $updates as $action_key => $changes ) {
        if ( isset($state[self::ACTIONS_KEY][$action_key]) && is_array($state[self::ACTIONS_KEY][$action_key]) ) {
          $state[self::ACTIONS_KEY][$action_key] = array_merge($state[self::ACTIONS_KEY][$action_key], $changes);
        }
      }
      self::prune_completed_actions($state);
      if ( $write_cursor ) {
        if ( null !== $next_action && isset($state[self::ACTIONS_KEY][$next_action]) ) {
          $state[self::STATUS_CURSOR_KEY] = $next_action;
        } else {
          unset($state[self::STATUS_CURSOR_KEY]);
        }
      }
      return $state;
    });
  }

  private static function is_transition_event_id( $event_id )
  {
    return is_string($event_id) && (1 === preg_match('/^[0-9]{1,32}$/D', $event_id)
      || 1 === preg_match('/^local-[a-f0-9]{32}$/D', $event_id));
  }

  private static function transition_is_committed( $state, $event_id, &$event_code = null )
  {
    if ( ! is_array($state) || ! self::is_transition_event_id($event_id) ) {
      return false;
    }
    if ( 1 === preg_match('/^local-[a-f0-9]{32}$/D', $event_id) ) {
      return ! empty($state['registered_locally']);
    }
    if ( empty($state['events']) || ! is_array($state['events']) ) {
      return false;
    }
    foreach ( $state['events'] as $event ) {
      if ( is_array($event) && isset($event['event_id']) && is_string($event['event_id']) && $event['event_id'] === $event_id ) {
        $event_code = $event['event_code'] ?? null;
        return true;
      }
    }
    return false;
  }

  private static function queue_entry_expired( $entry, $now )
  {
    return ! is_array($entry) || (int) ($entry['queued_at'] ?? 0) <= $now - self::QUEUE_TTL;
  }

  /** Batch alerts only for committed transitions whose shipment is still linked to the order. */
  public static function queue_pending_alert_batches( $storage, $account_id, &$sync )
  {
    global $wpdb;
    if ( ! $storage instanceof OmnivaLt_Tracking_Storage || ! is_string($account_id) || ! is_array($sync) ) {
      return false;
    }
    $actions = isset($sync[self::ACTIONS_KEY]) && is_array($sync[self::ACTIONS_KEY]) ? $sync[self::ACTIONS_KEY] : array();
    if ( empty($actions) ) {
      return true;
    }
    $ready = array();
    $available = true;
    $now = time();

    foreach ( $actions as $action_key => $action ) {
      if ( ! is_array($action) || ! empty($action['alerts_queued']) || empty($action['alerts']) || ! is_array($action['alerts']) ) {
        continue;
      }
      if ( self::queue_entry_expired($action, $now) ) {
        $ready[$action_key] = array();
        continue;
      }
      $order_id = isset($action['order_id']) ? (int) $action['order_id'] : 0;
      $barcode = OmnivaLt_Tracking_Storage::normalize_barcode($action['barcode'] ?? null);
      $event_id = isset($action['event_id']) && is_string($action['event_id']) ? $action['event_id'] : '';
      if ( $order_id < 1 || false === $barcode ) {
        $ready[$action_key] = array();
        continue;
      }
      $linked = $storage->order_barcodes($order_id);
      if ( false === $linked ) {
        $available = false;
        break;
      }
      if ( ! in_array($barcode, array_map(array('OmnivaLt_Tracking_Storage', 'normalize_barcode'), $linked), true) ) {
        $ready[$action_key] = array();
        continue;
      }
      $row = $storage->read($account_id, $barcode);
      if ( false === $row && '' !== $wpdb->last_error ) {
        $available = false;
        break;
      }
      if ( false === $row ) {
        // A malformed state cannot confirm the alert.
        $ready[$action_key] = array();
        continue;
      }
      if ( null === $row || ! self::transition_is_committed($row['state'], $event_id) ) {
        continue;
      }
      $events = array();
      foreach ( $action['alerts'] as $type ) {
        if ( is_string($type) && isset(self::alert_labels()[$type]) ) {
          $events[hash('sha256', $barcode . ':' . $type)] = array(
            'barcode' => $barcode,
            'type' => $type,
            'event_id' => $event_id,
            'queued_at' => $action['queued_at'],
          );
        }
      }
      $ready[$action_key] = array('order_id' => $order_id, 'events' => $events);
    }

    if ( ! empty($ready) ) {
      $state = OmnivaLt_Tracking_Sync::update_state($account_id, function( $state ) use ( $ready ) {
        foreach ( $ready as $action_key => $batch ) {
          if ( ! isset($state[self::ACTIONS_KEY][$action_key]) || ! is_array($state[self::ACTIONS_KEY][$action_key])
            || ! empty($state[self::ACTIONS_KEY][$action_key]['alerts_queued']) ) {
            continue;
          }
          if ( ! empty($batch['events']) && ! self::queue_entry_expired($state[self::ACTIONS_KEY][$action_key], time()) ) {
            if ( ! isset($state[self::ALERT_BATCHES_KEY]) || ! is_array($state[self::ALERT_BATCHES_KEY]) ) {
              $state[self::ALERT_BATCHES_KEY] = array();
            }
            $order_id = $batch['order_id'];
            if ( ! isset($state[self::ALERT_BATCHES_KEY][$order_id]['events']) || ! is_array($state[self::ALERT_BATCHES_KEY][$order_id]['events']) ) {
              $state[self::ALERT_BATCHES_KEY][$order_id] = array('events' => array());
            }
            foreach ( $batch['events'] as $event_key => $event ) {
              $current = $state[self::ALERT_BATCHES_KEY][$order_id]['events'][$event_key] ?? array();
              if ( ($current['event_id'] ?? null) !== $event['event_id'] ) {
                $state[self::ALERT_BATCHES_KEY][$order_id]['events'][$event_key] = $event;
              }
            }
          }
          $state[self::ACTIONS_KEY][$action_key]['alerts_queued'] = true;
          $state[self::ACTIONS_KEY][$action_key]['alerts_done'] = true;
        }
        self::prune_completed_actions($state);
        return $state;
      });
      if ( false === $state ) {
        return false;
      }
      $sync = $state;
    }
    return $available;
  }

  /** Schedule the alert job for the earliest batch that is due. */
  public static function schedule_pending_alerts( $sync )
  {
    if ( ! is_array($sync) || empty($sync[self::ALERT_BATCHES_KEY]) || ! is_array($sync[self::ALERT_BATCHES_KEY]) ) {
      return;
    }
    $now = time();
    $due = PHP_INT_MAX;
    foreach ( $sync[self::ALERT_BATCHES_KEY] as $batch ) {
      $due = min($due, is_array($batch) && isset($batch['next_attempt']) ? max($now, (int) $batch['next_attempt']) : $now);
    }
    self::schedule_alert_job($due);
  }

  private static function schedule_alert_job( $timestamp )
  {
    if ( ! function_exists('as_schedule_single_action') ) {
      return;
    }
    try {
      $next = function_exists('as_next_scheduled_action')
        ? as_next_scheduled_action(self::ALERTS_HOOK, array(), OmnivaLt_Tracking_Sync::GROUP)
        : false;
      if ( is_int($next) && $next <= $timestamp ) {
        return;
      }
      as_schedule_single_action($timestamp, self::ALERTS_HOOK, array(), OmnivaLt_Tracking_Sync::GROUP);
    } catch ( \Throwable $e ) {
      // Each tracking sync schedules the job again while batches remain.
    }
  }

  /** Called with the account sync lock held so both queue consumers are excluded. */
  public static function cleanup_queue( $account_id )
  {
    return self::with_alert_lock($account_id, function() use ( $account_id ) {
      return false !== self::expire_queue($account_id, true);
    });
  }

  private static function with_alert_lock( $account_id, $operation )
  {
    global $wpdb;
    $lock = 'omnivalt-tracking-alerts-' . substr(hash('sha256', $wpdb->prefix . $account_id), 0, 32);
    return OmnivaLt_Tracking_Sync::storage()->with_lock($lock, 0, $operation);
  }

  private static function expire_queue( $account_id, $include_actions )
  {
    $now = time();
    return OmnivaLt_Tracking_Sync::update_state($account_id, function( $state ) use ( $now, $include_actions ) {
      $unexpired = static function( $entry ) use ( $now ) {
        return ! self::queue_entry_expired($entry, $now);
      };
      if ( $include_actions && isset($state[self::ACTIONS_KEY]) && is_array($state[self::ACTIONS_KEY]) ) {
        $state[self::ACTIONS_KEY] = array_filter($state[self::ACTIONS_KEY], $unexpired);
        self::prune_completed_actions($state);
      }
      if ( ! isset($state[self::ALERT_BATCHES_KEY]) || ! is_array($state[self::ALERT_BATCHES_KEY]) ) {
        return $state;
      }
      foreach ( $state[self::ALERT_BATCHES_KEY] as $key => $batch ) {
        $events = array_filter((array) ($batch['events'] ?? array()), $unexpired);
        if ( empty($events) ) {
          unset($state[self::ALERT_BATCHES_KEY][$key]);
          continue;
        }
        $state[self::ALERT_BATCHES_KEY][$key]['events'] = $events;
        if ( isset($batch['sending']) ) {
          $claimed = array_filter((array) ($batch['sending']['events'] ?? array()), $unexpired);
          if ( empty($claimed) ) {
            unset($state[self::ALERT_BATCHES_KEY][$key]['sending']);
          } else {
            $state[self::ALERT_BATCHES_KEY][$key]['sending']['events'] = $claimed;
          }
        }
      }
      if ( empty($state[self::ALERT_BATCHES_KEY]) ) {
        unset($state[self::ALERT_BATCHES_KEY]);
      }
      return $state;
    });
  }

  /** Action Scheduler callback; sends a bounded number of order alert batches. */
  public static function run_alert_job()
  {
    $account = OmnivaLt_Tracking_Sync::account();
    if ( ! $account ) {
      return;
    }
    try {
      $completed = self::with_alert_lock($account['id'], function() use ( $account ) {
        self::send_alert_batches($account['id']);
        return true;
      });
    } catch ( \Throwable $e ) {
      $completed = false;
    }
    if ( true !== $completed ) {
      self::schedule_alert_job(time() + MINUTE_IN_SECONDS);
    }
  }

  private static function send_alert_batches( $account_id )
  {
    global $wpdb;
    $state = self::expire_queue($account_id, false);
    if ( false === $state ) {
      self::schedule_alert_job(time() + MINUTE_IN_SECONDS);
      return;
    }
    $batches = isset($state[self::ALERT_BATCHES_KEY]) && is_array($state[self::ALERT_BATCHES_KEY]) ? $state[self::ALERT_BATCHES_KEY] : array();
    if ( empty($batches) ) {
      return;
    }
    $settings = OmnivaLt_Core::get_settings();
    if ( ! is_array($settings) ) {
      self::schedule_alert_job(time() + HOUR_IN_SECONDS);
      return;
    }
    if ( array_key_exists('tracking_alerts_enabled', $settings) && ! self::alerts_enabled($settings) ) {
      OmnivaLt_Tracking_Sync::update_state($account_id, function( $state ) {
        unset($state[self::ALERT_BATCHES_KEY]);
        return $state;
      });
      return;
    }
    $recipient = self::tracking_alert_recipients($settings);
    if ( '' === $recipient ) {
      self::schedule_alert_job(time() + HOUR_IN_SECONDS);
      return;
    }

    $storage = OmnivaLt_Tracking_Sync::storage();
    $now = time();
    $deadline = $now + self::ALERT_TIME_BUDGET;
    $sent = 0;
    foreach ( $batches as $batch_key => $batch ) {
      if ( $sent >= self::ALERT_SEND_LIMIT || time() >= $deadline ) {
        self::schedule_alert_job(time());
        return;
      }
      $order_id = (int) $batch_key;
      $events = is_array($batch) && isset($batch['events']) && is_array($batch['events']) ? $batch['events'] : array();
      if ( is_array($batch) && isset($batch['sending']) ) {
        // The job lock excludes a concurrent sender, so a claim left by an earlier job is resolved as
        // sent: an accepted alert must not be sent twice.
        $claimed = isset($batch['sending']['events']) && is_array($batch['sending']['events']) ? $batch['sending']['events'] : array();
        if ( false === self::finish_alert_events($account_id, $batch_key, $claimed) ) {
          self::schedule_alert_job(time() + MINUTE_IN_SECONDS);
          return;
        }
        continue;
      }
      if ( $order_id < 1 || empty($events) ) {
        if ( false === self::finish_alert_events($account_id, $batch_key, $events) ) {
          self::schedule_alert_job(time() + MINUTE_IN_SECONDS);
          return;
        }
        continue;
      }
      if ( isset($batch['next_attempt']) && (int) $batch['next_attempt'] > $now ) {
        continue;
      }
      $current = self::current_alert_events($storage, $account_id, $order_id, $events);
      if ( false === $current ) {
        self::schedule_alert_job(time() + HOUR_IN_SECONDS);
        return;
      }
      $order = empty($current) ? false : OmnivaLt_Wc_Order::get_order($order_id);
      if ( ! empty($current) && ! $order ) {
        if ( '' !== $wpdb->last_error ) {
          self::schedule_alert_job(time() + HOUR_IN_SECONDS);
          return;
        }
        $current = array();
      }
      if ( empty($current) ) {
        if ( false === self::finish_alert_events($account_id, $batch_key, $events) ) {
          self::schedule_alert_job(time() + MINUTE_IN_SECONDS);
          return;
        }
        continue;
      }
      $claim = self::claim_alert_batch($account_id, $batch_key, $events);
      if ( null === $claim ) {
        continue;
      }
      if ( false === $claim ) {
        self::schedule_alert_job(time() + MINUTE_IN_SECONDS);
        return;
      }
      $sent++;
      try {
        $email = new OmnivaLt_Emails();
        $delivered = $email->send_tracking_alert($order, $recipient, array_values($current));
      } catch ( \Throwable $e ) {
        $delivered = false;
      }
      $recorded = $delivered
        ? self::finish_alert_events($account_id, $batch_key, $events)
        : self::defer_alert_batch($account_id, $batch_key, $events, $now);
      if ( false === $recorded ) {
        // The claim stays stored, so the next job resolves this batch without sending it again.
        self::schedule_alert_job(time() + MINUTE_IN_SECONDS);
        return;
      }
    }
    self::schedule_pending_alerts(OmnivaLt_Tracking_Sync::read_state($account_id));
  }

  /**
   * Keep only alerts whose shipment is still linked to the order and still in the alerted state.
   *
   * @return array|false Alert events keyed like the batch, or false when tracking storage is unavailable.
   */
  private static function current_alert_events( $storage, $account_id, $order_id, $events )
  {
    global $wpdb;
    $linked = $storage->order_barcodes($order_id);
    if ( false === $linked ) {
      return false;
    }
    $linked = array_map(array('OmnivaLt_Tracking_Storage', 'normalize_barcode'), $linked);
    $rows = array();
    $current = array();
    foreach ( $events as $event_key => $event ) {
      if ( ! is_array($event) ) {
        continue;
      }
      $barcode = OmnivaLt_Tracking_Storage::normalize_barcode($event['barcode'] ?? null);
      $type = isset($event['type']) && is_string($event['type']) ? $event['type'] : '';
      if ( false === $barcode || ! isset(self::alert_labels()[$type]) || ! in_array($barcode, $linked, true) ) {
        continue;
      }
      if ( ! array_key_exists($barcode, $rows) ) {
        $row = $storage->read($account_id, $barcode);
        if ( false === $row && '' !== $wpdb->last_error ) {
          return false;
        }
        $rows[$barcode] = is_array($row) ? $row : null;
      }
      if ( self::alert_is_active($rows[$barcode], $type) ) {
        $current[$event_key] = array('barcode' => $barcode, 'type' => $type);
      }
    }
    return $current;
  }

  /** The shipment status is stored in its own column, outside the state JSON. */
  private static function alert_is_active( $row, $type )
  {
    if ( ! is_array($row) ) {
      return false;
    }
    if ( 'returning' === $type ) {
      return isset($row['shipment_status']) && 'returning' === $row['shipment_status'];
    }
    $warnings = isset($row['state']['warnings']) && is_array($row['state']['warnings']) ? $row['state']['warnings'] : array();
    return ! empty($warnings[$type]);
  }

  /**
   * Store the events about to be sent before the mailer is called.
   *
   * @return bool|null True when claimed, null when the batch is gone, false when the claim was not saved.
   */
  private static function claim_alert_batch( $account_id, $batch_key, $events )
  {
    $claimed = false;
    $state = OmnivaLt_Tracking_Sync::update_state($account_id, function( $state ) use ( $batch_key, $events, &$claimed ) {
      if ( ! isset($state[self::ALERT_BATCHES_KEY][$batch_key]) || ! is_array($state[self::ALERT_BATCHES_KEY][$batch_key]) ) {
        return $state;
      }
      $now = time();
      $current = $state[self::ALERT_BATCHES_KEY][$batch_key]['events'] ?? array();
      foreach ( $events as $key => $event ) {
        if ( ($current[$key] ?? null) !== $event || self::queue_entry_expired($event, $now) ) {
          return $state;
        }
      }
      $state[self::ALERT_BATCHES_KEY][$batch_key]['sending'] = array('events' => $events);
      $claimed = true;
      return $state;
    });
    if ( false === $state ) {
      return false;
    }
    return $claimed ? true : null;
  }

  /** Remove the processed events; events merged into the batch after it was read stay queued. */
  private static function finish_alert_events( $account_id, $batch_key, $events )
  {
    return OmnivaLt_Tracking_Sync::update_state($account_id, function( $state ) use ( $batch_key, $events ) {
      self::remove_alert_events($state, $batch_key, $events);
      return $state;
    });
  }

  private static function defer_alert_batch( $account_id, $batch_key, $events, $now )
  {
    return OmnivaLt_Tracking_Sync::update_state($account_id, function( $state ) use ( $batch_key, $events, $now ) {
      if ( ! isset($state[self::ALERT_BATCHES_KEY][$batch_key]) || ! is_array($state[self::ALERT_BATCHES_KEY][$batch_key]) ) {
        return $state;
      }
      unset($state[self::ALERT_BATCHES_KEY][$batch_key]['sending']);
      $attempts = max(0, (int) ($state[self::ALERT_BATCHES_KEY][$batch_key]['attempts'] ?? 0)) + 1;
      if ( ! isset(self::ALERT_RETRY_DELAYS[$attempts - 1]) ) {
        // Give up only on the attempted events; events merged meanwhile get their own attempts.
        self::remove_alert_events($state, $batch_key, $events);
        return $state;
      }
      $state[self::ALERT_BATCHES_KEY][$batch_key]['attempts'] = $attempts;
      $state[self::ALERT_BATCHES_KEY][$batch_key]['next_attempt'] = $now + self::ALERT_RETRY_DELAYS[$attempts - 1];
      return $state;
    });
  }

  private static function remove_alert_events( &$state, $batch_key, $events )
  {
    if ( ! isset($state[self::ALERT_BATCHES_KEY]) || ! is_array($state[self::ALERT_BATCHES_KEY])
      || ! array_key_exists($batch_key, $state[self::ALERT_BATCHES_KEY]) ) {
      return;
    }
    $batch = $state[self::ALERT_BATCHES_KEY][$batch_key];
    if ( is_array($batch) && isset($batch['events']) && is_array($batch['events']) ) {
      foreach ( $events as $event_key => $event ) {
        if ( isset($batch['events'][$event_key]) && $batch['events'][$event_key] === $event ) {
          unset($batch['events'][$event_key]);
        }
      }
    }
    if ( ! is_array($batch) || empty($batch['events']) || ! is_array($batch['events']) ) {
      unset($state[self::ALERT_BATCHES_KEY][$batch_key]);
    } else {
      unset($batch['attempts'], $batch['next_attempt'], $batch['sending']);
      $state[self::ALERT_BATCHES_KEY][$batch_key] = $batch;
    }
    if ( empty($state[self::ALERT_BATCHES_KEY]) ) {
      unset($state[self::ALERT_BATCHES_KEY]);
    }
  }

  private static function transition_alerts( $settings, $before, $after )
  {
    $alerts = array();
    $before_status = isset($before['shipment_status']) && is_string($before['shipment_status']) ? $before['shipment_status'] : '';
    $after_status = isset($after['shipment_status']) && is_string($after['shipment_status']) ? $after['shipment_status'] : '';
    $before_warnings = isset($before['warnings']) && is_array($before['warnings']) ? $before['warnings'] : array();
    $after_warnings = isset($after['warnings']) && is_array($after['warnings']) ? $after['warnings'] : array();

    if ( 'returning' !== $before_status && 'returning' === $after_status && ! empty($settings['tracking_alert_returning']) && 'yes' === $settings['tracking_alert_returning'] ) {
      $alerts[] = 'returning';
    }
    foreach ( array('missing', 'stopped') as $warning ) {
      $setting_key = 'tracking_alert_' . $warning;
      if ( empty($before_warnings[$warning]) && ! empty($after_warnings[$warning]) && ! empty($settings[$setting_key]) && 'yes' === $settings[$setting_key] ) {
        $alerts[] = $warning;
      }
    }
    return $alerts;
  }

  private static function tracking_alert_recipients( $settings )
  {
    if ( array_key_exists('tracking_alert_recipient_emails', $settings) && '' !== $settings['tracking_alert_recipient_emails'] ) {
      $recipients = self::normalize_alert_recipient_emails($settings['tracking_alert_recipient_emails']);
      return false === $recipients ? '' : $recipients;
    }

    $source = $settings['tracking_alert_recipient_source'] ?? '';
    $raw = '';
    if ( is_string($source) && 'admin_email' === sanitize_key($source) ) {
      $raw = get_option('admin_email', '');
    } else {
      // Keep the saved-recipient fallback when the WooCommerce mailer is unavailable.
      /** @var mixed $woocommerce */
      $woocommerce = function_exists('WC') ? WC() : null;
      if ( is_object($woocommerce) && method_exists($woocommerce, 'mailer') ) {
        $mailer = $woocommerce->mailer();
        if ( is_object($mailer) && method_exists($mailer, 'get_emails') ) {
          foreach ( $mailer->get_emails() as $email ) {
            $email_id = '';
            if ( is_object($email) && isset($email->id) ) {
              $email_id = $email->id;
            } elseif ( is_object($email) && is_callable(array($email, 'get_id')) ) {
              $email_id = $email->get_id();
            }
            if ( 'new_order' === $email_id && is_callable(array($email, 'get_recipient')) ) {
              $raw = $email->get_recipient();
              break;
            }
          }
        }
      }
      if ( '' === $raw ) {
        $email_settings = get_option('woocommerce_new_order_settings', array());
        $raw = is_array($email_settings) && isset($email_settings['recipient']) && is_string($email_settings['recipient'])
          ? $email_settings['recipient']
          : '';
      }
    }
    $recipients = self::normalize_alert_recipient_emails($raw, false);
    return false === $recipients ? '' : $recipients;
  }

  public static function normalize_alert_recipient_emails( $value, $require_all_valid = true )
  {
    if ( ! is_string($value) ) {
      return false;
    }

    $recipients = array();
    foreach ( explode(',', str_replace(array("\r", "\n"), ',', $value)) as $candidate ) {
      $candidate = trim($candidate);
      if ( '' === $candidate ) {
        continue;
      }
      $recipient = is_email($candidate) ? sanitize_email($candidate) : '';
      if ( '' === $recipient || ! is_email($recipient) ) {
        if ( $require_all_valid ) {
          return false;
        }
        continue;
      }
      $recipients[$recipient] = $recipient;
    }
    return implode(', ', array_values($recipients));
  }

  private static function alert_labels()
  {
    return array(
      'returning' => __('Shipment returning', 'omnivalt'),
      'missing' => __('Shipment not found in parcel machine', 'omnivalt'),
      'stopped' => __('Shipment movement stopped', 'omnivalt'),
    );
  }

  private static function prune_completed_actions( &$sync )
  {
    if ( ! isset($sync[self::ACTIONS_KEY]) || ! is_array($sync[self::ACTIONS_KEY]) ) {
      return;
    }
    foreach ( $sync[self::ACTIONS_KEY] as $action_key => $action ) {
      if ( ! is_array($action) ) {
        unset($sync[self::ACTIONS_KEY][$action_key]);
        continue;
      }
      if ( ! empty($action['status_done']) && ! empty($action['alerts_done']) ) {
        unset($sync[self::ACTIONS_KEY][$action_key]);
      }
    }
    if ( empty($sync[self::ACTIONS_KEY]) ) {
      unset($sync[self::ACTIONS_KEY], $sync[self::STATUS_CURSOR_KEY]);
    }
  }
}
