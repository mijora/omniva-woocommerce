<?php
class OmnivaLt_Labels
{
  private $omnivalt_api;
  private $omnivalt_emails;
  private $omnivalt_settings;
  private $omnivalt_configs;
  
  private $send_methods = array();
  private $send_methods_international = array();
  private $is_international = false;
  private $force_domestic_to_international_countries = array('FI');

  public function __construct()
  {
    $this->omnivalt_api = new OmnivaLt_Api();
    $this->omnivalt_emails = new OmnivaLt_Emails();
    $this->omnivalt_configs = OmnivaLt_Core::get_configs();
    $this->omnivalt_settings = OmnivaLt_Core::get_settings();
    
    $this->send_methods = OmnivaLt_Method::get_all_wc_methods_domestic_keys();
    $this->send_methods_international = OmnivaLt_Method::get_all_wc_methods_international_keys();
  }

  public function print_labels( $orderIds = false, $download = true, $regenerate = false, $inline = false, $allow_generation = true )
  {
    if ( empty($orderIds) ) {
      return;
    }

    if ( ! $this->output_labels($orderIds, $regenerate, $inline, $allow_generation) ) {
      wp_safe_redirect(wp_get_referer() ? wp_get_referer() : admin_url('edit.php?post_type=shop_order'));
    }

    exit;
  }

  /**
   * Stream the labels PDF. Returns false when no PDF was sent; API errors are added as notices.
   */
  public function output_labels( $orderIds, $regenerate = false, $inline = false, $allow_generation = true )
  {
    $collected = $this->collect_barcodes($orderIds, $regenerate, $allow_generation);
    if ( empty($collected['barcodes']) ) {
      return false;
    }

    $labels_status = $this->omnivalt_api->download_shipment_labels($collected['barcodes'], $inline);
    if ( ! $labels_status['status'] ) {
      OmnivaLt_Helper::add_msg(esc_html($labels_status['msg']), 'error');
      return false;
    }

    return true;
  }

  /**
   * Register missing or regenerated labels without sending a PDF.
   * Returns array('barcodes' => array, 'generated' => bool); "generated" is true when registration was attempted.
   */
  public function generate_labels( $orderIds, $regenerate = false )
  {
    return $this->collect_barcodes($orderIds, $regenerate, true);
  }

  private function collect_barcodes( $orderIds, $regenerate, $allow_generation )
  {
    $result = array(
      'barcodes' => array(),
      'generated' => false,
    );
    if ( empty($orderIds) ) {
      return $result;
    }

    if ( ! is_array($orderIds) )
      $orderIds = array($orderIds);

    $orderIds = array_unique($orderIds);

    foreach ( $orderIds as $orderId ) {
      $this->is_international = false;
      $order = OmnivaLt_Wc_Order::get_data($orderId, array('shipment', 'shipping', 'billing'));
      if ( ! $order ) {
        continue;
      }
      
      $send_method = $order->shipment->method;
      if ( ! in_array($send_method, $this->send_methods) && ! in_array($send_method, $this->send_methods_international) ) {
        OmnivaLt_Helper::add_msg($order->number . ' - ' . __('Shipping method is not Omniva', 'omnivalt'), 'error');
        continue;
      }

      if ( in_array($send_method, $this->send_methods_international) ) {
        $this->is_international = true;
        $this->omnivalt_api->change_api_type('international');
      }
      if ( in_array($order->shipment->country, $this->force_domestic_to_international_countries) ) {
        $this->is_international = true;
        $this->omnivalt_api->convert_domestic_order_to_international();
      }
      if ( ! $this->is_international && $this->omnivalt_api->get_api_type() == 'international' ) {
        $this->omnivalt_api->change_api_type($this->omnivalt_configs['api']['type']);
      }
      
      $barcodes = OmnivaLt_Omniva_Order::get_barcodes($order->id);

      $needs_generation = $regenerate || empty($barcodes);
      // A PDF viewer may reload the print URL with GET; that request must never register a shipment.
      if ( $needs_generation && ! $allow_generation ) {
        continue;
      }
      if ( $needs_generation && ! OmnivaLt_Helper::has_required_sender_information() ) {
        OmnivaLt_Helper::add_msg($order->number . ' - ' . __('Please fill in the sender information on the settings page.', 'omnivalt'), 'error');
        continue;
      }

      if ( $needs_generation ) {
        $result['generated'] = true;
        $barcodes = $this->register_label($order, $regenerate);
      }

      if ( ! is_array($barcodes) ) {
        continue;
      }

      foreach ( $barcodes as $barcode ) {
        $result['barcodes'][] = $barcode;
      }
    }

    return $result;
  }

