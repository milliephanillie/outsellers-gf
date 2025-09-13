<?php
namespace OtslrGf\Includes;

use OtslrGf\Includes\OtslrFormBean;

use WP_Query;

class OtslrEntryLoginRelay
{
  public const ACTION = 'otslr_entry_login';

  public static function boot(): void
  {
    // Register late so our redirect wins if others also modify confirmation
    add_filter('gform_confirmation', [self::class, 'filter_confirmation'], 9999, 4);

    // Relay endpoint
    add_action('admin_post_nopriv_' . self::ACTION, [self::class, 'handle_admin_post']);
    add_action('admin_post_'        . self::ACTION, [self::class, 'handle_admin_post']);
  }

  /**
   * Gravity Forms confirmation: bounce through our login relay with retry/verify flow.
   */
   public static function filter_confirmation($confirmation, $form, $entry, $ajax)
{
  \otslr_logger('entry-login: entered gform confirmation', [
    'form_id'          => $form['id'] ?? null,
    'expected_form_id' => \OtslrGf\Includes\OtslrFormBean::$modify_event_form_id,
    'ajax'             => (bool) $ajax,
    'confirmationType' => is_array($confirmation) ? 'array' : (is_string($confirmation) ? 'string' : gettype($confirmation)),
  ], 'entry-login.log');

  // Act only on target form
  if ((int)($form['id'] ?? 0) !== (int) \OtslrGf\Includes\OtslrFormBean::$modify_event_form_id) {
    \otslr_logger('entry-login: wrong form, skipping', [
      'form_id'  => $form['id'] ?? null,
      'expected' => \OtslrGf\Includes\OtslrFormBean::$modify_event_form_id,
    ], 'entry-login.log');
    return $confirmation;
  }

  // Basic entry fields
  $entry_id   = rgar($entry, 'id');
  $product_id = (int) rgar($entry, (string) \OtslrGf\Includes\OtslrFormBean::$product_field_id);

  \otslr_logger('entry-login: parsed entry', [
    'entry_id'              => $entry_id,
    'product_id'            => $product_id,
    'product_field_id'      => \OtslrGf\Includes\OtslrFormBean::$product_field_id,
    'raw_product_value'     => rgar($entry, (string)\OtslrGf\Includes\OtslrFormBean::$product_field_id),
  ], 'entry-login.log');

  // Bail if no product chosen
  if (!$entry_id || $product_id <= 0) {
    \otslr_logger('entry-login: missing entry_id or product_id, skipping', [
      'entry_id'   => $entry_id,
      'product_id' => $product_id,
    ], 'entry-login.log');
    return $confirmation;
  }

  // Resolve the product page directly (don’t re-query by p)
  $status = get_post_status($product_id);
  $perma  = get_permalink($product_id);

  \otslr_logger('entry-login: resolved product', [
    'product_id' => $product_id,
    'status'     => $status,
    'permalink'  => $perma,
  ], 'entry-login.log');

  if (!$perma || !$status || $status !== 'publish') {
    \otslr_logger('entry-login: product not published or no permalink, skipping', [
      'product_id' => $product_id,
      'status'     => $status,
      'permalink'  => $perma,
    ], 'entry-login.log');
    return $confirmation;
  }

  // Append entry id for later use in MP templates/logic
  $final = add_query_arg('entry', (int) $entry_id, $perma);

  // Build relay URL once; admin-post will verify/login/redirect
  $relay = add_query_arg([
    'action' => self::ACTION,
    'e'      => (int) $entry_id,
    'to'     => rawurlencode($final),
    'r'      => 0,
    'step'   => 'login',
  ], admin_url('admin-post.php'));

  \otslr_logger('entry-login: built relay URL', [
    'relay_url' => $relay,
    'ajax'      => (bool) $ajax,
    'final'     => $final,
  ], 'entry-login.log');

  // Always return an array redirect so no one clobbers it
  return ['redirect' => $relay];
}


