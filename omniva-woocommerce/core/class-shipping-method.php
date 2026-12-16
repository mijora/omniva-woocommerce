<?php
if ( ! class_exists('Omnivalt_Shipping_Method') ) {
  class Omnivalt_Shipping_Method extends WC_Shipping_Method
  {
    /**
     * Constructor for your shipping class
     *
     * @access public
     * @return void
     */
    public $errors = array();

    private $omnivalt_api_int;
    private $omnivalt_configs;
    private $shipping_methods;
    private $destinations_countries = array();

    public function __construct()
    {
      $this->id = 'omnivalt';
      $this->method_title = __('Omniva delivery', 'omnivalt');
      $this->method_description = __('Shipping methods for Omniva', 'omnivalt');

      // Initialize provider-specific API metadata, including the OMX integration header.
      new OmnivaLt_Api();
      $this->omnivalt_api_int = new OmnivaLt_Api_International();
      $this->omnivalt_configs = OmnivaLt_Core::get_configs();
      $this->shipping_methods = OmnivaLt_Method::get_all_shipping_methods();

      // Destination countries
      foreach ( $this->omnivalt_configs['shipping_params'] as $ship_params ) {
        foreach ( $ship_params['shipping_sets'] as $country => $set ) {
          if ( $country === 'call' ) continue;
          if ( ! isset($this->destinations_countries[$country]) ) {
            $country_name = $country;
            if ( isset($this->omnivalt_configs['shipping_params'][$country]['title']) ) {
              $country_name = $this->omnivalt_configs['shipping_params'][$country]['title'];
            }
            $this->destinations_countries[$country] = $country_name;
          }
        }
      }

      // Availability, Countries and other required Woocommerce functions
      $this->availability = 'including';
      $this->countries = array_unique(array_merge(array_keys($this->destinations_countries), $this->omnivalt_api_int->get_all_available_countries()));

      $this->init();

      $this->enabled = isset($this->settings['enabled']) ? $this->settings['enabled'] : 'yes';
      $this->title = isset($this->settings['title']) ? $this->settings['title'] : __('Omniva delivery', 'omnivalt');

      // Default values
      if ( empty($this->settings['api_country']) ) {
        $this->settings['api_country'] = $this->get_default_api_country();
      }
      foreach ( $this->shipping_methods as $method_key => $method ) {
        if ( empty($this->settings['method_' . $method['key']]) ) {
          $this->settings['method_' . $method['key']] = 'no';
        }
      }
    }

    /**
     * Init your settings
     *
     * @access public
     * @return void
     */
    public function init()
    {
      $this->init_settings();
    }

    private function add_required_mark( $title )
    {
      return $title . ' <span style="color: red;">*</span>';
    }

    private function get_default_api_country()
    {
      $locale = strtolower((string) get_locale());
      $language = substr($locale, 0, 2);
      $locale_countries = array(
        'lt' => 'LT',
        'lv' => 'LV',
        'et' => 'EE',
      );

      return isset($locale_countries[$language]) ? $locale_countries[$language] : 'LT';
    }

    /**
     * Define settings field for this shipping
     * @return void
     */
    public function init_form_fields()
    {
      $countries_options = array();
      foreach ($this->omnivalt_configs['shipping_params'] as $country_code => $ship_params) {
        $countries_options[$country_code] = $country_code . ' - ' . OmnivaLt_Wc::get_country_name($country_code);
      }

      $order_status_options = OmnivaLt_Wc_Order::get_all_statuses();

      $active_omx = ($this->omnivalt_configs['api']['type'] === 'omx');
      $feature_not_available_txt = '<br/><b>' . __('This feature is not working yet', 'omnivalt') . '.</b>';
      $feature_not_allowed_txt = '<br/><b>' . __('This feature is not allowed', 'omnivalt') . '.</b>';
      
      $fields = array(
        'enabled' => array(
          'title' => __('Enable', 'omnivalt'),
          'type' => 'checkbox',
          'description' => sprintf(__('Activate this plugin and allow to use %s methods', 'omnivalt'), $this->method_title),
          //'desc_tip' => true,
          'default' => 'yes',
        )
      );
      $fields['hr_api'] = array(
        'type' => 'hr',
        'title' => __('API', 'omnivalt'),
      );
      if ( ! $active_omx ) {
        $fields['api_url'] = array(
          'title' => __('API URL', 'omnivalt'),
          'type' => 'text',
          'default' => 'https://edixml.post.ee',
          'description' => __('Change only if want use custom API URL.', 'omnivalt') . ' ' . sprintf(__('Default Omniva API URL is %s', 'omnivalt'),'<code>https://edixml.post.ee</code>'),
        );
      }
      $fields['api_user'] = array(
        'title' => __('API user', 'omnivalt'),
        'type' => 'text',
      );
      $fields['api_pass'] = array(
        'title' => __('API password', 'omnivalt'),
        'type' => 'password',
      );
      $fields['api_country'] = array(
        'title' => __('API account country', 'omnivalt'),
        'type'    => 'select',
        'options' => array(
          'LT' => OmnivaLt_Wc::get_country_name('LT'),
          'LV' => OmnivaLt_Wc::get_country_name('LV'),
          'EE' => OmnivaLt_Wc::get_country_name('EE'),
        ),
        'default' => $this->get_default_api_country(),
        'description' => __('Choose the country of Omniva business customer support from which you received API logins.', 'omnivalt'),
      );
      $fields['hr_shop'] = array(
        'type' => 'hr',
        'title' => __('Sender information', 'omnivalt'),
      );
      $fields['company'] = array(
        'title' => $this->add_required_mark(__('Company name', 'omnivalt')),
        'type' => 'text',
      );
      $fields['shop_name'] = array(
        'title' => $this->add_required_mark(__('Shop name', 'omnivalt')),
        'type' => 'text',
      );
      $fields['shop_city'] = array(
        'title' => $this->add_required_mark(__('Shop city', 'omnivalt')),
        'type' => 'text',
      );
      $fields['shop_address'] = array(
        'title' => $this->add_required_mark(__('Shop address', 'omnivalt')),
        'type' => 'text',
      );
      $fields['shop_postcode'] = array(
        'title' => $this->add_required_mark(__('Shop postcode', 'omnivalt')),
        'type' => 'text',
      );
      $fields['shop_countrycode'] = array(
        'title' => $this->add_required_mark(__('Shop country code', 'omnivalt')),
        'type'    => 'select',
        'class' => 'checkout-style pickup-point',
        'options' => $countries_options,
        'default' => 'LT',
      );
      $fields['shop_phone'] = array(
        'title' => __('Shop phone number', 'omnivalt'),
        'type' => 'text',
        'description' => __('The value of this field is used only if the mobile number is not entered.', 'omnivalt'),
      );
      $desc = (isset($this->omnivalt_configs['additional_services']['delivery_confirmation_sms'])) ? sprintf(__('Required mobile phone number if want use service "%s".', 'omnivalt'), $this->omnivalt_configs['additional_services']['delivery_confirmation_sms']['title']) : false;
      $fields['shop_mobile'] = array(
        'title' => $this->add_required_mark(__('Shop mobile number', 'omnivalt')),
        'type' => 'text',
        'description' => $desc,
      );
      $fields['shop_email'] = array(
        'title' => $this->add_required_mark(__('Shop email', 'omnivalt')),
        'type' => 'text',
      );
      $fields['bank_account'] = array(
        'title' => __('Bank account', 'omnivalt'),
        'type' => 'text',
        'description' => __('Required if want to use the "Cash On Delivery" (COD) payment method.', 'omnivalt'),
      );
      $fields['pick_up_start'] = array(
        'title' => __('Courier collection window', 'omnivalt'),
        'type' => 'pickup_window',
        'end_field_key' => 'pick_up_end',
        'default' => '08:00',
      );
      $fields['pick_up_end'] = array(
        'type' => 'pickup_window_end',
        'default' => '17:00',
      );
      $fields['send_off'] = array(
        'title' => __('Send off type', 'omnivalt'),
        'type' => 'select',
        'description' => __('Send from store type.', 'omnivalt'),
        'options' => array(
          'pt' => __('Parcel machine', 'omnivalt'),
          'c' => __('Courier', 'omnivalt'),
          'po' => __('Post office', 'omnivalt'),
          'lc' => __('Logistics center', 'omnivalt'),
        )
      );
      $fields['hr_methods'] = array(
        'type' => 'hr',
        'title' => __('Shipping methods', 'omnivalt'),
      );
      foreach ( OmnivaLt_Method::get_all_shipping_methods() as $method_key => $method ) {
        $exists = false;
        foreach ( $this->omnivalt_configs['shipping_params'] as $ship_params ) {
          if ( in_array($method_key, $ship_params['methods']) ) {
            $exists = true;
          }
        }
        if ( ! $exists ) continue;

        $fields['method_' . $method['key']] = array(
          'title' => $method['title'],
          'type' => 'checkbox',
          'description' => $method['description'],
          'custom_attributes' => array(
            'data-method' => $method_key,
          ),
        );
      }
      $fields['txt_returns'] = array(
        'title' => __('Returns', 'omnivalt'),
        'type' => 'string',
        'text' => __('Please contact Omniva about parcels returns.', 'omnivalt'),
      );
      $fields['hr_prices'] = array(
        'type' => 'hr',
        'title' => __('Delivery countries and prices', 'omnivalt'),
      );
      foreach ( $this->destinations_countries as $country_code => $country_name ) {
        $fields['prices_' . $country_code] = array(
          'type' => 'prices_box',
          'lang' => $country_code,
        );
      }
      foreach ( $this->omnivalt_api_int->get_available_packages() as $package_key => $package_countries ) {
        $fields['prices_' . $package_key] = array(
          'type' => 'prices_box',
          'plan' => $package_key,
          'regions' => array_keys($package_countries),
        );
      }
      $fields['hr_settings'] = array(
        'type' => 'hr',
        'title' => __('Shipping methods settings', 'omnivalt'),
      );
      $fields['price_based_on'] = array(
        'title' => __('Shipping cost based on', 'omnivalt'),
        'type' => 'select',
        'description' => __('Select which cart price you want to use to calculate the shipping cost.', 'omnivalt'),
        'options' => array(
          'subtotal_tax' => __('Cart with tax before discounts', 'omnivalt'),
          'subtotal_no_tax' => __('Cart without tax before discounts', 'omnivalt'),
          'total_tax' => __('Cart with tax after discounts', 'omnivalt'),
          'total_no_tax' => __('Cart without tax after discounts', 'omnivalt'),
        ),
        'default' => 'total_tax'
      );
      foreach ( OmnivaLt_Method::get_all_shipping_methods() as $method_key => $method ) {
        $fields['weight_' . $method['key']] = array(
          'title' => sprintf(__('Max cart weight (%1$s) for %2$s', 'omnivalt'), 'kg', strtolower($method['title'])),
          'type' => 'number',
          'custom_attributes' => array(
            'step' => 0.001,
            'min' => 0
          ),
          'description' => sprintf(__('Maximum allowed all cart products weight for %s.', 'omnivalt'), strtolower($method['title'])),
          'default' => $method['max_weight'],
          'class' => 'omniva_' . $method_key,
        );
      }
      $fields['size_pt'] = array(
        'title' => sprintf(__('Max cart size (%s) for parcel machine', 'omnivalt'), get_option('woocommerce_dimension_unit')),
        'type' => 'dimensions',
        'description' => __('Maximum cart size for parcel machines. Leave all empty to disable.', 'omnivalt') . '<br/>' . __('Preliminary cart size is calculated by trying to fit all products by taking their dimensions (boxes) indicated in their settings.', 'omnivalt'),
        'class' => 'omniva_terminal'
      );
      /*$fields['size_c'] = array(
        'title' => sprintf(__('Max size (%s) for courier', 'omnivalt'),get_option('woocommerce_dimension_unit')),
        'type' => 'dimensions',
        'description' => __('Maximum product size for courier. Leave all empty to disable.', 'omnivalt') . '<br/>' . __('If the length, width or height of at least one product exceeds the specified values, then it will not be possible to select the courier delivery method for the whole cart.', 'omnivalt')
      );*/
      $fields['restricted_categories'] = array(
        'title' => __('Disable for specific categories', 'omnivalt'),
        'type' => 'multiselect',
        'class' => 'omnivalt-multiselect',
        'description' => __('Select categories for which you want to disable the Omniva method', 'omnivalt'),
        'options' => $this->omnivalt_get_categories(),
        //'desc_tip' => true,
        'required' => false,
        'custom_attributes' => array(
          'data-placeholder' => __('Select Categories', 'omnivalt'),
          'data-name' => 'restricted_categories'
        ),
      );
      $fields['restricted_shipclass'] = array(
        'title' => __('Disable for specific shipping classes', 'omnivalt'),
        'type' => 'multiselect',
        'class' => 'omnivalt-multiselect',
        'description' => __('Select shipping classes for which you want to disable the Omniva method', 'omnivalt'),
        'options' => $this->omnivalt_get_shipping_classes(),
        //'desc_tip' => true,
        'required' => false,
        'custom_attributes' => array(
          'data-placeholder' => __('Select Shipping classes', 'omnivalt'),
          'data-name' => 'restricted_shipclass'
        ),
      );
      $fields['auto_select'] = array(
        'title' => __('Automatic parcel machine selection', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Automatically select parcel machine by postcode.', 'omnivalt'),
        'default' => 'yes',
        'class' => 'omniva_terminal'
      );
      $fields['verify_phone'] = array(
        'title' => __('Check phone format', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('On the checkout page, check if the entered mobile phone number format is correct.', 'omnivalt'),
        'default' => '',
      );
      $fields['hr_design'] = array(
        'type' => 'hr',
        'title' => __('Design', 'omnivalt'),
      );
      $fields['show_map'] = array(
        'title' => __('Map', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Show map of parcel machines.', 'omnivalt'),
        'default' => 'yes',
        'class' => 'omniva_terminal'
      );
      $fields['label_design'] = array(
        'title' => __('Address card design', 'omnivalt'),
        'type' => 'select',
        'description' => __('Choose what the shipping method address card will be displayed on the Cart and Checkout pages.', 'omnivalt'),
        'options' => array(
          'classic' => 'Omniva ' . strtolower(__('Parcel machine', 'omnivalt')),
          'full' => 'LOGO Omniva ' . strtolower(__('Parcel machine', 'omnivalt')),
          'logo' => 'LOGO ' . __('Parcel machine', 'omnivalt'),
          'short' => __('Parcel machine', 'omnivalt'),
        )
      );
      $fields['position'] = array(
        'title' => __('Positions', 'omnivalt'),
        'type' => 'position',
        'description' => __('Position of each Omniva delivery method in shipping methods list on Checkout page.', 'omnivalt') . '<br/>' . __('NOTE', 'omnivalt') . ': ' . __('Positioning may be affected by other plugins or functions used in the theme.', 'omnivalt'),
      );
      $fields['hr_orders'] = array(
        'type' => 'hr',
        'title' => __('Orders', 'omnivalt'),
      );
      $fields['track_info_in_email'] = array(
        'title' => __('Show tracking information in emails', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Show tracking information in WooCommerce Order emails.', 'omnivalt'),
        'default' => 'yes',
      );
      $fields['tracking_auto_status_enabled'] = array(
        'title' => __('Automatically change order status from shipment tracking', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('When enabled, tracking status rules can change an order status. Orders in Cancelled, Refunded or Failed status are exempt from these rules.', 'omnivalt'),
        'default' => 'no',
      );
      $fields['tracking_status_rules'] = array(
        'title' => __('Shipment tracking status rules', 'omnivalt'),
        'type' => 'tracking_status_rules',
        'description' => __('Choose a WooCommerce order status for each shipment tracking status. For multi-parcel orders, choose whether any or all linked shipments must currently be in that status before the order changes.', 'omnivalt'),
        'default' => wp_json_encode(OmnivaLt_Tracking_Automations::default_rules()),
        'class' => 'omniva_tracking_auto',
      );
      $fields['tracking_alerts_enabled'] = array(
        'title' => __('Send email when selected shipment events occur', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Choose which shipment events send an email alert to the store team.', 'omnivalt'),
        'default' => OmnivaLt_Tracking_Automations::alerts_enabled(OmnivaLt_Core::get_settings()) ? 'yes' : 'no',
      );
      $fields['tracking_alert_returning'] = array(
        'title' => __('Shipment starts returning', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Send one alert when a shipment enters the Returning status.', 'omnivalt'),
        'default' => 'no',
        'class' => 'omniva_tracking_alert_event',
      );
      $fields['tracking_alert_missing'] = array(
        'title' => __('Shipment is missing', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Send one alert when Omniva reports that a shipment is missing from a parcel machine.', 'omnivalt'),
        'default' => 'no',
        'class' => 'omniva_tracking_alert_event',
      );
      $fields['tracking_alert_stopped'] = array(
        'title' => __('Shipment movement stops', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Send one alert when Omniva reports stopped shipment movement.', 'omnivalt'),
        'default' => 'no',
        'class' => 'omniva_tracking_alert_event',
      );
      $fields['tracking_alert_recipient_emails'] = array(
        'title' => __('Send tracking alerts to', 'omnivalt'),
        'type' => 'textarea',
        'default' => '',
        'description' => __('Enter store team email addresses, one per line or separated by commas. Leave blank to use the default store recipients.', 'omnivalt'),
        'class' => 'omniva_tracking_alert_recipient',
      );
      $fields['auto_generate_labels'] = array(
        'title' => __('Automatic address card generation', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Automatically generate Omniva address cards when the order changes to the selected status.', 'omnivalt'),
        'default' => 'no',
      );
      $fields['auto_generate_label_status'] = array(
        'title' => __('Generate address card when order changes to', 'omnivalt'),
        'type' => 'select',
        'options' => $order_status_options,
        'default' => 'wc-processing',
        'description' => __('Select the order status that triggers automatic address card generation.', 'omnivalt'),
        'class' => 'omniva_auto_labels',
      );
      $fields['auto_generate_only_payment'] = array(
        'title' => __('Generate address cards only on automatic status change', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Generate address cards only when the status changes automatically (e.g. after payment is received), not when an administrator changes it manually.', 'omnivalt'),
        'default' => 'no',
        'class' => 'omniva_auto_labels',
      );
      $fields['email_labels_to_admin'] = array(
        'title' => __('Email address cards to admin', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Attach the generated address card PDF to the WooCommerce new order admin email.', 'omnivalt'),
        'default' => 'no',
        'class' => 'omniva_auto_labels',
      );
      $fields['hr_labels'] = array(
        'type' => 'hr',
        'title' => __('Address cards', 'omnivalt'),
      );
      $fields['print_type'] = array(
        'title' => __('Address cards print type', 'omnivalt'),
        'type' => 'select',
        'options' => array(
          '1' => __('Original (single address card)', 'omnivalt'),
          '4' => __('A4 (4 address cards)', 'omnivalt')
        ),
        'default' => '4',
        'description' => __('How many address cards to print per page.', 'omnivalt')
      );
      $inline_variables = '';
      foreach ( $this->omnivalt_configs['text_variables'] as $key => $title ) {
        $inline_variables .= '<br/><code>{' . $key . '}</code> - ' . $title;
      }
      $fields['label_note'] = array(
        'title' => __('Note on address card', 'omnivalt'),
        'type' => 'text',
        'description' => sprintf(__('Show note or other comment on address card. You can use this variables: %s', 'omnivalt'), $inline_variables),
        'custom_attributes' => array(
          'maxlength' => 128,
        ),
      );
      $fields['email_created_label'] = array(
        'title' => __('Send email when a address card is created', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Send an email to customer with tracking code, when the address card is generated.', 'omnivalt') . '<br/>' . sprintf(__('To override email template, copy template file from %1$s to your theme %2$s directory.', 'omnivalt'), '<code>wp-content/plugins/omniva-woocommerce/templates/emails</code>', '<code>wp-content/themes/theme-name/omniva/emails</code>'),
        'default' => ''
      );
      $fields['email_created_label_subject'] = array(
        'title' => '',
        'type' => 'text',
        'description' => __('Custom email subject (this field value not translating into other languages).', 'omnivalt'),
        'placeholder' => __('Your order shipment has been registered', 'omnivalt')
      );
      $registered_rule_active = null !== OmnivaLt_Tracking_Automations::registered_status_rule(OmnivaLt_Core::get_settings());
      $fields['status_created_label'] = array(
        'title' => __('Change Order status when a address card is created', 'omnivalt'),
        'type' => 'select',
        'options' => array_merge(['' => '- ' . __('Do not change', 'omnivalt') . ' -'], $order_status_options),
        'default' => '',
        'description' => __('The order status will be changed to selected when the shipment address card is generated.', 'omnivalt') . ' <span role="status" class="omnivalt-label-status-overridden' . ($registered_rule_active ? '' : ' hidden') . '">' . sprintf(
          /* translators: %s: The Registered shipment tracking status. */
          esc_html__('The %s tracking rule takes priority over this setting.', 'omnivalt'),
          esc_html__('Registered', 'omnivalt')
        ) . '</span>'
      );
      $fields['send_email_on_arrive'] = array(
        'title' => __('Send email on shipment arrive', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Send email to customer from Omniva, when the shipment arrives at the terminal.', 'omnivalt'),
        'default' => '',
        'class' => 'omniva_terminal'
      );
      $fields['send_return_code'] = array(
        'title' => __('Send return code', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __("Please note that extra charges may apply. For more information, contact your Omniva`s business customer support.", 'omnivalt'),
        'default' => '',
      );
      $fields['hr_manifest'] = array(
        'type' => 'hr',
        'title' => __('Manifest', 'omnivalt'),
      );
      $fields['manifest_enable'] = array(
        'title' => __('Enable manifest print', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Allow print manifest. Disable this option will hide table manifest column and manifest generation buttons.', 'omnivalt'),
        'default' => 'yes',
      );
      $fields['manifest_show_barcode'] = array(
        'title' => __('Show barcode in manifest', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Show barcode image in manifest.', 'omnivalt'),
        'default' => 'yes',
      );
      $fields['hr_pickup'] = array(
        'type' => 'hr',
        'title' => __('Shipment collect', 'omnivalt'),
      );
      $field_custom_attributes = array(
        'maxlength' => 120,
      );
      if (!$active_omx) $field_custom_attributes['disabled'] = true;
      $fields['pickup_comment'] = array(
        'title' => __('Comment to the courier', 'omnivalt'),
        'type' => 'text',
        'description' => __('A comment that will be sent with the courier call request', 'omnivalt') . ((!$active_omx) ? '.' . $feature_not_allowed_txt : ''),
        'custom_attributes' => $field_custom_attributes,
      );
      $fields['hr_debug'] = array(
        'type' => 'hr',
        'title' => __('Debug', 'omnivalt'),
      );
      $fields['debug_mode'] = array(
        'title' => __('Enable debug mode', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Enable request and response logging.', 'omnivalt') . ' ' . sprintf(__('Log files are stored for %d days.', 'omnivalt'), $this->omnivalt_configs['debug']['delete_after']) . '<br/>' . __('Allow to use other debug parameters.', 'omnivalt'),
        'default' => ''
      );
      $fields['debug_notice'] = array(
        'title' => __('Show debug data in WP notice', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Display debug information via WP notice at the top of the web page after some action', 'omnivalt'),
        'default' => '',
        'class' => 'omniva_debug'
      );
      $fields['debug_front_js'] = array(
        'title' => __('Show debug data in Checkout', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Display Javascript debug information in the console of the Checkout page', 'omnivalt'),
        'default' => '',
        'class' => 'omniva_debug'
      );
      $fields['debug_front_post_data'] = array(
        'title' => __('Log the received Checkout data', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Save the data in the logs, that is received during the creation of the Order. Sensitive information will not be stored. Intended for use when there is a problem that the delivery method of Omniva is not recognized or the parcel machine is not added to the Order.', 'omnivalt'),
        'default' => '',
        'class' => 'omniva_debug'
      );
      $fields['debug_develop_mode'] = array(
        'title' => __('Enable development mode', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Enable testing mode for features that provide this capability', 'omnivalt') . '.<br/><b>' . __('It is not recommended to use on a website that is already LIVE, as the website data related to the Omniva plugin may be changed', 'omnivalt') . '.</b>',
        'default' => '',
        'class' => 'omniva_debug omniva_dev',
      );
      $fields['debugview_request'] = array(
        'type' => 'debug_window',
        'files' => OmnivaLt_Debug::get_all_files(),
        'title-main' => __('Logs list', 'omnivalt'),
        'title' => __('Logged communications with API', 'omnivalt'),
        'class' => 'omniva_debug'
      );
      $fields['hr_data_retention'] = array(
        'type' => 'hr',
        'title' => __('Data retention', 'omnivalt'),
      );
      $fields['delete_tracking_data_on_uninstall'] = array(
        'title' => __('Delete tracking data on uninstall', 'omnivalt'),
        'type' => 'checkbox',
        'description' => __('Deleting the plugin in WordPress permanently removes its tracking history, sync data and queues. WooCommerce orders, shipment barcodes and Omniva settings are kept.', 'omnivalt'),
        'default' => 'yes',
      );
      $fields['tracking_history_retention'] = array(
        'title' => __('Tracking history retention', 'omnivalt'),
        'type' => 'select',
        'description' => __('For finished shipments, this period starts at the last tracking event. Detailed history is deleted after the period ends. The latest status, last event date and barcode are kept. A shorter period also applies to existing history.', 'omnivalt'),
        'options' => array(
          '30' => __('30 days', 'omnivalt'),
          '60' => __('60 days', 'omnivalt'),
          '90' => __('90 days', 'omnivalt'),
          'unlimited' => __('Unlimited', 'omnivalt'),
        ),
        'default' => OmnivaLt_Tracking_Sync::DEFAULT_HISTORY_RETENTION,
      );
      $fields['hr_end'] = array(
        'type' => 'hr',
      );
      $this->form_fields = $fields;
    }

    /**
     * Normalizes and validates a sender phone number for the selected country.
     *
     * @param string $phone           Raw phone number from the settings form.
     * @param string $default_country ISO country code used for national numbers.
     * @param bool   $mobile          Whether the number must satisfy the mobile pattern.
     * @return string|false Normalized international number or false when invalid.
     */
    private function normalize_sender_phone( $phone, $default_country, $mobile )
    {
      $countries = array(
        'LT' => array('dial_code' => '370', 'phone' => '/^\d{8}$/', 'national_prefixes' => array('8', '0')),
        'LV' => array('dial_code' => '371', 'phone' => '/^\d{8}$/', 'national_prefixes' => array()),
        'EE' => array('dial_code' => '372', 'phone' => '/^\d{7,8}$/', 'national_prefixes' => array()),
        'FI' => array('dial_code' => '358', 'phone' => '/^\d{5,12}$/', 'national_prefixes' => array('0')),
      );
      $phone = preg_replace('/[^\d+]/', '', $phone);

      // Convert the common international dialing prefix to the format used by the API.
      if ( strpos($phone, '00') === 0 ) {
        $phone = '+' . substr($phone, 2);
      }

      $country = strtoupper($default_country);
      $national_number = ltrim($phone, '+');
      $has_international_prefix = strpos($phone, '+') === 0;
      foreach ( $countries as $country_code => $country_data ) {
        if ( strpos($phone, '+' . $country_data['dial_code']) === 0 ) {
          $country = $country_code;
          $national_number = substr($phone, strlen($country_data['dial_code']) + 1);
          $has_international_prefix = true;
          break;
        }
      }

      if ( ! isset($countries[$country]) ) {
        return false;
      }

      $national_prefixes = $countries[$country]['national_prefixes'];

      // National prefixes are valid only in national input. If an international
      // number contains one after its country code, reject it instead of silently
      // converting a malformed number into a different number.
      if ( $has_international_prefix && ! empty($national_number) && in_array($national_number[0], $national_prefixes, true) ) {
        return false;
      }

      if ( ! $has_international_prefix && ! empty($national_number) && in_array($national_number[0], $national_prefixes, true) ) {
        $national_number = substr($national_number, 1);
      }

      $normalized = '+' . $countries[$country]['dial_code'] . $national_number;
      $regex = $mobile ? OmnivaLt_Helper::get_mobile_regex($country) : $countries[$country]['phone'];

      if ( empty($regex) || ! preg_match($regex, $mobile ? $normalized : $national_number) ) {
        return false;
      }

      return $normalized;
    }

    private function normalize_pickup_time( $value, $fallback = false )
    {
      $value = trim((string) $value);

      if ( preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/', $value) ) {
        return $value;
      }

      if ( preg_match('/^(?:[0-9]|1[0-9]|2[0-3])$/', $value) ) {
        return sprintf('%02d:00', (int) $value);
      }

      return $fallback;
    }

    /**
     * Validates sender phone fields before saving the shipping settings.
     *
     * @return bool
     */
    public function process_admin_options()
    {
      $required_fields = OmnivaLt_Helper::get_required_sender_fields();

      $phone_errors = array();
      $pickup_time_errors = array();
      $default_country_field = $this->get_field_key('shop_countrycode');
      $default_country = isset($_POST[$default_country_field]) ? sanitize_key(wp_unslash($_POST[$default_country_field])) : 'LT';
      foreach ( array('shop_phone' => false, 'shop_mobile' => true) as $field_key => $mobile ) {
        $field_name = $this->get_field_key($field_key);
        $value = isset($_POST[$field_name]) ? sanitize_text_field(wp_unslash($_POST[$field_name])) : '';
        if ( empty($value) ) {
          continue;
        }

        $normalized_phone = $this->normalize_sender_phone($value, $default_country, $mobile);
        if ( $normalized_phone === false ) {
          $phone_errors[] = $field_key === 'shop_mobile' ? __('Shop mobile number', 'omnivalt') : __('Shop phone number', 'omnivalt');
          // Preserve the previously saved value when validation fails for one field.
          $_POST[$field_name] = $this->get_option($field_key);
          continue;
        }
        $_POST[$field_name] = $normalized_phone;
      }

      $pickup_start_field = $this->get_field_key('pick_up_start');
      $pickup_end_field = $this->get_field_key('pick_up_end');
      $pickup_start = isset($_POST[$pickup_start_field]) ? sanitize_text_field(wp_unslash($_POST[$pickup_start_field])) : '';
      $pickup_end = isset($_POST[$pickup_end_field]) ? sanitize_text_field(wp_unslash($_POST[$pickup_end_field])) : '';
      $normalized_pickup_start = $this->normalize_pickup_time($pickup_start);
      $normalized_pickup_end = $this->normalize_pickup_time($pickup_end);

      if ( $normalized_pickup_start === false || $normalized_pickup_end === false ) {
        $pickup_time_errors[] = __('Use the 24-hour HH:MM format for the courier collection window.', 'omnivalt');
      } elseif ( $normalized_pickup_start >= $normalized_pickup_end ) {
        $pickup_time_errors[] = __('Courier collection end time must be later than the start time.', 'omnivalt');
      }

      if ( ! empty($pickup_time_errors) ) {
        $_POST[$pickup_start_field] = $this->normalize_pickup_time($this->get_option('pick_up_start'), '08:00');
        $_POST[$pickup_end_field] = $this->normalize_pickup_time($this->get_option('pick_up_end'), '17:00');
      } else {
        $_POST[$pickup_start_field] = $normalized_pickup_start;
        $_POST[$pickup_end_field] = $normalized_pickup_end;
      }

      // Save all values
      $saved = parent::process_admin_options();

      // Add error message if required is empty
      $errors = array();
      foreach ( $required_fields as $field_key => $field_title ) {
        $field_name = $this->get_field_key($field_key);
        $value = isset($_POST[$field_name]) ? trim($_POST[$field_name]) : '';
        if ( empty($value) ) {
          $errors[] = $field_title;
        }
      }
      if ( ! empty($errors) ) {
        WC_Admin_Settings::add_error(__('Settings saved, but some required fields are empty', 'omnivalt') . ': ' . implode(', ', $errors));
      }
      if ( ! empty($phone_errors) ) {
        WC_Admin_Settings::add_error(__('Settings were not changed for invalid phone fields', 'omnivalt') . ': ' . implode(', ', $phone_errors));
      }
      if ( ! empty($pickup_time_errors) ) {
        WC_Admin_Settings::add_error(implode(' ', $pickup_time_errors));
      }

      return $saved;
    }

    public function generate_pickup_window_html( $key, $value )
    {
      $end_field_key = isset($value['end_field_key']) ? $value['end_field_key'] : 'pick_up_end';
      $start_field_key = $this->get_field_key($key);
      $end_field_name = $this->get_field_key($end_field_key);
      $start_value = $this->normalize_pickup_time($this->get_option($key), '08:00');
      $end_value = $this->normalize_pickup_time($this->get_option($end_field_key), '17:00');
      $description_id = $start_field_key . '_description';

      ob_start();
      ?>
      <tr valign="top" class="omnivalt-pickup-window">
        <th scope="row" class="titledesc">
          <label><?php echo esc_html($value['title']); ?></label>
        </th>
        <td class="forminp">
          <fieldset>
            <div class="omnivalt-pickup-window__fields">
              <div class="omnivalt-pickup-window__field">
                <label for="<?php echo esc_attr($start_field_key); ?>"><?php esc_html_e('Start time', 'omnivalt'); ?></label>
                <input type="time" id="<?php echo esc_attr($start_field_key); ?>" name="<?php echo esc_attr($start_field_key); ?>" value="<?php echo esc_attr($start_value); ?>" step="60" required aria-describedby="<?php echo esc_attr($description_id); ?>" />
              </div>
              <div class="omnivalt-pickup-window__field">
                <label for="<?php echo esc_attr($end_field_name); ?>"><?php esc_html_e('End time', 'omnivalt'); ?></label>
                <input type="time" id="<?php echo esc_attr($end_field_name); ?>" name="<?php echo esc_attr($end_field_name); ?>" value="<?php echo esc_attr($end_value); ?>" step="60" required aria-describedby="<?php echo esc_attr($description_id); ?>" />
              </div>
            </div>
            <p id="<?php echo esc_attr($description_id); ?>" class="description"><?php esc_html_e('Use 24-hour time, for example 08:00–17:00.', 'omnivalt'); ?></p>
          </fieldset>
        </td>
      </tr>
      <?php
      return ob_get_clean();
    }

    public function generate_pickup_window_end_html( $key, $value )
    {
      return '';
    }

    public function validate_pickup_window_field( $key, $value )
    {
      return sanitize_text_field($value);
    }

    public function validate_pickup_window_end_field( $key, $value )
    {
      return sanitize_text_field($value);
    }

    public function generate_string_html( $key, $value )
    {
      $class = (isset($value['class'])) ? $value['class'] : '';
      
      $html = '<tr valign="top">';
      $html .= '<th scope="row" class="titledesc"><label>' . $value['title'] . '</label></th>';
      $html .= '<td class="forminp"><fieldset><p class="description">' . $value['text'] . '</p></fieldset></td>';
      $html .= '</tr>';

      return $html;
    }

    public function get_prices_box_data( $key, $value )
    {
      $box_key = $this->get_field_key($key);
      $coupons = OmnivaLt_Wc::get_coupons(OmnivaLt_Filters::settings_coupon_args());
      $destination = array();

      if ( isset($value['lang']) ) {
        $shipping_country = new OmnivaLt_Shipping_Method_Country($value['lang'], $key);
        $destination = array(
          'type' => 'country',
          'key' => $value['lang'],
          'title' => $shipping_country->getTitle(),
          'image_url' => $shipping_country->getImgUrl(),
          'blocks' => array(),
        );

        foreach ( $shipping_country->getMethods() as $method_key => $method ) {
          if ( empty($method['fields']) ) {
            continue;
          }

          $field_builder = new OmnivaLt_Shipping_Method_Field($method['key'], $value['lang']);
          $params = $this->prepare_prices_box_method_params($box_key, $field_builder, $method['fields'], $coupons);
          $params['type'] = $method_key;
          $params['method_key'] = $method['key'];
          $params['title'] = $method['title'];
          $params['show_enable_label'] = false;
          $params['enable']['title'] = sprintf(__('Enable %s','omnivalt'), strtolower($method['title']));
          $params['prices']['type'] = $this->omnivalt_build_price_field($field_builder->buildIdFull('price_type'), $method['fields']['price_type']);
          $params['prices']['type_name'] = $field_builder->buildIdPrefix('price_type');
          $params['prices']['weight'] = $this->omnivalt_build_price_field($field_builder->buildIdFull('price_by_weight'), $method['fields']['price_by_weight']);
          $params['prices']['weight_name'] = $field_builder->buildIdPrefix('price_by_weight');
          $params['prices']['amount'] = $this->omnivalt_build_price_field($field_builder->buildIdFull('price_by_amount'), $method['fields']['price_by_amount']);
          $params['prices']['amount_name'] = $field_builder->buildIdPrefix('price_by_amount');

          if ( array_key_exists('price_by_boxsize', $method['fields']) ) {
            $params['prices']['boxsize'] = $this->omnivalt_build_price_field($field_builder->buildIdFull('price_by_boxsize'), $method['fields']['price_by_boxsize']);
            $params['prices']['boxsize_name'] = $field_builder->buildIdPrefix('price_by_boxsize');
          }

          $renderer = $shipping_country->setCurrentMethodKey($method_key);
          $destination['blocks'][] = array(
            'group_key' => $method['key'],
            'toggle_html' => $renderer->buildSettingsSwitcher($params),
            'block_html' => $renderer->buildSettingsBlock($params),
          );
        }

        return $destination;
      }

      if ( isset($value['plan']) ) {
        $international_data = array(
          'key' => $value['plan'],
          'title' => $this->omnivalt_api_int->get_package_title($value['plan']),
        );
        $shipping_international = new OmnivaLt_Shipping_Method_International($international_data, $key);
        $destination = array(
          'type' => 'plan',
          'key' => $value['plan'],
          'title' => __('International','omnivalt') . ': ' . $shipping_international->getTitle(),
          'image_url' => $shipping_international->getImgUrl(),
          'blocks' => array(),
        );

        foreach ( $shipping_international->getMethods() as $method_key => $method ) {
          if ( empty($method['fields']) ) {
            continue;
          }

          $region_title = $this->omnivalt_api_int->get_region_title($method_key);
          $field_builder = new OmnivaLt_Shipping_Method_Field($method_key, $value['plan']);
          $params = $this->prepare_prices_box_method_params($box_key, $field_builder, $method['fields'], $coupons);
          $params['type'] = $method_key;
          $params['method_key'] = $method_key;
          $params['title'] = $region_title;
          $params['show_enable_label'] = true;
          $params['enable']['title'] = sprintf(__('Enable %s','omnivalt'), $region_title);

          $renderer = $shipping_international->setCurrentMethodKey($method_key);
          $destination['blocks'][] = array(
            'group_key' => 'international',
            'toggle_html' => $renderer->buildSettingsSwitcher($params),
            'block_html' => $renderer->buildSettingsBlock($params),
          );
        }
      }

      return $destination;
    }

    private function prepare_prices_box_method_params( $box_key, $field_builder, $method_fields, $coupons )
    {
      return array(
        'box_key' => $box_key,
        'enable' => array(
          'id' => $this->get_field_key($field_builder->buildIdFull('enable')),
          'name' => $field_builder->buildIdPrefix('enable'),
          'checked' => ($method_fields['enable']) ? 'checked' : '',
          'class' => $field_builder->buildIdPrefix('enable'),
        ),
        'prices' => array(
          'single' => $this->omnivalt_build_price_field($field_builder->buildIdFull('price'), $method_fields['price_single']),
          'single_name' => $field_builder->buildIdPrefix('price_single'),
          'free_enable' => $this->omnivalt_build_price_field($field_builder->buildIdFull('enable_free_from'), $method_fields['enable_free_from']),
          'free_enable_name' => $field_builder->buildIdPrefix('enable_free_from'),
          'free_enable_class' => $field_builder->buildIdPrefix('enable_free'),
          'free' => $this->omnivalt_build_price_field($field_builder->buildIdFull('free_from'), $method_fields['free_from']),
          'free_name' => $field_builder->buildIdPrefix('free_from'),
          'coupon' => $this->omnivalt_build_price_field($field_builder->buildIdFull('coupon'), $method_fields['coupon']),
          'coupon_name' => $field_builder->buildIdPrefix('coupon'),
          'coupon_enable' => $this->omnivalt_build_price_field($field_builder->buildIdFull('enable_coupon'), $method_fields['enable_coupon']),
          'coupon_enable_name' => $field_builder->buildIdPrefix('enable_coupon'),
          'coupon_enable_class' => $field_builder->buildIdPrefix('enable_coupon'),
        ),
        'data' => array(
          'coupons' => $coupons,
        ),
        'other' => array(
          'label' => $this->omnivalt_build_price_field($field_builder->buildIdFull('label'), $method_fields['label']),
          'label_name' => $field_builder->buildIdPrefix('label'),
          'desc' => $this->omnivalt_build_price_field($field_builder->buildIdFull('description'), $method_fields['description']),
          'desc_name' => $field_builder->buildIdPrefix('description'),
        ),
      );
    }

    private function omnivalt_build_price_field( $field_key, $field_value ) {
      return array(
        'id' => $field_key,
        'key' => $this->get_field_key($field_key),
        'value' => $field_value,
      );
    }

    public function validate_prices_box_field( $key, $value ) {
      $values = wp_json_encode($value);
      return $values;
    }

    public function generate_dimensions_html( $key, $value ) {
      $field_key = $this->get_field_key($key);
      $field_class = (isset($value['class'])) ? $value['class'] : '';

      if ( $this->get_option($key) !== '' ) {
        $dim_values = $this->get_option($key);
        if ( is_string($dim_values) ) {
          $dim_values = json_decode($this->get_option($key), true);
        }
      } else {
        $dim_values = array();
      }

      ob_start();
      ?>
      <tr valign="top">
        <th scope="row" class="titledesc">
          <label><?php echo esc_html($value['title']); ?></label>
        </th>
        <td class="forminp">
          <fieldset class="field-dimensions <?php echo $field_class; ?>">
            <input type="number" value="<?php echo $dim_values[0] ?? ''; ?>"
              id="<?php echo esc_html($field_key); ?>_0"
              name="<?php echo esc_html($field_key); ?>[0]"
              min="0.001" step="0.001" placeholder="<?php echo __('Length','omnivalt'); ?>">
            <span>x</span>
            <input type="number" value="<?php echo $dim_values[1] ?? ''; ?>"
              id="<?php echo esc_html($field_key); ?>_1"
              name="<?php echo esc_html($field_key); ?>[1]"
              min="0.001" step="0.001" placeholder="<?php echo __('Width','omnivalt'); ?>">
            <span>x</span>
            <input type="number" value="<?php echo $dim_values[2] ?? ''; ?>"
              id="<?php echo esc_html($field_key); ?>_2"
              name="<?php echo esc_html($field_key); ?>[2]"
              min="0.001" step="0.001" placeholder="<?php echo __('Height','omnivalt'); ?>">
             <span><?php echo get_option('woocommerce_dimension_unit'); ?></span>
            <?php if ( ! empty($value['description']) ) : ?>
              <p class="description"><?php echo __($value['description']); ?></p>
            <?php endif; ?>
          </fieldset>
        </td>
      </tr>
      <?php
      $html = ob_get_contents();
      ob_end_clean();
      return $html;
    }
    public function validate_dimensions_field( $key, $value ) {
      $values = wp_json_encode($value);
      return $values;
    }

    public function generate_position_html( $key, $value ) {
      $field_key = $this->get_field_key($key);
      $field_class = (isset($value['class'])) ? $value['class'] : '';
      $field_values = array();

      if ( $this->get_option($key) !== '' ) {
        $field_values = $this->get_option($key);
        if ( is_string($field_values) ) {
          $field_values = json_decode($this->get_option($key), true);
        }
      }

      $methods = OmnivaLt_Method::get_all_shipping_methods();
      $splited_methods = array_chunk($methods, 5, true);

      ob_start();
      ?>
      <tr valign="top">
        <th scope="row" class="titledesc omnivalt-position-field-title">
          <label><?php echo esc_html($value['title']); ?></label>
          <button type="button" class="omnivalt-position-list__reset" data-settings-position-reset aria-label="<?php esc_attr_e('Reset', 'omnivalt'); ?>" title="<?php esc_attr_e('Reset', 'omnivalt'); ?>">
            <span class="omnivalt-position-list__reset-label"><?php esc_html_e('Reset', 'omnivalt'); ?></span>
            <span class="dashicons dashicons-update" aria-hidden="true"></span>
            <span class="screen-reader-text"><?php esc_html_e('Reset', 'omnivalt'); ?></span>
          </button>
        </th>
        <td class="forminp">
          <fieldset class="field-position <?php echo $field_class; ?>">
            <table>
              <?php foreach ( $splited_methods as $methods_row) : ?>
                <tr>
                  <?php foreach ( $methods_row as $method_key => $method_values ) : ?>
                    <th><?php echo $method_values['title']; ?></th>
                  <?php endforeach; ?>
                </tr>
                <tr>
                  <?php foreach ( $methods_row as $method_key => $method_values ) : ?>
                    <?php $current_value = (isset($field_values[$method_values['key']])) ? $field_values[$method_values['key']] : ""; ?>
                    <td>
                      <input type="number" name="<?php echo esc_html($field_key); ?>[<?php echo esc_html($method_values['key']); ?>]" value="<?php echo esc_html($current_value); ?>" min="0" max="90" step="1" data-position-method-key="<?php echo esc_attr($method_values['key']); ?>">
                    </td>
                  <?php endforeach; ?>
                </tr>
              <?php endforeach; ?>
            </table>
            <p class="description"><?php echo $value['description']; ?></p>
          </fieldset>
        </td>
      </tr>
      <?php
      $html = ob_get_contents();
      ob_end_clean();
      return $html;
    }
    public function validate_position_field( $key, $value ) {
      $values = wp_json_encode($value);
      return $values;
    }

    public function validate_tracking_auto_status_enabled_field( $key, $value )
    {
      if ( 'yes' !== $this->validate_checkbox_field($key, $value) ) {
        return 'no';
      }

      $rules = $this->get_field_value('tracking_status_rules', $this->form_fields['tracking_status_rules'], $this->get_post_data());
      foreach ( OmnivaLt_Tracking_Automations::normalize_rules($rules) as $rule ) {
        if ( '' !== $rule['target'] ) {
          return 'yes';
        }
      }
      return 'no';
    }

    public function validate_tracking_alerts_enabled_field( $key, $value )
    {
      if ( 'yes' !== $this->validate_checkbox_field($key, $value) ) {
        return 'no';
      }

      $post_data = $this->get_post_data();
      foreach ( array('tracking_alert_returning', 'tracking_alert_missing', 'tracking_alert_stopped') as $alert_key ) {
        if ( 'yes' === $this->get_field_value($alert_key, $this->form_fields[$alert_key], $post_data) ) {
          return 'yes';
        }
      }
      return 'no';
    }

    public function validate_tracking_alert_recipient_emails_field( $key, $value )
    {
      if ( null !== $value ) {
        $emails = OmnivaLt_Tracking_Automations::normalize_alert_recipient_emails(is_string($value) ? wp_unslash($value) : $value);
        if ( false !== $emails ) {
          return $emails;
        }
        WC_Admin_Settings::add_error(__('Enter valid email addresses for tracking alerts, one per line or separated by commas.', 'omnivalt'));
      }

      return $this->get_option($key, '');
    }

    public function validate_tracking_history_retention_field( $key, $value )
    {
      if ( is_string($value) && in_array($value, OmnivaLt_Tracking_Sync::HISTORY_RETENTION_VALUES, true) ) {
        return $value;
      }
      return $this->get_option($key);
    }

    public function validate_tracking_status_rules_field( $key, $value )
    {
      if ( ! is_array($value) ) {
        $current = $this->get_option($key, wp_json_encode(OmnivaLt_Tracking_Automations::default_rules()));
        return is_string($current) ? $current : wp_json_encode(OmnivaLt_Tracking_Automations::default_rules());
      }

      $order_statuses = OmnivaLt_Wc_Order::get_all_statuses();
      $tracking_statuses = OmnivaLt_Tracking_Sync::status_labels();
      $rules = OmnivaLt_Tracking_Automations::normalize_rules(array());

      if ( ! empty($value['conditions_present']) ) {
        $conditions = isset($value['conditions']) && is_array($value['conditions']) ? $value['conditions'] : array();
        $used_statuses = array();
        foreach ( $conditions as $condition ) {
          if ( ! is_array($condition) || ! isset($condition['shipment_status']) || ! is_string($condition['shipment_status']) ) {
            continue;
          }
          $tracking_status = sanitize_key(wp_unslash($condition['shipment_status']));
          if ( ! isset($tracking_statuses[$tracking_status]) || isset($used_statuses[$tracking_status]) ) {
            continue;
          }
          $used_statuses[$tracking_status] = true;

          $target = isset($condition['target']) && is_string($condition['target']) ? sanitize_key(wp_unslash($condition['target'])) : '';
          if ( '' === $target || ! isset($order_statuses[$target]) ) {
            continue;
          }
          $scope = isset($condition['scope']) && is_string($condition['scope']) ? sanitize_key(wp_unslash($condition['scope'])) : '';
          if ( ! in_array($scope, array('any', 'all'), true) ) {
            $scope = $rules[$tracking_status]['scope'];
          }
          $rules[$tracking_status] = array('target' => $target, 'scope' => $scope);
        }
      } else {
        // Keep accepting the previous status-keyed shape for integrations and older saved values.
        foreach ( $tracking_statuses as $tracking_status => $label ) {
          $rule = isset($value[$tracking_status]) && is_array($value[$tracking_status]) ? $value[$tracking_status] : array();
          $target = isset($rule['target']) && is_string($rule['target']) ? sanitize_key(wp_unslash($rule['target'])) : '';
          $scope = isset($rule['scope']) && is_string($rule['scope']) ? sanitize_key(wp_unslash($rule['scope'])) : '';
          if ( '' !== $target && ! isset($order_statuses[$target]) ) {
            $target = '';
          }
          if ( ! in_array($scope, array('any', 'all'), true) ) {
            $scope = $rules[$tracking_status]['scope'];
          }
          $rules[$tracking_status] = array('target' => $target, 'scope' => $scope);
        }
      }

      $encoded = wp_json_encode($rules);
      return is_string($encoded) ? $encoded : wp_json_encode(OmnivaLt_Tracking_Automations::default_rules());
    }

    public function generate_tracking_status_rules_html( $key, $value )
    {
      $field_key = $this->get_field_key($key);
      $raw_rules = $this->get_option($key, isset($value['default']) ? $value['default'] : '');
      if ( is_string($raw_rules) ) {
        $decoded = json_decode($raw_rules, true);
        $raw_rules = is_array($decoded) ? $decoded : array();
      }
      $rules = OmnivaLt_Tracking_Automations::normalize_rules($raw_rules);
      $tracking_statuses = OmnivaLt_Tracking_Sync::status_labels();
      $order_statuses = OmnivaLt_Wc_Order::get_all_statuses();
      $condition_rows = array();
      foreach ( $rules as $tracking_status => $rule ) {
        if ( '' !== $rule['target'] ) {
          $condition_rows[] = array(
            'shipment_status' => $tracking_status,
            'target' => $rule['target'],
            'scope' => $rule['scope'],
          );
        }
      }
      if ( empty($condition_rows) ) {
        $condition_rows[] = array('shipment_status' => '', 'target' => '', 'scope' => 'any');
      }

      ob_start();
      ?>
      <tr valign="top" class="omniva_tracking_auto">
        <th scope="row" class="titledesc"><span><?php echo esc_html($value['title']); ?></span></th>
        <td class="forminp">
          <fieldset class="omnivalt-tracking-rule-builder" data-tracking-rule-builder data-tracking-status-count="<?php echo esc_attr((string) count($tracking_statuses)); ?>">
            <legend class="screen-reader-text"><?php esc_html_e('Shipment tracking order status conditions', 'omnivalt'); ?></legend>
            <input type="hidden" name="<?php echo esc_attr($field_key . '[conditions_present]'); ?>" value="1">
            <div class="omnivalt-tracking-rule-builder__header" aria-hidden="true">
              <span><?php esc_html_e('Shipment status', 'omnivalt'); ?></span>
              <span><?php esc_html_e('Change order status to', 'omnivalt'); ?></span>
              <span><?php esc_html_e('For multiple shipments', 'omnivalt'); ?></span>
              <span></span>
            </div>
            <div class="omnivalt-tracking-rule-builder__rows" data-tracking-rule-rows>
              <?php foreach ( $condition_rows as $index => $condition ) : ?>
                <?php echo $this->tracking_status_rule_row_html($field_key, $index, $condition, $tracking_statuses, $order_statuses); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Dynamic values are escaped in the row renderer. ?>
              <?php endforeach; ?>
            </div>
            <template data-tracking-rule-template>
              <?php echo $this->tracking_status_rule_row_html($field_key, '__index__', array('shipment_status' => '', 'target' => '', 'scope' => 'any'), $tracking_statuses, $order_statuses); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Dynamic values are escaped in the row renderer. ?>
            </template>
            <button type="button" class="omnivalt-tracking-rule-builder__add" data-tracking-rule-add>
              <span aria-hidden="true">+</span>
              <?php esc_html_e('Add condition', 'omnivalt'); ?>
            </button>
            <?php if ( ! empty($value['description']) ) : ?>
              <p class="description"><?php echo wp_kses_post($value['description']); ?></p>
            <?php endif; ?>
          </fieldset>
        </td>
      </tr>
      <?php
      return ob_get_clean();
    }

    private function tracking_status_rule_row_html( $field_key, $index, $condition, $tracking_statuses, $order_statuses )
    {
      $row_index = (string) $index;
      $shipment_status = isset($condition['shipment_status']) && is_string($condition['shipment_status']) ? $condition['shipment_status'] : '';
      $target = isset($condition['target']) && is_string($condition['target']) ? $condition['target'] : '';
      $scope = isset($condition['scope']) && is_string($condition['scope']) && in_array($condition['scope'], array('any', 'all'), true) ? $condition['scope'] : 'any';
      $shipment_status_id = $field_key . '_condition_' . $row_index . '_shipment_status';
      $target_id = $field_key . '_condition_' . $row_index . '_order_status';
      $scope_id = $field_key . '_condition_' . $row_index . '_scope';
      $shipment_status_name = $field_key . '[conditions][' . $row_index . '][shipment_status]';
      $target_name = $field_key . '[conditions][' . $row_index . '][target]';
      $scope_name = $field_key . '[conditions][' . $row_index . '][scope]';
      $shipment_color = $shipment_status;
      $target_color = 0 === strpos($target, 'wc-') ? substr($target, 3) : $target;

      ob_start();
      ?>
      <div class="omnivalt-tracking-rule-builder__row" data-tracking-rule-row data-rule-index="<?php echo esc_attr($row_index); ?>">
        <div class="omnivalt-tracking-rule-builder__field omnivalt-tracking-rule-builder__field--shipment">
          <label class="omnivalt-tracking-rule-builder__label" for="<?php echo esc_attr($shipment_status_id); ?>"><?php esc_html_e('Shipment status', 'omnivalt'); ?></label>
          <select id="<?php echo esc_attr($shipment_status_id); ?>" name="<?php echo esc_attr($shipment_status_name); ?>" data-rule-field="shipment_status" data-rule-kind="shipment" data-status="<?php echo esc_attr($shipment_color); ?>">
            <option value="" data-status="" <?php selected($shipment_status, ''); ?>><?php esc_html_e('Select shipment status', 'omnivalt'); ?></option>
            <?php foreach ( $tracking_statuses as $status_key => $status_label ) : ?>
              <option value="<?php echo esc_attr($status_key); ?>" data-status="<?php echo esc_attr($status_key); ?>" <?php selected($shipment_status, $status_key); ?>><?php echo esc_html($status_label); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="omnivalt-tracking-rule-builder__field omnivalt-tracking-rule-builder__field--order">
          <label class="omnivalt-tracking-rule-builder__label" for="<?php echo esc_attr($target_id); ?>"><?php esc_html_e('Change order status to', 'omnivalt'); ?></label>
          <select id="<?php echo esc_attr($target_id); ?>" name="<?php echo esc_attr($target_name); ?>" data-rule-field="target" data-rule-kind="order" data-status="<?php echo esc_attr($target_color); ?>">
            <option value="" data-status="" <?php selected($target, ''); ?>><?php esc_html_e('Select order status', 'omnivalt'); ?></option>
            <?php foreach ( $order_statuses as $status_key => $status_label ) : ?>
              <?php $order_status_slug = 0 === strpos($status_key, 'wc-') ? substr($status_key, 3) : $status_key; ?>
              <option value="<?php echo esc_attr($status_key); ?>" data-status="<?php echo esc_attr($order_status_slug); ?>" <?php selected($target, $status_key); ?>><?php echo esc_html(wp_strip_all_tags($status_label)); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="omnivalt-tracking-rule-builder__field omnivalt-tracking-rule-builder__field--scope">
          <label class="omnivalt-tracking-rule-builder__label" for="<?php echo esc_attr($scope_id); ?>"><?php esc_html_e('For orders with multiple shipments', 'omnivalt'); ?></label>
          <select id="<?php echo esc_attr($scope_id); ?>" name="<?php echo esc_attr($scope_name); ?>" data-rule-field="scope" data-rule-kind="scope">
            <option value="any" <?php selected($scope, 'any'); ?>><?php esc_html_e('Any shipment is in this status', 'omnivalt'); ?></option>
            <option value="all" <?php selected($scope, 'all'); ?>><?php esc_html_e('All shipments are in this status', 'omnivalt'); ?></option>
          </select>
        </div>
        <button type="button" class="omnivalt-tracking-rule-builder__remove" data-tracking-rule-remove aria-label="<?php esc_attr_e('Remove condition', 'omnivalt'); ?>" title="<?php esc_attr_e('Remove condition', 'omnivalt'); ?>">
          <span aria-hidden="true">−</span>
        </button>
      </div>
      <?php
      return ob_get_clean();
    }

    /**
     * Get categories for "restricted_categories" field
     */
    public function omnivalt_get_categories()
    {
      $cats = $this->get_categories_hierarchy();
      $result = [];
          
      foreach ( $cats as $item ) {
        $this->create_categories_list('', $item, $result);
      }

      return $result;
    }

    /**
     * Makes a list of categories to select from in settings page. array(lowest cat id => full cat path name)
     */
    private function create_categories_list( $prefix, $data, &$results )
    {
      if ( $prefix ) {
        $prefix = $prefix . ' &gt; ';
        $results[$data->term_id] = $prefix . $data->name;
      }
      $children = isset($data->children) && is_array($data->children) ? $data->children : array();
      if ( empty($children) ) {
        $results[$data->term_id] = $prefix . $data->name;

        return true;
      }

      foreach ( $children as $child ) {
        $this->create_categories_list($prefix . $data->name, $child, $results);
      }
    }

    private function get_categories_hierarchy( $parent = 0 )
    {
      $taxonomy = 'product_cat';
      $orderby = 'name';
      $hide_empty = 0;

      $args = array(
        'taxonomy'   => $taxonomy,
        'parent'     => $parent,
        'orderby'    => $orderby,
        'hide_empty' => $hide_empty,
      );

      $args['taxonomy'] = apply_filters('get_categories_taxonomy', $args['taxonomy'], $args);
      $cats = get_terms( $args );
      $children = array();

      if ( is_wp_error($cats) ) {
        OmnivaLt_Debug::log_error($cats->get_error_message());
        return array();
      }

      foreach( $cats as $cat ) {
        $children[ $cat->term_id ] = (object) array(
          'term_id' => $cat->term_id,
          'name' => $cat->name,
          'children' => $this->get_categories_hierarchy( $cat->term_id ),
        );
      }

      return $children;
    }

    /**
     * Get shipping classes for "restricted_shipclass" field
     */
    public function omnivalt_get_shipping_classes()
    {
      $result = [];
      $shipping_classes = $this->get_all_shipping_classes();
          
      foreach ( $shipping_classes as $item ) {
        $this->create_categories_list('', $item, $result);
      }

      return $result;
    }

    private function get_all_shipping_classes()
    {
      $taxonomy = 'product_shipping_class';
      $orderby = 'name';
      $hide_empty = 0;

      $args = array(
        'orderby'    => $orderby,
        'hide_empty' => $hide_empty,
      );

      $shipping_classes = OmnivaLt_Compatibility::get_terms($taxonomy, $args);

      if ( is_wp_error($shipping_classes) ) {
        OmnivaLt_Debug::log_error($shipping_classes->get_error_message());
        return array();
      }

      return $shipping_classes;
    }

    public function generate_debug_window_html( $key, $value ) {
      $field_class = (isset($value['class'])) ? $value['class'] : '';
      $files = (isset($value['files'])) ? $value['files'] : array();
      $files_dir = OmnivaLt_Debug::$_debug_dir;
      $files_subtitle = (isset($value['subtitle'])) ? $value['subtitle'] : '';
      $main_title = (isset($value['title-main'])) ? $value['title-main'] : '';

      ob_start();
      ?>
      <tr class="omniva-debugview" valign="top">
        <th scope="row" class="titledesc">
          <label><?php echo esc_html($main_title); ?></label>
        </th>
        <td class="forminp">
          <fieldset class="field-debug <?php echo $field_class; ?>">
            <span class="title"><?php echo esc_html($value['title']); ?></span>
            <?php if ( empty($files) ) : ?>
              <textarea readonly rows="2" style="width:100%">- <?php echo __('Debug files still not created','omnivalt'); ?> -</textarea>
            <?php else : ?>
              <?php foreach ( $files as $file_data ) : ?>
                <div class="debug-row">
                  <?php
                  $file_path = $files_dir . $file_data['name'];
                  $file = fopen($file_path, 'r');
                  if ( filesize($file_path) > 0 ) {
                    $file_content = fread($file,filesize($file_path));
                  } else {
                    $file_content = '- ' . __('File is empty','omnivalt') . ' -';
                  }
                  fclose($file);
                  if ( ! empty($file_data['day']) ) {
                    $date = date("Y-m-d H:i:s", strtotime($file_data['day'] . ' ' . $file_data['time']));
                  } else {
                    $date = __('Date unknown', 'omnivalt');
                  }
                  $subtitle = '';
                  if ( empty($files_subtitle) ) {
                    $all_subtitles = array(
                      'request' => __('Request', 'omnivalt'),
                      'response' => __('Response', 'omnivalt'),
                    );
                    foreach ( $all_subtitles as $subtitle_key => $subtitle_value ) {
                      if ( false !== strpos($file_data['name'], $subtitle_key) ) {
                        if ( ! empty($subtitle) ) $subtitle .= '/';
                        $subtitle .= $subtitle_value;
                      }
                    }
                  }
                  ?>
                  <span class="date"><?php echo trim(esc_html($subtitle) . ' ' . esc_html($date)); ?></span>
                  <textarea readonly rows="11" style="width:100%;display:none;"><?php echo $file_content; ?></textarea>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </fieldset>
        </td>
      </tr>
      <?php
      $html = ob_get_contents();
      ob_end_clean();
      return $html;
    }

    /**
     * This function is used to calculate the shipping cost. Within this function we can check for weights, dimensions and other parameters.
     *
     * @access public
     * @param mixed $package
     * @return void
     */
    public function calculate_shipping( $package = array() )
    {
      $country = $package["destination"]["country"];
      $cart = OmnivaLt_Wc::get_cart();
      if ( empty($cart) || empty($cart->cart_contents) ) {
        return;
      }
      $cart_amount = $this->get_cart_amount($cart);
      $products = OmnivaLt_Shipmethod_Helper::get_splited_cart_products($package['contents']);

      $prices_key = (array_key_exists($country, $this->omnivalt_configs['shipping_params'])) ? 'prices_' . $country : 'prices_LT';
      $shipping_country = new OmnivaLt_Shipping_Method_Country($country, $prices_key);
      foreach ( $shipping_country->getMethods() as $method_key => $method ) {
        if ( ! OmnivaLt_Shipmethod_Helper::is_rate_allowed($method['key'], $country) || $this->settings['method_' . $method['key']] != 'yes' ) {
          continue;
        }
        $shipping_country->setCurrentMethodKey($method_key);
        $this->add_shipping_rate($package, $country, $shipping_country, $cart_amount);
      }

      foreach ( $this->omnivalt_api_int->get_available_packages() as $package_key => $package_zones ) {
        foreach ( $package_zones as $zone => $zone_countries ) {
          if ( in_array($country, $zone_countries) ) {
            $prices_key = 'prices_' . $package_key;
            $international_data = array(
              'key' => $package_key,
              'title' => $this->omnivalt_api_int->get_package_title($package_key),
              'country' => $country,
            );
            $shipping_international = new OmnivaLt_Shipping_Method_International($international_data, $prices_key);
            $shipping_international->setCurrentMethodKey($zone);
            $shipping_international->setCartProducts($products);
            if ( ! $shipping_international->ifServiceAvaible() ) {
              continue;
            }
            $this->add_shipping_rate($package, $country, $shipping_international, $cart_amount);
          }
        }
      }
    }

    private function get_cart_amount( $cart )
    {
      $based_on = (isset($this->settings['price_based_on'])) ? $this->settings['price_based_on'] : 'total_tax';
      $value = 0;

      $cart_subtotal = (float) $cart->get_subtotal(); // Products subtotal (excluding tax and before discounts)
      $cart_tax = (float) $cart->get_subtotal_tax(); // Total product tax amount (before discounts)
      $cart_after_discount = (float) $cart->get_cart_contents_total(); // Products subtotal (excluding tax, after discounts)
      $cart_discount_total = (float) $cart->get_cart_discount_total(); // Total discount amount (excluding tax)
      $cart_discount_tax = (float) $cart->get_cart_discount_tax_total(); // Tax reduced by discounts
      $shipping_total = (float) $cart->get_shipping_total(); // Shipping cost (excluding tax)
      $shipping_tax = (float) $cart->get_shipping_tax(); // Shipping tax amount
      $order_total = (float) $cart->get_total('edit'); // Final order total

      switch ( $based_on ) {
        case 'subtotal_tax': // With tax before discounts
          $value = $cart_subtotal + $cart_tax;
          break;
        case 'subtotal_no_tax': // Without tax before discounts
          $value = $cart_subtotal;
          break;
        case 'total_tax': // With tax after discounts
          $value = $cart_after_discount + $cart_tax - $cart_discount_tax;
          break;
        case 'total_no_tax': // Without tax after discounts
          $value = $cart_after_discount;
          break;
        default:
          $value = $cart_after_discount + $cart_tax - $cart_discount_tax;
          break;
      }

      return round($value, 2);
    }

    private function add_shipping_rate( $package, $country, $shipping_method, $cart_amount )
    {
      $weight = 0;
      $products_for_dim = array();
      $show = true;
      $method = $shipping_method->getCurrentMethod();
      $prices = $shipping_method->getSettings();

      if ( empty($method['key'])
        || ! $method['fields']['enable']
      ) {
        return;
      }
      
      foreach ( $package['contents'] as $item_id => $values ) {
        $product = $values['data'];
        if ( $product->get_weight() ) {
          $weight = $weight + $product->get_weight() * $values['quantity'];
        }
        for ( $i = 0; $i < $values['quantity']; $i++ ) {
          array_push($products_for_dim, $product);
        }
      }
      $weight = OmnivaLt_Wc::get_weight($weight, 'kg');

      $check_restrictions = OmnivaLt_Shipmethod_Helper::check_restrictions($this->settings, $method['key'], $weight, $products_for_dim);

      if ( ! $check_restrictions ) {
        return;
      }

      $amount_data = $shipping_method->getCartMethodAmount($weight, $cart_amount, false);
      $amount = $amount_data['amount'];

      if ( empty($amount) && $amount !== 0 && $amount !== '0' ) {
        return;
      }
      
      $meta_data = array(
        __('Carrier', 'omnivalt') => 'Omniva',
      );
      $meta_data = array_merge($meta_data, $amount_data['meta_data']);
      
      if ( $shipping_method->isCartMethodFreeByValue($cart_amount)
        || $shipping_method->isCartMethodFreeByCoupon($package['applied_coupons'])
      ) {
        $amount = 0.0;
      }

      $rate = array(
        'id' => OmnivaLt_Omniva_Order::get_method_id_from_key($method['key']),
        'label' => OmnivaLt_Shipmethod_Helper::get_rate_name($method, $country, $this->settings),
        'cost' => $amount,
        'meta_data' => $meta_data,
      );

      if ( 'pt' === $method['key'] && OmnivaLt_Picapac::is_supported_country($country) ) {
        $picapac_rate = $rate;
        $picapac_rate['id'] = OmnivaLt_Picapac::get_rate_id();
        $picapac_rate['label'] = OmnivaLt_Picapac::get_label();
        $this->add_rate($picapac_rate);
      }

      $this->add_rate($rate);
    }
  }
}
