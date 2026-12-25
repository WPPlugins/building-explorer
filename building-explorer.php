<?php
/**
 * Plugin Name:       Building Explorer – Interactive Floor Plans & Apartment Selector
 * Plugin URI:        https://getbuildingexplorer.com
 * Description:       Interactive buildings, floor plans and unit availability for real estate developers.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            MEDIACHANGER
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       building-explorer
 * Domain Path:       /languages
 */

defined('ABSPATH') || exit;

if (function_exists('bexp_fs')) {
    // Building Explorer and Building Explorer Pro are both active: Freemius keeps one of them and deactivates the other.
    // This copy stops here, so the two never run side by side.
    bexp_fs()->set_basename(true, __FILE__);
    return;
}

// Keep bexp_fs() inside this if: a function declared at the top level exists before the file runs,
// so the function_exists() check above would always be true.
if (!function_exists('bexp_fs')) {
    /**
     * Freemius SDK: opt-in usage data and the page with the prices of the separate Pro plugin. No function here depends on it.
     * Local / development sites run in anonymous mode (no opt-in screen, nothing sent), so the tests are not disturbed.
     */
    function bexp_fs()
    {
        global $bexp_fs;
        if (!isset($bexp_fs)) {
            require_once __DIR__ . '/vendor/freemius/start.php';
            $bexp_fs = fs_dynamic_init(array(
                'id'                  => '47528',
                'slug'                => 'building-explorer',
                'premium_slug'        => 'building-explorer-premium',
                'type'                => 'plugin',
                'public_key'          => 'pk_966a04d246816520d6de64d2ec890',
                'is_premium'          => false,
                'premium_suffix'      => 'Pro',
                'has_premium_version' => true,
                'has_addons'          => false,
                'has_paid_plans'      => true,
                'is_org_compliant'    => true,
                'anonymous_mode'      => in_array(wp_get_environment_type(), array('local', 'development'), true),
                'menu'                => array(
                    'slug'    => 'edit.php?post_type=bexp_building',
                    'pricing' => true,  // prices of the Pro plugin (Plugin::upgrade_url())
                    'account' => true,
                    'contact' => false, // help: Plugin::support_url() (the WordPress.org forum)
                    'support' => false,
                ),
            ));
        }
        return $bexp_fs;
    }
    bexp_fs();
    // No uninstall.php – Freemius owns the uninstall hook and then fires after_uninstall (clean-up: src/Uninstall.php).
    bexp_fs()->add_action('after_uninstall', array('Bexp\\Uninstall', 'run'));
    do_action('bexp_fs_loaded');
}

define('BEXP_VERSION', '1.0.0');
define('BEXP_FILE', __FILE__);
define('BEXP_DIR', plugin_dir_path(__FILE__));
define('BEXP_URL', plugin_dir_url(__FILE__));

// Autoloader PSR-4: Bexp\Admin\MetaBoxes -> src/Admin/MetaBoxes.php
spl_autoload_register(function ($class) {
    $prefix = 'Bexp\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $file = BEXP_DIR . 'src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_readable($file)) {
        require $file;
    }
});

register_activation_hook(__FILE__, array('Bexp\\Installer', 'activate'));
register_deactivation_hook(__FILE__, array('Bexp\\Installer', 'deactivate'));

add_action('plugins_loaded', array('Bexp\\Plugin', 'instance'));
