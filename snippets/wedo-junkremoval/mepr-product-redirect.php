<?php
$gf_form_id = 4;

add_filter('gform_confirmation_'.$gf_form_id, function($confirmation, $form, $entry, $ajax) {
  $entry_id   = rgar($entry, 'id');
  $product_id = (int) rgar($entry, '29');
  if (!$entry_id || $product_id <= 0) return $confirmation;

  $q = new WP_Query([
    'post_type'      => 'memberpressproduct',
    'post_status'    => 'publish',
    'posts_per_page' => 1,
    'p'              => $product_id,
  ]);
  if (!$q->have_posts()) return $confirmation;

  $final = add_query_arg('entry', $entry_id, get_permalink($q->posts[0]->ID));

  // /wp-admin/admin-post.php?action=otslr_entry_login&e=<id>&to=<encoded>
  $relay = add_query_arg([
    'action' => 'otslr_entry_login',
    'e'      => (int) $entry_id,
    'to'     => rawurlencode($final),
    'r'      => 0,         // retry counter
    'step'   => 'login',   // first hop
  ], admin_url('admin-post.php'));

  if ($ajax) {
    return ['redirect' => $relay];
  }

  while (ob_get_level()) { ob_end_clean(); }
  nocache_headers();
  wp_redirect($relay, 303);
  exit;
}, 10, 4);

// ---- Minimal logger
if (!function_exists('otslr_log')) {
  function otslr_log($msg, $ctx = []) {
    if (!empty($ctx)) {
      $json = function_exists('wp_json_encode') ? wp_json_encode($ctx) : json_encode($ctx);
      $msg .= ' | ' . $json;
    }
    error_log('[ENTRY-LOGIN] ' . $msg);
  }
}

// ---- Small safe URL helper (onsite only)
if (!function_exists('otslr_safe_url')) {
  function otslr_safe_url($url) {
    $url = $url ?: home_url('/');
    $home = home_url();
    // allow only same host (including path). If not same host, drop to home.
    return (strpos($url, $home) === 0) ? $url : home_url('/');
  }
}

// Handle: /wp-admin/admin-post.php?action=otslr_entry_login
add_action('admin_post_nopriv_otslr_entry_login', 'otslr_entry_login_handler');
add_action('admin_post_otslr_entry_login',        'otslr_entry_login_handler');

function otslr_entry_login_handler() {
  while (ob_get_level()) { ob_end_clean(); }
  nocache_headers();

  $entry_id = isset($_GET['e'])    ? (int) $_GET['e'] : 0;
  $to_raw   = isset($_GET['to'])   ? (string) $_GET['to'] : '';
  $to       = otslr_safe_url($to_raw ? rawurldecode($to_raw) : '');
  $step     = isset($_GET['step']) ? (string) $_GET['step'] : 'login'; // login|verify
  $retry    = isset($_GET['r'])    ? max(0, (int) $_GET['r']) : 0;
  $max_retries = 2;

  if ($entry_id <= 0 || !class_exists('GFAPI')) {
    otslr_log('bad request', ['entry_id'=>$entry_id, 'has_GFAPI'=>class_exists('GFAPI')]);
    wp_safe_redirect(add_query_arg('login', 'fail', $to), 303);
    exit;
  }

  $entry = GFAPI::get_entry($entry_id);
  if (is_wp_error($entry) || empty($entry)) {
    otslr_log('entry not found', ['entry_id'=>$entry_id, 'error'=>is_wp_error($entry) ? $entry->get_error_message() : null]);
    wp_safe_redirect(add_query_arg('login', 'fail', $to), 303);
    exit;
  }

  // Email from field 32 (your requirement)
  $email = isset($entry['32']) ? trim((string)$entry['32']) : '';
  if (!$email || !is_email($email)) {
    otslr_log('invalid email in field 32', ['entry_id'=>$entry_id, 'email'=>$email]);
    wp_safe_redirect(add_query_arg('login', 'fail', $to), 303);
    exit;
  }

  $user = get_user_by('email', $email);
  $target_uid = ($user && $user->ID) ? (int) $user->ID : 0;
  if (!$target_uid) {
    otslr_log('no wp user for email', ['entry_id'=>$entry_id, 'email'=>$email]);
    // per constraint: do not auto-create — just continue to target
    wp_redirect(add_query_arg('login', 'nouser', $to), 303);
    exit;
  }

  $current_uid = get_current_user_id();

  // Helper to bounce to same handler with updated params
  $bounce = function($params) use ($entry_id, $to, $retry) {
    $url = add_query_arg(array_merge([
      'action' => 'otslr_entry_login',
      'e'      => $entry_id,
      'to'     => rawurlencode($to),
      'r'      => $retry,
    ], $params), admin_url('admin-post.php'));
    wp_redirect($url, 303);
    exit;
  };

  if ($step === 'login') {
    // If someone is logged in and it's NOT the target user, logout first and try again
    if ($current_uid && $current_uid !== $target_uid) {
      otslr_log('different user logged in; logging out first', [
        'entry_id'=>$entry_id, 'current_uid'=>$current_uid, 'target_uid'=>$target_uid, 'retry'=>$retry
      ]);
      wp_logout();
      $retry++;
      $bounce(['step'=>'login', 'r'=>$retry]); // new request with cookies cleared
    }

    // If not logged in (or already the right user), set auth cookie for target
    if ($current_uid !== $target_uid) {
      wp_set_current_user($target_uid);
      wp_set_auth_cookie($target_uid, true);
      do_action('wp_login', $user->user_login, $user);
      otslr_log('set auth cookie', ['entry_id'=>$entry_id, 'user_id'=>$target_uid, 'retry'=>$retry]);
    } else {
      otslr_log('already logged in as target', ['entry_id'=>$entry_id, 'user_id'=>$target_uid]);
    }

    // Hop to verify so the browser can send back the cookie
    $bounce(['step'=>'verify', 'r'=>$retry]);
  }

  // step === 'verify'
  $current_uid = get_current_user_id();
  if ($current_uid === $target_uid) {
    otslr_log('verify ok → redirecting to target', ['entry_id'=>$entry_id, 'user_id'=>$target_uid]);
    wp_redirect($to, 303);
    exit;
  }

  // Verification failed → optionally retry once more after a hard logout
  otslr_log('verify failed', ['entry_id'=>$entry_id, 'expected'=>$target_uid, 'actual'=>$current_uid, 'retry'=>$retry]);

  if ($retry < $max_retries) {
    wp_logout();
    $retry++;
    $bounce(['step'=>'login', 'r'=>$retry]);
  }

  // Give up: go to target but flag
  wp_redirect(add_query_arg('login', 'fail', $to), 303);
  exit;
}
