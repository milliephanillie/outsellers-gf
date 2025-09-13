<?php
global $modify_event_form_id, $modify_event_field_id, $modify_event_sub_field_id, $zip_code_field_id;
$modify_event_form_id      = 4;  // GF form ID
$modify_event_field_id     = 28; // Event field ID
$modify_event_sub_field_id = 5;  // (unused in example; keep if you need more subinputs later)
$zip_code_field_id         = 20;  

// ===== Defaults =====
if (!defined('OTSLR_ZIP_TAX'))               define('OTSLR_ZIP_TAX', 'zip-codes');
if (!defined('OTSLR_TZ'))                    define('OTSLR_TZ', 'America/Los_Angeles'); // Seattle/OR
if (!defined('OTSLR_EVENT_DEFAULT_START'))   define('OTSLR_EVENT_DEFAULT_START', '09:00'); // H:i
if (!defined('OTSLR_EVENT_DEFAULT_DURATION')) define('OTSLR_EVENT_DEFAULT_DURATION', 30);  // minutes


// ===== Zip helpers =====
function otslr_zip_term_by_code($code) {
  $code = preg_replace('/\D+/', '', (string) $code); // keep digits only
  if ($code === '') return null;
  $term = get_term_by('name', $code, OTSLR_ZIP_TAX);
  if (!$term) $term = get_term_by('slug', $code, OTSLR_ZIP_TAX);
  return $term ?: null;
}

function otslr_zip_effective_term_id($term_id, $depth = 0) {
  if ($depth > 5) return $term_id;
  $type = function_exists('get_field') ? get_field('schedule_type', OTSLR_ZIP_TAX . '_' . $term_id) : null;
  if ($type === 'inherit') {
    $ref = (int) get_field('inherit_from_zip', OTSLR_ZIP_TAX . '_' . $term_id);
    if ($ref) return otslr_zip_effective_term_id($ref, $depth + 1);
  }
  return $term_id;
}

function otslr_zip_schedule($term_id) {
  $eff  = otslr_zip_effective_term_id($term_id);
  WedoLogger::custom_write("EFFECTIVE ID", 'wedo.log');
  WedoLogger::custom_write($eff, 'wedo.log');
  $type = function_exists('get_field') ? get_field('schedule_rule', OTSLR_ZIP_TAX . '_' . $eff) : null;
  WedoLogger::custom_write("TYPE", 'wedo.log');
  WedoLogger::custom_write($type, 'wedo.log');
  if ($type !== 'rule') return null;

  $ord        = get_field('schedule_ordinal',     OTSLR_ZIP_TAX . '_' . $eff);
  $day        = get_field('schedule_weekday',     OTSLR_ZIP_TAX . '_' . $eff);
  $start_time = get_field('schedule_start_time',  OTSLR_ZIP_TAX . '_' . $eff); // H:i
  $end_time   = get_field('schedule_end_time',    OTSLR_ZIP_TAX . '_' . $eff); // H:i

  if (!$ord || !$day) return null;

  return [
    'ordinal'    => strtolower($ord),
    'weekday'    => strtolower($day),
    'start_time' => (preg_match('/^\d{2}:\d{2}$/', (string) $start_time) ? $start_time : OTSLR_EVENT_DEFAULT_START),
    'end_time'   => (preg_match('/^\d{2}:\d{2}$/', (string) $end_time)   ? $end_time   : null),
  ];
}

