<?php
/**
 * Gravity Forms x GravityCalendar x MemberPress
 * Hide GF entries from Calendar until the MemberPress subscription is active.
 * Matching is EMAIL-ONLY (no created_by).
 */

global $modify_event_form_id, $modify_event_field_id, $modify_event_sub_field_id, $zip_code_field_id;
$modify_event_form_id      = 4;  // GF form ID
$modify_event_field_id     = 28; // Event field ID
$modify_event_sub_field_id = 5;  // (unused in example; keep if you need more subinputs later)
$zip_code_field_id         = 20; 

/* =========================
 * Config
 * ========================= */
if ( ! defined( 'OTSLR_FORM_ID' ) )        define( 'OTSLR_FORM_ID', 4 ); // your GF form id
if ( ! defined( 'OTSLR_META_KEY' ) )       define( 'OTSLR_META_KEY', '_gv_cal_pending_until_mp_active' );
if ( ! defined( 'OTSLR_LOG_FILE' ) )       define( 'OTSLR_LOG_FILE', 'delay.log' );
if ( ! defined( 'OTSLR_EMAIL_FIELD_ID' ) ) define( 'OTSLR_EMAIL_FIELD_ID', 32 ); // set to GF email field id if known; 0 = auto-detect

/* =========================
 * Logger
 * ========================= */
if ( ! function_exists( 'otslr_logger' ) ) {
  function otslr_logger( $message, $file = 'newdelay.log', $context = array(), $path=null) {
    $path = $path ?? trailingslashit(OUTSELLERS_GF_PLUGIN_PATH);
    $prefix  = '[OTSLR] ';
    $payload = $message;
    if ( ! empty( $context ) ) {
      $json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $context ) : json_encode( $context );
      $payload .= ' | ' . $json;
    }

    if ( class_exists( 'OtslrLogger' ) && method_exists( 'OtslrLogger', 'custom_write' ) ) {
      try { OtslrLogger::custom_write( $prefix . $payload, $file, $path); return; }
      catch ( Exception $e ) { error_log( $prefix . 'OtslrLogger failed: ' . $e->getMessage() ); }
    }

    error_log( $prefix . '[' . $file . '] ' . $payload );
  }
}

/* =========================
 * Correlation id
 * ========================= */
if ( ! function_exists( 'otslr_run_id' ) ) {
  function otslr_run_id() {
    static $rid = null;
    if ( $rid ) return $rid;
    if ( function_exists( 'wp_generate_uuid4' ) ) $rid = wp_generate_uuid4();
    else $rid = uniqid( 'rid_', true );
    return $rid;
  }
}

/* =========================
 * Helpers
 * ========================= */
if ( ! function_exists( 'otslr_tolower' ) ) {
  function otslr_tolower( $s ) {
    $s = (string) $s;
    return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
  }
}

if ( ! function_exists( 'otslr_get_email_field_id' ) ) {
  function otslr_get_email_field_id( $form_id ) {
    $override = (int) OTSLR_EMAIL_FIELD_ID;
    if ( $override > 0 ) return $override;

    $form = GFAPI::get_form( (int) $form_id );
    if ( empty( $form ) || empty( $form['fields'] ) ) { return 0; }
    foreach ( $form['fields'] as $field ) {
      $type = is_object( $field ) ? $field->type : ( isset( $field['type'] ) ? $field['type'] : '' );
      $id   = is_object( $field ) ? $field->id   : ( isset( $field['id'] )   ? $field['id']   : 0  );
      if ( strtolower( (string) $type ) === 'email' && $id ) { return (int) $id; }
    }
    return 0;
  }
}

/* =========================
 * 1) On submit: flag entry pending and store a normalized email
 * ========================= */
