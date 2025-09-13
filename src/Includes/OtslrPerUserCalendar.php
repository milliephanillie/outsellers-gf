<?php
namespace OtslrGf\Includes;

use GFAPI;
use GFFormsModel;
use WP_Error;

class OtslrPerUserCalendar
{
  /** single place to define the GC addon slug */
  protected const ADDON_SLUG = 'gravityview-calendar';

  public static function boot(): void
  {
    add_action('mepr-txn-status-complete',                   [__CLASS__, 'ensureForTxn'], 9);
    add_action('mepr-event-transaction-completed',           [__CLASS__, 'ensureForEventTxn'], 9);
    add_action('mepr-event-recurring-transaction-completed', [__CLASS__, 'ensureForEventRecurring'], 9);
    add_action('mepr-account-is-active',                     [__CLASS__, 'ensureForTxn'], 9);
    add_action('mepr_subscription_transition_status',        [__CLASS__, 'ensureForSubTransition'], 9, 3);
    add_action('mepr-txn-transition-status',                 [__CLASS__, 'ensureForTxnTransition'], 9, 3);
    add_action('mepr-txn-store',                             [__CLASS__, 'ensureForTxnStore'], 9, 2);
    add_action('mepr-event-subscription-created',            [__CLASS__, 'ensureForSubEvent'], 9);
  }

  /** === MemberPress triggers -> ensure per-user feed ===================== */
  public static function ensureForTxn($txn): void
  {
    if(!$txn || !is_object($txn)) return;
    if(empty($txn->user_id) || empty($txn->product_id)) return;
    if(!method_exists($txn,'user')) return;
    if(class_exists('\OtslrGf\Includes\OtslrMemberpressSync')
      && !OtslrMemberpressSync::mpIsUserActiveOnProduct($txn->user(), (int)$txn->product_id)) return;
    self::ensureUserCalendar((int)$txn->user_id, 'txn-status-complete');
  }

  public static function ensureForEventTxn($event): void
  {
    if(!$event || !method_exists($event,'get_data')) return;
    $txn = $event->get_data();
    if(!$txn || !is_object($txn)) return;
    if(empty($txn->user_id) || empty($txn->product_id)) return;
    if(!method_exists($txn,'user')) return;
    if(class_exists('\OtslrGf\Includes\OtslrMemberpressSync')
      && !OtslrMemberpressSync::mpIsUserActiveOnProduct($txn->user(), (int)$txn->product_id)) return;
    self::ensureUserCalendar((int)$txn->user_id, 'event-transaction-completed');
  }

  public static function ensureForEventRecurring($event): void
  {
    if(!$event || !method_exists($event,'get_data')) return;
    $txn = $event->get_data();
    if(!$txn || !is_object($txn)) return;
    if(empty($txn->user_id) || empty($txn->product_id)) return;
    if(!method_exists($txn,'user')) return;
    if(class_exists('\OtslrGf\Includes\OtslrMemberpressSync')
      && !OtslrMemberpressSync::mpIsUserActiveOnProduct($txn->user(), (int)$txn->product_id)) return;
    self::ensureUserCalendar((int)$txn->user_id, 'event-recurring-transaction-completed');
  }

  public static function ensureForSubTransition($old, $new, $sub): void
  {
    if(strtolower((string)$new) !== 'active') return;
    if(!$sub || !is_object($sub)) return;
    if(empty($sub->user_id) || empty($sub->product_id)) return;
    self::ensureUserCalendar((int)$sub->user_id, 'sub-transition-active');
  }

  public static function ensureForTxnTransition($old, $new, $txn): void
  {
    if(!$txn || !is_object($txn)) return;
    if(strtolower((string)$new) !== 'complete') return;
    if(empty($txn->user_id)) return;
    self::ensureUserCalendar((int)$txn->user_id, 'txn-transition-complete');
  }

  public static function ensureForTxnStore($txn, $old_txn): void
  {
    if(!$txn || !is_object($txn)) return;
    if($txn->status !== 'complete' || empty($txn->user_id)) return;
    self::ensureUserCalendar((int)$txn->user_id, 'txn-store-complete');
  }

  public static function ensureForSubEvent($event): void
  {
    if(!$event || !method_exists($event,'get_data')) return;
    $sub = $event->get_data();
    if(!$sub || !is_object($sub)) return;
    if(empty($sub->user_id)) return;
    self::ensureUserCalendar((int)$sub->user_id, 'sub-created');
  }

