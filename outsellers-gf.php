<?php
/**
 * Plugin Name:     OTSLR Gravity Forms for Memberpress
 * Plugin URI:      https://philiparudy.com
 * Description:     A simple plugin to extend gravity forms
 * Author:          Philip Rudy
 * Author URI:      https://philiprudy.com
 * Text Domain:     outsellers
 * Domain Path:     /languages
 * Version:         1.0.0
 */

if (!defined('ABSPATH')) exit;

define('OUTSELLERS_GF_PLUGIN', __FILE__);
define('OUTSELLERS_GF_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('OUTSELLERS_GF_PLUGIN_URL', plugin_dir_url(__FILE__));
define('OUTSELLERS_GF_ASSETS_VERSION', '1.0.1');

require_once 'vendor/autoload.php';

use OtslrGf\Includes\OtslrLogger;

/**
 * Single lightweight logger used everywhere.
 * Uses OtslrLogger::custom_write() when available; falls back to error_log().
 * Safe to include multiple times thanks to function_exists guard.
 *
 * @param string $message
 * @param array  $context  Optional key/value context; JSON-encoded
 * @param string $file     Optional filename (relative to wp-content/), defaults to 'otslr.log'
 * @param string|null $path Optional absolute dir path override; defaults to ABSPATH . 'wp-content/'
 */
if (!function_exists('otslr_logger')) {
  function otslr_logger($message, array $context = [], $file = 'otslr.log', $path = null) {
    // Normalize message
    if (is_array($message) || is_object($message)) {
      // allow array/object as message for convenience
      $message = function_exists('wp_json_encode') ? wp_json_encode($message) : json_encode($message);
    } else {
      $message = (string) $message;
    }

    // Append JSON context if provided
    if (!empty($context)) {
      $json = function_exists('wp_json_encode') ? wp_json_encode($context) : json_encode($context);
      $message .= ' | ' . $json;
    }

    // Standard prefix
    $prefix = '[OTSLR] ';

    // Prefer project logger class if present
    if (class_exists('OtslrLogger') && method_exists('OtslrLogger', 'custom_write')) {
      try {
        // OtslrLogger::custom_write handles file pathing; we pass our prefixed message
        \OtslrLogger::custom_write($prefix . $message, $file, $path);
        return;
      } catch (\Throwable $e) {
        // Fall back if the class throws
        error_log($prefix . '[fallback] ' . $message . ' | {"logger_error":"' . $e->getMessage() . '"}');
        return;
      }
    }

    // Fallback: PHP/system error_log
    error_log($prefix . '[' . $file . '] ' . $message);
  }
}

use OtslrGf\Routes\OtslrGfFieldRoute;
$OtslrGfFieldRoute = new OtslrGfFieldRoute();
add_action('rest_api_init', [$OtslrGfFieldRoute, 'boot']);

\OtslrGf\Includes\OtslrCalendarGate::boot();
\OtslrGf\Includes\OtslrMemberpressSync::boot();
\OtslrGf\Includes\OtslrEventAutoPopulateAndCalendar::boot();
\OtslrGf\Includes\OtslrWeDoAccountHandler::boot();
\OtslrGf\Includes\OtslrEntryLoginRelay::boot();
\OtslrGf\Includes\OtslrPerUserCalendar::boot();
\OtslrGf\Includes\OtslrPopulateZipCodeField::boot();

use \OtslrGf\Includes\OtslrEventFieldHtml;
$otslrEventFieldHtml = new OtslrEventFieldHtml();

include 'filters.php';
include 'footer-service-area-modal.php';

add_filter('mepr_view_paths', function($paths) {
	$custom_path = trailingslashit(OUTSELLERS_GF_PLUGIN_PATH) . 'templates/memberpress';
	array_unshift($paths, $custom_path);
	return $paths;
});

// ---- Constants for this snippet pack ----
if ( ! defined('OUTSELLERS_WJR_DIR') ) {
  define('OUTSELLERS_WJR_DIR', plugin_dir_path(__FILE__) . 'snippets/wedo-junkremoval/');
}
if ( ! defined('OUTSELLERS_WJR_URL') ) {
  define('OUTSELLERS_WJR_URL', plugin_dir_url(__FILE__) . 'snippets/wedo-junkremoval/');
}

// // ---- Include all PHP in the folder (once) ----
// add_action('init', function () {
//   if ( ! is_dir(OUTSELLERS_WJR_DIR) ) { return; }
//   foreach (glob(OUTSELLERS_WJR_DIR . '*.php') as $php_file) {
//     include_once $php_file;
//   }
// });

// // ---- Enqueue CSS (cache-busted by filemtime) ----
// add_action('wp_enqueue_scripts', function () {
//   $css_path = OUTSELLERS_WJR_DIR . 'css/gf-styles.css';
//   if ( file_exists($css_path) ) {
//     wp_enqueue_style(
//       'outsellers-wjr-gf-styles',
//       OUTSELLERS_WJR_URL . 'css/gf-styles.css',
//       [],
//       time()
//     );
//   }
// });

class OtslrGf {
	public function boot() {
		add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
		// add_filter('mepr-signup-styles', [$this, 'enqueue_mepr_styles']);
	}

	public function enqueue_assets() {
		$ver         = defined('OUTSELLERS_GF_ASSETS_VERSION') ? OUTSELLERS_GF_ASSETS_VERSION : (defined('WP_DEBUG') && WP_DEBUG ? time() : '1.0.0');
		$plugin_url  = defined('OUTSELLERS_GF_PLUGIN_URL') ? OUTSELLERS_GF_PLUGIN_URL : plugin_dir_url(__FILE__);
		$plugin_path = defined('OUTSELLERS_GF_PLUGIN_PATH') ? OUTSELLERS_GF_PLUGIN_PATH : plugin_dir_path(__FILE__);

		// CSS (existing)
		wp_enqueue_style('gf-styles', $plugin_url . 'resources/assets/css/gf-styles.css', [], $ver);

		// A tiny runtime JS handle to attach localized data (use file if present, else inline-only)
		$runtime_fs  = trailingslashit($plugin_path) . 'resources/assets/js/otslr-gf-runtime.js';
		$runtime_url = file_exists($runtime_fs) ? $plugin_url . 'resources/assets/js/otslr-gf-runtime.js' : '';
		$deps        = []; // add core deps here if you want, e.g. ['wp-util']

		wp_register_script('otslr-gf-runtime', $runtime_url, $deps, $ver, true);
		wp_enqueue_script('otslr-gf-runtime');

		// Build robust, sanitized config
		$post_id    = get_queried_object_id();
		$user       = wp_get_current_user();
		$is_logged  = is_user_logged_in();
		$is_admin   = current_user_can('manage_options');

		// MemberPress active membership flag (best-effort, won’t fatal if MP not active)
		$has_membership = false;
		if ($is_logged && class_exists('MeprUser')) {
			try {
				$mpu  = new \MeprUser(get_current_user_id());
				$subs = (array) $mpu->active_product_subscriptions('ids');
				$has_membership = !empty($subs);
			} catch (\Throwable $e) {
				$has_membership = false;
			}
		}

		// REST roots and endpoints
		$rest_root_abs = trailingslashit( get_rest_url() );        // e.g. https://example.com/wp-json/
		$rest_root_rel = trailingslashit( wp_make_link_relative( $rest_root_abs ) ); // e.g. /wp-json/

		$entries_abs   = get_rest_url( null, 'otslr/v1/entries' );
		$terms_abs     = get_rest_url( null, 'otslr/v1/terms/zip-codes' );

		$entries_rel   = wp_make_link_relative( $entries_abs );
		$terms_rel     = wp_make_link_relative( $terms_abs );

		// Gravity Forms / bean values (best-effort)
		$form_id        = class_exists('\OtslrGf\Includes\OtslrFormBean') ? (int) \OtslrGf\Includes\OtslrFormBean::$form_id : 0;
		if (!$form_id && class_exists('\OtslrGf\Includes\OtslrFormBean')) {
			$form_id = (int) \OtslrGf\Includes\OtslrFormBean::$modify_event_form_id;
		}
		$zip_field_id   = class_exists('\OtslrGf\Includes\OtslrFormBean') ? (int) \OtslrGf\Includes\OtslrFormBean::$zip_code_field_id : 0;
		$event_field_id = class_exists('\OtslrGf\Includes\OtslrFormBean') ? (int) (\OtslrGf\Includes\OtslrFormBean::$event_field_id ?? \OtslrGf\Includes\OtslrFormBean::$modify_event_field_id) : 0;
		$tz_default     = class_exists('\OtslrGf\Includes\OtslrFormBean') ? (string) \OtslrGf\Includes\OtslrFormBean::$tz : wp_timezone_string();

    	$members_abs   = get_rest_url( null, 'otslr/v1/members' );
    	$members_rel   = wp_make_link_relative( $members_abs );

		// Final localized object
		$cfg = [
			'site' => [
				'siteUrl'  => esc_url( site_url() ),
				'homeUrl'  => esc_url( home_url('/') ),
				'ajaxUrl'  => esc_url( admin_url('admin-ajax.php') ),
				'pluginUrl'=> esc_url( $plugin_url ),
				'themeUrl' => esc_url( get_stylesheet_directory_uri() . '/' ),
			],
			'rest' => [
				'nonce'     => wp_create_nonce('wp_rest'),
				'rootAbs'   => esc_url( $rest_root_abs ),
				'root'      => esc_url( $rest_root_rel ),
				'namespace' => 'otslr/v1',
				'entries'   => esc_url( $entries_rel ),
				'entriesAbs'=> esc_url( $entries_abs ),
				'termsZip'  => esc_url( $terms_rel ),
				'termsZipAbs'=> esc_url( $terms_abs ),
        'members'    => esc_url( $members_rel ),
        'membersAbs' => esc_url( $members_abs ),
			],
			'user' => [
				'isLoggedIn'     => (bool) $is_logged,
				'isAdmin'        => (bool) $is_admin,
				'id'             => (int) get_current_user_id(),
				'email'          => $user && $user->user_email ? (string) $user->user_email : '',
				'login'          => $user && $user->user_login ? (string) $user->user_login : '',
				'hasMembership'  => (bool) $has_membership,
			],
			'context' => [
				'postId'         => (int) $post_id,
				'timezone'       => (string) $tz_default,
				'nowIso'         => gmdate('c'),
			],
			'gf' => [
				'formId'        => (int) $form_id,
				'zipFieldId'    => (int) $zip_field_id,
				'eventFieldId'  => (int) $event_field_id,
			],
		];

		wp_localize_script('otslr-gf-runtime', 'OtslrGf', $cfg);
	}

	public function enqueue_mepr_styles($prereqs) {
		if (!is_array($prereqs)) $prereqs = [];
		wp_register_style(
			'outsellers-checkout',
			OUTSELLERS_GF_PLUGIN_URL . 'resources/assets/css/outsellers-checkout.css',
			[],
			defined('OUTSELLERS_GF_ASSETS_VERSION') ? OUTSELLERS_GF_ASSETS_VERSION : '1.0.0'
		);
		$prereqs[] = 'outsellers-checkout';
		return $prereqs;
	}
}


$otslrGf = new OtslrGf();
add_action('init', [$otslrGf, 'boot']);

use OtslrGf\Includes\OtslrWeDoAccountHandler;
$OtslrWeDoAccountHandler = new OtslrWeDoAccountHandler();
add_action('init', [$OtslrWeDoAccountHandler, 'boot']);