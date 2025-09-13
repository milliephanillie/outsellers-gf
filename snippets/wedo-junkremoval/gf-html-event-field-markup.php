<?php
namespace OtslrGf\Includes;

use OtslrGf\Includes\OtslrFormBean;

class OtslrEventFieldHtml {
  public function __construct() {
    add_filter('gform_field_content', [$this, 'otslr_custom_event_field_wrapper'], 10, 5);
  }

  public function otslr_custom_event_field_wrapper($content, $field, $value, $lead_id, $form_id) {
    global $modify_event_form_id, $modify_event_field_id, $zip_code_field_id;

    if (is_admin()) return $content;
    if ((int)$form_id !== (int)$modify_event_form_id) return $content;
    if ($field->type !== 'event' || (int)$field->id !== (int)$modify_event_field_id) return $content;

    // Build a simple overview box (keep GF markup intact so JS works)
    $zip_name = 'input_' . (int)$zip_code_field_id;
    $zip      = isset($_POST[$zip_name]) ? sanitize_text_field((string)$_POST[$zip_name]) : '';

    $summary = '';
    if ($zip !== '') {
      $term  = otslr_zip_term_by_code($zip);
      $sched = $term ? otslr_zip_schedule($term->term_id) : null;
      if ($sched) {
        $start = otslr_event_fill_from_zip($zip);
        if ($start) {
          [$s,$e] = $start;
          $summary = sprintf(
            '<div class="otslr-schedule-overview">
              <div class="otslr-sched-zip"><strong>ZIP:</strong> %s</div>
              <div class="otslr-sched-rule"><strong>Repeats:</strong> %s %s of each month</div>
              <div class="otslr-sched-next"><strong>Next:</strong> %s</div>
            </div>',
            esc_html($zip),
            esc_html(ucfirst($sched["ordinal"])),
            esc_html(ucfirst($sched["weekday"])),
            esc_html($s->format('l, F j, Y'))
          );
        }
      }
    }

    // Optionally hide the raw GF field with CSS (not display:none inline — let GF JS run)
    $wrapped = <<<HTML
    <div class="otslr-event-field-wrapper">
    <div class="otslr-event-field-inner">
      {$summary}
      <div class="otslr-hidden-event-fields" style="opacity:.01;height:0;overflow:hidden;">
        {$content}
      </div>
    </div>
    </div>
    HTML;

    return $wrapped;
  }
}


