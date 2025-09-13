<?php
namespace OtslrGf\Includes;

use GFAPI;
use GravityKit\EventField\EventField;

class OtslrEventAutoPopulateAndCalendar
{
  public static function boot(): void
  {
    $form_id = (int) OtslrFormBean::$modify_event_form_id;

    add_filter("gform_pre_render_{$form_id}",            [__CLASS__, 'prefill'], 50);
    add_filter("gform_pre_validation_{$form_id}",        [__CLASS__, 'prefill'], 50);
    add_filter("gform_pre_submission_filter_{$form_id}", [__CLASS__, 'prefill'], 50);
    add_filter("gform_admin_pre_render_{$form_id}",      [__CLASS__, 'prefill'], 50);

    add_filter('gravityview/calendar/events', [__CLASS__, 'replaceMonthlyWithOrdinal'], 20, 5);

    // NEW: when calendar events are fetched, opportunistically repair feed meta if required fields are missing
    add_filter('gravityview/calendar/events', [__CLASS__, 'ensureFeedHasRequiredMeta'], 5, 5);
  }

  /** Prefill Event field from ZIP taxonomy schedule */
  public static function prefill(array $form)
  {
    $form_id  = (int) OtslrFormBean::$modify_event_form_id;
    $field_id = (int) OtslrFormBean::$modify_event_field_id;
    $zip_id   = (int) OtslrFormBean::$zip_code_field_id;

    if ((int) rgar($form, 'id') !== $form_id) return $form;

    \otslr_logger('GF prefill: hook start', [
      'form_id'         => $form_id,
      'event_field_id'  => $field_id,
      'zip_field_id'    => $zip_id,
      'GET'             => $_GET,
      'POST'            => $_POST,
      'source_page'     => rgpost("gform_source_page_number_{$form_id}"),
      'target_page'     => rgpost("gform_target_page_number_{$form_id}"),
    ]);

    // ZIP
    $zip_name = 'input_' . $zip_id;
    $zip_raw  = rgpost($zip_name);
    if (!$zip_raw && isset($form['submitted_values'])) {
      $zip_raw = rgar($form['submitted_values'], (string)$zip_id)
             ?: rgar($form['submitted_values'], $zip_name);
    }
    $zip = preg_replace('/\D+/', '', (string) $zip_raw);
    \otslr_logger('GF prefill: zip resolved', ['zip_name'=>$zip_name,'zip_raw'=>$zip_raw,'zip_sanitized'=>$zip]);

    if ($zip === '') {
      \otslr_logger('GF prefill: no ZIP set yet, skipping population this pass.');
      return $form;
    }

    // Schedule lookup via helpers
    $term  = OtslrHelpers::zipTermByCode($zip);
    if (!$term) { \otslr_logger('GF prefill: term not found for ZIP', ['zip'=>$zip]); return $form; }

    \otslr_logger('GF prefill: term found', ['term_id'=>$term->term_id,'name'=>$term->name,'slug'=>$term->slug]);
    $eff_id = OtslrHelpers::zipEffectiveTermId($term->term_id);
    \otslr_logger('GF prefill: effective term id', ['effective_term_id'=>$eff_id]);

    $sched = OtslrHelpers::zipSchedule($eff_id);
    if (!$sched) { \otslr_logger('GF prefill: no schedule for term or schedule_type != rule', ['effective_term_id'=>$eff_id]); return $form; }
    \otslr_logger('GF prefill: schedule', $sched);

    // Next occurrence
    [$start, $end] = OtslrHelpers::eventFillFromZip($zip) ?: [null, null];
    if (!$start || !$end) { \otslr_logger('GF prefill: could not compute start/end from schedule'); return $form; }

    \otslr_logger('GF prefill: computed times', [
      'start_ymd_his' => $start->format('Y-m-d H:i:s'),
      'end_ymd_his'   => $end->format('Y-m-d H:i:s'),
      'tz'            => OtslrFormBean::$tz,
    ]);

    // Names
    $n1  = 'input_' . $field_id . '_1';
    $n2  = 'input_' . $field_id . '_2';
    $n4  = 'input_' . $field_id . '_4';
    $n5  = 'input_' . $field_id . '_5';
    $n6  = 'input_' . $field_id . '_6';
    $n7  = 'input_' . $field_id . '_7';
    $n8  = 'input_' . $field_id . '_8';
    $n9  = 'input_' . $field_id . '_9';

    // Fill POST
    $_POST[$n1] = $start->format('m/d/Y');
    $_POST[$n2] = $end->format('m/d/Y');
    $_POST[$n4] = $start->format('g:i a');
    $_POST[$n5] = $end->format('g:i a');
    $_POST[$n6] = OtslrFormBean::$tz;

    $_POST[$n7] = 'every_month';
    $_POST[$n8] = 'number_of_occurrences';
    $_POST[$n9] = OtslrFormBean::$default_occurrences;

    \otslr_logger('GF prefill: POST names set', [
      $n1 => $_POST[$n1], $n2 => $_POST[$n2],
      $n4 => $_POST[$n4], $n5 => $_POST[$n5],
      $n6 => $_POST[$n6], $n7 => $_POST[$n7],
      $n8 => $_POST[$n8], $n9 => $_POST[$n9],
    ]);

    // Default values for UI
    $sub1 = $field_id . '.1';
    $sub2 = $field_id . '.2';
    $sub4 = $field_id . '.4';
    $sub5 = $field_id . '.5';
    $sub6 = $field_id . '.6';
    $sub7 = $field_id . '.7';
    $sub8 = $field_id . '.8';
    $sub9 = $field_id . '.9';

    foreach ($form['fields'] as &$f) {
      if ((int)$f->id !== $field_id || empty($f->inputs)) continue;

      \otslr_logger('GF prefill: inspecting Event field inputs', $f->inputs);

      foreach ($f->inputs as &$input) {
        switch ((string) $input['id']) {
          case $sub1: $input['defaultValue'] = $_POST[$n1]; break;
          case $sub2: $input['defaultValue'] = $_POST[$n2]; break;
          case $sub4: $input['defaultValue'] = $_POST[$n4]; break;
          case $sub5: $input['defaultValue'] = $_POST[$n5]; break;
          case $sub6: $input['defaultValue'] = $_POST[$n6]; break;
          case $sub7: $input['defaultValue'] = $_POST[$n7]; break;
          case $sub8: $input['defaultValue'] = $_POST[$n8]; break;
          case $sub9: $input['defaultValue'] = (string) $_POST[$n9]; break;
        }
      }

      \otslr_logger('GF prefill: Event field inputs after defaults', $f->inputs);
    }

    \otslr_logger('GF prefill: hook end (success)');
    return $form;
  }

