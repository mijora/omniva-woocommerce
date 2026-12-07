<?php
class OmnivaLt_Terminals
{
  public static $_terminals_dir = OMNIVALT_DIR . 'var/locations/';
  private static $terminals_file_cache = array();

  public static function add_terminal_to_session()
  {
    check_ajax_referer('omnivalt_add_terminal', 'nonce');

    $terminal_id = '';
    if ( isset($_POST['terminal_id']) && is_scalar($_POST['terminal_id']) ) {
      $terminal_id = sanitize_text_field(wp_unslash((string) $_POST['terminal_id']));
    }

    if ( '' !== $terminal_id && ctype_digit($terminal_id) ) {
      OmnivaLt_Wc::set_session('omnivalt_terminal_id', $terminal_id);
    }
    wp_die();
  }

  public static function clear_terminal_from_session()
  {
    check_ajax_referer('omnivalt_clear_terminal', 'nonce');

    OmnivaLt_Wc::set_session('omnivalt_terminal_id', '');

    wp_send_json_success();
  }

  public static function has_terminals_data()
  {
    return ! empty(self::read_terminals_file());
  }

  public static function is_valid_terminal( $terminal_id, $country, $type = 'terminal' )
  {
    if ( ! is_scalar($terminal_id) || ! is_string($country) || '' === $country || ! in_array($type, array('terminal', 'post'), true) ) {
      return false;
    }

    $terminal_id = (string) $terminal_id;
    if ( '' === $terminal_id ) {
      return false;
    }
    $country = strtoupper($country);
    $terminal_type = ('post' === $type) ? '1' : '0';

    foreach ( self::read_terminals_file() as $terminal ) {
      if ( ! is_array($terminal) || ! isset($terminal['ZIP'], $terminal['A0_NAME'], $terminal['TYPE'])
        || ! is_scalar($terminal['ZIP']) || ! is_string($terminal['A0_NAME']) || ! is_scalar($terminal['TYPE']) ) {
        continue;
      }

      if ( $terminal_id === (string) $terminal['ZIP']
        && $country === $terminal['A0_NAME']
        && $terminal_type === (string) $terminal['TYPE'] ) {
        return true;
      }
    }

    return false;
  }

  public static function get_terminals_list( $country = "ALL", $get_list = 'terminal' ) {
    $terminals = self::read_terminals_file();
    $grouped_options = array();
    if ( is_array($terminals) ) {
      $type = 0;
      if ( $get_list === 'post' ) $type = 1;
      foreach ( $terminals as $terminal ) {
        if ( intval($terminal['TYPE']) !== $type ) {
          continue;
        }
        /*if ( ! floatval($terminal['X_COORDINATE']) && ! floatval($terminal['Y_COORDINATE']) ) {
          continue;
        }*/

        //if ($terminal['A0_NAME'] != $country && $country != "ALL") continue;
        if ( ! isset($grouped_options[$terminal['A0_NAME']]) ) $grouped_options[(string) $terminal['A0_NAME']] = array();
        if ( ! isset($grouped_options[$terminal['A0_NAME']][$terminal['A1_NAME']]) ) $grouped_options[(string) $terminal['A0_NAME']][(string) $terminal['A1_NAME']] = array();
        $grouped_options[(string) $terminal['A0_NAME']][(string) $terminal['A1_NAME']][(string) $terminal['ZIP']] = $terminal['NAME'];
      }
    }
    $grouped_options = self::sort_terminals_list($grouped_options);
    return ($country != "ALL" && isset($grouped_options[$country])) ? $grouped_options[$country] : $grouped_options;
  }

  public static function get_terminals_options( $selected = '', $country = "ALL", $get_list = 'terminal' )
  {
    $omniva_settings = get_option(OmnivaLt_Core::get_configs('plugin')['settings_key']);
    $show_map = (isset($omniva_settings['show_map']) && $omniva_settings['show_map'] == 'yes') ? true : ((! isset($omniva_settings['show_map'])) ? true : false);

    if ( $show_map ) {
      return self::get_terminals_options_new($selected, $country, $get_list);
    }
    
    return self::get_terminals_options_old($selected, $country, $get_list);
  }

