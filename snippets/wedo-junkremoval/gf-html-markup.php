<?php
use OtslrGf\Includes\OtslrFormBean;

/**
 * Single lightweight logger used everywhere.
 * Standalone (not in a class); safe if declared more than once.
 */
if (!function_exists('otslr_logger')) {
  function otslr_logger($message, array $context = [], $file = 'otslr.log') {
    $prefix = '[OTSLR] ';
    if (!empty($context)) {
      $json = function_exists('wp_json_encode') ? wp_json_encode($context) : json_encode($context);
      $message .= ' | ' . $json;
    }
    error_log($prefix . '[' . $file . '] ' . $message);
  }
}

/**
 * Body class for the register template page
 */
add_filter('body_class', function ($classes) {
  if (is_page([4428, 'Bulk Pickup Membership'])) {
    $classes[] = 'otslr-register-template-divi';
  }
  return $classes;
});

/**
 * Custom radio layout
 */
add_filter('gform_field_content', 'otslr_custom_radio_html', 10, 5);
function otslr_custom_radio_html($content, $field, $value, $lead_id, $form_id) {
  if (is_admin()) return $content;

  if ((int)$form_id === (int) OtslrFormBean::$outsellers_gf_form_id && $field->type === 'radio') {
    $custom_html  = '<div class="otslr-radios" style="align-items: center;margin-bottom: 0 !important; padding: 10px 0;">';
    $custom_html .= '<div class="otslr-radio-label"><h5>' . esc_html($field->label) . '</h5></div>';
    $custom_html .= '<div class="otslr-radio-fields">';

    foreach ((array) $field->choices as $i => $choice) {
      $index       = $i + 1;
      $g_choice    = "gchoice_{$form_id}_{$field->id}_{$index}";
      $choice_id   = "choice_{$form_id}_{$field->id}_{$index}";
      $label_id    = "label_{$form_id}_{$field->id}_{$index}";
      $input_name  = "input_{$field->id}";
      $input_value = esc_attr($choice['value']);
      $input_label = esc_html($choice['text']);
      $checked     = ($value == $choice['value']) ? 'checked' : '';

      $custom_html .= "
        <div class='otslr-radio-wrapper radio-wrapper'>
          <div class='gchoice {$g_choice}' style='align-items: center;margin-bottom: 0 !important;'>
            <input type='radio' class='gfield-choice-input' name='{$input_name}' id='{$choice_id}' value='{$input_value}' {$checked}>
            <label id='{$label_id}' for='{$choice_id}' class='custom-radio'>{$input_label}</label>
          </div>
        </div>
      ";
    }

    $custom_html .= '</div></div>';
    return $custom_html;
  }

  return $content;
}

/**
 * Text-like inputs wrapper (text, date, textarea, name, email, phone, password)
 */