add_action( 'gform_after_submission', function( $entry, $form ) {
  $rid     = otslr_run_id();
  $form_id = isset( $form['id'] ) ? (int) $form['id'] : 0;
  if ( $form_id !== (int) OTSLR_FORM_ID ) return;

  $entry_id = (int) $entry['id'];

  // set pending flag
  $prev = (int) gform_get_meta( $entry_id, OTSLR_META_KEY );
  if ( $prev !== 1 ) {
    $ok = gform_update_meta( $entry_id, OTSLR_META_KEY, 1 );
    otslr_logger( 'after_submit: set pending', OTSLR_LOG_FILE, array(
      'rid' => $rid, 'form_id' => $form_id, 'entry_id' => $entry_id, 'updated' => (bool) $ok,
    ) );
  } else {
    otslr_logger( 'after_submit: already pending', OTSLR_LOG_FILE, array(
      'rid' => $rid, 'form_id' => $form_id, 'entry_id' => $entry_id,
    ) );
  }

  // capture submitter email for later matching
  $email_field_id = otslr_get_email_field_id( $form_id );
  if ( $email_field_id && ! empty( $entry[ (string) $email_field_id ] ) ) {
    $email = otslr_tolower( trim( $entry[ (string) $email_field_id ] ) );
    if ( $email ) {
      gform_update_meta( $entry_id, '_otslr_entry_email', $email );
      otslr_logger( 'after_submit: stored entry email', OTSLR_LOG_FILE, array(
        'rid' => $rid, 'entry_id' => $entry_id, 'email_field' => $email_field_id, 'email' => $email,
      ) );
    }
  } else {
    otslr_logger( 'after_submit: email field not found or empty', OTSLR_LOG_FILE, array(
      'rid' => $rid, 'form_id' => $form_id, 'entry_id' => $entry_id, 'email_field' => $email_field_id,
    ) );
  }
}, 10, 2 );

/* =========================
 * 2) Calendar: exclude entries that are still pending
 * ========================= */
add_filter( 'gravityview/calendar/events/exclude', function( $ids, $form, $feed, $field_map, $entries ) {
  $rid     = otslr_run_id();
  $form_id = isset( $form['id'] ) ? (int) $form['id'] : 0;
  if ( $form_id !== (int) OTSLR_FORM_ID ) return $ids;

  $feed_id = isset( $feed['id'] ) ? (int) $feed['id'] : 0;
  otslr_logger( 'calendar/exclude: evaluating', OTSLR_LOG_FILE, array(
    'rid' => $rid, 'form_id' => $form_id, 'feed_id' => $feed_id,
    'existing_ids' => $ids, 'entry_count' => is_array( $entries ) ? count( $entries ) : 0,
  ) );

  $excluded = array();
  foreach ( (array) $entries as $e ) {
    // normalize to array with id
    if ( is_object( $e ) ) {
      if ( method_exists( $e, 'as_entry' ) ) $e = $e->as_entry();
      elseif ( isset( $e->id ) ) $e = array( 'id' => $e->id );
      elseif ( isset( $e->ID ) ) $e = array( 'id' => $e->ID );
      else continue;
    }
    if ( empty( $e['id'] ) ) continue;

    $eid = (int) $e['id'];
    $is_pending = (int) gform_get_meta( $eid, OTSLR_META_KEY ) === 1;
    if ( $is_pending ) {
      $ids[] = $eid;
      $excluded[] = $eid;
      otslr_logger( 'calendar/exclude: excluding pending entry', OTSLR_LOG_FILE, array(
        'rid' => $rid, 'entry_id' => $eid,
      ) );
    }
  }

  $ids = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );

  otslr_logger( 'calendar/exclude: completed', OTSLR_LOG_FILE, array(
    'rid' => $rid, 'form_id' => $form_id, 'feed_id' => $feed_id,
    'excluded_cnt' => count( $excluded ), 'excluded_ids' => $excluded, 'final_ids' => $ids,
  ) );

  return $ids;
}, 10, 5 );

/* =========================
 * 3) MP -> on completed txn where member is active, clear pending by EMAIL
 * ========================= */