function otslr_next_monthly_occurrence($ordinal, $weekday, $tz, $start_time = null) {
  $map_ord = ['first'=>1,'second'=>2,'third'=>3,'fourth'=>4,'last'=>'last'];
  $map_day = ['monday'=>'Monday','tuesday'=>'Tuesday','wednesday'=>'Wednesday','thursday'=>'Thursday','friday'=>'Friday','saturday'=>'Saturday','sunday'=>'Sunday'];
  if (!isset($map_ord[$ordinal]) || !isset($map_day[$weekday])) return null;
  
  $now    = new DateTimeImmutable('now', new DateTimeZone($tz));
  $month  = (int) $now->format('n');
  $year   = (int) $now->format('Y');

  $target = function($y,$m) use($map_ord,$ordinal,$map_day,$weekday,$tz,$start_time) {
    $first = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00',$y,$m), new DateTimeZone($tz));
    if ($map_ord[$ordinal] === 'last') {
      $d = new DateTimeImmutable($first->format('Y-m-t 00:00:00'), new DateTimeZone($tz));
      while ($d->format('l') !== $map_day[$weekday]) $d = $d->modify('-1 day');
    } else {
      $d = $first;
      while ($d->format('l') !== $map_day[$weekday]) $d = $d->modify('+1 day');
      $d = $d->modify('+' . ($map_ord[$ordinal]-1) . ' week');
    }
    if ($start_time && preg_match('/^\d{2}:\d{2}$/',$start_time)) {
      [$hh,$mm] = explode(':',$start_time);
      $d = $d->setTime((int)$hh,(int)$mm,0);
    } else {
      $d = $d->setTime(9,0,0);
    }
    return $d;
  };

  $cand = $target($year,$month);
  if ($cand <= $now) {
    if ($month === 12) { $year++; $month = 1; } else { $month++; }
    $cand = $target($year,$month);
  }
  return $cand;
}

function otslr_event_fill_from_zip($zip) {
  $term = otslr_zip_term_by_code($zip);
  if (!$term) return null;
  $sched = otslr_zip_schedule($term->term_id);
  if (!$sched) return null;

  $start = otslr_next_monthly_occurrence($sched['ordinal'], $sched['weekday'], OTSLR_TZ, $sched['start_time']);
  if (!$start) return null;

  if (!empty($sched['end_time']) && preg_match('/^\d{2}:\d{2}$/',$sched['end_time'])) {
    [$eh,$em] = explode(':',$sched['end_time']);
    $end = $start->setTime((int)$eh,(int)$em,0);
    if ($end <= $start) $end = $start->modify('+' . OTSLR_EVENT_DEFAULT_DURATION . ' minutes');
  } else {
    $end = $start->modify('+' . OTSLR_EVENT_DEFAULT_DURATION . ' minutes');
  }
  return [$start, $end];
}

// ===== Gravity Forms hooks (use globals & dynamic hook names) =====
$__form_id  = (int) $modify_event_form_id;   // e.g. 5
$__field_id = (int) $modify_event_field_id;  // e.g. 7 (Event field)
$__zip_id   = (int) $zip_code_field_id;      // e.g. 3

// --- simple logger ---
if (!function_exists('otslr_log')) {

  function otslr_log($label, $data = null, $log = null) {
    $log = $log ?? 'wedo.log';
    $line = '[' . date('Y-m-d H:i:s') . "] {$label}";
    if ($data !== null) {
      $line .= ' ' . (is_string($data) ? $data : print_r($data, true));
    }
    if (class_exists('WedoLogger') && method_exists('WedoLogger', 'custom_write')) {
      WedoLogger::custom_write($line, $log);
    } else {
      error_log($line);
    }
  }
}

