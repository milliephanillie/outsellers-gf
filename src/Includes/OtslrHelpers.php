<?php
namespace OtslrGf\Includes;

class OtslrHelpers
{
    public static function runId(): string
  {
    static $rid = null;
    if ($rid) return $rid;

    if (function_exists('wp_generate_uuid4')) {
      $rid = wp_generate_uuid4();
    } else {
      // Fallback (not cryptographically strong, but fine for logging correlation)
      $rid = uniqid('rid_', true);
    }
    return $rid;
  }
  public static function toLower(string $s): string
  {
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
  }

  /** Resolve the email field id on a GF form (returns 0 if none found) */
  public static function getEmailFieldId(int $form_id): int
  {
    $override = (int) OtslrFormBean::$email_field_id;
    if ($override > 0) return $override;

    $form = \GFAPI::get_form((int) $form_id);
    if (empty($form) || empty($form['fields'])) return 0;

    foreach ($form['fields'] as $field) {
      $type = is_object($field) ? $field->type : ($field['type'] ?? '');
      $id   = is_object($field) ? $field->id   : (int)($field['id'] ?? 0);
      if (is_string($type) && strtolower($type) === 'email' && $id) {
        return (int)$id;
      }
    }
    return 0;
  }
  /** ZIP ⇢ term (by name/slug) */
  public static function zipTermByCode(string $code)
  {
    $code = preg_replace('/\D+/', '', $code);
    if ($code === '') return null;
    $tax  = OtslrFormBean::$zip_tax;
    $term = get_term_by('name', $code, $tax);
    if (!$term) $term = get_term_by('slug', $code, $tax);
    return $term ?: null;
  }

  /** Follow “inherit from ZIP” chain to effective term id */
  public static function zipEffectiveTermId(int $term_id, int $depth = 0): int
  {
    if ($depth > 5) return $term_id;
    $tax  = OtslrFormBean::$zip_tax;
    $type = function_exists('get_field') ? get_field('schedule_type', $tax . '_' . $term_id) : null;
    if ($type === 'inherit') {
      $ref = (int) get_field('inherit_from_zip', $tax . '_' . $term_id);
      if ($ref) return self::zipEffectiveTermId($ref, $depth + 1);
    }
    return $term_id;
  }

  /** Read ACF schedule for a term_id (normalized) */
  public static function zipSchedule(int $term_id): ?array
  {
    $eff  = self::zipEffectiveTermId($term_id);
    $tax  = OtslrFormBean::$zip_tax;

    $type = function_exists('get_field') ? get_field('schedule_rule', $tax . '_' . $eff) : null;
    \otslr_logger('zipSchedule: resolve', ['effective_id'=>$eff,'type'=>$type], 'otslr-wedo.log');
    if ($type !== 'rule') return null;

    $ord        = get_field('schedule_ordinal',    $tax . '_' . $eff);
    $day        = get_field('schedule_weekday',    $tax . '_' . $eff);
    $start_time = get_field('schedule_start_time', $tax . '_' . $eff); // H:i
    $end_time   = get_field('schedule_end_time',   $tax . '_' . $eff); // H:i

    if (!$ord || !$day) return null;

    $start = (preg_match('/^\d{2}:\d{2}$/', (string) $start_time) ? $start_time : OtslrFormBean::$event_default_start);
    $end   = (preg_match('/^\d{2}:\d{2}$/', (string) $end_time)   ? $end_time   : null);

    return [
      'ordinal'    => strtolower((string)$ord),
      'weekday'    => strtolower((string)$day),
      'start_time' => $start,
      'end_time'   => $end,
    ];
  }

