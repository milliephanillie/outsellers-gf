<?php
add_filter('gform_entry_post_save', function($entry, $form) {
        // log the inputs we’re working with
    OtslrLogger::custom_write([
        'post_action_save_entry' => $entry,
        'fields'    => $form['fields'],
    ], 'otslr-event-field.log');
    $eventField = null;
    foreach ($form['fields'] as $f) {
        if (isset($f->type) && $f->type === 'event') { 
            $eventField = $f; 
            break; 
        }
    }
    if (!$eventField) return $entry;

    $sid = (string) $eventField->id;
    $id_start_date       = $sid . '.1';
    $id_repeat_ends      = $sid . '.8';
    $id_occurrences      = $sid . '.9';
    $id_repeat_ends_date = $sid . '.10';
    $id_repeat           = $sid . '.7';

    $repeatEnds = rgar($entry, $id_repeat_ends);
    if ($repeatEnds !== 'number_of_occurrences') return $entry;

    $startDate = rgar($entry, $id_start_date);
    $repeat    = rgar($entry, $id_repeat);
    $occ       = (int) rgar($entry, $id_occurrences);

    $ordinalFieldId = 123;
    $weekdayFieldId = 124;
    $ordinal = strtolower((string) rgar($entry, (string) $ordinalFieldId));
    $weekday = (int) rgar($entry, (string) $weekdayFieldId);

    // log the inputs we’re working with
    OtslrLogger::custom_write([
        'startDate' => $startDate,
        'repeat'    => $repeat,
        'occ'       => $occ,
        'ordinal'   => $ordinal,
        'weekday'   => $weekday,
    ], 'otslr-event-field.log');

    if (!$startDate || !$occ || !$ordinal || $weekday < 0 || $weekday > 6) return $entry;

    $map = ['first'=>1,'second'=>2,'third'=>3,'fourth'=>4,'last'=>'last'];
    $n = $map[$ordinal] ?? 1;

    $start = new DateTime($startDate);
    $y = (int) $start->format('Y');
    $m = (int) $start->format('m');

    $found = [];
    while (count($found) < $occ) {
        $candidate = otslr_nth_weekday_of_month($y, $m, $weekday, $n);
        if ($candidate >= $start->format('Y-m-d')) {
            $found[] = $candidate;
        }
        $m++;
        if ($m > 12) { $m = 1; $y++; }
        if ($y > (int) $start->format('Y') + 50) break;
    }

    OtslrLogger::custom_write([
        'calculated_dates' => $found
    ], 'otslr-event-field.log');

    if ($found) {
        $entry[$id_repeat_ends_date] = end($found);
        OtslrLogger::custom_write(
            'Final repeat_ends_date set to: ' . $entry[$id_repeat_ends_date],
            'otslr-event-field.log'
        );
    }

    return $entry;
}, 10, 2);
