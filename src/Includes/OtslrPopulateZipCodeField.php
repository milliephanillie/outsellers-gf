<?php
namespace OtslrGf\Includes;

class OtslrPopulateZipCodeField {
  public static function boot() {
    add_action('init', [__CLASS__, 'register_hooks'], 20);
  }

  public static function register_hooks() {
    $id = OtslrFormBean::$admin_form_id;
    add_filter('gform_pre_render',                [__CLASS__, 'maybe_populate']);
    add_filter('gform_pre_validation',            [__CLASS__, 'maybe_populate']);
    add_filter('gform_pre_submission_filter',     [__CLASS__, 'maybe_populate']);
    add_filter('gform_admin_pre_render',          [__CLASS__, 'maybe_populate']);
    add_filter("gform_pre_render_{$id}",          [__CLASS__, 'maybe_populate']);
    add_filter("gform_pre_validation_{$id}",      [__CLASS__, 'maybe_populate']);
    add_filter("gform_pre_submission_filter_{$id}", [__CLASS__, 'maybe_populate']);
    add_filter("gform_admin_pre_render_{$id}",    [__CLASS__, 'maybe_populate']);
  }

  protected static function get_choices(): array {
    $terms = get_terms([
      'taxonomy'   => OtslrFormBean::$zip_tax,
      'hide_empty' => false,
      'orderby'    => 'name',
      'order'      => 'ASC',
    ]);
    if (is_wp_error($terms) || empty($terms)) {
      self::log('no_terms', ['taxonomy' => OtslrFormBean::$zip_tax]);
      return [];
    }
    $out = [];
    foreach ($terms as $t) {
      $out[] = ['text' => $t->name, 'value' => $t->slug];
    }
    self::log('built_choices', ['count' => count($out)]);
    return $out;
  }

  public static function maybe_populate($form) {
    if ((int) rgar($form, 'id') !== (int) OtslrFormBean::$admin_form_id) return $form;

    $choices = self::get_choices();
    if (!$choices) return $form;

    foreach ($form['fields'] as &$field) {
      if ((int) $field->id !== (int) OtslrFormBean::$admin_zip_code_field_id) continue;
      if (!in_array($field->type, ['select', 'multiselect'], true)) continue;

      $field->enableChoiceValue = true;
      $field->choices = $choices;
      if (empty($field->placeholder)) $field->placeholder = 'Select ZIP code';
      self::log('populated_field', ['form_id' => $form['id'], 'field_id' => $field->id, 'choices' => count($choices)]);
    }
    return $form;
  }

  protected static function log(string $msg, array $ctx = []): void {
    if (!OtslrFormBean::$log_enabled) return;
    $dir  = WP_CONTENT_DIR . '/uploads/otslr-logs';
    if (!is_dir($dir)) wp_mkdir_p($dir);
    $path = ($p = OtslrFormBean::$log_path) ? $p : $dir . '/' . OtslrFormBean::$log_file;
    error_log('[' . date('c') . "] zip-populate {$msg} " . json_encode($ctx) . PHP_EOL, 3, $path);
  }
}