  /** Compute next monthly ordinal occurrence */
  public static function nextMonthlyOccurrence(string $ordinal, string $weekday, string $tz, ?string $start_time)
  {
    $map_ord = ['first'=>1,'second'=>2,'third'=>3,'fourth'=>4,'last'=>'last'];
    $map_day = ['monday'=>'Monday','tuesday'=>'Tuesday','wednesday'=>'Wednesday','thursday'=>'Thursday','friday'=>'Friday','saturday'=>'Saturday','sunday'=>'Sunday'];
    if (!isset($map_ord[$ordinal]) || !isset($map_day[$weekday])) return null;

    $now   = new \DateTimeImmutable('now', new \DateTimeZone($tz));
    $month = (int) $now->format('n');
    $year  = (int) $now->format('Y');

    $target = function($y,$m) use($map_ord,$ordinal,$map_day,$weekday,$tz,$start_time) {
      $first = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00',$y,$m), new \DateTimeZone($tz));
      if ($map_ord[$ordinal] === 'last') {
        $d = new \DateTimeImmutable($first->format('Y-m-t 00:00:00'), new \DateTimeZone($tz));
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

  /** ZIP ⇢ next start/end pair (DateTimeImmutable[]) */
  public static function eventFillFromZip(string $zip): ?array
  {
    $term = self::zipTermByCode($zip);
    if (!$term) return null;
    $sched = self::zipSchedule($term->term_id);
    if (!$sched) return null;

    $start = self::nextMonthlyOccurrence($sched['ordinal'], $sched['weekday'], OtslrFormBean::$tz, $sched['start_time']);
    if (!$start) return null;

    if (!empty($sched['end_time']) && preg_match('/^\d{2}:\d{2}$/',$sched['end_time'])) {
      [$eh,$em] = explode(':',$sched['end_time']);
      $end = $start->setTime((int)$eh,(int)$em,0);
      if ($end <= $start) $end = $start->modify('+' . (int) OtslrFormBean::$event_default_duration . ' minutes');
    } else {
      $end = $start->modify('+' . (int) OtslrFormBean::$event_default_duration . ' minutes');
    }
    return [$start, $end];
  }

  /** Build N ordinal monthly dates from a start (Y-m-d) */
  public static function buildOrdinalSeriesFrom(string $startYmd, string $ordinal, string $weekday, string $tz, int $count): array
  {
    $dates = [];
    $cur = new \DateTime($startYmd, new \DateTimeZone($tz));
    $y = (int)$cur->format('Y'); $m = (int)$cur->format('n');
    while (count($dates) < $count) {
      $ymd = self::nthWeekdayOfMonth($y, $m, $ordinal, $weekday, $tz);
      if ($ymd >= $startYmd) $dates[] = $ymd;
      $m++; if ($m > 12) { $m = 1; $y++; if ($y > (int)$cur->format('Y') + 50) break; }
    }
    return $dates;
  }

  /** Build ordinal monthly dates until (inclusive) */
  public static function buildOrdinalSeriesUntil(string $startYmd, string $ordinal, string $weekday, string $tz, string $untilYmd): array
  {
    $dates = [];
    $cur = new \DateTime($startYmd, new \DateTimeZone($tz));
    $y = (int)$cur->format('Y'); $m = (int)$cur->format('n');
    while (true) {
      $ymd = self::nthWeekdayOfMonth($y, $m, $ordinal, $weekday, $tz);
      if ($ymd >= $startYmd) $dates[] = $ymd;
      if ($ymd >= $untilYmd) break;
      $m++; if ($m > 12) { $m = 1; $y++; if ($y > (int)$cur->format('Y') + 50) break; }
    }
    return $dates;
  }

  /** nth/last weekday of month → Y-m-d */
  public static function nthWeekdayOfMonth(int $year, int $month, string $ordinal, string $weekday, string $tz): string
  {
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

  public static function safeUrl(?string $url): string {
    $url  = $url ?: home_url('/');
    $home = home_url();
    return (strpos($url, $home) === 0) ? $url : home_url('/');
  }

  /* =========================
   * NEW: Event field helpers
   * ========================= */

    /** NEW: decide which form should own the per-user calendar feed */
  public static function pickCalendarFormId(): int
  {
    // Preference order: explicit calendar form (if you set one), else modify_event_form_id, else main form_id
    $candidate_ids = [];
    if (!empty(OtslrFormBean::$calendar_form_id)) {
      $candidate_ids[] = (int) OtslrFormBean::$calendar_form_id;
    }
    if (!empty(OtslrFormBean::$modify_event_form_id)) {
      $candidate_ids[] = (int) OtslrFormBean::$modify_event_form_id;
    }
    if (!empty(OtslrFormBean::$form_id)) {
      $candidate_ids[] = (int) OtslrFormBean::$form_id;
    }

    foreach ($candidate_ids as $fid) {
      $form = \GFAPI::get_form($fid);
      if (!empty($form) && !empty($form['fields'])) {
        // Prefer a form that actually has the Event field
        foreach ($form['fields'] as $f) {
          $type = is_object($f) ? $f->type : ($f['type'] ?? '');
          if ($type === 'event') return $fid;
        }
      }
    }

    // fallback to main form id
    return (int) OtslrFormBean::$form_id;
  }

  /** NEW: first Event field id on a form (0 if none) */
  public static function getEventFieldId(int $form_id): int
  {
    $form = \GFAPI::get_form((int)$form_id);
    if (empty($form) || empty($form['fields'])) return 0;
    foreach ($form['fields'] as $f) {
      $type = is_object($f) ? $f->type : ($f['type'] ?? '');
      $id   = is_object($f) ? (int)$f->id : (int)($f['id'] ?? 0);
      if ($type === 'event' && $id) return $id;
    }
    return 0;
  }

  /** NEW: normalized subinput map for GravityKit Event field */
  public static function eventInputMap(int $form_id, int $event_field_id): array
  {
    $p = (string)$event_field_id . '.';
    return [
      'startdate'        => $p . '1',
      'enddate'          => $p . '2',
      'starttime'        => $p . '4',
      'endtime'          => $p . '5',
      'timezone'         => $p . '6',
      'repeat'           => $p . '7',
      'repeat_ends'      => $p . '8',
      'occurrences'      => $p . '9',
      'repeat_ends_date' => $p . '10',
      'show_as'          => $p . '11',
    ];
  }

  /** Pick a form that actually contains an Event field (fallback to main) */
public static function pickCalendarFormIdByEventField(): int
{
  // First choice: explicit modify_event form
  $candidates = [];
  if(!empty(OtslrFormBean::$modify_event_form_id)) $candidates[] = (int) OtslrFormBean::$modify_event_form_id;
  if(!empty(OtslrFormBean::$calendar_form_id))     $candidates[] = (int) OtslrFormBean::$calendar_form_id;
  if(!empty(OtslrFormBean::$form_id))              $candidates[] = (int) OtslrFormBean::$form_id;

  foreach ($candidates as $fid) {
    $form = \GFAPI::get_form($fid);
    if (!empty($form['fields'])) {
      foreach ($form['fields'] as $f) {
        $type = is_object($f) ? $f->type : ($f['type'] ?? '');
        if ($type === 'event') return (int)$fid;
      }
    }
  }

  // As a last resort, scan all forms
  if(method_exists('\GFAPI','get_forms')) {
    $forms = \GFAPI::get_forms();
    foreach($forms as $f){
      foreach($f['fields'] as $fld){
        $type = is_object($fld) ? $fld->type : ($fld['type'] ?? '');
        if ($type === 'event') return (int)$f['id'];
      }
    }
  }
  return (int) OtslrFormBean::$form_id;
}


/**
 * NEW: Build the Event sub-input map using the actual field object (so we don’t assume 1/2/4/5).
 * Falls back to standard numbering if get_field_inputs() isn’t available.
 */
public static function eventInputMapFromFieldObject(int $form_id, int $event_field_id): array
{
  $form = \GFAPI::get_form((int)$form_id);
  $fieldObj = null;
  foreach(($form['fields'] ?? []) as $f){
    $id = is_object($f) ? (int)$f->id : (int)($f['id'] ?? 0);
    if($id === (int)$event_field_id){ $fieldObj = $f; break; }
  }
  $prefix = (string)$event_field_id . '.';

  // Default fallback (common numbering)
  $map = [
    'startdate'        => $prefix . '1',
    'enddate'          => $prefix . '2',
    'starttime'        => $prefix . '4',
    'endtime'          => $prefix . '5',
    'timezone'         => $prefix . '6',
    'repeat'           => $prefix . '7',
    'repeat_ends'      => $prefix . '8',
    'occurrences'      => $prefix . '9',
    'repeat_ends_date' => $prefix . '10',
  ];

  // If the Event field exposes its inputs, use those IDs
  if(is_object($fieldObj) && method_exists($fieldObj, 'get_field_inputs')) {
    $inputs = $fieldObj->get_field_inputs();
    $sid    = (string)$event_field_id;

    $sd = rgars($inputs, 'start_date/id', false);
    $ed = rgars($inputs, 'end_date/id', false);
    $st = rgars($inputs, 'start_time/id', false);
    $et = rgars($inputs, 'end_time/id', false);
    $tz = rgars($inputs, 'timezone/id',  false);
    $rp = rgars($inputs, 'repeat/id',    false);
    $re = rgars($inputs, 'repeat_ends/id',      false);
    $oc = rgars($inputs, 'occurrences/id',      false);
    $rd = rgars($inputs, 'repeat_ends_date/id', false);

    if($sd) $map['startdate']        = $sid.'.'.$sd;
    if($ed) $map['enddate']          = $sid.'.'.$ed;
    if($st) $map['starttime']        = $sid.'.'.$st;
    if($et) $map['endtime']          = $sid.'.'.$et;
    if($tz) $map['timezone']         = $sid.'.'.$tz;
    if($rp) $map['repeat']           = $sid.'.'.$rp;
    if($re) $map['repeat_ends']      = $sid.'.'.$re;
    if($oc) $map['occurrences']      = $sid.'.'.$oc;
    if($rd) $map['repeat_ends_date'] = $sid.'.'.$rd;
  }

  return $map;
}

}
