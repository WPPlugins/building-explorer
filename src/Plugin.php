<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Starts the plugin: registers every module (hooks() of each class) and keeps the addresses of our pages.
 *
 * - One code base, two plugins: this one and the separate Building Explorer Pro (tools/build-free.php, docs).
 * - show_credit(): the plugin icon with a link on the plan – only after credit_link is switched on (wp.org guideline 10:
 *   credits are opt-in; never make it default-on).
 * - Addresses: upgrade_url() – prices of the Pro plugin, pro_info_url() – its description on our website, support_url() – help.
 */
final class Plugin
{
    private static $instance = null;

    /** Our page about the Pro plugin. */
    const PRO_INFO_URL = 'https://getbuildingexplorer.com/pro/';
    /** The plugin forum on WordPress.org. */
    const SUPPORT_URL = 'https://wordpress.org/support/plugin/building-explorer/';

    /** Prices of the Pro plugin (page in the admin, loaded from Freemius when opened). */
    public static function upgrade_url(): string
    {
        return (string) bexp_fs()->get_upgrade_url();
    }

    public static function pro_info_url(): string
    {
        return self::PRO_INFO_URL;
    }

    /** Where "Report a problem" leads. */
    public static function support_url(): string
    {
        $url = self::SUPPORT_URL;
        
        return $url;
    }

    /**
     * Small plugin icon in the corner of the plan, linking to the plugin site – only when the site owner turned it on
     * (wordpress.org guideline 10: credits on the site must be opt-in, off by default).
     */
    public static function show_credit(): bool
    {
        return !empty(Settings::get()['credit_link']);
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        
        (new Language())->hooks(); // plugin translations (init 0) – admin / site language from the settings
        add_action('init', array('Bexp\\Installer', 'maybe_upgrade'), 1);

        (new PostTypes())->hooks();
        (new Fields())->hooks();
        (new Hierarchy())->hooks();
        (new Availability())->hooks();
        (new PriceHistory())->hooks();
        (new Accessories())->hooks();
        (new Rest())->hooks();
        (new Privacy())->hooks();
        (new Compat())->hooks(); // speed / consent plugins (delayed JS, script blocking)
        (new Appearance())->hooks();
        (new Sample())->hooks(); // sample estate images (previews in Settings)
        (new Frontend\Templates())->hooks();
        (new Frontend\Viewer())->hooks();
        (new Frontend\UnitsList())->hooks();
        (new Frontend\Contact())->hooks();
        (new Frontend\Block())->hooks();
        

        if (is_admin()) {
            (new Admin\Assets())->hooks();
            (new Admin\MetaBoxes())->hooks();
            (new Admin\OutlineEditor())->hooks();
            (new Admin\AccessoriesBox())->hooks();
            (new Admin\TrashWarning())->hooks(); // warning before a parent goes to the trash with its children
            (new Admin\PublishGuard())->hooks(); // publishing an estate / building / floor needs a confirmation
            (new Admin\Columns())->hooks();
            (new Admin\QuickEdit())->hooks(); // area, price and status in Quick Edit of units
            (new Admin\Settings())->hooks();
            (new Admin\Import())->hooks();
            (new Admin\ContactForms())->hooks();
            
            (new Admin\Wizard())->hooks(); // kreator „pierwsze uruchomienie” (strona „Zacznij” + okno)
            (new Admin\WhatsNew())->hooks(); // "What's new" window after an update
            (new Admin\Feedback())->hooks(); // "still being developed" icon + link to report a problem
            (new Admin\Setup())->hooks(); // highlight after a link of the "To do" card
            (new Admin\BulkUnits())->hooks(); // "Add several units" to a floor
            (new Admin\Menu())->hooks();
        }
    }
}