if ( ! function_exists( 'otslr_mp_is_user_active_on_product' ) ) {
  function otslr_mp_is_user_active_on_product( $user, $product_id ) {
    if ( ! $user || empty( $user->ID ) ) return false;
    $product_id = (int) $product_id;

    // Prefer built-in helper if present
    if ( method_exists( $user, 'is_already_subscribed_to' ) ) {
      return (bool) $user->is_already_subscribed_to( $product_id );
    }

    // Fallback: scan active subs for product id
    if ( method_exists( $user, 'active_product_subscriptions' ) ) {
      $subs = (array) $user->active_product_subscriptions();
      foreach ( $subs as $sub ) {
        $status = isset( $sub->status ) ? strtolower( (string) $sub->status ) : '';
        if ( (int) $sub->product_id === $product_id && in_array( $status, array( 'active', 'enabled' ), true ) ) {
          return true;
        }
      }
    }

    return false;
  }
}

if ( ! function_exists( 'otslr_clear_pending_by_user_email' ) ) {
  function otslr_clear_pending_by_user_email( $user_id, $source_tag, $product_id = 0 ) {
    $rid     = otslr_run_id();
    $form_id = (int) OTSLR_FORM_ID;

    $user = get_user_by( 'id', (int) $user_id );
    if ( ! $user || empty( $user->user_email ) ) {
      otslr_logger( 'mp-clear: missing user or email', OTSLR_LOG_FILE, array(
        'rid' => $rid, 'source' => $source_tag, 'user_id' => (int) $user_id,
      ) );
      return;
    }

    $email           = otslr_tolower( trim( $user->user_email ) );
    $email_field_id  = otslr_get_email_field_id( $form_id );

    otslr_logger( 'mp-clear: searching entries by email', OTSLR_LOG_FILE, array(
      'rid' => $rid, 'source' => $source_tag, 'user_id' => (int) $user_id,
      'form_id' => $form_id, 'product_id' => (int) $product_id,
      'email_field' => $email_field_id, 'email' => $email
    ) );

    // Primary query: filter directly on the email field
    $criteria = array( 'status' => 'active' );
    if ( $email_field_id ) {
      $criteria['field_filters'] = array(
        'mode' => 'all',
        array( 'key' => (string) $email_field_id, 'value' => $email, 'operator' => 'is' ),
      );
    } else {
      // No email field id detected: limit time window to reduce scan
      $criteria['start_date'] = gmdate( 'Y-m-d', strtotime( '-180 days' ) );
    }

    $paging  = array( 'offset' => 0, 'page_size' => 200 );
    $entries = GFAPI::get_entries( $form_id, $criteria, null, $paging );

    // Fallback if nothing matched exactly
    if ( ! is_wp_error( $entries ) && empty( $entries ) && $email_field_id ) {
      $criteria['field_filters'][0]['operator'] = 'contains';
      $entries = GFAPI::get_entries( $form_id, $criteria, null, $paging );
      otslr_logger( 'mp-clear: using contains fallback', OTSLR_LOG_FILE, array(
        'rid' => $rid, 'source' => $source_tag, 'email' => $email,
      ) );
    }

    if ( is_wp_error( $entries ) ) {
      otslr_logger( 'mp-clear: GFAPI error', OTSLR_LOG_FILE, array(
        'rid' => $rid, 'source' => $source_tag, 'error' => $entries->get_error_message(),
      ) );
      return;
    }

    if ( empty( $entries ) ) {
      otslr_logger( 'mp-clear: no entries found for email', OTSLR_LOG_FILE, array(
        'rid' => $rid, 'source' => $source_tag, 'email' => $email,
      ) );
      return;
    }

    $cleared = array();
    foreach ( $entries as $entry ) {
      $eid = (int) $entry['id'];

      $is_pending = (int) gform_get_meta( $eid, OTSLR_META_KEY ) === 1;
      if ( ! $is_pending ) { continue; }

      // Double-check email by stored meta or the field value
      $stored_email = otslr_tolower( trim( (string) gform_get_meta( $eid, '_otslr_entry_email' ) ) );
      $field_email  = '';
      if ( $email_field_id && isset( $entry[ (string) $email_field_id ] ) ) {
        $field_email = otslr_tolower( trim( (string) $entry[ (string) $email_field_id ] ) );
      }

      $email_match = ( $stored_email && $stored_email === $email ) || ( $field_email && $field_email === $email );
      if ( ! $email_match ) { continue; }

      $deleted = gform_delete_meta( $eid, OTSLR_META_KEY );
      $cleared[] = array( 'entry_id' => $eid, 'deleted' => (bool) $deleted );

      otslr_logger( 'mp-clear: cleared pending flag', OTSLR_LOG_FILE, array(
        'rid' => $rid, 'source' => $source_tag, 'entry_id' => $eid, 'deleted' => (bool) $deleted,
      ) );
    }

    if ( function_exists('gravityview') && method_exists(gravityview(), 'cache') ) {
      try { gravityview()->cache->flush(); } catch (Exception $e) {}
    }


    otslr_logger( 'mp-clear: summary', OTSLR_LOG_FILE, array(
      'rid' => $rid, 'source' => $source_tag, 'email' => $email,
      'found' => count( $entries ), 'cleared' => count( $cleared ), 'items' => $cleared,
    ) );
  }
}