  /**
   * Automatically register an Omniva label when an order changes to the configured status.
   * Hooked to the configured "woocommerce_order_status_..." action when enabled in settings.
   */
  public static function auto_generate_label( $order_id, $order = null )
  {
    $settings = OmnivaLt_Core::get_settings();

    if ( empty($settings['auto_generate_labels']) || $settings['auto_generate_labels'] !== 'yes' ) {
      return;
    }

    // Optionally generate labels only on automatic status changes (e.g. after payment), not on manual admin changes
    $only_on_payment = ( isset($settings['auto_generate_only_payment']) && $settings['auto_generate_only_payment'] === 'yes' );
    if ( $only_on_payment ) {
      if ( is_admin() && ! wp_doing_cron() && ! defined('DOING_AJAX') ) {
        OmnivaLt_Debug::log('order', 'Auto label: skipping order #' . $order_id . ' - manual status change in admin');
        return;
      }
      if ( is_user_logged_in() && current_user_can('manage_woocommerce') && ! did_action('woocommerce_payment_complete') ) {
        OmnivaLt_Debug::log('order', 'Auto label: skipping order #' . $order_id . ' - admin manual change');
        return;
      }
    }

    if ( ! OmnivaLt_Omniva_Order::have_omniva_shipping($order_id) ) {
      return;
    }

    $existing_barcodes = OmnivaLt_Omniva_Order::get_barcodes($order_id);
    if ( ! empty($existing_barcodes) ) {
      OmnivaLt_Debug::log('order', 'Auto label: labels already exist for order #' . $order_id . ' (' . implode(', ', (array) $existing_barcodes) . ')');
      return;
    }

    OmnivaLt_Debug::log('order', 'Auto label: generating label for order #' . $order_id);

    $labels = new self();
    $barcodes = $labels->register_order_label($order_id);

    if ( ! empty($barcodes) ) {
      OmnivaLt_Debug::log('order', 'Auto label: generated for order #' . $order_id . ': ' . implode(', ', (array) $barcodes));
    } else {
      OmnivaLt_Debug::log('error', 'Auto label: failed to generate label for order #' . $order_id);
    }
  }

  /**
   * Register a label for a single order, handling the same API type setup as print_labels().
   * Returns an array of barcodes (empty on failure).
   */
  public function register_order_label( $order_id )
  {
    $order = OmnivaLt_Wc_Order::get_data($order_id, array('shipment', 'shipping', 'billing'));
    if ( ! $order ) {
      return array();
    }

    $send_method = $order->shipment->method;
    if ( ! in_array($send_method, $this->send_methods, true) && ! in_array($send_method, $this->send_methods_international, true) ) {
      return array();
    }

    $this->is_international = false;
    if ( in_array($send_method, $this->send_methods_international, true) ) {
      $this->is_international = true;
      $this->omnivalt_api->change_api_type('international');
    }
    if ( in_array($order->shipment->country, $this->force_domestic_to_international_countries, true) ) {
      $this->is_international = true;
      $this->omnivalt_api->convert_domestic_order_to_international();
    }
    if ( ! $this->is_international && $this->omnivalt_api->get_api_type() == 'international' ) {
      $this->omnivalt_api->change_api_type($this->omnivalt_configs['api']['type']);
    }

    $barcodes = OmnivaLt_Omniva_Order::get_barcodes($order->id);
    if ( empty($barcodes) ) {
      $barcodes = $this->register_label($order);
    }

    return is_array($barcodes) ? $barcodes : array();
  }