  /**
   * Handle /wp-admin/admin-post.php?action=otslr_entry_login
   */
  public static function handle_admin_post()
  {
    while (ob_get_level()) { ob_end_clean(); }
    nocache_headers();

    $entry_id    = isset($_GET['e'])    ? (int) $_GET['e'] : 0;
    $to_raw      = isset($_GET['to'])   ? (string) $_GET['to'] : '';
    $to          = OtslrHelpers::safeUrl($to_raw ? rawurldecode($to_raw) : '');
    $step        = isset($_GET['step']) ? (string) $_GET['step'] : 'login'; // login|verify
    $retry       = isset($_GET['r'])    ? max(0, (int) $_GET['r']) : 0;
    $max_retries = 2;

    if ($entry_id <= 0 || !class_exists('\GFAPI')) {
      \otslr_logger('entry-login: bad request', ['entry_id'=>$entry_id, 'has_GFAPI'=>class_exists('\GFAPI')], 'entry-login.log');
      wp_safe_redirect(add_query_arg('login', 'fail', $to), 303);
      exit;
    }

    $entry = \GFAPI::get_entry($entry_id);
    if (is_wp_error($entry) || empty($entry)) {
      \otslr_logger('entry-login: entry not found', ['entry_id'=>$entry_id, 'error'=>is_wp_error($entry) ? $entry->get_error_message() : null], 'entry-login.log');
      wp_safe_redirect(add_query_arg('login', 'fail', $to), 303);
      exit;
    }

    // Email from bean-defined field (default 32)
    $email = isset($entry[(string) OtslrFormBean::$email_field_id])
      ? trim((string) $entry[(string) OtslrFormBean::$email_field_id])
      : '';

    if (!$email || !is_email($email)) {
      \otslr_logger('entry-login: invalid email', ['entry_id'=>$entry_id, 'email'=>$email], 'entry-login.log');
      wp_safe_redirect(add_query_arg('login', 'fail', $to), 303);
      exit;
    }

    $user       = get_user_by('email', $email);
    $target_uid = ($user && $user->ID) ? (int) $user->ID : 0;

    if (!$target_uid) {
      \otslr_logger('entry-login: no wp user for email', ['entry_id'=>$entry_id, 'email'=>$email], 'entry-login.log');
      wp_redirect(add_query_arg('login', 'nouser', $to), 303);
      exit;
    }

    $current_uid = get_current_user_id();

    // Re-enter helper
    $bounce = function(array $params) use ($entry_id, $to, $retry) {
      $url = add_query_arg(array_merge([
        'action' => self::ACTION,
        'e'      => $entry_id,
        'to'     => rawurlencode($to),
        'r'      => $retry,
      ], $params), admin_url('admin-post.php'));
      wp_redirect($url, 303);
      exit;
    };

    if ($step === 'login') {
      if ($current_uid && $current_uid !== $target_uid) {
        \otslr_logger('entry-login: different user logged in; logging out first', ['entry_id'=>$entry_id, 'current_uid'=>$current_uid, 'target_uid'=>$target_uid, 'retry'=>$retry], 'entry-login.log');
        wp_logout();
        $retry++;
        $bounce(['step'=>'login', 'r'=>$retry]);
      }

      if ($current_uid !== $target_uid) {
        wp_set_current_user($target_uid);
        wp_set_auth_cookie($target_uid, true);
        do_action('wp_login', $user->user_login, $user);
        \otslr_logger('entry-login: set auth cookie', ['entry_id'=>$entry_id, 'user_id'=>$target_uid, 'retry'=>$retry], 'entry-login.log');
      } else {
        \otslr_logger('entry-login: already logged in as target', ['entry_id'=>$entry_id, 'user_id'=>$target_uid], 'entry-login.log');
      }

      $bounce(['step'=>'verify', 'r'=>$retry]);
    }

    // verify
    $current_uid = get_current_user_id();
    if ($current_uid === $target_uid) {
      \otslr_logger('entry-login: verify OK → redirect to final', ['entry_id'=>$entry_id, 'user_id'=>$target_uid], 'entry-login.log');
      wp_redirect($to, 303);
      exit;
    }

    \otslr_logger('entry-login: verify failed', ['entry_id'=>$entry_id, 'expected'=>$target_uid, 'actual'=>$current_uid, 'retry'=>$retry], 'entry-login.log');

    if ($retry < $max_retries) {
      wp_logout();
      $retry++;
      $bounce(['step'=>'login', 'r'=>$retry]);
    }

    wp_redirect(add_query_arg('login', 'fail', $to), 303);
    exit;
  }
}
