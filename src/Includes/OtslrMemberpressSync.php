<?php
namespace OtslrGf\Includes;

use GFAPI;
use MeprSubscription;
use MeprTransaction;

class OtslrMemberpressSync
{
  public static function boot(): void
  {
    // Core signals that imply “active/usable”
    add_action('mepr-txn-status-complete',                [__CLASS__, 'onTxnStatusComplete'], 10, 1);
    add_action('mepr-event-transaction-completed',        [__CLASS__, 'onEventTxnCompleted'], 10, 1);
    add_action('mepr-event-recurring-transaction-completed',[__CLASS__, 'onEventRecurringTxnCompleted'], 99, 1);
    add_action('mepr-account-is-active',                  [__CLASS__, 'onAccountIsActive'], 10, 1);
    add_action('mepr_subscription_transition_status',     [__CLASS__, 'onSubTransitionStatus'], 10, 3);
    add_action('mepr-txn-transition-status',              [__CLASS__, 'onTxnTransitionStatus'], 10, 3);
    add_action('mepr-txn-store',                          [__CLASS__, 'onTxnStore'], 10, 2);

    // Catch-all event creator
    add_action('mepr-event-create',                       [__CLASS__, 'onEventCreate'], 10, 1);

    // Make sure subscription-created is definitely wired early
    add_action('plugins_loaded', function () {
      add_action('mepr-event-subscription-created', [__CLASS__, 'onSubCreated'], 5);
    }, 0);
  }

  /** === Event handlers ==================================================== */

  public static function onTxnStatusComplete($txn): void
  {
    $rid = OtslrHelpers::runId();
    if (!$txn || empty($txn->user_id) || empty($txn->product_id)) {
      \otslr_logger('mepr-txn-status-complete: missing txn data', ['rid'=>$rid], OtslrFormBean::$log_file, OtslrFormBean::$log_path);
      return;
    }
    $user   = $txn->user();
    $active = self::mpIsUserActiveOnProduct($user, (int)$txn->product_id);
    \otslr_logger('mepr-txn-status-complete: status check',
      ['rid'=>$rid,'user_id'=>(int)$txn->user_id,'product_id'=>(int)$txn->product_id,'is_active'=>(bool)$active],
      OtslrFormBean::$log_file, OtslrFormBean::$log_path
    );
    if ($active) self::clearPendingByUserEmail((int)$txn->user_id, 'mepr-txn-status-complete', (int)$txn->product_id);
  }

  public static function onEventTxnCompleted($event): void
  {
    $rid = OtslrHelpers::runId();
    if (!$event || !method_exists($event, 'get_data')) {
      \otslr_logger('mepr-event-transaction-completed: invalid event', ['rid'=>$rid], OtslrFormBean::$log_file, OtslrFormBean::$log_path);
      return;
    }
    $txn = $event->get_data();
    if (!$txn || empty($txn->user_id) || empty($txn->product_id)) {
      \otslr_logger('mepr-event-transaction-completed: missing txn data', ['rid'=>$rid], OtslrFormBean::$log_file, OtslrFormBean::$log_path);
      return;
    }
    $user   = $txn->user();
    $active = self::mpIsUserActiveOnProduct($user, (int)$txn->product_id);
    \otslr_logger('mepr-event-transaction-completed: status check',
      ['rid'=>$rid,'user_id'=>(int)$txn->user_id,'product_id'=>(int)$txn->product_id,'is_active'=>(bool)$active],
      OtslrFormBean::$log_file, OtslrFormBean::$log_path
    );
    if ($active) self::clearPendingByUserEmail((int)$txn->user_id, 'mepr-event-transaction-completed', (int)$txn->product_id);
  }

  public static function onEventRecurringTxnCompleted($event): void
  {
    if (!$event || !method_exists($event, 'get_data')) return;
    $rid = OtslrHelpers::runId();
    $txn = $event->get_data();
    if (!$txn || empty($txn->user_id) || empty($txn->product_id)) return;

    $user   = $txn->user();
    $active = self::mpIsUserActiveOnProduct($user, (int)$txn->product_id);

    \otslr_logger('mepr-event-recurring-transaction-completed: status check',
      ['rid'=>$rid,'user_id'=>(int)$txn->user_id,'product_id'=>(int)$txn->product_id,'is_active'=>(bool)$active],
      OtslrFormBean::$log_file, OtslrFormBean::$log_path
    );

    if ($active) self::clearPendingByUserEmail((int)$txn->user_id, 'mepr-event-recurring-transaction-completed', (int)$txn->product_id);
  }

  public static function onAccountIsActive($txn): void
  {
    if (empty($txn->user_id) || empty($txn->product_id)) return;
    \otslr_logger('mp: account is active (txn)',
      ['rid'=>OtslrHelpers::runId(),'user_id'=>(int)$txn->user_id,'product_id'=>(int)$txn->product_id],
      OtslrFormBean::$log_file, OtslrFormBean::$log_path
    );
    self::clearPendingByUserEmail((int)$txn->user_id, 'mepr-account-is-active', (int)$txn->product_id);
  }