$__apply = function($form) use ($__form_id, $__field_id, $__zip_id) {
  if ((int) rgar($form, 'id') !== $__form_id) {
    return $form;
  }

  otslr_log('GF prefill: hook start', [
    'form_id'         => $__form_id,
    'event_field_id'  => $__field_id,
    'zip_field_id'    => $__zip_id,
    'GET'             => $_GET,
    'POST'            => $_POST,
    'source_page'     => rgpost("gform_source_page_number_{$__form_id}"),
    'target_page'     => rgpost("gform_target_page_number_{$__form_id}"),
  ]);

  // 1) ZIP from POST (input_{zipId}) or submitted_values
  $zip_name = 'input_' . $__zip_id; // e.g. input_3
  $zip_raw  = rgpost($zip_name);
  if (!$zip_raw && isset($form['submitted_values'])) {
    $zip_raw = rgar($form['submitted_values'], (string)$__zip_id)
            ?: rgar($form['submitted_values'], $zip_name);
  }
  $zip = preg_replace('/\D+/', '', (string) $zip_raw);
  otslr_log('GF prefill: zip resolved', ['zip_name' => $zip_name, 'zip_raw' => $zip_raw, 'zip_sanitized' => $zip]);

  if ($zip === '') {
    otslr_log('GF prefill: no ZIP set yet, skipping population this pass.');
    return $form;
  }

  // 2) Resolve ZIP taxonomy + schedule
  $term = otslr_zip_term_by_code($zip);
  if (!$term) { otslr_log('GF prefill: term not found for ZIP', $zip); return $form; }
  otslr_log('GF prefill: term found', ['term_id' => $term->term_id, 'name' => $term->name, 'slug' => $term->slug]);

  $eff_id = otslr_zip_effective_term_id($term->term_id);
  otslr_log('GF prefill: effective term id', $eff_id);

  $sched = otslr_zip_schedule($eff_id);
  if (!$sched) { otslr_log('GF prefill: no schedule for term or schedule_type != rule', $eff_id); return $form; }
  otslr_log('GF prefill: schedule', $sched);

  // 3) Compute next occurrence in OTSLR_TZ
  [$start, $end] = otslr_event_fill_from_zip($zip) ?: [null, null];
  if (!$start || !$end) { otslr_log('GF prefill: could not compute start/end from schedule'); return $form; }
  otslr_log('GF prefill: computed times', [
    'start_ymd_his' => $start->format('Y-m-d H:i:s'),
    'end_ymd_his'   => $end->format('Y-m-d H:i:s'),
    'tz'            => OTSLR_TZ,
  ]);

  // 4) Correct GF input NAMES used in POST
  $name_start_date   = 'input_' . $__field_id . '_1'; // input_7_1
  $name_end_date     = 'input_' . $__field_id . '_2'; // input_7_2
  $name_start_time   = 'input_' . $__field_id . '_4'; // input_7_4
  $name_end_time     = 'input_' . $__field_id . '_5'; // input_7_5
  $name_tz           = 'input_' . $__field_id . '_6'; // input_7_6
  $name_repeat        = 'input_' . $__field_id . '_7'; // input_7_7
  $name_repeat_ends  = 'input_' . $__field_id . '_8'; // input_7_8
  $name_occurrences  = 'input_' . $__field_id . '_9'; // input_7_9

  // set values into $_POST
  $_POST[$name_start_date]  = $start->format('m/d/Y');
  $_POST[$name_end_date]    = $end->format('m/d/Y');
  $_POST[$name_start_time]  = $start->format('g:i a');
  $_POST[$name_end_time]    = $end->format('g:i a');
  $_POST[$name_tz]          = OTSLR_TZ;

  // NEW: default Repeat Ends + Occurrences
  $occ_default = 12; // change if you want a different default
  $_POST[$name_repeat]       = 'every_month';
  $_POST[$name_repeat_ends] = 'number_of_occurrences';
  $_POST[$name_occurrences] = $occ_default;

  otslr_log('GF prefill: POST names set', [
    $name_start_date  => $_POST[$name_start_date],
    $name_end_date    => $_POST[$name_end_date],
    $name_start_time  => $_POST[$name_start_time],
    $name_end_time    => $_POST[$name_end_time],
    $name_tz          => $_POST[$name_tz],
    $name_repeat       => $_POST[$name_repeat],
    $name_repeat_ends => $_POST[$name_repeat_ends], // should be "number_of_occurrences"
    $name_occurrences => $_POST[$name_occurrences], // should be 12
  ]);

  // 5) Also set defaultValue so UI shows the values
  $sub1 = $__field_id . '.1';
  $sub2 = $__field_id . '.2';
  $sub4 = $__field_id . '.4';
  $sub5 = $__field_id . '.5';
  $sub6 = $__field_id . '.6';
  $sub7 = $__field_id . '.7'; 
  $sub8 = $__field_id . '.8';
  $sub9 = $__field_id . '.9';

  foreach ($form['fields'] as &$field) {
    if ((int) $field->id !== $__field_id || empty($field->inputs)) continue;

    otslr_log('GF prefill: inspecting Event field inputs', $field->inputs);

    foreach ($field->inputs as &$input) {
      switch ((string) $input['id']) {
        case $sub1: $input['defaultValue'] = $_POST[$name_start_date];  break;
        case $sub2: $input['defaultValue'] = $_POST[$name_end_date];    break;
        case $sub4: $input['defaultValue'] = $_POST[$name_start_time];  break;
        case $sub5: $input['defaultValue'] = $_POST[$name_end_time];    break;
        case $sub6: $input['defaultValue'] = $_POST[$name_tz];          break;
        case $sub7: $input['defaultValue'] = $_POST[$name_repeat];      break;
        case $sub8: $input['defaultValue'] = $_POST[$name_repeat_ends]; break;
        case $sub9: $input['defaultValue'] = (string) $_POST[$name_occurrences]; break;
      }
    }

    otslr_log('GF prefill: Event field inputs after defaults', $field->inputs);
  }

  otslr_log('GF prefill: hook end (success)');
  return $form;
};