/* =========================
 * Hook: transaction completed (direct)
 * ========================= */
add_action( 'mepr-txn-status-complete', function( $txn ) {
  $rid = otslr_run_id();
  if ( ! $txn || empty( $txn->user_id ) || empty( $txn->product_id ) ) {
    otslr_logger( 'mepr-txn-status-complete: missing txn data', OTSLR_LOG_FILE, array( 'rid' => $rid ) );
    return;
  }
  $user = $txn->user();
  $active = otslr_mp_is_user_active_on_product( $user, (int) $txn->product_id );
  otslr_logger( 'mepr-txn-status-complete: status check', OTSLR_LOG_FILE, array(
    'rid' => $rid, 'user_id' => (int) $txn->user_id, 'product_id' => (int) $txn->product_id, 'is_active' => (bool) $active,
  ) );
  if ( $active ) {
    otslr_clear_pending_by_user_email( (int) $txn->user_id, 'mepr-txn-status-complete', (int) $txn->product_id );
  }
}, 10, 1 );

/* =========================
 * Hook: transaction completed (event wrapper)
 * ========================= */
add_action( 'mepr-event-transaction-completed', function( $event ) {
  $rid = otslr_run_id();
  if ( ! $event || ! method_exists( $event, 'get_data' ) ) {
    otslr_logger( 'mepr-event-transaction-completed: invalid event', OTSLR_LOG_FILE, array( 'rid' => $rid ) );
    return;
  }
  $txn = $event->get_data();
  if ( ! $txn || empty( $txn->user_id ) || empty( $txn->product_id ) ) {
    otslr_logger( 'mepr-event-transaction-completed: missing txn data', OTSLR_LOG_FILE, array( 'rid' => $rid ) );
    return;
  }
  $user = $txn->user();
  $active = otslr_mp_is_user_active_on_product( $user, (int) $txn->product_id );
  otslr_logger( 'mepr-event-transaction-completed: status check', OTSLR_LOG_FILE, array(
    'rid' => $rid, 'user_id' => (int) $txn->user_id, 'product_id' => (int) $txn->product_id, 'is_active' => (bool) $active,
  ) );
  if ( $active ) {
    otslr_clear_pending_by_user_email( (int) $txn->user_id, 'mepr-event-transaction-completed', (int) $txn->product_id );
  }
}, 10, 1 );