  /** === Core: create/update the user’s Calendar feed ===================== */
  public static function ensureUserCalendar(int $user_id, string $source = ''): ?int
  {
    $rid  = OtslrHelpers::runId();
    $user = get_user_by('id', $user_id);
    if(!$user) { self::log(['rid'=>$rid,'op'=>'ensure','src'=>$source,'err'=>'no-user','user_id'=>$user_id]); return null; }
    if(!class_exists('GFAPI')) { self::log(['rid'=>$rid,'op'=>'ensure','src'=>$source,'err'=>'gfapi-missing']); return null; }

    // Use the *form that actually contains the Event field* (or your configured form).
    $feed_form_id = (int) (class_exists('\OtslrGf\Includes\OtslrFormBean') ? (OtslrFormBean::$modify_event_form_id ?: 0) : 0);
    if($feed_form_id <= 0) { $feed_form_id = OtslrHelpers::pickCalendarFormIdByEventField(); }
    if($feed_form_id <= 0)  { self::log(['rid'=>$rid,'op'=>'ensure','src'=>$source,'err'=>'no-form-with-event']); return null; }

    $email_field_id = OtslrHelpers::getEmailFieldId($feed_form_id);
    if(!$email_field_id) { self::log(['rid'=>$rid,'op'=>'ensure','src'=>$source,'err'=>'no-email-field','form_id'=>$feed_form_id]); return null; }

    $template_feed_id = (int) (class_exists('\OtslrGf\Includes\OtslrFormBean') ? OtslrFormBean::$main_calendar_feed_id : 0);
    if($template_feed_id <= 0) { self::log(['rid'=>$rid,'op'=>'ensure','src'=>$source,'err'=>'no-template-feed']); return null; }

    // Load template for defaults
    $tpl = GFAPI::get_feed($template_feed_id);
    if(is_wp_error($tpl) || empty($tpl)) { self::log(['rid'=>$rid,'op'=>'ensure','src'=>$source,'err'=>'bad-template','template_id'=>$template_feed_id]); return null; }

    $addon_slug = (string) ($tpl['addon_slug'] ?? self::ADDON_SLUG);
    if($addon_slug !== self::ADDON_SLUG) $addon_slug = self::ADDON_SLUG; // enforce GC ownership

    $form = GFAPI::get_form((int)$feed_form_id);

    // Base meta (start with template, then specialize to user)
    $meta = is_array($tpl['meta'] ?? null) ? $tpl['meta'] : [];
    $meta = self::stripTemplateOnlyBits($meta);
    $meta = self::applyUserFilterMeta($meta, $email_field_id, (string)$user->user_email); // filter by email
    $meta['feedName'] = self::userCalendarTitle($user);                                    // GC Feed Name
    $meta = self::ensureCalendarRequiredMeta($meta, $form, $user);                         // required calendar keys

    // Update existing per-user feed?
    $existing_id = (int) get_user_meta($user_id, '_otslr_user_calendar_feed_id', true);
    if($existing_id > 0) {
      $feed = GFAPI::get_feed($existing_id);
      if(!is_wp_error($feed) && is_array($feed) && !empty($feed)) {

        // If it was tied to a different form, recreate it on the correct one
        if((int)$feed['form_id'] !== (int)$feed_form_id) {
          $new_id = GFAPI::add_feed($feed_form_id, $meta, $addon_slug);
          if(!is_wp_error($new_id)) {
            GFAPI::delete_feed($existing_id);
            update_user_meta($user_id, '_otslr_user_calendar_feed_id', (int)$new_id);
            GFAPI::update_feed((int)$new_id, [
              'id'         => (int)$new_id,
              'form_id'    => (int)$feed_form_id,
              'is_active'  => 1,
              'meta'       => $meta,
              'addon_slug' => $addon_slug,
            ]);
            self::log(['rid'=>$rid,'op'=>'migrate','src'=>$source,'from'=>$existing_id,'to'=>(int)$new_id,'user_id'=>$user_id,'addon'=>$addon_slug,'meta_keys'=>array_keys($meta)]);
            return (int)$new_id;
          }
        }

        // Same form: just update meta in GC’s expected shape
        $updated = GFAPI::update_feed((int)$existing_id, [
          'id'         => (int)$existing_id,
          'form_id'    => (int)$feed_form_id,
          'is_active'  => 1,
          'meta'       => $meta,
          'addon_slug' => $addon_slug,
        ]);
        if(!is_wp_error($updated)) {
          self::log(['rid'=>$rid,'op'=>'update','src'=>$source,'feed_id'=>$existing_id,'user_id'=>$user_id,'addon'=>$addon_slug,'meta_keys'=>array_keys($meta)]);
          return (int)$existing_id;
        }

        // Fell through – remove pointer and re-create
        delete_user_meta($user_id, '_otslr_user_calendar_feed_id');
      }
    }

    // Create new per-user feed
    $new_id = GFAPI::add_feed($feed_form_id, $meta, $addon_slug);
    if(is_wp_error($new_id)) { self::log(['rid'=>$rid,'op'=>'add','src'=>$source,'err'=>$new_id->get_error_message()]); return null; }

    GFAPI::update_feed((int)$new_id, [
      'id'         => (int)$new_id,
      'form_id'    => (int)$feed_form_id,
      'is_active'  => 1,
      'meta'       => $meta,
      'addon_slug' => $addon_slug,
    ]);

    update_user_meta($user_id, '_otslr_user_calendar_feed_id', (int)$new_id);
    self::log(['rid'=>$rid,'op'=>'add','src'=>$source,'feed_id'=>(int)$new_id,'user_id'=>$user_id,'addon'=>$addon_slug,'meta_keys'=>array_keys($meta)]);
    return (int)$new_id;
  }