  public static function onSubTransitionStatus($old, $new, $sub): void
  {
    if ($new !== 'active' || empty($sub->user_id) || empty($sub->product_id)) return;
    \otslr_logger('mp: sub transitioned to active',
      ['rid'=>OtslrHelpers::runId(),'sub_id'=>(int)$sub->id,'user_id'=>(int)$sub->user_id,'product_id'=>(int)$sub->product_id],
      OtslrFormBean::$log_file, OtslrFormBean::$log_path
    );
    self::clearPendingByUserEmail((int)$sub->user_id, 'mepr_subscription_transition_status', (int)$sub->product_id);
  }

  public static function onTxnTransitionStatus($old, $new, $txn): void
  {
    if (!$txn || empty($txn->user_id) || empty($txn->product_id)) return;
    if (strtolower((string)$new) === 'complete') {
      \otslr_logger('mp-txn: status complete; clearing pending',
        ['rid'=>OtslrHelpers::runId(),'txn_id'=>(int)$txn->id,'user_id'=>(int)$txn->user_id,'product_id'=>(int)$txn->product_id,'old'=>$old,'new'=>$new],
        OtslrFormBean::$log_file, OtslrFormBean::$log_path
      );
      self::clearPendingByUserEmail((int)$txn->user_id, 'mepr-txn-transition-status', (int)$txn->product_id);
    }
  }

  public static function onTxnStore($txn, $old_txn): void
  {
    if (empty($txn->user_id) || empty($txn->product_id)) return;
    if ($txn->status !== 'complete') return;
    \otslr_logger('mp: txn stored as complete',
      ['rid'=>OtslrHelpers::runId(),'txn_id'=>(int)$txn->id,'user_id'=>(int)$txn->user_id,'product_id'=>(int)$txn->product_id],
      OtslrFormBean::$log_file, OtslrFormBean::$log_path
    );
    self::clearPendingByUserEmail((int)$txn->user_id, 'mepr-txn-store', (int)$txn->product_id);
  }

  public static function onSubCreated($event): void
  {
    \otslr_logger('HIT mepr-event-subscription-created (enter)', [], OtslrFormBean::$log_file, OtslrFormBean::$log_path);

    if (!$event || !method_exists($event,'get_data')) return;
    $sub = $event->get_data();
    if (!$sub || empty($sub->user_id) || empty($sub->product_id)) return;

    $user   = $sub->user();
    $status = isset($sub->status) ? strtolower((string)$sub->status) : '';
    $usable = in_array($status, ['active','enabled'], true) || self::mpIsUserActiveOnProduct($user, (int)$sub->product_id);

    \otslr_logger('mp-sub: created',
      ['sub_id'=>(int)$sub->id,'user_id'=>(int)$sub->user_id,'product_id'=>(int)$sub->product_id,'status'=>$status,'usable'=>$usable],
      OtslrFormBean::$log_file, OtslrFormBean::$log_path
    );

    self::clearPendingByUserEmail((int)$sub->user_id, 'mepr-event-subscription-created', (int)$sub->product_id);
  }

  public static function onEventCreate($event): void
  {
    if (!$event || !method_exists($event,'get_data')) {
      \otslr_logger('mp: event-create missing get_data', [], OtslrFormBean::$log_file, OtslrFormBean::$log_path);
      return;
    }

    $obj = $event->get_data();
    if (!($obj instanceof MeprSubscription) && !($obj instanceof MeprTransaction)) return;

    $user       = method_exists($obj,'user') ? $obj->user() : null;
    $product_id = isset($obj->product_id) ? (int)$obj->product_id : 0;
    if (!$user || empty($user->ID) || $product_id <= 0) {
      \otslr_logger('mp: event-create missing user/product', ['type'=>($obj instanceof MeprSubscription) ? 'sub' : 'txn'], OtslrFormBean::$log_file, OtslrFormBean::$log_path);
      return;
    }

    $sub_ctx = ($obj instanceof MeprSubscription) ? $obj : null;
    $active  = self::mpIsEffectivelyActive($user, $product_id, $sub_ctx);

    \otslr_logger('mp: event-create status check',
      ['rid'=>OtslrHelpers::runId(),'type'=>($obj instanceof MeprSubscription) ? 'subscription' : 'transaction','user_id'=>(int)$user->ID,'product_id'=>$product_id,'sub_status'=>($sub_ctx->status ?? null),'is_active'=>(bool)$active],
      OtslrFormBean::$log_file, OtslrFormBean::$log_path
    );

    if ($active) self::clearPendingByUserEmail((int)$user->ID, 'mepr-event-create', $product_id);
  }

  /** === Internals ========================================================= */

  /** Treat sub status active/enabled as OK, else fall back to product access check */
  public static function mpIsEffectivelyActive($user, int $product_id, $sub = null): bool
  {
    if ($sub && isset($sub->status)) {
      $st = strtolower((string)$sub->status);
      if (in_array($st, ['active','enabled'], true)) return true;
    }
    return self::mpIsUserActiveOnProduct($user, $product_id);
  }