  /** Calendar: replace P1M recurrences using ordinal schedule derived from ZIP */
  public static function replaceMonthlyWithOrdinal($events, $form, $feed, $field_map, $entries)
  {
    if ((int) rgar($form, 'id') !== (int) OtslrFormBean::$modify_event_form_id) return $events;

    $event_fields  = GFAPI::get_fields_by_type($form, ['event']);
    $feed_start_id = rgars($feed, 'meta/startdate', false);
    $feed_end_id   = rgars($feed, 'meta/enddate', $feed_start_id);
    $field_used    = null;

    foreach ($event_fields as $ef) {
      $inputs = $ef->get_field_inputs();
      $sid    = $ef->id;
      $start  = $sid . '.' . rgars($inputs, 'start_date/id', false);
      $end    = $sid . '.' . rgars($inputs, 'end_date/id', false);
      if ($start === $feed_start_id && ($end === $feed_end_id || $start === $feed_end_id)) {
        $field_used = $ef; break;
      }
    }
    if (!$field_used) return $events;

    $inputs = $field_used->get_field_inputs();
    $sid    = $field_used->id;

    $id_repeat           = $sid . '.' . rgars($inputs, 'repeat/id', false);
    $id_repeat_ends      = $sid . '.' . rgars($inputs, 'repeat_ends/id', false);
    $id_occurrences      = $sid . '.' . rgars($inputs, 'occurrences/id', false);
    $id_repeat_ends_date = $sid . '.' . rgars($inputs, 'repeat_ends_date/id', false);
    $id_timezone         = $sid . '.' . rgars($inputs, 'timezone/id', false);
    $id_start_date       = $sid . '.' . rgars($inputs, 'start_date/id', false);
    $id_end_date         = $sid . '.' . rgars($inputs, 'end_date/id', false);
    $id_start_time       = $sid . '.' . rgars($inputs, 'start_time/id', false);
    $id_end_time         = $sid . '.' . rgars($inputs, 'end_time/id', false);

    $byEntry = [];
    foreach ($events as $ev) { $byEntry[(int)$ev['event_id']][] = $ev; }

    $out = [];
    foreach ($byEntry as $entryId => $list) {
      $entry = GFAPI::get_entry($entryId);
      if (!$entry) { $out = array_merge($out, $list); continue; }

      $repeat     = rgar($entry, $id_repeat);
      $interval   = EventField::date_interval_from_cron((string)$repeat);
      $repeatEnds = rgar($entry, $id_repeat_ends);
      $occRaw     = rgar($entry, $id_occurrences);
      $occ        = (is_numeric($occRaw) && (int)$occRaw > 0) ? (int)$occRaw : 1;
      $untilDate  = rgar($entry, $id_repeat_ends_date);

      if ($interval !== 'P1M') { $out = array_merge($out, $list); continue; }

      $zip   = preg_replace('/\D+/', '', (string) rgar($entry, (string) OtslrFormBean::$zip_code_field_id));
      $sched = null;
      if ($zip) {
        $term = OtslrHelpers::zipTermByCode($zip);
        if ($term) $sched = OtslrHelpers::zipSchedule($term->term_id);
      }
      if (!$sched || empty($sched['ordinal']) || empty($sched['weekday'])) {
        $out = array_merge($out, $list); continue;
      }

      $tz    = rgar($entry, $id_timezone) ?: OtslrFormBean::$tz;
      $sYmd  = rgar($entry, $id_start_date) ?: date('Y-m-d');

      if ($repeatEnds === 'number_of_occurrences') {
        $maxCount = max(1, (int)$occ);
        $series   = OtslrHelpers::buildOrdinalSeriesFrom($sYmd, strtolower($sched['ordinal']), strtolower($sched['weekday']), $tz, $maxCount);
      } elseif ($repeatEnds === 'on_date' && $untilDate) {
        $series   = OtslrHelpers::buildOrdinalSeriesUntil($sYmd, strtolower($sched['ordinal']), strtolower($sched['weekday']), $tz, $untilDate);
      } else {
        $series   = OtslrHelpers::buildOrdinalSeriesFrom($sYmd, strtolower($sched['ordinal']), strtolower($sched['weekday']), $tz, 12);
      }

      \otslr_logger('cal: ordinal takeover', [
        'entry_id'   => $entryId,
        'repeat'     => $repeat,
        'interval'   => $interval,
        'repeatEnds' => $repeatEnds,
        'occ'        => $occ,
        'until'      => $untilDate,
        'ordinal'    => $sched['ordinal'],
        'weekday'    => $sched['weekday'],
        'series'     => $series,
      ], 'otslr-wedo.log');

      $template = $list[0];
      try { $tzObj = new \DateTimeZone($tz); } catch (\Exception $e) { $tzObj = new \DateTimeZone('UTC'); }

      $startTime = trim((string) rgar($entry, $id_start_time));
      $endTime   = trim((string) rgar($entry, $id_end_time));

      if ($startTime === '') {
        $startTime = !empty($sched['start_time']) ? $sched['start_time'] : OtslrFormBean::$event_default_start;
      }

      $endFromDuration = false;
      if ($endTime === '') {
        if (!empty($sched['end_time'])) {
          $endTime = $sched['end_time'];
        } else {
          $endFromDuration = true;
        }
      }

      $newList = [];
      foreach ($series as $ymd) {
        $startDT = new \DateTime("$ymd $startTime", $tzObj);

        if ($endFromDuration) {
          $endDT = (clone $startDT)->modify('+' . (int) OtslrFormBean::$event_default_duration . ' minutes');
        } else {
          $endDT = new \DateTime("$ymd $endTime", $tzObj);
          if ($endDT <= $startDT) {
            $endDT = (clone $startDT)->modify('+' . (int) OtslrFormBean::$event_default_duration . ' minutes');
          }
        }

        $ev = $template;
        $ev['start'] = $startDT->format('c');
        $ev['end']   = $endDT->format('c');
        $newList[]   = $ev;
      }

      $out = array_merge($out, $newList);
    }

    return array_values($out);
  }

