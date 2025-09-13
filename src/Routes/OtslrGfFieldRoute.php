<?php
namespace OtslrGf\Routes;

use OtslrGf\Includes\OtslrFormBean;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

class OtslrGfFieldRoute extends OtslrGfRoutes {
  protected $routes = [
    'entries' => [
      'methods'             => WP_REST_Server::CREATABLE, // POST
      'callback'            => 'get_entries',
      'path'                => '/entries',
      'permission_callback' => '__return_true',
    ],
    'members' => [
      'methods'             => WP_REST_Server::CREATABLE, // POST
      'callback'            => 'get_members',
      'path'                => '/members',
      'permission_callback' => '__return_true',
    ],
    'zip_terms' => [
      'methods'             => 'GET',
      'callback'            => 'get_zip_terms',
      'path'                => '/terms/zip-codes',
      'permission_callback' => '__return_true',
    ],
  ];

  public function boot(){ $this->register_routes(); }

  public function get_entries(\WP_REST_Request $request) {
    if (!class_exists('\GFAPI')) return new \WP_REST_Response([], 200);

    $p         = (array) $request->get_json_params();
    $zip       = sanitize_text_field($p['zip_code']  ?? '');
    $date_from = sanitize_text_field($p['date_from'] ?? '');
    $date_to   = sanitize_text_field($p['date_to']   ?? '');
    $limit     = max(1, (int)($p['limit'] ?? 300));

    $form_id         = (int) (OtslrGfFormBean::$form_id ?? OtslrGfFormBean::$modify_event_form_id);
    $event_field_id  = (int) (OtslrGfFormBean::$event_field_id ?? OtslrGfFormBean::$modify_event_field_id);
    $zip_field_id    = (int) OtslrGfFormBean::$zip_code_field_id;
    $email_field_id  = (int) OtslrGfFormBean::$email_field_id;
    $product_field_id= (int) OtslrGfFormBean::$product_field_id;
    $address_field_id= (int) OtslrGfFormBean::$address_field_id;

    $search = ['status'=>'active','field_filters'=>['mode'=>'all']];
    if ($zip !== '') {
      $search['field_filters'][] = ['key'=>(string)$zip_field_id,'value'=>$zip,'operator'=>'contains'];
    }
    $sorting = ['key'=>'date_created','direction'=>'DESC'];
    $paging  = ['offset'=>0,'page_size'=>$limit];

    $entries = \GFAPI::get_entries($form_id, $search, $sorting, $paging);
    if (is_wp_error($entries)) return new \WP_REST_Response([], 200);

    $tzForm = new \DateTimeZone(OtslrFormBean::$tz);
    $fromDT = $this->safeDate($date_from ? $date_from.' 00:00:00' : null, $tzForm);
    $toDT   = $this->safeDate($date_to ? $date_to.' 23:59:59' : null, $tzForm);

    $rows = [];
    foreach ($entries as $e) {
      $start_date = $e[$this->key($event_field_id, 1)] ?? '';
      $end_date   = $e[$this->key($event_field_id, 2)] ?? '';
      $start_time = $e[$this->key($event_field_id, 4)] ?? '';
      $end_time   = $e[$this->key($event_field_id, 5)] ?? '';
      $tzName     = $e[$this->key($event_field_id, 6)] ?? OtslrFormBean::$tz;

      $email      = (string)($e[(string)$email_field_id] ?? '');
      $plan_id    = (string)($e[(string)$product_field_id] ?? '');
      $addr_line1 = (string)($e[$this->key($address_field_id,1)] ?? '');
      $addr_line2 = (string)($e[$this->key($address_field_id,2)] ?? '');
      $addr_city  = (string)($e[$this->key($address_field_id,3)] ?? '');
      $addr_state = (string)($e[$this->key($address_field_id,4)] ?? '');
      $addr_zip   = (string)($e[$this->key($address_field_id,5)] ?? '');
      $addr_ctry  = (string)($e[$this->key($address_field_id,6)] ?? '');

      $product_name = '';
      if ($plan_id !== '') {
        // try MemberPress product title
        if (post_type_exists('memberpressproduct')) {
          $t = get_the_title((int)$plan_id);
          if (is_string($t)) $product_name = $t;
        } else {
          $t = get_the_title((int)$plan_id);
          if (is_string($t)) $product_name = $t; // harmless even if CPT name differs
        }
      }

      $tzEntry  = $this->safeTz($tzName) ?: $tzForm;
      $startIso = $this->buildIso($start_date, $start_time ?: OtslrFormBean::$event_default_start, $tzEntry);
      $endIso   = $this->buildIso($end_date ?: $start_date, $end_time, $tzEntry);
      if (!$endIso && $startIso) $endIso = $this->addMinutesIso($startIso, (int) OtslrFormBean::$event_default_duration);

      if ($fromDT || $toDT) {
        $cmp = $startIso ? new \DateTime($startIso) : null;
        if ($cmp) {
          if ($fromDT && $cmp < $fromDT) continue;
          if ($toDT && $cmp > $toDT) continue;
        }
      }

      $wp_user = $email ? get_user_by('email', $email) : false;
      $user_payload = [];
      if ($wp_user instanceof \WP_User) {
        $user_payload = [
          'id'      => (int)$wp_user->ID,
          'display' => (string)$wp_user->display_name,
          'first'   => (string)get_user_meta($wp_user->ID,'first_name',true),
          'last'    => (string)get_user_meta($wp_user->ID,'last_name',true),
        ];
      }

      $full_addr = trim(implode(', ', array_filter([$addr_line1, $addr_line2, $addr_city, $addr_state, $addr_zip, $addr_ctry])));

      $rows[] = [
        'id'          => (int)($e['id'] ?? 0),
        'created'     => (string)($e['date_created'] ?? ''),
        'zip'         => (string)($e[(string)$zip_field_id] ?? ''),
        'start'       => (string)($startIso ?? ''),
        'end'         => (string)($endIso ?? ''),
        'email'       => $email,
        'plan'        => $plan_id,           // e.g. "377"
        'product_name'=> $product_name,      // resolved title if we can
        'address'     => [
          'street'  => $addr_line1,
          'street2' => $addr_line2,
          'city'    => $addr_city,
          'state'   => $addr_state,
          'zip'     => $addr_zip,
          'country' => $addr_ctry,
          'full'    => $full_addr,
        ],
        'user'        => $user_payload,      // WP fallback for name
      ];
    }

    return new \WP_REST_Response($rows, 200);
  }

public function get_members(\WP_REST_Request $request) {
  $p            = (array) $request->get_json_params();
  $limit        = max(1, (int)($p['limit'] ?? 500));
  $only_current = !empty($p['current_user']);            // optional: lock to current user
  $email_filter = sanitize_email($p['email'] ?? '');     // optional: lock to specific email

  $members = [];

  // Prefer MemberPress subscriptions table (site-wide)
  if (class_exists('\MeprSubscription')) {
    global $wpdb;
    $table = $wpdb->prefix . 'mepr_subscriptions';

    // Status string from MP constant, fallback "active"
    $active_str = property_exists('\MeprSubscription','active_str')
      ? \MeprSubscription::$active_str
      : 'active';

    // Build WHERE
    $where  = "WHERE status = %s";
    $params = [ $active_str ];

    if ($only_current && is_user_logged_in()) {
      $where   .= " AND user_id = %d";
      $params[] = get_current_user_id();
    } elseif ($email_filter !== '') {
      $u = get_user_by('email', $email_filter);
      if (!$u) { return new \WP_REST_Response([], 200); }
      $where   .= " AND user_id = %d";
      $params[] = (int) $u->ID;
    }

    $sql = "SELECT id, user_id, product_id, status, created_at, expires_at, subscr_id
            FROM {$table}
            {$where}
            ORDER BY created_at DESC
            LIMIT %d";
    $params[] = $limit;

    // prepare with variadics
    $sql     = $wpdb->prepare($sql, ...$params);
    $rows    = $wpdb->get_results($sql, ARRAY_A);

    foreach ((array)$rows as $r) {
      $uid   = (int)$r['user_id'];
      $pid   = (int)$r['product_id'];
      $u     = $uid ? get_userdata($uid) : false;
      $title = $pid ? get_the_title($pid) : '';

      $members[] = [
        'subscription_id' => (int)$r['id'],
        'user_id'         => $uid,
        'email'           => $u ? (string)$u->user_email : '',
        'name'            => $u ? (string)$u->display_name : '',
        'product_id'      => (string)$r['product_id'],
        'product_name'    => (string)$title,
        'status'          => (string)$r['status'],
        'started'         => !empty($r['created_at']) ? mysql2date('c', $r['created_at']) : '',
        'renew'           => !empty($r['expires_at']) ? mysql2date('c', $r['expires_at']) : '',
        'subscr_id'       => (string)$r['subscr_id'],
      ];
    }
  }

  // Fallback: synthesize from recent GF entries if MP gave nothing
  if (empty($members) && class_exists('\GFAPI')) {
    $members = $this->fallback_members_from_entries($limit);
  }

  return new \WP_REST_Response($members, 200);
}