// Run on all the key passes so it works for multipage + AJAX + admin preview
add_filter("gform_pre_render_{$__form_id}", $__apply, 50);
add_filter("gform_pre_validation_{$__form_id}", $__apply, 50);
add_filter("gform_pre_submission_filter_{$__form_id}", $__apply, 50);
add_filter("gform_admin_pre_render_{$__form_id}", $__apply, 50);




// Replace monthly (P1M) calendar recurrences with ACF ordinal recurrences.
add_filter('gravityview/calendar/events', function($events, $form, $feed, $field_map, $entries)
    use ($modify_event_form_id, $zip_code_field_id) {

  if ((int) rgar($form, 'id') !== (int) $modify_event_form_id) {
    return $events;
  }

  // Find the Event field used by this feed (same logic the plugin uses).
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
      $field_used = $ef;
      break;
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

  // Group the already-built events by entry_id so we can replace per entry.
  $byEntry = [];
  foreach ($events as $ev) { $byEntry[(int)$ev['event_id']][] = $ev; }

  $out = [];
  foreach ($byEntry as $entryId => $list) {
    $entry = GFAPI::get_entry($entryId);
    if (!$entry) { $out = array_merge($out, $list); continue; }

    $repeat     = rgar($entry, $id_repeat);
    $interval   = \GravityKit\EventField\EventField::date_interval_from_cron((string)$repeat);
    $repeatEnds = rgar($entry, $id_repeat_ends);
    $occRaw     = rgar($entry, $id_occurrences);
    $occ        = (is_numeric($occRaw) && (int)$occRaw > 0) ? (int)$occRaw : 1;
    $untilDate  = rgar($entry, $id_repeat_ends_date); // yyyy-mm-dd (plugin saves standardized)

    // Only take over MONTHLY recurrences (P1M).
    if ($interval !== 'P1M') { $out = array_merge($out, $list); continue; }

    // Look up ordinal schedule from ZIP taxonomy.
    $zip = preg_replace('/\D+/', '', (string) rgar($entry, (string) $zip_code_field_id));
    $sched = null;
    if ($zip) {
      $term = otslr_zip_term_by_code($zip);
      if ($term) $sched = otslr_zip_schedule($term->term_id); // ['ordinal','weekday','start_time','end_time']
    }

    if (!$sched || empty($sched['ordinal']) || empty($sched['weekday'])) {
      // No ordinal data -> keep plugin output
      $out = array_merge($out, $list);
      continue;
    }

    $tz    = rgar($entry, $id_timezone) ?: (defined('OTSLR_TZ') ? OTSLR_TZ : 'UTC');
    $sYmd  = rgar($entry, $id_start_date) ?: date('Y-m-d');
    $eYmd  = rgar($entry, $id_end_date)   ?: $sYmd;

    // Determine how many ordinal dates to build.
    if ($repeatEnds === 'number_of_occurrences') {
      $maxCount = max(1, (int)$occ);
      $series   = otslr_build_ordinal_series_from($sYmd, strtolower($sched['ordinal']), strtolower($sched['weekday']), $tz, $maxCount);
    } elseif ($repeatEnds === 'on_date' && $untilDate) {
      $series   = otslr_build_ordinal_series_until($sYmd, strtolower($sched['ordinal']), strtolower($sched['weekday']), $tz, $untilDate);
    } else {
      // Fallback: make a year’s worth so calendar has something sane
      $series   = otslr_build_ordinal_series_from($sYmd, strtolower($sched['ordinal']), strtolower($sched['weekday']), $tz, 12);
    }

    // Log what we’re doing
    otslr_log('cal: ordinal takeover', [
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

    // Keep same times/duration; use first existing event as template.
    $template = $list[0];
    try { $tzObj = new \DateTimeZone($tz); } catch (\Exception $e) { $tzObj = new \DateTimeZone('UTC'); }

    $startTime = trim((string) rgar($entry, $id_start_time));
    $endTime   = trim((string) rgar($entry, $id_end_time));

    // Enforce a sane fallback if the entry didn't capture times
    if ($startTime === '') {
      // Use ACF schedule start_time (H:i) or default 09:00
      $startTime = !empty($sched['start_time']) ? $sched['start_time'] : OTSLR_EVENT_DEFAULT_START;
    }

    // If no end time saved, we will compute it from duration below
    $endFromDuration = false;
    if ($endTime === '') {
      if (!empty($sched['end_time'])) {
        $endTime = $sched['end_time']; // H:i from ACF
      } else {
        $endFromDuration = true; // compute later as start + default duration
      }
    }

    $newList = [];
    foreach ($series as $ymd) {
      // Build start/end in the right tz
      $startDT = new DateTime("$ymd $startTime", $tzObj);

      if ($endFromDuration) {
        $endDT = (clone $startDT)->modify('+' . (int) OTSLR_EVENT_DEFAULT_DURATION . ' minutes');
      } else {
        $endDT = new DateTime("$ymd $endTime", $tzObj);
        if ($endDT <= $startDT) {
          $endDT = (clone $startDT)->modify('+' . (int) OTSLR_EVENT_DEFAULT_DURATION . ' minutes');
        }
      }

      $ev = $template; // copy meta/title/url/etc.
      $ev['start'] = $startDT->format('c');
      $ev['end']   = $endDT->format('c');
      $newList[] = $ev;
    }

    // Replace plugin’s events for this entry with our ordinal ones.
    $out = array_merge($out, $newList);
  }

  // Reindex and return
  return array_values($out);
}, 20, 5);

/**
 * Helpers: build ordinal series.
 */
if (!function_exists('otslr_build_ordinal_series_from')) {
  function otslr_build_ordinal_series_from($startYmd, $ordinal, $weekday, $tz, $count) {
    $dates = [];
    $cur = new \DateTime($startYmd, new \DateTimeZone($tz));
    $y = (int)$cur->format('Y'); $m = (int)$cur->format('n');
    while (count($dates) < $count) {
      $ymd = otslr_nth_weekday_of_month($y, $m, $ordinal, $weekday, $tz);
      if ($ymd >= $startYmd) $dates[] = $ymd;
      // next month
      $m++; if ($m > 12) { $m = 1; $y++; if ($y > (int)$cur->format('Y') + 50) break; }
    }
    return $dates;
  }
}
if (!function_exists('otslr_build_ordinal_series_until')) {
  function otslr_build_ordinal_series_until($startYmd, $ordinal, $weekday, $tz, $untilYmd) {
    $dates = [];
    $cur = new \DateTime($startYmd, new \DateTimeZone($tz));
    $y = (int)$cur->format('Y'); $m = (int)$cur->format('n');
    while (true) {
      $ymd = otslr_nth_weekday_of_month($y, $m, $ordinal, $weekday, $tz);
      if ($ymd >= $startYmd) $dates[] = $ymd;
      if ($ymd >= $untilYmd) break;
      $m++; if ($m > 12) { $m = 1; $y++; if ($y > (int)$cur->format('Y') + 50) break; }
    }
    return $dates;
  }
}
if (!function_exists('otslr_nth_weekday_of_month')) {
  function otslr_nth_weekday_of_month($year, $month, $ordinal, $weekday, $tz) {
    $mapOrd = ['first'=>1,'second'=>2,'third'=>3,'fourth'=>4,'last'=>'last'];
    $mapDay = ['sunday'=>'Sunday','monday'=>'Monday','tuesday'=>'Tuesday','wednesday'=>'Wednesday','thursday'=>'Thursday','friday'=>'Friday','saturday'=>'Saturday'];
    if (!isset($mapOrd[$ordinal]) || !isset($mapDay[$weekday])) return sprintf('%04d-%02d-01', $year, $month);
    $first = new \DateTime(sprintf('%04d-%02d-01 00:00:00', $year, $month), new \DateTimeZone($tz));
    if ($mapOrd[$ordinal] === 'last') {
      $d = new \DateTime($first->format('Y-m-t 00:00:00'), new \DateTimeZone($tz));
      while ($d->format('l') !== $mapDay[$weekday]) $d = $d->modify('-1 day');
    } else {
      $d = $first;
      while ($d->format('l') !== $mapDay[$weekday]) $d = $d->modify('+1 day');
      $d = $d->modify('+' . ($mapOrd[$ordinal]-1) . ' week');
    }
    return $d->format('Y-m-d');
  }
}