// 1) Log the raw Event field values stored on each entry the feed is about to render
add_filter('gravityview/calendar/events', function($events, $form, $feed, $field_map, $entries) {
  if ((int)$form['id'] !== (int)OTSLR_FORM_ID) return $events;

  $event_field_id = 28; // your Event field id on Form 4

  foreach ((array)$entries as $e) {
    if (is_object($e) && method_exists($e, 'as_entry')) $e = $e->as_entry();
    if (empty($e['id'])) continue;

    $eid = (int) $e['id'];
    $v = function($k) use($e){ return rgar($e, (string)$k); };

    otslr_logger('cal/debug entry event fields', OTSLR_LOG_FILE, [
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
    ]);
  }

  return $events;
}, 9, 5);


// 2) Log the actual event payloads being sent to FullCalendar (what the UI renders)
add_filter('gravityview/calendar/events', function($events, $form, $feed) {
  if ((int)$form['id'] !== (int)OTSLR_FORM_ID) return $events;

  foreach ($events as $ev) {
    otslr_logger('cal/debug fullcalendar payload', OTSLR_LOG_FILE, [
      'event_id' => isset($ev['event_id']) ? (int)$ev['event_id'] : 0,
      'start'    => isset($ev['start']) ? $ev['start'] : null,
      'end'      => isset($ev['end']) ? $ev['end'] : null,
    ]);
  }

  return $events;
}, 99, 3);

// When a subscription status changes (paused → active, pending → active, etc.)
add_action('mepr_subscription_transition_status', function($old_status, $new_status, $sub) {
  if( ! $sub || empty($sub->user_id) || empty($sub->product_id) ) return;
  // Only clear when becoming active
  if( $new_status === 'active' ) {
    otslr_logger('mp-sub: became active; clearing pending', OTSLR_LOG_FILE, [
      'rid' => otslr_run_id(),
      'sub_id' => (int) $sub->id,
      'user_id' => (int) $sub->user_id,
      'product_id' => (int) $sub->product_id,
      'old' => $old_status, 'new' => $new_status
    ]);
    otslr_clear_pending_by_user_email( (int) $sub->user_id, 'mepr_subscription_transition_status', (int) $sub->product_id );
  }
}, 10, 3);

add_action('mepr-txn-transition-status', function($old_status, $new_status, $txn) {
  if ( ! $txn || empty($txn->user_id) || empty($txn->product_id) ) return;
  if ( strtolower((string)$new_status) === 'complete' ) {
    otslr_logger('mp-txn: status complete; clearing pending', OTSLR_LOG_FILE, [
      'rid' => otslr_run_id(),
      'txn_id' => (int) $txn->id,
      'user_id' => (int) $txn->user_id,
      'product_id' => (int) $txn->product_id,
      'old' => $old_status, 'new' => $new_status
    ]);
    otslr_clear_pending_by_user_email( (int) $txn->user_id, 'mepr-txn-transition-status', (int) $txn->product_id );
  }
}, 10, 3);



// 0) Small helper to decide "active enough to show"
// Decide "active enough to show": accept 'active' OR 'enabled', else ask MP if the user has access
if ( ! function_exists('otslr_mp_is_effectively_active') ) {
  function otslr_mp_is_effectively_active( $user, $product_id, $sub = null ) {
    if ( $sub && isset($sub->status) ) {
      $st = strtolower((string)$sub->status);
      if ( in_array($st, array('active','enabled'), true) ) return true;
    }
    return otslr_mp_is_user_active_on_product( $user, (int)$product_id );
  }
}


add_action('mepr-event-subscription-created', function($event) {
  if( ! $event || ! method_exists($event,'get_data') ) return;
  $sub = $event->get_data();
  if( ! $sub || empty($sub->user_id) || empty($sub->product_id) ) return;

  $user   = $sub->user();
  $usable = otslr_mp_is_effectively_active($user, (int)$sub->product_id, $sub);

  otslr_logger('mp-sub: created', OTSLR_LOG_FILE, [
    'rid'      => otslr_run_id(),
    'sub_id'   => (int) $sub->id,
    'user_id'  => (int) $sub->user_id,
    'product_id'=> (int) $sub->product_id,
    'status'   => isset($sub->status)?$sub->status:null,
    'usable'   => (bool)$usable
  ]);

  if ($usable) {
    otslr_clear_pending_by_user_email((int)$sub->user_id, 'mepr-event-subscription-created', (int)$sub->product_id);
  }
}, 99);