  public static function get_terminals_options_old( $selected = '', $country = "ALL", $get_list = 'terminal' )
  {
    $terminals = self::read_terminals_file();
    $parcel_terminals = '';
    
    $list_options = array(
      'list' => 'terminal',
      'type' => 0,
      'txt_select' => __('Select parcel machine', 'omnivalt'),
      'txt_show_map' => __('Show parcel machines map', 'omnivalt'),
    );
    if ( $get_list === 'post' ) {
      $list_options['list'] = 'post';
      $list_options['type'] = 1;
      $list_options['txt_select'] = __('Select post office', 'omnivalt');
      $list_options['txt_show_map'] = __('Show post offices map', 'omnivalt');
    }

    if ( is_array($terminals) ) {
      $grouped_options = array();
      foreach ( $terminals as $terminal ) {
        if ( intval($terminal['TYPE']) !== $list_options['type'] ) {
          continue;
        }
        if ( ! floatval($terminal['X_COORDINATE']) && ! floatval($terminal['Y_COORDINATE']) ) {
          continue;
        }

        if ( $terminal['A0_NAME'] != $country && $country != "ALL" ) continue;
        if ( ! isset($grouped_options[$terminal['A1_NAME']]) ) $grouped_options[(string) $terminal['A1_NAME']] = array();
        $grouped_options[(string) $terminal['A1_NAME']][(string) $terminal['ZIP']] = $terminal['NAME'];
      }
      $counter = 0;
      foreach ( $grouped_options as $city => $locs ) {
        $parcel_terminals .= '<optgroup data-id = "' . $counter . '" label = "' . $city . '">';
        
        foreach ( $locs as $key => $loc ) {
          $parcel_terminals .= '<option value = "' . $key . '" ' . ($key == $selected ? 'selected' : '') . '>' . $loc . '</option>';
        }

        $parcel_terminals .= '</optgroup>';
        $counter++;
      }
    }

    $nonce = wp_create_nonce("omniva_terminals_json_nonce");
    $omniva_settings = get_option(OmnivaLt_Core::get_configs('plugin')['settings_key']);
    $parcel_terminals = '<option value = "">' . $list_options['txt_select'] . '</option>' . $parcel_terminals;
    $set_autoselect = (isset($omniva_settings['auto_select'])) ? $omniva_settings['auto_select'] : 'yes';
    
    $script = "<script style='display:none;'>
      var omnivaTerminals = JSON.stringify(" . json_encode(self::get_terminals_for_map_old('', $country, $get_list)) . ");
    </script>";
    $script .= "<script style='display:none;'>
      var omniva_current_country = '" . $country . "';
      var omnivaSettings = {
        auto_select:'" . $set_autoselect . "'
      };
      var omniva_type = '" . $get_list . "';
      var omniva_current_terminal = '" . $selected . "';
      jQuery('document').ready(function($){        
        $('.omnivalt_terminal').omniva();
        $(document).trigger('omnivalt.checkpostcode');
      });
      </script>";

    $button = '';
    if ( ! isset($omniva_settings['show_map']) || isset($omniva_settings['show_map']) && $omniva_settings['show_map'] == 'yes' ) {
      $button = '<button type="button" id="show-omniva-map" class="btn btn-basic btn-sm omniva-btn" style = "display: none;">' . __('Show in map', 'omnivalt') . '<img src = "' . OMNIVALT_URL . 'assets/img/sasi.png" title = "' . $list_options['txt_show_map'] . '"/></button>';
    }
    return '<div class="omnivalt_terminal_container old"><select class="omnivalt_terminal" name="omnivalt_terminal">' . $parcel_terminals . '</select>
      ' . $button . ' </div>' . $script;
  }