  /** === Meta shaping ===================================================== */

  protected static function userCalendarTitle($user): string
  {
    $name = trim((string)($user->display_name ?: $user->user_login ?: $user->user_email));
    return $name !== '' ? $name : ('User-'.$user->ID);
  }

  /**
   * Build a valid merge-tag for the Event Title meta (GC expects a text w/ merge tags).
   * Prefers common labels, then any single line text, then email, then {entry_id}.
   */
  protected static function buildEventTitleMergeTag(array $form, int $email_field_id = 0): string
  {
    $prefer = ['Event Title','Event Name','Title','Name','Subject'];
    $pick = null;

    // search labeled fields first
    foreach(($form['fields'] ?? []) as $f){
      $label = is_object($f) ? (string)($f->label ?? '') : (string)($f['label'] ?? '');
      $type  = is_object($f) ? (string)($f->type ?? '')  : (string)($f['type'] ?? '');
      $id    = is_object($f) ? (int)($f->id ?? 0)        : (int)($f['id'] ?? 0);
      if(!$id) continue;
      if(in_array(strtolower($type), ['text','singleline','name'], true)){
        foreach($prefer as $needle){
          if($label && stripos($label, $needle) !== false){ $pick = [$label,$id]; break 2; }
        }
        if(!$pick) $pick = [$label ?: 'Field', $id]; // keep a fallback text field
      }
    }

    // email field fallback
    if(!$pick && $email_field_id > 0){
      $fld = GFFormsModel::get_field($form, $email_field_id);
      $lab = $fld ? (string)$fld->label : 'Email';
      $pick = [$lab, (int)$email_field_id];
    }

    if($pick) {
      // Standard GF merge tag is "{Label:ID}"
      return '{' . trim($pick[0]) . ':' . (int)$pick[1] . '}';
    }

    return '{entry_id}';
  }

