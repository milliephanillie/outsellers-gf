<?php
/**
 * Zip-code validation (GF Form 4, Field 20).
 *
 * - Adds the `otslr-zip-codes` CSS class to the field.
 * - Builds the allowlist from the `zip-codes` taxonomy.
 *
 * @updated 2025-08-20
 * @see https://wedo-junkremoval.com/wp-admin/edit-tags.php?taxonomy=zip-codes
 */
global $modify_event_form_id, $modify_event_field_id, $modify_event_sub_field_id, $zip_code_field_id;
$modify_event_form_id      = 4;  // GF form ID
$modify_event_field_id     = 28; // Event field ID
$modify_event_sub_field_id = 5;  // (unused in example; keep if you need more subinputs later)
$zip_code_field_id         = 20; 

add_filter('gform_field_css_class', function($classes, $field, $form){
  if ((int)$form['id'] === $modify_event_form_id && (int)$field->id === $zip_code_field_id) {
    if (strpos($classes, 'otslr-zip-codes') === false) {
      $classes .= ' otslr-zip-codes';
    }
  }
  return $classes;
}, 10, 3);

add_filter('gform_field_validation_4_20', function($result, $value){
  if(!$result['is_valid']) return $result;

  $zip = preg_replace('/\D/', '', (string)$value);
  if ($zip === '') return $result; 

  $found = get_term_by('slug', $zip, 'zip-codes');
  if (!$found) {
    $found = get_term_by('name', $zip, 'zip-codes');
  }

  if (!$found || is_wp_error($found)) {
    $result['is_valid'] = false;
    $result['message']  = 'Sorry, we do not serve that area yet.';
  }

  return $result;
}, 10, 2);