  public static function get_terminals_options_new( $selected = '', $country = "ALL", $get_list = 'terminal' )
  {
    $terminals = self::read_terminals_file();
    $parcel_terminals = '';
    
    $list_options = array(
      'list' => 'terminal',
      'type' => 0,
      'txt_select' => __('Select parcel machine', 'omnivalt'),
      'txt_show_map' => __('Show parcel machines map', 'omnivalt'),
    );
    if ( $get_list === 'post' ) {
      $list_options['list'] = 'post';
      $list_options['type'] = 1;
      $list_options['txt_select'] = __('Select post office', 'omnivalt');
      $list_options['txt_show_map'] = __('Show post offices map', 'omnivalt');
    }

    if ( is_array($terminals) ) {
      $grouped_options = array();
      foreach ( $terminals as $terminal ) {
        if ( intval($terminal['TYPE']) !== $list_options['type'] ) {
          continue;
        }
        if ( ! floatval($terminal['X_COORDINATE']) && ! floatval($terminal['Y_COORDINATE']) ) {
          continue;
        }

        if ( $terminal['A0_NAME'] != $country && $country != "ALL" ) continue;
        if ( ! isset($grouped_options[$terminal['A1_NAME']]) ) $grouped_options[(string) $terminal['A1_NAME']] = array();
        $grouped_options[(string) $terminal['A1_NAME']][(string) $terminal['ZIP']] = $terminal['NAME'];
      }
      $counter = 0;
      foreach ( $grouped_options as $city => $locs ) {
        $parcel_terminals .= '<optgroup data-id = "' . $counter . '" label = "' . $city . '">';
        
        foreach ( $locs as $key => $loc ) {
          $parcel_terminals .= '<option value = "' . $key . '" ' . ($key == $selected ? 'selected' : '') . '>' . $loc . '</option>';
        }

        $parcel_terminals .= '</optgroup>';
        $counter++;
      }
    }

    $nonce = wp_create_nonce("omniva_terminals_json_nonce");
    $omniva_settings = get_option(OmnivaLt_Core::get_configs('plugin')['settings_key']);
    $omniva_methods = OmnivaLt_Method::get_all();
    $omniva_method = ($get_list == 'post') ? $omniva_methods['post_specific'] : $omniva_methods['pickup'];
    $parcel_terminals = '<option value = "">' . $list_options['txt_select'] . '</option>' . $parcel_terminals;
    $set_autoselect = (isset($omniva_settings['auto_select'])) ? $omniva_settings['auto_select'] : 'yes';
    $show_map = (isset($omniva_settings['show_map']) && $omniva_settings['show_map'] == 'yes') ? true : ((! isset($omniva_settings['show_map'])) ? true : false);
    $map_icon = $omniva_method['map_marker'];
    $provider = 'omniva';
    if ( $country == 'FI' ) {
      $provider = 'matkahuolto';
      $map_icon = $omniva_method['display_by_country']['FI']['map_marker'];
    }
    
    $map_script = "<script style='display:none;'>
      var omnivalt_terminals = " . json_encode(self::get_terminals_for_map_new($country, $get_list)) . ";
    </script>";
    $map_script .= "<script style='display:none;'>
      var omnivalt_current_country = '" . $country . "';
      var omnivalt_provider = '" . $provider . "';
      var omnivalt_map_icon = '" . $map_icon . "';
      var omnivalt_type = '" . $get_list . "';
      var omnivalt_current_terminal = '" . $selected . "';
      var omnivalt_settings = {
        auto_select:'" . $set_autoselect . "',
        show_map: " . (($show_map) ? 'true' : 'false') . ",
      };
      jQuery('document').ready(function(){
        jQuery(document).on('updated_checkout updated_shipping_method', function() {
            omnivalt_init_map();
        });
        omnivalt_init_map();
      });
      </script>";

    $container = '<div class="omnivalt_terminal_container">';
    $container .= '<select id="omnivalt-terminal-selected" class="omnivalt_terminal_select_field" name="omnivalt_terminal">' . $parcel_terminals . '</select>';

    if ( $show_map ) {
      $map_class = 'omnivalt_terminal_container_map';
      if ( $provider == 'matkahuolto' ) {
        $map_class .= ' matkahuolto';
      }
      $container .= '<div id="omnivalt-terminal-container-map" class="' . $map_class . '"></div>' . $map_script;
    }
    $container .= '</div>';

    return $container;
  }