  private function fallback_members_from_entries(int $limit): array {
    // use entries + WP users to synthesize a member list
    $form_id         = (int) (OtslrFormBean::$form_id ?? OtslrFormBean::$modify_event_form_id);
    $email_field_id  = (int) OtslrFormBean::$email_field_id;
    $product_field_id= (int) OtslrFormBean::$product_field_id;

    $search  = ['status'=>'active'];
    $sorting = ['key'=>'date_created','direction'=>'DESC'];
    $paging  = ['offset'=>0,'page_size'=>$limit];

    $entries = \GFAPI::get_entries($form_id, $search, $sorting, $paging);
    if (is_wp_error($entries)) return [];

    $seen = [];
    $out  = [];
    foreach ($entries as $e) {
      $email = (string)($e[(string)$email_field_id] ?? '');
      if ($email === '' || isset($seen[strtolower($email)])) continue;
      $seen[strtolower($email)] = true;

      $plan_id = (string)($e[(string)$product_field_id] ?? '');
      $u = get_user_by('email', $email);

      $out[] = [
        'user_id'      => $u ? (int)$u->ID : 0,
        'email'        => $email,
        'name'         => $u ? (string)$u->display_name : '',
        'product_id'   => $plan_id,
        'product_name' => $plan_id ? (string)get_the_title((int)$plan_id) : '',
        'started'      => '',  // unknown without MP sub; leave blank
        'renew'        => '',  // unknown without MP sub; leave blank
      ];
    }
    return $out;
  }

