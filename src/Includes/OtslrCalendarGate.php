<?php
namespace OtslrGf\Includes;

class OtslrCalendarGate
{
  public static function boot(): void
  {
    add_action('gform_after_submission', [__CLASS__, 'afterSubmission'], 10, 2);
    add_filter('gravityview/calendar/events/exclude', [__CLASS__, 'excludePending'], 10, 5);

    // Debug logs (same behavior as your original)
    add_filter('gravityview/calendar/events', [__CLASS__, 'logEntryEventFields'], 9, 5);
    add_filter('gravityview/calendar/events', [__CLASS__, 'logFullcalendarPayload'], 99, 3);
  }

  /** 1) On submit: flag pending + store normalized email */
  public static function afterSubmission($entry, $form): void
  {
    $bean    = OtslrFormBean::class; // readability shortcut
    $rid     = OtslrHelpers::runId();
    $form_id = (int) ($form['id'] ?? 0);
    if ($form_id !== (int) $bean::$form_id) return;

    $entry_id = (int) $entry['id'];

    // set pending flag
    $prev = (int) gform_get_meta($entry_id, $bean::$pending_meta_key);
    if ($prev !== 1) {
      $ok = gform_update_meta($entry_id, $bean::$pending_meta_key, 1);
      \otslr_logger('after_submit: set pending', ['rid'=>$rid,'form_id'=>$form_id,'entry_id'=>$entry_id,'updated'=>(bool)$ok], $bean::$log_file, $bean::$log_path);
    } else {
      \otslr_logger('after_submit: already pending', ['rid'=>$rid,'form_id'=>$form_id,'entry_id'=>$entry_id], $bean::$log_file, $bean::$log_path);
    }

    // capture submitter email
    $email_field_id = OtslrHelpers::getEmailFieldId($form_id);
    if ($email_field_id && !empty($entry[(string)$email_field_id])) {
      $email = OtslrHelpers::toLower(trim((string)$entry[(string)$email_field_id]));
      if ($email) {
        gform_update_meta($entry_id, '_otslr_entry_email', $email);
        \otslr_logger('after_submit: stored entry email',
          ['rid'=>$rid,'entry_id'=>$entry_id,'email_field'=>$email_field_id,'email'=>$email],
          $bean::$log_file, $bean::$log_path
        );
      }
    } else {
      \otslr_logger('after_submit: email field not found or empty',
        ['rid'=>$rid,'form_id'=>$form_id,'entry_id'=>$entry_id,'email_field'=>$email_field_id],
        $bean::$log_file, $bean::$log_path
      );
    }
  }

  /** 2) Calendar: exclude entries still marked pending */
  public static function excludePending($ids, $form, $feed, $field_map, $entries)
  {
    $bean    = OtslrFormBean::class;
    $rid     = OtslrHelpers::runId();
    $form_id = (int) ($form['id'] ?? 0);
    if ($form_id !== (int) $bean::$form_id) return $ids;

    $feed_id = (int) ($feed['id'] ?? 0);
    \otslr_logger('calendar/exclude: evaluating',
      ['rid'=>$rid,'form_id'=>$form_id,'feed_id'=>$feed_id,'existing_ids'=>$ids,'entry_count'=>is_array($entries)?count($entries):0],
      $bean::$log_file, $bean::$log_path
    );

    $excluded = [];
    foreach ((array)$entries as $e) {
      if (is_object($e)) {
        if (method_exists($e, 'as_entry'))       $e = $e->as_entry();
        elseif (isset($e->id))                   $e = ['id'=>$e->id];
        elseif (isset($e->ID))                   $e = ['id'=>$e->ID];
        else                                     continue;
      }
      if (empty($e['id'])) continue;

      $eid        = (int) $e['id'];
      $is_pending = (int) gform_get_meta($eid, $bean::$pending_meta_key) === 1;
      if ($is_pending) {
        $ids[]      = $eid;
        $excluded[] = $eid;
        \otslr_logger('calendar/exclude: excluding pending entry', ['rid'=>$rid,'entry_id'=>$eid], $bean::$log_file, $bean::$log_path);
      }
    }

    $ids = array_values(array_unique(array_map('intval', (array)$ids)));

    \otslr_logger('calendar/exclude: completed',
      ['rid'=>$rid,'form_id'=>$form_id,'feed_id'=>$feed_id,'excluded_cnt'=>count($excluded),'excluded_ids'=>$excluded,'final_ids'=>$ids],
      $bean::$log_file, $bean::$log_path
    );

    return $ids;
  }

  /** Debug: log raw Event sub-field values on each entry about to render */
  public static function logEntryEventFields($events, $form, $feed, $field_map, $entries)
  {
    $bean = OtslrFormBean::class;
    if ((int)$form['id'] !== (int)$bean::$form_id) return $events;

    $event_field_id = (int) $bean::$event_field_id;

    foreach ((array)$entries as $e) {
      if (is_object($e) && method_exists($e, 'as_entry')) $e = $e->as_entry();
      if (empty($e['id'])) continue;

      $eid = (int) $e['id'];
      $v = fn($k) => rgar($e, (string)$k);

      \otslr_logger('cal/debug entry event fields', [
        'entry_id'   => $eid,
        'start_date' => $v($event_field_id . '.1'),
        'end_date'   => $v($event_field_id . '.2'),
        'all_day'    => $v($event_field_id . '.3'),
        'start_time' => $v($event_field_id . '.4'),
        'end_time'   => $v($event_field_id . '.5'),
        'timezone'   => $v($event_field_id . '.6'),
        'repeat'     => $v($event_field_id . '.7'),
        'repeat_ends'=> $v($event_field_id . '.8'),
        'occurrences'=> $v($event_field_id . '.9'),
        'ends_date'  => $v($event_field_id . '.10'),
        'show_as'    => $v($event_field_id . '.11'),
      ], $bean::$log_file, $bean::$log_path);
    }
    return $events;
  }

  /** Debug: log what FullCalendar actually receives */
  public static function logFullcalendarPayload($events, $form, $feed)
  {
    $bean = OtslrFormBean::class;
    if ((int)$form['id'] !== (int)$bean::$form_id) return $events;

    foreach ($events as $ev) {
      \otslr_logger('cal/debug fullcalendar payload', [
        'event_id' => isset($ev['event_id']) ? (int)$ev['event_id'] : 0,
        'start'    => $ev['start'] ?? null,
        'end'      => $ev['end']   ?? null,
      ], $bean::$log_file, $bean::$log_path);
    }
    return $events;
  }
}