  public static function get_terminals_for_map_new( $country = "LT", $get_list = 'terminal' )
  {
    $shipping_params = OmnivaLt_Core::get_configs('shipping_params');
    $terminals = self::read_terminals_file();
    $parcel_terminals = '';
    $terminalsList = array();
    $comment_lang = (!empty($shipping_params[strtoupper($country)]['comment_lang'])) ? $shipping_params[strtoupper($country)]['comment_lang'] : 'lit';

    if ( is_array($terminals) ) {
      $type = 0;
      if ( $get_list === 'post' ) $type = 1;
      foreach ( $terminals as $terminal ) {
        if ( $terminal['A0_NAME'] != $country && isset($shipping_params[$country]) || intval($terminal['TYPE']) !== $type ) {
          continue;
        }
        if ( ! floatval($terminal['X_COORDINATE']) && ! floatval($terminal['Y_COORDINATE']) ) {
          continue;
        }

        if ( ! isset($grouped_options[$terminal['A1_NAME']]) ) {
          $grouped_options[(string) $terminal['A1_NAME']] = array();
        }
        $grouped_options[(string) $terminal['A1_NAME']][(string) $terminal['ZIP']] = $terminal['NAME'];

        $terminalsList[] = [
          'identifier' => 'omnivalt_icon',
          'name' => $terminal['NAME'],
          'coords' => array(
            'lat' => $terminal['Y_COORDINATE'],
            'lng' => $terminal['X_COORDINATE'],
          ),
          'id' => $terminal['ZIP'],
          'city' => self::build_terminal_city($terminal),
          'address' => self::build_terminal_address($terminal),
          'comment' => str_ireplace('"', '\"', $terminal['comment_' . $comment_lang])
        ];
      }
    }
    return $terminalsList;
  }

  private static function build_terminal_address( $terminal )
  {
    $address = (! empty($terminal['A5_NAME'])) ? $terminal['A5_NAME'] : '-';
    if ( ! empty($terminal['A7_NAME']) ) {
      $address .= ' ' . $terminal['A7_NAME'];
    }
    if ( ! empty($terminal['A3_NAME']) ) {
      $address .= ', ' . $terminal['A3_NAME'];
    }

    return $address;
  }

  private static function build_terminal_city( $terminal )
  {
    return trim($terminal['A2_NAME'] . ' ' . $terminal['A1_NAME']);
  }

  public static function get_terminals_for_map_old( $selected = '', $country = "LT", $get_list = 'terminal' )
  {
    $shipping_params = OmnivaLt_Core::get_configs('shipping_params');
    $terminals = self::read_terminals_file();
    $parcel_terminals = '';
    $terminalsList = array();
    $comment_lang = (!empty($shipping_params[strtoupper($country)]['comment_lang'])) ? $shipping_params[strtoupper($country)]['comment_lang'] : 'lit';
    if ( is_array($terminals) ) {
      $type = 0;
      if ( $get_list === 'post' ) $type = 1;
      foreach ( $terminals as $terminal ) {
        if ( $terminal['A0_NAME'] != $country && isset($shipping_params[$country]) || intval($terminal['TYPE']) !== $type ) {
          continue;
        }
        if ( ! floatval($terminal['X_COORDINATE']) && ! floatval($terminal['Y_COORDINATE']) ) {
          continue;
        }

        if ( ! isset($grouped_options[$terminal['A1_NAME']]) ) {
          $grouped_options[(string) $terminal['A1_NAME']] = array();
        }
        $grouped_options[(string) $terminal['A1_NAME']][(string) $terminal['ZIP']] = $terminal['NAME'];

        $terminalsList[] = [$terminal['NAME'], $terminal['Y_COORDINATE'], $terminal['X_COORDINATE'], $terminal['ZIP'], $terminal['A1_NAME'], $terminal['A2_NAME'] !== 'NULL' ? $terminal['A2_NAME'] : '', str_ireplace('"', '\"', $terminal['comment_' . $comment_lang])];
      }
    }
    return $terminalsList;
  }

