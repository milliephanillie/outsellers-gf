<?php
namespace OtslrGf\Includes;

class OtslrWeDoAccountHandler {
    public static function boot() {
        add_action('mepr_account_nav_content', [self::class, 'render_patient_content'], 11, 2);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue_styles']);
    }

    public static function render_patient_content($action, $attr) {
        if ($action === 'calendar') {
            include OUTSELLERS_GF_PLUGIN_PATH . 'snippets/wedo-junkremoval/otslr-templates/calendar.php';
        }
    }

    public static function enqueue_styles() {
        $queried_object = get_queried_object();

        wp_register_style(
            'mepr-otslr-wedo-account',
            OUTSELLERS_GF_PLUGIN_URL . 'snippets/wedo-junkremoval/css/account.css',
            [],
            time(),
            'all'
        );

        if (is_a($queried_object, 'WP_Post') && \MeprUser::is_account_page($queried_object)) {
            wp_enqueue_style('mepr-otslr-wedo-account');
        }
    }
}