  private function register_label( $order, $regenerate = false )
  {
    // Keep the tracking links through the temporary clear in case registration returns the same barcode.
    $cleared = $regenerate && OmnivaLt_Omniva_Order::set_barcodes($order->id, '', false);
    $saved = false;
    try {
      OmnivaLt_Omniva_Order::set_error($order->id, '');
      $status = $this->omnivalt_api->get_tracking_number($order->id);

      if ( ! empty($status['debug']) && isset($this->omnivalt_settings['debug_notice']) && $this->omnivalt_settings['debug_notice'] === 'yes' ) {
        OmnivaLt_Helper::add_msg('<b>OMNIVA RESPONSE DEBUG:</b><br/><pre style="white-space:pre-wrap;">' . htmlspecialchars(wp_json_encode($status['debug'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . '</pre>', 'notice');
      }

      $registered = isset($status['status']) && $status['status'] === true;
      if ( $registered ) {
        $barcodes = $status['barcodes'];
        // The registration path reconciles the links and records the actual registration event.
        $saved = OmnivaLt_Omniva_Order::set_barcodes($order->id, $barcodes, false);
      }
    } finally {
      if ( ($cleared && ! $saved) || ($saved && empty($barcodes)) ) {
        try {
          OmnivaLt_Tracking_Sync::reconcile_order_barcodes($order->id);
        } catch ( \Throwable $e ) {
          // A tracking cleanup failure cannot replace the label registration result.
        }
      }
    }

    if ( $registered ) {
      $use_registered_rule = null !== OmnivaLt_Tracking_Automations::registered_status_rule(OmnivaLt_Core::get_settings());
      try {
        if ( $saved ) {
          OmnivaLt_Tracking_Sync::registered($order->id, $barcodes, $use_registered_rule);
        }
      } catch ( \Throwable $e ) {
        // A tracking queue failure cannot undo the shipment registration.
      }
      OmnivaLt_Wc_Order::add_note($order->id, '<b>Omniva:</b> ' . __('Registered address cards', 'omnivalt') . ":\n" . implode(', ', $barcodes));

      $change_order_status = (isset($this->omnivalt_settings['status_created_label'])) ? $this->omnivalt_settings['status_created_label'] : '';
      if ( ! $use_registered_rule && ! empty($change_order_status) ) {
        OmnivaLt_Wc_Order::update_status($order->id, $change_order_status, '<b>Omniva:</b>');
      }

      $send_email = (isset($this->omnivalt_settings['email_created_label'])) ? $this->omnivalt_settings['email_created_label'] : 'yes';
      if ( $send_email === 'yes' ) {
        $email_subject = (isset($this->omnivalt_settings['email_created_label_subject'])) ? $this->omnivalt_settings['email_created_label_subject'] : '';
        $customer_country = OmnivaLt_Order::get_customer_shipping_country($order);
        $tracking_codes = $this->build_tracking_links($customer_country, $barcodes, true);
        $email_params = array(
          'tracking_code' => $barcodes[0],
          'tracking_link' => $this->get_tracking_link($customer_country, $barcodes[0], true),
          'tracking_codes' => $tracking_codes,
          'subject' => $email_subject
        );
        $this->omnivalt_emails->send_label($order, $order->billing->email, $email_params);
      }

      do_action('omnivalt_label_register_successfully', $order->id);

      return $barcodes;
    }
    
    OmnivaLt_Omniva_Order::set_error($order->id, $status['msg']);
    OmnivaLt_Helper::add_msg(esc_html($order->number . ' - ' . $status['msg']), 'error');

    do_action('omnivalt_label_register_failed', $order->id);

    return array();
  }

  public function print_manifest( $orders_ids, $save_manifest_date = true )
  {
    $manifest_ids = $this->output_manifest($orders_ids);
    if ( empty($manifest_ids) ) {
      wp_safe_redirect(wp_get_referer());
      exit;
    }

    if ( $save_manifest_date ) {
      $this->set_manifest_dates($manifest_ids);
    }

    exit;
  }

  /**
   * Stream the manifest PDF. Returns the included order IDs, or an empty array after adding an error notice.
   */
  public function output_manifest( $orders_ids )
  {
    return $this->get_manifest_order_ids($orders_ids, true);
  }

  /**
   * Build the manifest PDF without sending it and save the dates only after it was built.
   * Returns the included order IDs, or an empty array after adding an error notice.
   */
  public function save_manifest_dates( $orders_ids )
  {
    $manifest_ids = $this->get_manifest_order_ids($orders_ids, false);
    $this->set_manifest_dates($manifest_ids);

    return $manifest_ids;
  }

  private function get_manifest_order_ids( $orders_ids, $download )
  {
    $result = $this->omnivalt_api->get_manifest($orders_ids, $download);

    if ( ! $result['status'] ) {
      OmnivaLt_Helper::add_msg(__('Failed to get manifest', 'omnivalt') . '. ' . __('Error', 'omnivalt') . ': ' . esc_html($result['msg']), 'error');
      return array();
    }
    if ( empty($result['success']) ) {
      OmnivaLt_Helper::add_msg(__('No compatible orders for manifest', 'omnivalt'), 'error');
      return array();
    }

    return $result['success'];
  }

  private function set_manifest_dates( $orders_ids )
  {
    foreach ( $orders_ids as $order_id ) {
      OmnivaLt_Omniva_Order::set_manifest_date($order_id, current_time('Y-m-d H:i:s'));
    }
  }

  public function get_tracking_link( $country_code, $barcode, $link_only = false )
  {
    $country_code = strtoupper($country_code);
    $omniva_tracking_url = array();
 
    foreach ( $this->omnivalt_configs['shipping_params'] as $ship_country => $ship_values ) {
      $omniva_tracking_url[$ship_country] = $ship_values['tracking_url'];
    }
    
    if ( ! isset($omniva_tracking_url[$country_code]) || empty($omniva_tracking_url[$country_code]) ) {
      return $barcode;
    }
    if ( $link_only ) {
      return $omniva_tracking_url[$country_code] . $barcode;
    }
    
    return "<a href=\"" . $omniva_tracking_url[$country_code] . $barcode . "\" target=\"_blank\">" . $barcode . "</a>";
  }

  public function print_tracking_link( $order, $admin_panel = true, $print = true )
  {
    $shipping_settings = OmnivaLt_Core::get_settings();
    $barcodes = $order->omniva->barcodes;
    
    if ( $admin_panel ) {
      $country_code = $shipping_settings['shop_countrycode'];
      $text = __('Omniva tracking number', 'omnivalt');
    } else {
      $country_code = OmnivaLt_Order::get_customer_shipping_country($order);
      $text = __('You can track your parcels with this numbers', 'omnivalt');
    }

    $html = '';
    if ( ! empty($barcodes) ) {
      $barcodes_html = '';
      foreach ( $barcodes as $barcode ) {
        if ( ! empty($barcodes_html) ) {
          $barcodes_html .= ', ';
        }
        $barcodes_html .= $this->get_tracking_link($country_code, $barcode);
      }
      $html = '<p><strong>' . $text . ':</strong> ' . $barcodes_html . '</p>';
    }
    if ( $print ) {
      echo $html;
    }
    return $html;
  }

  public function build_tracking_links( $country_code, $barcodes, $link_only = false )
  {
    if ( ! is_array($barcodes) ) {
      $barcodes = array($barcodes);
    }
    
    $links = array();
    
    foreach ( $barcodes as $barcode ) {
      $links[$barcode] = $this->get_tracking_link($country_code, $barcode, $link_only);
    }

    return $links;
  }

  public static function post_call_courier_actions()
  {
    if ( ! current_user_can('manage_woocommerce') ) {
      wp_die(esc_html__('You are not allowed to call an Omniva courier.', 'omnivalt'), '', array('response' => 403));
    }

    $request_method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
    if ( 'POST' !== $request_method ) {
      wp_die(esc_html__('This action requires a POST request.', 'omnivalt'), '', array('response' => 405));
    }

    check_admin_referer('omnivalt_call_courier', 'omnivalt_call_courier_nonce');

    $call_quantity = 0;
    if ( isset($_POST['call_quantity']) && is_scalar($_POST['call_quantity']) ) {
      $quantity_value = sanitize_text_field(wp_unslash($_POST['call_quantity']));
      if ( ctype_digit($quantity_value) ) {
        $normalized_quantity = ltrim($quantity_value, '0');
        if ( strlen($normalized_quantity) <= 2 ) {
          $call_quantity = (int) $normalized_quantity;
        }
      }
    }
    if ( $call_quantity < 1 || $call_quantity > 29 ) {
      OmnivaLt_Helper::add_msg(__('Please enter a valid number of parcels.', 'omnivalt'), 'error');
      wp_safe_redirect(wp_get_referer());
      exit;
    }

    $call_options = isset($_POST['call_checkboxes']) && is_array($_POST['call_checkboxes']) ? map_deep(wp_unslash($_POST['call_checkboxes']), 'sanitize_key') : array();

    $shipping_settings = OmnivaLt_Core::get_settings();
    $omnivalt_api = new OmnivaLt_Api();

    $call_params = array();
    $call_params['quantity'] = $call_quantity;
    $call_params['heavy'] = in_array('heavy', $call_options, true);
    $call_params['twoman'] = in_array('twoman', $call_options, true);

    $call_result = $omnivalt_api->call_courier($call_params);

    if ( ! empty($call_result['debug']) && isset($shipping_settings['debug_notice']) && $shipping_settings['debug_notice'] === 'yes' ) {
      OmnivaLt_Helper::add_msg('<b>OMNIVA RESPONSE DEBUG:</b><br/><pre style="white-space:pre-wrap;">' . htmlspecialchars(print_r($call_result['debug'], true)) . '</pre>', 'notice');
    }

    if ( $call_result['status'] == true ) {
      if ( isset($call_result['call_id']) ) {
        $result = OmnivaLt_Helper::update_courier_calls(array(
          'id' => esc_attr($call_result['call_id']),
          'start' => esc_attr($call_result['start_time']),
          'end' => esc_attr($call_result['end_time']),
        ));
        $arrival_start = date('Y-m-d H:i', strtotime($call_result['start_time']));
        $arrival_end = date('Y-m-d H:i', strtotime($call_result['end_time']));
      } else {
        $pick_day = date('Y-m-d');
        $pick_start = OmnivaLt_Helper::get_formated_time($shipping_settings['pick_up_start'], '08:00');
        $pick_end = OmnivaLt_Helper::get_formated_time($shipping_settings['pick_up_end'], '08:00');
        if ( time() > strtotime($pick_day . ' ' . $pick_start) ) {
          $pick_day = date('Y-m-d', strtotime($pick_day . "+1 days"));
        }
        $arrival_start = date('Y-m-d H:i', strtotime($pick_day . ' ' . $pick_start));
        $arrival_end = date('Y-m-d H:i', strtotime($pick_day . ' ' . $pick_end));
      }

      OmnivaLt_Helper::add_msg(sprintf(__('Omniva courier called. Arrival time between %s.', 'omnivalt'), $arrival_start . ' - ' . $arrival_end), 'success');
    } else {
      OmnivaLt_Helper::add_msg(__('There was an error calling Omniva courier. Error: ', 'omnivalt') . esc_html($call_result['msg']), 'error');
    }
    wp_safe_redirect(wp_get_referer());
    exit;
  }

  public static function post_cancel_courier_actions()
  {
    if ( ! current_user_can('manage_woocommerce') ) {
      wp_die(esc_html__('You are not allowed to cancel an Omniva courier call.', 'omnivalt'), '', array('response' => 403));
    }

    $request_method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
    if ( 'POST' !== $request_method ) {
      wp_die(esc_html__('This action requires a POST request.', 'omnivalt'), '', array('response' => 405));
    }

    check_admin_referer('omnivalt_cancel_courier', 'omnivalt_cancel_courier_nonce');

    $call_id = isset($_POST['call_id']) && is_scalar($_POST['call_id']) ? sanitize_text_field(wp_unslash($_POST['call_id'])) : '';
    if ( '' === $call_id ) {
      OmnivaLt_Helper::add_msg(__('Failed to get courier invitation number', 'omnivalt'), 'error');
      wp_safe_redirect(wp_get_referer());
      exit;
    }

    $omnivalt_api = new OmnivaLt_Api();
    $result = $omnivalt_api->cancel_courier_call($call_id);
    if ( ! $result['status'] ) {
      OmnivaLt_Helper::add_msg(esc_html($result['msg']), 'error');
      wp_safe_redirect(wp_get_referer());
      exit;
    }

    OmnivaLt_Helper::remove_courier_calls($call_id);

    OmnivaLt_Helper::add_msg('Courier call canceled successfully', 'success');
    wp_safe_redirect(wp_get_referer());
    exit;
  }

  public static function ajax_remove_courier_call()
  {
    $result = array(
      'status' => 'error',
      'msg' => '',
    );

    if ( ! current_user_can('manage_woocommerce') ) {
      $result['msg'] = __('You are not allowed to remove courier calls.', 'omnivalt');
      wp_send_json($result, 403);
    }

    $request_method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
    if ( 'POST' !== $request_method ) {
      $result['msg'] = __('This action requires a POST request.', 'omnivalt');
      wp_send_json($result, 405);
    }

    if ( ! check_ajax_referer('omnivalt_remove_courier_call', 'nonce', false) ) {
      $result['msg'] = __('Request security check failed', 'omnivalt');
      wp_send_json($result, 403);
    }

    $call_id = isset($_POST['call_id']) && is_scalar($_POST['call_id']) ? sanitize_text_field(wp_unslash($_POST['call_id'])) : '';
    if ( '' === $call_id ) {
      $result['msg'] = __('Failed to get courier invitation number', 'omnivalt');
      wp_send_json($result, 400);
    }

    OmnivaLt_Helper::remove_courier_calls($call_id);
    $result['status'] = 'OK';

    wp_send_json($result);
  }
}