  private function key(int $field_id, int $sub): string { return $field_id.'.'.$sub; }
  private function safeDate(?string $s, \DateTimeZone $tz): ?\DateTime { if(!$s) return null; try { return new \DateTime($s,$tz);} catch(\Exception $e){return null;} }
  private function safeTz(?string $tzName): ?\DateTimeZone { if(!$tzName) return null; try { return new \DateTimeZone($tzName);} catch(\Exception $e){return null;} }
  private function buildIso(?string $ymd, ?string $hhmm, \DateTimeZone $tz): ?string {
    $ymd = trim((string)$ymd); if ($ymd==='') return null;
    $time = $hhmm && preg_match('/^\d{1,2}:\d{2}(\s?[AP]M)?$/i',$hhmm) ? trim($hhmm) : OtslrFormBean::$event_default_start;
    $time24 = $time;
    if (preg_match('/^\d{1,2}:\d{2}\s?[AP]M$/i', $time)) {
      $t = date_create_from_format('g:i A', strtoupper(str_replace(['am','pm'],['AM','PM'],$time)), $tz);
      if ($t instanceof \DateTime) $time24 = $t->format('H:i');
    }
    try { return (new \DateTime("$ymd $time24", $tz))->format('c'); } catch(\Exception $e){ return null; }
  }
  private function addMinutesIso(string $iso, int $minutes): string { try { $dt=new \DateTime($iso); $dt->modify('+'.max(1,$minutes).' minutes'); return $dt->format('c'); } catch(\Exception $e){ return $iso; } }
}