  public static function get_terminal_name( $terminal_code, $get_with_country = false )
  {
    $terminals = self::read_terminals_file();
    $parcel_terminals = '';
    if ( is_array($terminals) ) {
      foreach ( $terminals as $terminal ) {
        if ( (string) $terminal['ZIP'] == $terminal_code ) {
          $terminal_name = (string) $terminal['NAME'];
          if ( ! empty($terminal['A1_NAME']) ) {
            $terminal_name .= ', ' . $terminal['A1_NAME'];
          }
          if ( $get_with_country ) {
            $terminal_name .= ', ' . $terminal['A0_NAME'];
          }
          return $terminal_name;
        }
      }
    }
    return false;
  }

  public static function get_terminal_address( $terminal_id, $get_with_country = false )
  {
    $terminal_name = self::get_terminal_name($terminal_id, $get_with_country);
    if ( ! $terminal_name && OmnivaLt_Picapac::is_terminal_id($terminal_id) ) {
      $terminal_name = OmnivaLt_Picapac::get_label();
    }
    if ( ! $terminal_name ) {
      $terminal_name  = __('Location not found!!!', 'omnivalt');
    }
    
    return $terminal_name;
  }

  public static function terminals_modal()
  {
    return '
    <div id="omnivaLtModal" class="modal">
        <div class="omniva-modal-content">
            <div class="omniva-modal-header">
            <span class="close" id="terminalsModal">&times;</span>
            <h5 id="omnivaLt_modal_title" style="display: inline">' . __('Omniva parcel machines', 'omnivalt') . '</h5>
            </div>
            <div class="omniva-modal-body" style="/*overflow: hidden;*/">
                <div id = "omnivaMapContainer"></div>
                <div class="omniva-search-bar" >
                    <h4 id="omnivaLt_modal_search" style="margin-top: 0px;">' . __('Parcel machines addresses', 'omnivalt') . '</h4>
                    <div id="omniva-search">
                    <form>
                    <input type = "text" placeholder = "' . __('Enter postcode', 'omnivalt') . '"/>
                    <button type = "submit" id="map-search-button"></button>
                    </form>                    
                    <div class="omniva-autocomplete scrollbar" style = "display:none;"><ul></ul></div>
                    </div>
                    <div class = "omniva-back-to-list" style = "display:none;">' . __('Back', 'omnivalt') . '</div>
                    <div class="found_terminals scrollbar" id="style-8">
                      <ul>
                      
                      </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>';
  }

  public static function check_terminals_json_file()
  {
    OmnivaLt_Core::add_required_directories();

    if ( ! file_exists(self::$_terminals_dir . 'locations.json') ) {
      OmnivaLt_Cronjob::generate_locations_file();
    }
  }

  public static function get_terminals_json()
  {
    if ( ! wp_verify_nonce($_REQUEST['nonce'], "omniva_terminals_json_nonce") ) {
      exit("Not allowed");
    }

    $terminals_json = self::generate_terminals_json($_REQUEST['q'], $_REQUEST['country']);
    echo json_encode($terminals_json);
    
    die();
  }

  public static function clear_terminals_file_cache()
  {
    self::$terminals_file_cache = array();
  }