  /** Robust “user active on product” */
  public static function mpIsUserActiveOnProduct($user, int $product_id): bool
  {
    if (!$user || empty($user->ID)) return false;

    if (method_exists($user, 'is_already_subscribed_to')) {
      return (bool) $user->is_already_subscribed_to($product_id);
    }

    if (method_exists($user, 'active_product_subscriptions')) {
      $subs = (array) $user->active_product_subscriptions();
      foreach ($subs as $sub) {
        $status = isset($sub->status) ? strtolower((string)$sub->status) : '';
        if ((int)$sub->product_id === $product_id && in_array($status, ['active','enabled'], true)) {
          return true;
        }
      }
    }
    return false;
  }

  /** Find matching GF entries by email and clear the “pending” meta */
  public static function clearPendingByUserEmail(int $user_id, string $source_tag, int $product_id = 0): void
  {
    $rid     = OtslrHelpers::runId();
    $bean    = OtslrFormBean::class;
    $form_id = (int) $bean::$form_id;

    $user = get_user_by('id', $user_id);
    if (!$user || empty($user->user_email)) {
      \otslr_logger('mp-clear: missing user or email', ['rid'=>$rid,'source'=>$source_tag,'user_id'=>$user_id], $bean::$log_file, $bean::$log_path);
      return;
    }

    $email          = OtslrHelpers::toLower(trim($user->user_email));
    $email_field_id = OtslrHelpers::getEmailFieldId($form_id);

    \otslr_logger('mp-clear: searching entries by email', [
      'rid'=>$rid,'source'=>$source_tag,'user_id'=>$user_id,
      'form_id'=>$form_id,'product_id'=>$product_id,
      'email_field'=>$email_field_id,'email'=>$email
    ], $bean::$log_file, $bean::$log_path);

    // Primary query
    $criteria = ['status'=>'active'];
    if ($email_field_id) {
      $criteria['field_filters'] = ['mode'=>'all', ['key'=>(string)$email_field_id, 'value'=>$email, 'operator'=>'is']];
    } else {
      $criteria['start_date'] = gmdate('Y-m-d', strtotime('-180 days'));
    }

    $paging  = ['offset'=>0, 'page_size'=>200];
    $entries = GFAPI::get_entries($form_id, $criteria, null, $paging);

    // Fallback: contains
    if (!is_wp_error($entries) && empty($entries) && $email_field_id) {
      $criteria['field_filters'][0]['operator'] = 'contains';
      $entries = GFAPI::get_entries($form_id, $criteria, null, $paging);
      \otslr_logger('mp-clear: using contains fallback', ['rid'=>$rid,'source'=>$source_tag,'email'=>$email], $bean::$log_file, $bean::$log_path);
    }

    if (is_wp_error($entries)) {
      \otslr_logger('mp-clear: GFAPI error', ['rid'=>$rid,'source'=>$source_tag,'error'=>$entries->get_error_message()], $bean::$log_file, $bean::$log_path);
      return;
    }

    if (empty($entries)) {
      \otslr_logger('mp-clear: no entries found for email', ['rid'=>$rid,'source'=>$source_tag,'email'=>$email], $bean::$log_file, $bean::$log_path);
      return;
    }

    $cleared = [];
    foreach ($entries as $entry) {
      $eid        = (int) $entry['id'];
      $is_pending = (int) gform_get_meta($eid, $bean::$pending_meta_key) === 1;
      if (!$is_pending) continue;

      $stored_email = OtslrHelpers::toLower(trim((string) gform_get_meta($eid, '_otslr_entry_email')));
      $field_email  = '';
      if ($email_field_id && isset($entry[(string)$email_field_id])) {
        $field_email = OtslrHelpers::toLower(trim((string)$entry[(string)$email_field_id]));
      }

      $email_match = ($stored_email && $stored_email === $email) || ($field_email && $field_email === $email);
      if (!$email_match) continue;

      $deleted   = gform_delete_meta($eid, $bean::$pending_meta_key);
      $cleared[] = ['entry_id'=>$eid, 'deleted'=>(bool)$deleted];

      \otslr_logger('mp-clear: cleared pending flag', ['rid'=>$rid,'source'=>$source_tag,'entry_id'=>$eid,'deleted'=>(bool)$deleted], $bean::$log_file, $bean::$log_path);
    }

    // Clear GV cache if available
    if (function_exists('gravityview') && method_exists(gravityview(),'cache')) {
      try { gravityview()->cache->flush(); } catch (\Throwable $e) {}
    }

    \otslr_logger('mp-clear: summary', [
      'rid'=>$rid,'source'=>$source_tag,'email'=>$email,
      'found'=>count($entries), 'cleared'=>count($cleared), 'items'=>$cleared,
    ], $bean::$log_file, $bean::$log_path);

    if (class_exists('\OtslrGf\Includes\OtslrPerUserCalendar')) {
      try { \OtslrGf\Includes\OtslrPerUserCalendar::ensureUserCalendar((int)$user_id, 'mp-clear'); } catch (\Throwable $e) {}
    }

    /**
     * Fires after a user's pending events are released due to membership activation.
     *
     * @param int $user_id
     * @param int $product_id
     */
    do_action('otslr_user_calendar_released', (int)$user_id, (int)$product_id);
  }
}