add_filter('gform_field_content', 'custom_input_field_wrapper', 10, 5);
function custom_input_field_wrapper($content, $field, $value, $lead_id, $form_id) {
  if (is_admin()) return $content;
  if ((int)$form_id !== (int) OtslrFormBean::$outsellers_gf_form_id) return $content;

  $display_placeholder = true;
  $special_field_id    = OtslrFormBean::$zip_code_field_id;
  $location_arrow_url  = OtslrFormBean::$location_arrow_url;

  $field_type  = $field->type;
  $input_id    = "input_{$form_id}_{$field->id}";
  $input_name  = "input_{$field->id}";
  $input_value = esc_attr($value);

  $wrapper_classes = [
    'text'     => 'otslr-text-wrapper',
    'date'     => 'otslr-date-wrapper',
    'textarea' => 'otslr-paragraph-wrapper',
    'name'     => 'otslr-name-wrapper',
    'email'    => 'otslr-email-wrapper',
    'phone'    => 'otslr-phone-wrapper',
    'password' => 'otslr-password-wrapper',
  ];

  if (!array_key_exists($field_type, $wrapper_classes)) return $content;

  $wrapper_class = $wrapper_classes[$field_type];

  // Placeholder
  $ph = '';
  if ($display_placeholder) {
    if (!empty($field->placeholder)) {
      $ph = $field->placeholder;
    } else {
      if ($field_type === 'phone') {
        $ph = '(07) 1234 5678';
      } elseif ($field_type !== 'name' && $field_type !== 'password') {
        $ph = $field->label ?? '';
      }
    }
  }
  $ph_attr = $ph !== '' ? " placeholder='" . esc_attr($ph) . "'" : '';

  // Field types
  if ($field_type === 'date') {
    $input_html = "<input type='date' name='{$input_name}' id='{$input_id}' value='{$input_value}' class='gform-date-picker gfield-choice-input custom-date-field'{$ph_attr}>";
    return "<div class='{$wrapper_class}'><div>{$input_html}</div></div>";

  } elseif ($field_type === 'textarea') {
    $input_html = "<textarea name='{$input_name}' id='{$input_id}' class='gform-textarea gfield-choice-input custom-textarea'{$ph_attr}>{$input_value}</textarea>";
    return "<div class='{$wrapper_class}'><div>{$input_html}</div></div>";

  } elseif ($field_type === 'name') {
    preg_match('/(<legend.*<\/legend>)/isU', $content, $legend_match);
    $legend = $legend_match[1] ?? '';
    $fields = str_replace($legend, '', $content);
    return "<div class='{$wrapper_class}'><div><div class='otslr-legend'>{$legend}</div><div class='otslr-name-fields'>{$fields}</div></div></div>";

  } elseif ($field_type === 'password') {
    $label1 = isset($field->inputs[0]['label']) ? esc_html($field->inputs[0]['label']) : 'Enter Password';
    $label2 = isset($field->inputs[1]['label']) ? esc_html($field->inputs[1]['label']) : 'Confirm Password';
    $id1    = $input_id;
    $id2    = "{$input_id}_2";
    $name1  = $input_name;
    $name2  = "{$input_name}_2";

    $input1 = "<span id='{$id1}_container' class='ginput_password ginput_left gform-grid-col gform-grid-col--size-auto'>
      <span class='password_input_container'>
        <input type='password' name='{$name1}' id='{$id1}' value='' autocomplete='new-password'>
      </span>
      <label for='{$id1}' class='gform-field-label gform-field-label--type-sub'>{$label1}</label>
    </span>";

    $input2 = "<span id='{$id2}_container' class='ginput_password ginput_right gform-grid-col gform-grid-col--size-auto'>
      <span class='password_input_container'>
        <input type='password' name='{$name2}' id='{$id2}' value='' autocomplete='new-password'>
      </span>
      <label for='{$id2}' class='gform-field-label gform-field-label--type-sub'>{$label2}</label>
    </span>";

    $fieldset = "<div class='ginput_complex ginput_container ginput_container_password gform-grid-row' id='{$input_id}_container'>{$input1}{$input2}<div class='gf_clear gf_clear_complex'></div></div>";
    $legend   = "<legend class='gfield_label gform-field-label gfield_label_before_complex'>" . esc_html($field->label ?: 'Password') . "</legend>";

    return "<div class='{$wrapper_class}'><div>{$legend}{$fieldset}</div></div>";

  } else {
    $type        = ($field_type === 'email') ? 'email' : (($field_type === 'phone') ? 'tel' : 'text');
    $field_label = esc_html($field->label);
    $input_html  = "<input type='{$type}' name='{$input_name}' id='{$input_id}' value='{$input_value}' class='otslr-special-input gform-text-input gfield-choice-input custom-text-field'{$ph_attr}>";

    if ((int)$field->id === (int) $special_field_id) {
      $nav = "<nav class='otslr-location-nav' aria-label='Location navigation'>
        <h2 id='location-heading' aria-controls='locations-popup'>Choose Location
          <img src='" . esc_url($location_arrow_url) . "' alt='Change location'>
        </h2>
        <a href='#' role='button' aria-haspopup='dialog' aria-controls='locations-popup'>See all service areas</a>
      </nav>";
      return "<div class='{$wrapper_class}'><div class='otslr-input-with-right'><div class='otslr-input-col'>{$input_html}</div><div class='otslr-right-col'>{$nav}</div></div></div>";
    } elseif ($field_type === 'email' || $field_type === 'phone') {
      return "<div class='{$wrapper_class}'><div><div class='otslr-label'><span>{$field_label}</span></div><div>{$input_html}</div></div></div>";
    } else {
      return "<div class='{$wrapper_class}'><div>{$input_html}</div></div>";
    }
  }
}