  private static function read_terminals_file()
  {
    $terminals_path = self::$_terminals_dir . 'locations.json';
    if ( isset(self::$terminals_file_cache[$terminals_path]) ) {
      return self::$terminals_file_cache[$terminals_path];
    }

    OmnivaLt_Core::add_required_directories();

    if ( ! is_readable($terminals_path) ) {
      return array();
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read-only access to the plugin's local runtime cache.
    $terminals_json = file_get_contents($terminals_path);
    if ( false === $terminals_json || '' === trim($terminals_json) ) {
      return array();
    }

    $terminals = json_decode($terminals_json, true);
    if ( ! is_array($terminals) ) {
      return array();
    }

    self::$terminals_file_cache[$terminals_path] = $terminals;

    return $terminals;
  }

  private static function generate_terminals_json( $term = "", $country = "ALL", $get_list = 'terminal' )
  {
    $c_p = false;
    if ( strlen($term) >= 4 && strlen($term) ) {
      $c_p = self::search_postcode($term, $country);
    }
    $terminals = self::read_terminals_file();
    $parcel_terminals = array();
    if ( is_array($terminals) ) {
      $grouped_options = array();
      $type = 0;
      if ( $get_list === 'post' ) $type = 1;
      foreach ( $terminals as $terminal ) {
        if ( intval($terminal['TYPE']) !== $type ) {
          continue;
        }
        if ( $terminal['A0_NAME'] != $country && $country != "ALL" ) continue;

        if ( ! isset($grouped_options[$terminal['A1_NAME']]) ) $grouped_options[(string) $terminal['A1_NAME']] = array();
        $grouped_options[(string) $terminal['A1_NAME']][(string) $terminal['ZIP']] = $terminal;
      }
      $counter = 0;
      foreach ( $grouped_options as $city => $locs ) {
        $group = array("text" =>  $city, "distance" => 0, "children" => array());
        $group_distance = false;
        foreach ( $locs as $key => $loc ) {
          if ( $term != "" && $c_p == false && stripos($loc['NAME'], $term) !== false ) {
            $group['children'][] = array("id" => $key, "text" => $loc['NAME'], "distance" => 0);
          } elseif ( is_array($c_p) ) {
            $distance = self::calc_distance($c_p[0], $c_p[1], $loc['Y_COORDINATE'], $loc['X_COORDINATE']);
            $group['children'][] = array("id" => $key, "text" => $loc['NAME'], "distance" => $distance);
            if ( $group_distance == false || $group_distance > $distance ) {
              $group_distance = $distance;
            }
          } elseif ( $term == "" ) {
            $group['children'][] = array("id" => $key, "text" => $loc['NAME'], "distance" => 0);
          }
        }
        $group['distance'] = $group_distance;
        if ( count($group['children']) && $c_p == false ) {
          $parcel_terminals[] = $group;
        } elseif ( count($group['children']) ) {
          $parcel_terminals = array_merge($parcel_terminals, $group['children']);
        }
        $counter++;
      }
    }
    if ( $c_p != false ) {
      usort($parcel_terminals, function ($a, $b) {
        return $b['distance'] > $a['distance'] ? -1 : 1;
      });
      return array_slice($parcel_terminals, 0, 8);
    }
    return $parcel_terminals;
  }

  private static function search_postcode( $postcode, $country )
  {
    if ( $postcode == "" ) return false;
    $postcode = urlencode($postcode);
    $data = file_get_contents("http://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/findAddressCandidates?singleLine=" . $postcode . "," . $country . "&category=&outFields=Postal&maxLocations=1&forStorage=false&f=pjson");
    if ( $data ) {
      $data = json_decode($data);
    } else {
      return false;
    }
    if ( isset($data->candidates) && count($data->candidates) ) {
      if ($data->candidates[0]->score > 90) {
        return array($data->candidates[0]->location->y, $data->candidates[0]->location->x);
      }
    }
    return false;
  }

  private static function calc_distance( $latitudeFrom, $longitudeFrom, $latitudeTo, $longitudeTo, $earthRadius = 6371000 )
  {
    // convert from degrees to radians
    $latFrom = deg2rad($latitudeFrom);
    $lonFrom = deg2rad($longitudeFrom);
    $latTo = deg2rad($latitudeTo);
    $lonTo = deg2rad($longitudeTo);

    $latDelta = $latTo - $latFrom;
    $lonDelta = $lonTo - $lonFrom;

    $angle = 2 * asin(sqrt(pow(sin($latDelta / 2), 2) +
      cos($latFrom) * cos($latTo) * pow(sin($lonDelta / 2), 2)));
    
    return round($angle * $earthRadius / 1000, 2);
  }

  private static function sort_terminals_list( $list ) 
  {
    $sorted_list = array();
    foreach ( $list as $key => $elem ) {
      ksort($elem);
      $sorted_list[$key] = $elem;
    }

    return $sorted_list;
  }
}
