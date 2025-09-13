<?php
namespace OtslrGf\Includes;

class OtslrFormBean
{
  // Core GF fields
//  public static int $modify_event_form_id      = 4;
//   public static int $modify_event_field_id     = 28;
//   public static int $modify_event_sub_field_id = 5;  // if you need it later
//   public static int $zip_code_field_id         = 20;
//   public static int $outsellers_gf_form_id     = 4;
//   public static int $email_field_id          = 32;
//   public static int $product_field_id        = 29; // MP product field on the GF form
//   public static string $calendar_shortcode = '[gravitycalendar id="1" secret="cd90f296e1d4"]';
  

//staging
    public static int $modify_event_form_id         = 5;
    public static int $main_calendar_feed_id        = 4;
    public static int $form_id                      = 5;
    public static int $outsellers_gf_form_id        = 5;
    public static int $modify_event_field_id        = 7;
    public static int $event_field_id               = 7;
    public static int $modify_event_sub_field_id    = 5;  // if you need it later
    public static int $zip_code_field_id            = 3;
    
    public static int $email_field_id               = 10;
    public static int $product_field_id             = 12; // MP product field on the GF form
    public static int $address_field_id             = 13; // MP product field on the GF form
    public static string $calendar_shortcode        = '[gravitycalendar id="4" secret="8a0c169ded92"]';
   // Email field on the GF form

   public static int $admin_form_id                 = 7;
   public static int $admin_zip_code_field_id       = 2;

    // Calendar gating
    public static string $pending_meta_key            = '_gv_cal_pending_until_mp_active'; // formerly OTSLR_META_KEY
    public static string $log_file                    = 'delay.log';
    public static ?string $log_path                   = null;
    public static bool $log_enabled                   = true;

    // ZIP taxonomy & scheduling defaults
    public static string $zip_tax                     = 'zip-codes';
    public static string $tz                          = 'America/Los_Angeles';
    public static string $event_default_start         = '09:00'; // H:i
    public static int    $event_default_duration      = 30;      // minutes
    public static int    $default_occurrences         = 12;      // default repeat count

    public static string $location_arrow_url          = 'https://wedo-junkremoval.com/wp-content/uploads/2025/08/otslr-down-arrow-21.png';
}