/** B) Also catch the “first recurring txn completed” case explicitly */
add_action('mepr-event-recurring-transaction-completed', function($event){
  if( ! $event || ! method_exists($event,'get_data') ) return;
  $rid = otslr_run_id();
  $txn = $event->get_data();
  if( ! $txn || empty($txn->user_id) || empty($txn->product_id) ) return;

  $user = $txn->user();
  $active = otslr_mp_is_user_active_on_product($user, (int)$txn->product_id);

  otslr_logger('mepr-event-recurring-transaction-completed: status check', OTSLR_LOG_FILE, [
    'rid'=>$rid,'user_id'=>(int)$txn->user_id,'product_id'=>(int)$txn->product_id,'is_active'=>(bool)$active
  ]);

  if ($active) {
    otslr_clear_pending_by_user_email((int)$txn->user_id, 'mepr-event-recurring-transaction-completed', (int)$txn->product_id);
  }
}, 99);

// 0) helper stays the same: otslr_clear_pending_by_user_email( $user_id, $source, $product_id );

// A) Clear when MemberPress says “account is active” for a new txn
add_action('mepr-account-is-active', function($txn){
  if(empty($txn->user_id) || empty($txn->product_id)) return;
  otslr_logger('mp: account is active (txn)', OTSLR_LOG_FILE, [
    'rid'=>otslr_run_id(), 'user_id'=>(int)$txn->user_id, 'product_id'=>(int)$txn->product_id
  ]);
  otslr_clear_pending_by_user_email((int)$txn->user_id, 'mepr-account-is-active', (int)$txn->product_id);
}, 10, 1);

// B) Clear on subscription status transitions to ACTIVE (works on admin change AND webhook flips)
add_action('mepr_subscription_transition_status', function($old, $new, $sub){
  if($new !== 'active' || empty($sub->user_id) || empty($sub->product_id)) return;
  otslr_logger('mp: sub transitioned to active', OTSLR_LOG_FILE, [
    'rid'=>otslr_run_id(), 'sub_id'=>(int)$sub->id, 'user_id'=>(int)$sub->user_id, 'product_id'=>(int)$sub->product_id
  ]);
  otslr_clear_pending_by_user_email((int)$sub->user_id, 'mepr_subscription_transition_status', (int)$sub->product_id);
}, 10, 3);

// C) Clear on txn stored when status becomes complete (fires in more places than txn-status-complete)
add_action('mepr-txn-store', function($txn, $old_txn){
  if(empty($txn->user_id) || empty($txn->product_id)) return;
  if($txn->status !== 'complete') return;
  otslr_logger('mp: txn stored as complete', OTSLR_LOG_FILE, [
    'rid'=>otslr_run_id(), 'txn_id'=>(int)$txn->id, 'user_id'=>(int)$txn->user_id, 'product_id'=>(int)$txn->product_id
  ]);
  otslr_clear_pending_by_user_email((int)$txn->user_id, 'mepr-txn-store', (int)$txn->product_id);
}, 10, 2);