/**
 * Half-width wrapper rows
 */
add_filter('gform_field_container', 'custom_wrap_half_width_fields', 10, 6);
function custom_wrap_half_width_fields($field_container, $field, $form, $css_class, $style, $field_content) {
  if (is_admin()) return $field_container;

  static $half_field_index = 0;
  static $current_form_id  = null;

  if ($current_form_id !== $form['id']) {
    $half_field_index = 0;
    $current_form_id  = $form['id'];
  }

  if (strpos($css_class, 'gfield--width-half') !== false) {
    $open_row  = ($half_field_index % 2 === 0) ? "<div class='otslr-gf-row'><div>" : '';
    $close_row = ($half_field_index % 2 === 1) ? '</div></div>' : '';
    $half_field_index++;

    return $open_row .
      "<div class='{$css_class}' id='field_{$form['id']}_{$field->id}' {$style}>{$field_content}</div>" .
      $close_row;
  }

  return "<div class='{$css_class}' id='field_{$form['id']}_{$field->id}' {$style}>{$field_content}</div>";
}

/**
 * Add AU phone format mask/validation
 */
add_filter('gform_phone_formats', 'australian_phone_format');
function australian_phone_format($phone_formats) {
  $phone_formats['australia'] = [
    'label'       => 'Australia',
    'mask'        => '9999 999 999',
    'regex'       => '/^(\(0[2-8]\)\s?\d{4}\s?\d{4}|0[2-8]\s?\d{4}\s?\d{4}|04\d{2}\s?\d{3}\s?\d{3})$/',
    'instruction' => 'Format: (07) 1234 5678 or 0412 345 678',
  ];
  return $phone_formats;
}

/**
 * Address field wrapper
 */
add_filter('gform_field_content', 'custom_address_field_wrapper', 10, 5);
function custom_address_field_wrapper($content, $field, $value, $lead_id, $form_id) {
  if (is_admin()) return $content;
  if ((int)$form_id !== (int) OtslrFormBean::$outsellers_gf_form_id) return $content;

  if ($field->type === 'address') {
    return "<div class='otslr-address-wrapper'><div>{$content}</div></div>";
  }
  return $content;
}

/**
 * Consent field wrapper
 */
add_filter('gform_field_content', 'custom_consent_field_wrapper', 10, 5);
function custom_consent_field_wrapper($content, $field, $value, $lead_id, $form_id) {
  if (is_admin()) return $content;
  if ((int)$form_id !== (int) OtslrFormBean::$outsellers_gf_form_id) return $content;

  if ($field->type === 'consent') {
    $input_id    = "input_{$form_id}_{$field->id}";
    $input_name  = "input_{$field->id}";
    $checked     = $value ? 'checked' : '';
    $field_label = esc_html($field->label);
    $consent_txt = isset($field->checkboxLabel) ? esc_html($field->checkboxLabel) : '';

    $html = "
      <div class='otslr-consent-wrapper'>
        <div>
          <div class='otslr-consent-label'><h4>{$field_label}</h4></div>
          <div class='otslr-consent-checkbox-text'>
            <input type='checkbox' id='{$input_id}' name='{$input_name}' {$checked} class='gform-consent-checkbox'>
            <label for='{$input_id}' class='otslr-consent-text'>{$consent_txt}</label>
          </div>
        </div>
      </div>
    ";
    return $html;
  }
  return $content;
}
