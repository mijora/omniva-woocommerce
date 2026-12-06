<?php
class OmnivaLt_Compat_Wpo_Pdf_Invoices
{
  private const MIN_WPO_VERSION = '2.7.0';
  private const DELIVERY_ADDRESS_SETTING = 'omnivalt_display_delivery_address';

  /**
   * Register the integration for WP Overnight 2.7.0 and later.
   *
   * WP Overnight 3.7.0 and later use the PDF-specific settings filter.
   *
   * @return void
   */
  public static function register_hooks()
  {
    if ( ! defined('WPO_WCPDF_VERSION') || version_compare(WPO_WCPDF_VERSION, self::MIN_WPO_VERSION, '<') ) {
      return;
    }

    if ( version_compare(WPO_WCPDF_VERSION, '3.7.0', '>=') ) {
      add_filter('wpo_wcpdf_invoice_pdf_settings_fields', array(__CLASS__, 'add_delivery_address_setting'), 10, 2);
    } else {
      add_filter('wpo_wcpdf_settings_fields_documents_invoice', array(__CLASS__, 'add_legacy_delivery_address_setting'), 10, 4);
    }

    add_filter('wpo_wcpdf_document_settings_categories', array(__CLASS__, 'place_delivery_address_setting'), 10, 3);
    add_filter('wpo_wcpdf_woocommerce_totals', array(__CLASS__, 'format_shipping_total'), 10, 3);
    add_action('wpo_wcpdf_before_document_notes', array(__CLASS__, 'render_delivery_details'), 10, 2);
  }

  private static function is_delivery_address_enabled()
  {
    $settings = get_option('wpo_wcpdf_documents_settings_invoice', array());

    return ($settings[self::DELIVERY_ADDRESS_SETTING] ?? 'yes') === 'yes';
  }

  /**
   * Add the delivery address setting via wpo_wcpdf_invoice_pdf_settings_fields.
   *
   * @param array[] $fields      Invoice PDF settings field definitions.
   * @param string  $option_name WordPress option that stores the invoice settings.
   * @return array[] Invoice PDF settings fields with the Omniva field.
   */
  public static function add_delivery_address_setting( $fields, $option_name )
  {
    if ( in_array(self::DELIVERY_ADDRESS_SETTING, array_column($fields, 'id'), true) ) {
      return $fields;
    }

    $position = count($fields);
    $section = 'invoice';
    foreach ( array_values($fields) as $index => $field ) {
      if ( ($field['id'] ?? '') === 'display_shipping_address' ) {
        $position = $index + 1;
        $section = $field['section'] ?? $section;
        break;
      }
    }

    array_splice($fields, $position, 0, array(array(
      'type' => 'setting',
      'id' => self::DELIVERY_ADDRESS_SETTING,
      'title' => __('Display Omniva delivery address', 'omnivalt'),
      'callback' => 'select',
      'section' => $section,
      'args' => array(
        'option_name' => $option_name,
        'id' => self::DELIVERY_ADDRESS_SETTING,
        'default' => 'yes',
        'options' => array(
          'yes' => __('Yes', 'omnivalt'),
          'no' => __('No', 'omnivalt'),
        ),
      ),
    )));

    return $fields;
  }

  /**
   * Adapt wpo_wcpdf_settings_fields_documents_invoice to the shared field builder.
   *
   * @param array[] $fields       Invoice settings field definitions.
   * @param string  $page         Settings page slug. Accepted for the legacy hook signature.
   * @param string  $option_group Settings API group. Accepted for the legacy hook signature.
   * @param string  $option_name  WordPress option that stores the invoice settings.
   * @return array[] Invoice settings fields with the Omniva field.
   */
  public static function add_legacy_delivery_address_setting( $fields, $page, $option_group, $option_name )
  {
    return self::add_delivery_address_setting($fields, $option_name);
  }