  /**
   * Fill GC-required mapping keys: start/end date/time, title, etc.
   * Honors a Gravity Forms "Event" field if present (and maps its inputs),
   * otherwise falls back to first Date/Time fields on the form.
   */
  protected static function ensureCalendarRequiredMeta(array $meta, array $form, \WP_User $user): array
  {
    $form_id = (int)($form['id'] ?? 0);

    // Try Event field map first (helper expected to return sub-input ids)
    $event_field_id = OtslrHelpers::getEventFieldId($form_id);
    if($event_field_id > 0){
      $map = (array) OtslrHelpers::eventInputMapFromFieldObject($form_id, $event_field_id);
      foreach (['startdate','enddate','starttime','endtime','timezone','repeat','repeat_ends','occurrences','repeat_ends_date'] as $k) {
        if(!empty($map[$k])) $meta[$k] = (string)$map[$k];
      }
    }

    // Fallbacks: first Date/Time fields on form (only if missing)
    $firstDate = 0; $secondDate = 0; $firstTime = 0; $secondTime = 0;
    foreach(($form['fields'] ?? []) as $f){
      $type = is_object($f) ? (string)$f->type : (string)($f['type'] ?? '');
      $id   = is_object($f) ? (int)$f->id     : (int)($f['id'] ?? 0);
      if(!$id) continue;

      if(strtolower($type) === 'date'){
        if(!$firstDate) $firstDate = $id; elseif(!$secondDate) $secondDate = $id;
      }
      if(strtolower($type) === 'time'){
        if(!$firstTime) $firstTime = $id; elseif(!$secondTime) $secondTime = $id;
      }
    }
    if(empty($meta['startdate']) && $firstDate) $meta['startdate'] = (string)$firstDate;
    if(empty($meta['enddate'])   && $secondDate) $meta['enddate']   = (string)$secondDate;
    if(empty($meta['starttime']) && $firstTime) $meta['starttime'] = (string)$firstTime;
    if(empty($meta['endtime'])   && $secondTime) $meta['endtime']   = (string)$secondTime;

    // Event Title (text with merge tags)
    if(empty($meta['eventtitle'])){
      $email_field_id = OtslrHelpers::getEmailFieldId($form_id) ?: 0;
      $meta['eventtitle'] = self::buildEventTitleMergeTag($form, $email_field_id);
    }

    // Make sure the feed has a Name visible in GC lists
    if(empty($meta['feedName'])) $meta['feedName'] = self::userCalendarTitle($user);

    return $meta;
  }

  /**
   * Attach per-user filtering in all shapes GC may look at.
   */
  protected static function applyUserFilterMeta(array $meta, int $email_field_id, string $email): array
  {
    $val    = OtslrHelpers::toLower(trim((string)$email));
    $filter = ['key'=>(string)$email_field_id, 'operator'=>'is', 'value'=>$val];

    // historical shapes kept for safety
    $meta['filters'] = ['mode'=>'all','filters'=>[$filter]];
    $meta['advanced_filters'] = [
      ['field'=>(string)$email_field_id, 'operator'=>'is', 'value'=>$val]
    ];
    $meta['search_criteria'] = [
      'field_filters' => ['mode' => 'all', $filter]
    ];
    $meta['gf_query'] = [
      'field_filters' => ['mode' => 'all', 'filters' => [$filter]]
    ];

    // modern conditional logic key GC writes/reads
    $meta['conditional_logic'] = [
      'logicType'  => 'all',
      'conditions' => [
        ['field'=>(string)$email_field_id, 'operator'=>'is', 'value'=>$val],
      ],
    ];

    // back-compat for older GC builds (<= 2.1.x)
    $meta['feed_condition_conditional_logic_object'] = [
      'conditionalLogic' => [
        'actionType' => 'show',
        'logicType'  => 'all',
        'rules'      => [
          ['fieldId'=>(string)$email_field_id, 'operator'=>'is', 'value'=>$val],
        ],
      ],
    ];

    // debug breadcrumbs
    $meta['_owner_user_id']  = get_current_user_id() ?: 0;
    $meta['_for_user_email'] = $val;

    return $meta;
  }

  /** Remove template-only bits that should not be copied into user feeds */
  protected static function stripTemplateOnlyBits(array $meta): array
  {
    foreach (['iCalUrl','icalurl','iCalEventColor','embeddedpageid'] as $k) {
      if(isset($meta[$k])) unset($meta[$k]);
    }
    return $meta;
  }

  /** compat wrapper if you need it elsewhere */
  protected static function updateFeed(int $feed_id, int $form_id, string $addon_slug, array $meta)
  {
    if(method_exists('GFAPI','update_feed')) {
      return GFAPI::update_feed($feed_id, [
        'id'         => $feed_id,
        'form_id'    => $form_id,
        'is_active'  => 1,
        'meta'       => $meta,
        'addon_slug' => $addon_slug,
      ]);
    }
    return new WP_Error('no_update', 'GFAPI::update_feed unavailable');
  }

  protected static function log(array $data): void
  {
    if(!class_exists('\OtslrGf\Includes\OtslrFormBean')) return;
    if(!OtslrFormBean::$log_enabled) return;
    $file = OtslrFormBean::$log_file ?: 'otslr.log';
    $path = OtslrFormBean::$log_path;
    if(class_exists('\OtslrGf\Includes\OtslrLogger')) { OtslrLogger::custom_write($data, $file, $path); }
    else if(function_exists('\otslr_logger')) { \otslr_logger('per-user-calendar', $data, $file, $path); }
  }
}