// Put this near the top of the file (not inside another hook), or in an mu-plugin:
add_action('plugins_loaded', function() {

  // tracer: log every mepr* action that fires so we can see order/timing
  add_action('all', function($tag) {
    if (strpos($tag, 'mepr') === 0) {
      otslr_logger('TRACE action fired: ' . $tag, OTSLR_LOG_FILE);
    }
  }, 1);

  // re-register the critical MP hooks EARLY in the request
  add_action('mepr-event-subscription-created', function($event){
    otslr_logger('HIT mepr-event-subscription-created (enter)', OTSLR_LOG_FILE);
    if( ! $event || ! method_exists($event,'get_data') ) return;
    $sub = $event->get_data();
    if( ! $sub || empty($sub->user_id) || empty($sub->product_id) ) return;
    $user = $sub->user();

    // treat active OR enabled as good
    $st = isset($sub->status) ? strtolower((string)$sub->status) : '';
    $usable = in_array($st, ['active','enabled'], true) || otslr_mp_is_user_active_on_product($user, (int)$sub->product_id);

    otslr_logger('mp-sub: created', OTSLR_LOG_FILE, [
      'sub_id'=>(int)$sub->id, 'user_id'=>(int)$sub->user_id, 'product_id'=>(int)$sub->product_id,
      'status'=>$st, 'usable'=>$usable
    ]);

    otslr_clear_pending_by_user_email((int)$sub->user_id, 'mepr-event-subscription-created', (int)$sub->product_id);

  }, 5); // register with low priority so it's in place early

  // txn transition is the other main path that fires on front-end/webhooks
  add_action('mepr-txn-transition-status', function($old, $new, $txn){
    if( ! $txn || empty($txn->user_id) || empty($txn->product_id) ) return;
    if( strtolower((string)$new) === 'complete' ) {
      otslr_logger('mp-txn: transitioned complete', OTSLR_LOG_FILE, [
        'txn_id'=>(int)$txn->id, 'user_id'=>(int)$txn->user_id, 'product_id'=>(int)$txn->product_id,
        'old'=>$old, 'new'=>$new
      ]);
      otslr_clear_pending_by_user_email((int)$txn->user_id, 'mepr-txn-transition-status', (int)$txn->product_id);
    }
  }, 5);

}, 0); // plugins_loaded priority 0 to register ASAP


add_action('plugins_loaded', function() {
  add_action('all', function($tag){
    if ($tag === 'mepr-event-subscription-created') {
      otslr_logger('TRACE: mepr-event-subscription-created fired', 'traces.log');
    }
  }, 1);
}, 0);

// One catch-all for MP event creation (subs or txns)
add_action('mepr-event-create', function($event){
  if( ! $event || ! method_exists($event,'get_data') ) {
    otslr_logger('mp: event-create missing get_data', OTSLR_LOG_FILE);
    return;
  }

  $obj = $event->get_data();
  if( ! ($obj instanceof MeprSubscription) && ! ($obj instanceof MeprTransaction) ) {
    // Not a sub or txn – ignore
    return;
  }

  // Shared fields
  $user       = method_exists($obj,'user') ? $obj->user() : null;
  $product_id = isset($obj->product_id) ? (int)$obj->product_id : 0;

  if( ! $user || empty($user->ID) || $product_id <= 0 ) {
    otslr_logger('mp: event-create missing user/product', OTSLR_LOG_FILE, [
      'type' => ($obj instanceof MeprSubscription) ? 'sub' : 'txn'
    ]);
    return;
  }

  // Reuse your “effectively active” check (sub active OR user active on product)
  $sub_ctx = ($obj instanceof MeprSubscription) ? $obj : null;
  $active  = otslr_mp_is_effectively_active($user, $product_id, $sub_ctx);

  otslr_logger('mp: event-create status check', OTSLR_LOG_FILE, [
    'rid'         => otslr_run_id(),
    'type'        => ($obj instanceof MeprSubscription) ? 'subscription' : 'transaction',
    'user_id'     => (int)$user->ID,
    'product_id'  => $product_id,
    'sub_status'  => ($sub_ctx && isset($sub_ctx->status)) ? $sub_ctx->status : null,
    'is_active'   => (bool)$active,
  ]);

  if( $active ) {
    // This will only clear entries that still have the pending meta flag
    otslr_clear_pending_by_user_email((int)$user->ID, 'mepr-event-create', $product_id);
  }
}, 10);