  /**
   * Place the field in Document Details via wpo_wcpdf_document_settings_categories.
   *
   * @param array[] $categories Setting categories keyed by category ID.
   * @param string  $format     Document output format, such as pdf or ubl.
   * @param object  $document   WP Overnight document with a get_type() method.
   * @return array[] Settings categories for the document.
   */
  public static function place_delivery_address_setting( $categories, $format, $document )
  {
    if ( $format !== 'pdf' || $document->get_type() !== 'invoice'
      || ! is_array($categories['document_details']['members'] ?? null) ) {
      return $categories;
    }

    $members = $categories['document_details']['members'];
    if ( in_array(self::DELIVERY_ADDRESS_SETTING, $members, true) ) {
      return $categories;
    }

    $index = array_search('display_shipping_address', array_values($members), true);
    $position = $index === false ? count($members) : $index + 1;
    array_splice($members, $position, 0, array(self::DELIVERY_ADDRESS_SETTING));
    $categories['document_details']['members'] = $members;

    return $categories;
  }

  /**
   * Shorten Omniva service names via wpo_wcpdf_woocommerce_totals.
   *
   * @param array[]                 $totals        Formatted totals keyed by row ID.
   * @param \WC_Abstract_Order|null $order         WooCommerce order associated with the document.
   * @param string                  $document_type WP Overnight document type.
   * @return array[] Totals with the shipping display value updated when applicable.
   */
  public static function format_shipping_total( $totals, $order, $document_type )
  {
    if ( $document_type !== 'invoice' || ! ($order instanceof WC_Order)
      || ! isset($totals['shipping']['value']) || ! is_string($totals['shipping']['value'])
      || ! self::is_delivery_address_enabled() ) {
      return $totals;
    }

    $shipping_methods = $order->get_shipping_methods();
    $delivery = self::get_delivery_method($order, $shipping_methods);
    if ( $delivery === null ) {
      return $totals;
    }

    $names = array();
    foreach ( $shipping_methods as $item ) {
      $names[] = $item === $delivery['shipping_item'] ? 'Omniva' : $item->get_name();
    }

    /* translators: %s: shipping provider name. */
    $via = esc_html(sprintf(__('via %s', 'woocommerce'), implode(', ', array_unique($names))));
    $value = $totals['shipping']['value'];
    if ( $value === $order->get_shipping_method()
      && (float) $order->get_shipping_total() === 0.0 && (float) $order->get_shipping_tax() === 0.0 ) {
      // WooCommerce uses the method name alone for zero-cost shipping.
      $totals['shipping']['value'] = esc_html__('Free', 'woocommerce') . ' ' . $via;
    } else {
      // Match the exact class token and keep the original element and its attributes.
      $pattern = <<<'REGEX'
~(?<opening>
  <(?<tag>small|span)(?=[\s>])
  (?:[^<>"']|"[^"]*"|'[^']*')*?
  \sclass\s*=\s*
  (?:
    "(?:[^"]*\s)?(?-i:shipped_via)(?:\s[^"]*)?"
    | '(?:[^']*\s)?(?-i:shipped_via)(?:\s[^']*)?'
  )
  (?:[^<>"']|"[^"]*"|'[^']*')*(?<!/)>
)
(?:(?!</?\k<tag>(?=[\s>])).)*
(?<closing></\k<tag>\s*>)~isx
REGEX;

      $updated = preg_replace_callback(
        $pattern,
        function ( $matches ) use ( $via ) {
          return $matches['opening'] . $via . $matches['closing'];
        },
        $value,
        1
      );
      if ( $updated !== null ) {
        $totals['shipping']['value'] = $updated;
      }
    }

    return $totals;
  }

  /**
   * Output the Omniva delivery block on wpo_wcpdf_before_document_notes.
   *
   * @param string                  $document_type WP Overnight document type.
   * @param \WC_Abstract_Order|null $order         WooCommerce order associated with the document.
   * @return void
   */
  public static function render_delivery_details( $document_type, $order )
  {
    if ( $document_type !== 'invoice' || ! ($order instanceof WC_Order) ) {
      return;
    }

    if ( ! self::is_delivery_address_enabled() ) {
      return;
    }

    $delivery = self::get_delivery_method($order, $order->get_shipping_methods());
    if ( $delivery === null ) {
      return;
    }

    $method = $delivery['method'];
    $country = $order->get_shipping_country() ?: $order->get_billing_country();
    $label = $method['display_by_country'][$country]['front_title'] ?? $method['front_title'] ?? $delivery['shipping_item']->get_name();
    $details = '';

    if ( ! empty($method['terminals_type']) ) {
      $terminal_id = $order->get_meta($delivery['terminal_meta_key'], true);
      $terminal_name = false;
      if ( is_scalar($terminal_id) && (string) $terminal_id !== '' ) {
        if ( OmnivaLt_Picapac::is_terminal_id($terminal_id) ) {
          $label = OmnivaLt_Picapac::get_label();
        } else {
          $terminal_name = OmnivaLt_Terminals::get_terminal_name($terminal_id, true);
          if ( $terminal_name === false || $terminal_name === '' ) {
            $terminal_name = self::get_terminal_name_from_order_notes($order->get_id(), (string) $terminal_id);
          }
        }
      }

      if ( $terminal_name !== false && $terminal_name !== '' ) {
        $details = '<br />' . esc_html($terminal_name);
      }
    } else {
      $address = $order->get_address('shipping');

      // The order data sent to the shipment API omits address_2.
      if ( trim($address['address_1'] ?? '') === '' && trim($address['city'] ?? '') === ''
        && trim($address['postcode'] ?? '') === ''
        && trim($address['country'] ?? '') === '' ) {
        $address = $order->get_address('billing');
      }

      unset($address['first_name'], $address['last_name'], $address['company'], $address['phone'], $address['email']);

      if ( ! empty($address['address_1']) || ! empty($address['address_2']) || ! empty($address['city']) || ! empty($address['postcode']) ) {
        $formatted = WC()->countries->get_formatted_address($address);
        if ( $formatted !== '' ) {
          $details = '<br />' . $formatted;
        }
      }
    }

    echo '<p class="omnivalt-pdf-delivery" style="padding: 6px 0.375em 0;"><strong>'
      . esc_html__('Delivery method:', 'omnivalt') . ' ' . esc_html($label) . '</strong>'
      . wp_kses($details, array('br' => array())) . '</p>';
  }

  private static function get_terminal_name_from_order_notes( $order_id, $terminal_id )
  {
    if ( $order_id <= 0 ) {
      return false;
    }

    $notes = wc_get_order_notes(array(
      'order_id' => $order_id,
      'type' => 'internal',
      'orderby' => 'id',
      'order' => 'DESC',
    ));

    // The action text is translated. Catalog addresses include a country code, unlike lookup errors.
    $pattern = '~\A<b>Omniva:</b> [^<\r\n]+? - ([^<\r\n]+, [A-Z]{2}) <i>\(ID: ' . preg_quote($terminal_id, '~') . '\)</i>\z~';
    foreach ( $notes as $note ) {
      $content = $note->content ?? null;
      if ( is_string($content) && preg_match($pattern, $content, $matches) === 1 ) {
        return $matches[1];
      }
    }

    return false;
  }

  private static function get_delivery_method( $order, $shipping_methods )
  {
    foreach ( $shipping_methods as $shipping_item ) {
      if ( $shipping_item->get_method_id() !== 'omnivalt' ) {
        continue;
      }

      $configs = OmnivaLt_Core::get_configs();
      $meta_keys = $configs['meta_keys'];
      $method_id = $order->get_meta($meta_keys['method'], true);
      if ( ! is_string($method_id) || $method_id === '' ) {
        return null;
      }

      $method_key = OmnivaLt_Omniva_Order::get_method_key_from_id($method_id);
      $method = OmnivaLt_Method::find_by_key($configs['method_params'], $method_key);
      if ( $method === false && ! OmnivaLt_Method::is_omniva_international($method_key) ) {
        return null;
      }

      // International rates use the saved item name and the delivery address.
      return array(
        'shipping_item' => $shipping_item,
        'method' => $method ?: array(),
        'terminal_meta_key' => $meta_keys['terminal_id'],
      );
    }

    return null;
  }
}