  /**
   * NEW: If a feed is missing required meta (startdate/eventtitle), repair it on the fly.
   * Runs BEFORE events are rendered so later filters see the fixed meta.
   */
  public static function ensureFeedHasRequiredMeta($events, $form, $feed, $field_map, $entries)
  {
    $feed_id = (int) rgar($feed, 'id');
    $form_id = (int) rgar($form, 'id');
    if ($feed_id <= 0 || $form_id <= 0) return $events;

    $meta = $feed['meta'] ?? [];
    $needs = empty($meta['startdate']) || empty($meta['eventtitle']);
    if (!$needs) return $events;

    $user = wp_get_current_user();
    if (!$user || empty($user->ID)) return $events;

    $meta = OtslrPerUserCalendar::ensureCalendarRequiredMeta($meta, $form_id, $user);
    if (method_exists('GFAPI','update_feed')) {
      // try meta-only then compat
      $res = GFAPI::update_feed($feed_id, $meta);
      if (is_wp_error($res)) {
        $res = OtslrPerUserCalendar::updateFeedCompat($feed_id, $form_id, (string)($feed['addon_slug'] ?? ''), $meta);
      }
      \otslr_logger('gc: repaired feed meta on events fetch', ['feed_id'=>$feed_id,'ok'=>!is_wp_error($res),'keys'=>array_keys($meta)], 'otslr-wedo.log');
    }

    return $events;
  }
}
