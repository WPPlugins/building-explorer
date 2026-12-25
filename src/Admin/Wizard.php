<?php

namespace Bexp\Admin;

use Bexp\Levels;
use Bexp\PostTypes;

defined('ABSPATH') || exit;

/**
 * "First run" wizard (decided 2026-12-03):
 * - Since 2026-12-11 (user) there is no separate "Get started" screen: after activation (option bexp_start_redirect) and
 *   from url() the person lands on Start › First steps and the wizard window opens by itself (?bexp_wizard=1, wizard.js);
 *   the old bexp-start address redirects there. The first time (no building yet) the window starts with the welcome text.
 *   While there is no building it is also a panel above the empty estate / building lists (empty_list_panel()); always the
 *   "Quick start" card in Start › First steps (banner()). After "Create" and "Close" the page reloads with ?bexp_created=1
 *   – a "created" notice (created_notice()).
 * - The window exists only where it can be opened (screen_has_wizard()). There is NO "Wizard" button next to screen
 *   titles any more (removed at the user's request 2026-12-03 – do not bring it back).
 * - "New development": estate (optional) → buildings (max MAX_BUILDINGS) → storeys → images ("Use this plan for the
 *   other floors") → page with the plan block (align wide). Nothing is saved before the last step – one AJAX request
 *   bexp_wizard_create (ajax_create()) creates everything and rolls back on error; next_steps() = links afterwards.
 * - New estate: existing buildings without an estate can join it (standalone_buildings(), user 2026-12-09) – with their
 *   storeys, units and outlines; new buildings are then optional. With a new page, "relink" clears their own
 *   "Investment page", so their unit pages link to the estate page.
 * - JS assets/admin/wizard.js: the window opens with dialog.show() (NOT showModal – wp.media must be above it), is moved
 *   to <body> and #wpwrap gets `inert`. Cards / tables / image blocks come from <template class="bexp-wizard-tpl-…">.
 */
final class Wizard
{
    const PAGE     = 'bexp-start';
    const REDIRECT = 'bexp_start_redirect'; // option set on activation – one-time redirect to "Get started"
    const NONCE    = 'bexp_wizard';
    const MAX_ABOVE = 100;
    const MAX_BELOW = 20;
    const MAX_BUILDINGS = 30;

    public function hooks(): void
    {
        add_action('admin_menu', array($this, 'menu'), 20);
        add_action('admin_init', array($this, 'maybe_redirect'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue'));
        add_action('admin_footer', array($this, 'dialog'));
        add_action('admin_notices', array($this, 'empty_list_panel'));
        add_action('admin_notices', array($this, 'created_notice'));
        add_action('wp_ajax_bexp_wizard_create', array($this, 'ajax_create'));
    }

    /** After "Create" → "Close" the screen reloads with ?bexp_created=1 (wizard.js). */
    public function created_notice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- message only
        if (empty($_GET['bexp_created']) || !self::screen_has_wizard()) {
            return;
        }
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Created. The next steps are in “Your plan, step by step”.', 'building-explorer') . '</p></div>';
    }

    /** Who can go through the wizard: creating and publishing estates / buildings / floors. */
    public static function can(): bool
    {
        foreach (array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::FLOOR) as $type) {
            $cap = get_post_type_object($type)->cap;
            if (!current_user_can($cap->create_posts) || !current_user_can($cap->publish_posts)) {
                return false;
            }
        }
        return true;
    }

    /** Whether there is any building yet (also a draft) – then "Get started" leaves the menu and does not show by itself. */
    public static function has_buildings(): bool
    {
        $counts = (array) wp_count_posts(PostTypes::BUILDING);
        unset($counts['trash'], $counts['auto-draft']);
        return array_sum(array_map('intval', $counts)) > 0;
    }

    /** The slim "Quick start" banner: in Overview only while nothing has been added yet, in Start › First steps always ($always). */
    public static function banner(bool $always = false): string
    {
        if (!self::can() || (!$always && self::has_buildings())) {
            return '';
        }
        ob_start();
        ?>
        <section class="bexp-card is-wide bexp-quickstart">
            <span class="dashicons dashicons-welcome-learn-more" aria-hidden="true"></span>
            <div class="bexp-quickstart__text">
                <h2><?php echo esc_html__('Quick start', 'building-explorer'); ?></h2>
                <p><?php echo esc_html__('The wizard guides you step by step. You can run it as often as you like.', 'building-explorer'); ?></p>
            </div>
            <button type="button" class="button button-primary" data-bexp-wizard-open="start"><?php echo esc_html__('Run the wizard', 'building-explorer'); ?></button>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    /** Buildings that are not in any estate (post_parent 0) and can be edited – they can join a new estate in the wizard. */
    private static function standalone_buildings(): array
    {
        return array_values(array_filter(get_posts(array(
            'post_type'      => PostTypes::BUILDING,
            'post_status'    => array('publish', 'draft', 'pending', 'private', 'future'),
            'post_parent'    => 0,
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        )), function ($post) {
            return current_user_can('edit_post', $post->ID);
        }));
    }

    /** Start › First steps with the wizard window opening by itself. */
    public static function url(): string
    {
        return add_query_arg(array('page' => Settings::PAGE, 'tab' => 'first-steps', 'bexp_wizard' => 1), admin_url('admin.php'));
    }

    public function menu(): void
    {
        if (!self::can()) {
            return;
        }
        // The old "Get started" address (outside the menu) – kept only to redirect to Start with the wizard window.
        $hook = add_submenu_page('', __('Get started', 'building-explorer'), __('Get started', 'building-explorer'), get_post_type_object(PostTypes::BUILDING)->cap->publish_posts, self::PAGE, '__return_null');
        if ($hook) {
            add_action('load-' . $hook, function () {
                if (wp_safe_redirect(self::url())) {
                    exit;
                }
            });
        }
    }

    /** Once after activation (not when several plugins are activated at once) – "Get started" when there are no buildings yet. */
    public function maybe_redirect(): void
    {
        if (!get_option(self::REDIRECT)) {
            return;
        }
        if (wp_doing_ajax() || wp_doing_cron() || is_network_admin() || (defined('WP_CLI') && WP_CLI)) {
            return;
        }
        delete_option(self::REDIRECT);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks whether this is a bulk plugin activation
        if (isset($_GET['activate-multi']) || !self::can() || self::has_buildings()) {
            return;
        }
        if (wp_safe_redirect(self::url())) {
            exit;
        }
    }

    /** Screens with the "Wizard" button: estate / building lists and "Get started". */
    private static function screen_has_wizard(): bool
    {
        if (!self::can() || !function_exists('get_current_screen')) {
            return false;
        }
        $screen = get_current_screen();
        if (!$screen) {
            return false;
        }
        // Entry points: the start screen, "Run the wizard" in Settings › General and the "Get started" panel above the
        // estate / building list while there is no building yet (no button next to screen titles).
        if ($screen->base === 'edit' && in_array($screen->post_type, array(PostTypes::ESTATE, PostTypes::BUILDING), true)) {
            return !self::has_buildings();
        }
        if (strpos($screen->id, self::PAGE) !== false) {
            return true;
        }
        if (strpos($screen->id, Settings::PAGE) !== false) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view choice only
            $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
            return in_array($tab, array('', 'overview', 'first-steps'), true);
        }
        return false;
    }

    public function enqueue(): void
    {
        if (!self::screen_has_wizard()) {
            return;
        }
        $css = 'assets/admin/admin.css';
        $js  = 'assets/admin/wizard.js';
        wp_enqueue_media();
        wp_enqueue_style('bexp-admin', BEXP_URL . $css, array(), (string) filemtime(BEXP_DIR . $css));
        wp_enqueue_script('bexp-wizard', BEXP_URL . $js, array(), (string) filemtime(BEXP_DIR . $js), true);
        wp_localize_script('bexp-wizard', 'bexpWizard', array(
            'ajax'     => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce(self::NONCE),
            'maxAbove' => self::MAX_ABOVE,
            'maxBelow' => self::MAX_BELOW,
            'maxBuildings' => self::MAX_BUILDINGS,
            'i18n'     => array(
                'wizard'      => __('Wizard', 'building-explorer'),
                'close'       => __('Close', 'building-explorer'),
                /* translators: 1: current step, 2: number of steps */
                'stepOf'      => __('Step %1$d of %2$d', 'building-explorer'),
                'ground'      => Levels::label(0),
                /* translators: %d: floor number above ground floor */
                'floor'       => __('Floor %d', 'building-explorer'),
                /* translators: %d: underground level number, e.g. -1 */
                'level'       => __('Level %d', 'building-explorer'),
                'selectImage' => __('Select image', 'building-explorer'),
                'change'      => __('Change', 'building-explorer'),
                'use'         => __('Use', 'building-explorer'),
                'remove'      => __('Remove', 'building-explorer'),
                /* translators: %d: number of floors */
                'samePlan'    => __('Use this plan for the other floors without a plan (%d)', 'building-explorer'),
                'required'    => __('Enter a name.', 'building-explorer'),
                'pickEstate'  => __('Select an estate.', 'building-explorer'),
                /* translators: 1: minimum, 2: maximum */
                'range'       => __('Enter a number from %1$d to %2$d.', 'building-explorer'),
                'noFloors'    => __('Select at least one storey.', 'building-explorer'),
                /* translators: %s: page title */
                'existingPage' => __('This estate already has a page: “%s”. The new building appears on its plan once you outline it on the aerial view – a new page is usually not needed.', 'building-explorer'),
                'closeAsk'    => __('Close the wizard? Nothing has been saved yet.', 'building-explorer'),
                'creating'    => __('Creating…', 'building-explorer'),
                'error'       => __('Something went wrong. Nothing was created – try again.', 'building-explorer'),
                // Podsumowanie (krok 6).
                'sumEstateNew'  => __('New estate', 'building-explorer'),
                'sumEstate'     => __('Estate', 'building-explorer'),
                'sumBuilding'   => __('Building', 'building-explorer'),
                'sumFloors'     => __('Storeys', 'building-explorer'),
                'sumImages'     => __('Images', 'building-explorer'),
                'sumPage'       => __('Page', 'building-explorer'),
                'sumNoPage'     => __('none – add the plan block to a page yourself', 'building-explorer'),
                'sumDraft'      => __('draft', 'building-explorer'),
                'sumPublished'  => __('published', 'building-explorer'),
                'sumWithList'   => __('plan with the list of units', 'building-explorer'),
                'sumPlanOnly'   => __('plan only', 'building-explorer'),
                /* translators: 1: number of images chosen, 2: number of images the investment can have */
                'sumImageCount' => __('Selected %1$d/%2$d', 'building-explorer'),
                /* translators: %s: list of missing images */
                'sumMissing'    => __('Missing: %s', 'building-explorer'),
                'sumEstateImg'  => __('aerial view of the estate', 'building-explorer'),
                /* translators: %s: building name */
                'sumElevation'  => __('elevation of %s', 'building-explorer'),
                /* translators: %s: storey name */
                'sumPlan'       => __('floor plan of %s', 'building-explorer'),
                'sumNoImages'   => __('none yet – you can add them later', 'building-explorer'),
                'sumAttached'   => __('Existing buildings', 'building-explorer'),
                /* translators: %s: names of buildings */
                'relink'        => __('Unit pages of %s link to the new estate page (instead of the building’s own page)', 'building-explorer'),
                'needBuilding'  => __('Tick an existing building or enter the name of a new one.', 'building-explorer'),
            ),
        ));
    }

    /** Above an empty estate / building list (no building at all) – the same three paths instead of an empty table. */
    public function empty_list_panel(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->base !== 'edit' || !in_array($screen->post_type, array(PostTypes::ESTATE, PostTypes::BUILDING), true) || !self::can() || self::has_buildings()) {
            return;
        }
        ?>
        <div class="bexp-start bexp-start--panel">
            <h2><?php echo esc_html__('Get started', 'building-explorer'); ?></h2>
            <p class="bexp-start__lead"><?php echo esc_html__('There are no buildings yet. The wizard sets up an estate or building with its storeys, images and a page with the plan in a few steps.', 'building-explorer'); ?></p>
            <?php self::paths(); ?>
        </div>
        <?php
    }

    /** The card that starts the wizard. */
    private static function paths(): void
    {
        ?>
        <div class="bexp-paths">
            <div class="bexp-path is-main">
                <span class="dashicons dashicons-building" aria-hidden="true"></span>
                <h3><?php echo esc_html__('New investment', 'building-explorer'); ?></h3>
                <p><?php echo esc_html__('An estate or a single building, its storeys, the elevation and floor plans, and a page with the interactive plan.', 'building-explorer'); ?></p>
                <button type="button" class="button button-primary" data-bexp-wizard-open="investment"><?php echo esc_html__('Start', 'building-explorer'); ?></button>
            </div>
        </div>
        <?php
    }

    /** Small drawing next to a choice of step 1: estate = several buildings on a plot, building = one, existing = one more (+). */
    private static function choice_icon(string $kind): string
    {
        $tower = function ($x, $w, $h) {
            $top = 44 - $h;
            $out = '<rect x="' . $x . '" y="' . $top . '" width="' . $w . '" height="' . $h . '" rx="1"/>';
            for ($y = $top + 5; $y < 40; $y += 7) {
                $out .= '<path d="M' . ($x + 3) . ' ' . $y . 'h' . ($w - 6) . '"/>';
            }
            return $out;
        };
        $shapes = array(
            'estate'   => '<path d="M2 44h60" />' . $tower(6, 14, 26) . $tower(24, 16, 36) . $tower(44, 14, 22),
            'building' => '<path d="M2 44h60" />' . $tower(22, 20, 38),
            'existing' => '<path d="M2 44h60" />' . $tower(6, 14, 26) . $tower(24, 16, 36) . '<g class="is-new">' . $tower(44, 14, 22) . '<path d="M51 6v10M46 11h10"/></g>',
        );
        return '<svg class="bexp-wizard__choice-icon" viewBox="0 0 64 48" width="64" height="48" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">' . ($shapes[$kind] ?? '') . '</svg>';
    }

    /** Wizard window (one per page) – wizard.js switches the steps; without JS the "Wizard" button is not visible. */
    public function dialog(): void
    {
        if (!self::screen_has_wizard()) {
            return;
        }
        $estates = get_posts(array(
            'post_type'      => PostTypes::ESTATE,
            'post_status'    => array('publish', 'draft', 'pending', 'private'),
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ));
        $can_page    = current_user_can('edit_pages');
        $can_publish = current_user_can('publish_pages');
        $steps = array(
            __('Investment', 'building-explorer'),
            __('Building', 'building-explorer'),
            __('Storeys', 'building-explorer'),
            __('Images', 'building-explorer'),
            __('Page', 'building-explorer'),
            __('Summary', 'building-explorer'),
        );
        ?>
        <dialog class="bexp-wizard" aria-labelledby="bexp-wizard-title" data-steps="<?php echo (int) count($steps); ?>">
            <form class="bexp-wizard__form" novalidate>
                <header class="bexp-wizard__head">
                    <h2 id="bexp-wizard-title"><?php echo esc_html__('Wizard', 'building-explorer'); ?></h2>
                    <ol class="bexp-wizard__progress" hidden>
                        <?php foreach ($steps as $i => $label) : ?>
                            <li data-step="<?php echo (int) $i + 1; ?>"><span class="bexp-wizard__num"><?php echo (int) $i + 1; ?></span> <span class="bexp-wizard__label"><?php echo esc_html($label); ?></span></li>
                        <?php endforeach; ?>
                    </ol>
                    <button type="button" class="bexp-wizard__close" data-bexp-wizard-close aria-label="<?php echo esc_attr__('Close', 'building-explorer'); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
                </header>

                <div class="bexp-wizard__body">
                    <?php // Opens on step 1: a path choice had one option only (the Start page shows the paths). ?>
                    <?php // 1 – development: building alone / new estate / building in an existing estate. ?>
                    <section class="bexp-wizard__step" data-step="1" hidden>
                        <?php if (!self::has_buildings()) : // first run: the welcome that used to be the separate "Get started" screen ?>
                            <div class="bexp-wizard__intro">
                                <p class="bexp-wizard__intro-title"><?php echo esc_html__('Get started with Building Explorer', 'building-explorer'); ?></p>
                                <p><?php echo esc_html__('The wizard sets up your investment in a few steps. You can run it again any time from Start › First steps (“Run the wizard”).', 'building-explorer'); ?></p>
                            </div>
                        <?php endif; ?>
                        <h3><?php echo esc_html__('What are you adding?', 'building-explorer'); ?></h3>
                        <fieldset class="bexp-wizard__choices">
                            <legend class="screen-reader-text"><?php echo esc_html__('What are you adding?', 'building-explorer'); ?></legend>
                            <label class="bexp-wizard__choice"><input type="radio" name="mode" value="estate" checked>
                                <?php echo wp_kses(self::choice_icon('estate'), \Bexp\Html::allowed()); ?>
                                <span><strong><?php echo esc_html__('A new estate', 'building-explorer'); ?></strong><?php echo esc_html__('Several buildings shown on an aerial view. You can add all of them in the next step.', 'building-explorer'); ?></span></label>
                            <label class="bexp-wizard__choice"><input type="radio" name="mode" value="building">
                                <?php echo wp_kses(self::choice_icon('building'), \Bexp\Html::allowed()); ?>
                                <span><strong><?php echo esc_html__('A single building', 'building-explorer'); ?></strong><?php echo esc_html__('One building with storeys and units. You can add it to an estate later.', 'building-explorer'); ?></span></label>
                            <?php if ($estates) : ?>
                                <label class="bexp-wizard__choice"><input type="radio" name="mode" value="existing">
                                    <?php echo wp_kses(self::choice_icon('existing'), \Bexp\Html::allowed()); ?>
                                    <span><strong><?php echo esc_html__('A building in an existing estate', 'building-explorer'); ?></strong><?php echo esc_html__('The next building of an estate you already have.', 'building-explorer'); ?></span></label>
                            <?php endif; ?>
                        </fieldset>
                        <p class="bexp-wizard__field" data-bexp-when="estate" hidden>
                            <label for="bexp-wizard-estate-name"><?php echo esc_html__('Estate name', 'building-explorer'); ?></label>
                            <input type="text" id="bexp-wizard-estate-name" name="estate_name" class="regular-text" maxlength="200">
                        </p>
                        <?php if ($estates) : ?>
                            <p class="bexp-wizard__field" data-bexp-when="existing" hidden>
                                <label for="bexp-wizard-estate"><?php echo esc_html__('Estate', 'building-explorer'); ?></label>
                                <select id="bexp-wizard-estate" name="estate_id">
                                    <option value=""><?php echo esc_html__('— Select —', 'building-explorer'); ?></option>
                                    <?php foreach ($estates as $estate) : ?>
                                        <?php $page = (int) get_post_meta($estate->ID, 'bexp_investment_page', true); ?>
                                        <option value="<?php echo (int) $estate->ID; ?>" data-page="<?php echo esc_attr($page && get_post_status($page) ? get_the_title($page) : ''); ?>"><?php echo esc_html(get_post_field('post_title', $estate->ID, 'raw') ?: __('(no title)', 'building-explorer')); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </p>
                        <?php endif; ?>
                    </section>

                    <?php // 2 – buildings (with an estate several – "Add another building"; cards from the template below, wizard.js). ?>
                    <section class="bexp-wizard__step" data-step="2" hidden>
                        <h3 data-bexp-multi="0"><?php echo esc_html__('Building', 'building-explorer'); ?></h3>
                        <h3 data-bexp-multi="1" hidden><?php echo esc_html__('Buildings of the estate', 'building-explorer'); ?></h3>
                        <p class="description" data-bexp-multi="1" hidden><?php echo esc_html__('Add all buildings of the estate – each gets its own storeys, elevation and floor plans. You can also add more later with the wizard.', 'building-explorer'); ?></p>
                        <?php $loose = self::standalone_buildings(); ?>
                        <?php if ($loose) : ?>
                            <?php // New estate: buildings that are already there (without an estate) can join it – with storeys, units and outlines. ?>
                            <fieldset class="bexp-wizard__attach" data-bexp-when="estate" hidden>
                                <legend><?php echo esc_html__('Existing buildings', 'building-explorer'); ?></legend>
                                <p class="description"><?php echo esc_html__('Tick the buildings you already have that belong to this estate – they join it with their storeys, units and outlines.', 'building-explorer'); ?></p>
                                <?php foreach ($loose as $building) : ?>
                                    <?php $own = (int) get_post_meta($building->ID, 'bexp_investment_page', true); ?>
                                    <label class="bexp-wizard__attach-item"><input type="checkbox" name="attach[]" value="<?php echo (int) $building->ID; ?>" data-name="<?php echo esc_attr(get_post_field('post_title', $building->ID, 'raw')); ?>"<?php echo $own && get_post_status($own) ? ' data-page="1"' : ''; ?>> <?php echo esc_html(get_post_field('post_title', $building->ID, 'raw') ?: __('(no title)', 'building-explorer')); ?><?php echo $building->post_status !== 'publish' ? ' <span class="description">(' . esc_html__('draft', 'building-explorer') . ')</span>' : ''; ?></label>
                                <?php endforeach; ?>
                                <h4 class="bexp-wizard__attach-new"><?php echo esc_html__('New buildings', 'building-explorer'); ?></h4>
                                <p class="description"><?php echo esc_html__('Leave the name empty when the estate has no other buildings.', 'building-explorer'); ?></p>
                            </fieldset>
                        <?php endif; ?>
                        <div class="bexp-wizard__buildings"></div>
                        <p data-bexp-multi="1" hidden><button type="button" class="button" data-bexp-add-building><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> <?php echo esc_html__('Add another building', 'building-explorer'); ?></button></p>
                    </section>

                    <?php // 3 – storeys: a table for each building. ?>
                    <section class="bexp-wizard__step" data-step="3" hidden>
                        <h3><?php echo esc_html__('Storeys', 'building-explorer'); ?></h3>
                        <p class="description"><?php echo esc_html__('Each storey gets its own floor plan with units. Change the names if you like (e.g. “Garage”) and untick storeys without units.', 'building-explorer'); ?></p>
                        <div class="bexp-wizard__floor-groups"></div>
                    </section>

                    <?php // 4 – images (all optional): the estate, and below it each building separately. ?>
                    <section class="bexp-wizard__step" data-step="4" hidden>
                        <h3><?php echo esc_html__('Images', 'building-explorer'); ?></h3>
                        <p class="description"><?php echo esc_html__('Optional – you can add them later when editing. Outlines are drawn on these images after the wizard.', 'building-explorer'); ?></p>
                        <?php
                        // Folded "Ask AI": how to prepare the elevation / floor plan images from what a developer usually has (PDF, DWG).
                        AiHint::render(__('I am a real estate developer and I am preparing images for an interactive apartment plan on my WordPress website: a photo or visualization of the building (elevation) and a floor plan of each storey, on which apartments will be outlined. I have [write what you have: PDF from the architect / DWG / JPG / visualizations]. Explain to me step by step how to turn them into good images: format (JPG / PNG / WebP), size in pixels, cropping, the same size and position for all floors, removing dimensions and small text, file size, and which free tools I can use. I am not a graphic designer.', 'building-explorer'), 'bexp-wizard-images-ai', __('How to prepare the building and floor plan images?', 'building-explorer'));
                        ?>
                        <div class="bexp-wizard__level is-estate" data-bexp-when="estate" hidden>
                            <h4><span class="bexp-wizard__tag"><?php echo esc_html__('Estate', 'building-explorer'); ?></span> <span data-bexp-name="estate"></span></h4>
                            <div class="bexp-wizard__images">
                                <div class="bexp-wizard__image" data-bexp-image="estate_image">
                                    <?php echo wp_kses(\Bexp\Sample::example(PostTypes::ESTATE), \Bexp\Html::allowed()); ?>
                                    <span class="bexp-wizard__image-label"><?php echo esc_html__('Aerial view of the estate', 'building-explorer'); ?></span>
                                    <span class="description"><?php echo esc_html__('Buildings are outlined on this image.', 'building-explorer'); ?></span>
                                </div>
                            </div>
                        </div>
                        <div class="bexp-wizard__building-images"></div>
                    </section>

                    <?php // Templates for wizard.js (texts translated in PHP). ?>
                    <template class="bexp-wizard-tpl-building">
                        <div class="bexp-wizard__bcard">
                            <div class="bexp-wizard__bcard-head">
                                <h4><span class="bexp-wizard__tag"><?php echo esc_html__('Building', 'building-explorer'); ?></span> <span class="bexp-wizard__bnum"></span></h4>
                                <button type="button" class="button-link button-link-delete" data-bexp-remove-building><?php echo esc_html__('Remove building', 'building-explorer'); ?></button>
                            </div>
                            <p class="bexp-wizard__field">
                                <label data-for="name"><?php echo esc_html__('Building name', 'building-explorer'); ?></label>
                                <input type="text" data-field="name" class="regular-text" maxlength="200" placeholder="<?php echo esc_attr__('e.g. Building A', 'building-explorer'); ?>">
                            </p>
                            <div class="bexp-wizard__row">
                                <p class="bexp-wizard__field">
                                    <label data-for="above"><?php echo esc_html__('Above-ground storeys', 'building-explorer'); ?></label>
                                    <input type="number" data-field="above" min="1" max="<?php echo (int) self::MAX_ABOVE; ?>" step="1" class="small-text">
                                    <span class="description"><?php echo esc_html__('Including the ground floor, e.g. 4 = ground floor + 3 floors.', 'building-explorer'); ?></span>
                                </p>
                                <p class="bexp-wizard__field">
                                    <label data-for="below"><?php echo esc_html__('Underground storeys', 'building-explorer'); ?></label>
                                    <input type="number" data-field="below" min="0" max="<?php echo (int) self::MAX_BELOW; ?>" step="1" class="small-text">
                                    <span class="description"><?php echo esc_html__('E.g. 1 for an underground garage.', 'building-explorer'); ?></span>
                                </p>
                            </div>
                        </div>
                    </template>
                    <template class="bexp-wizard-tpl-floors">
                        <div class="bexp-wizard__floor-group">
                            <h4><span class="bexp-wizard__tag"><?php echo esc_html__('Building', 'building-explorer'); ?></span> <span class="bexp-wizard__bname"></span></h4>
                            <table class="widefat striped bexp-wizard__floors">
                                <thead><tr>
                                    <th scope="col" class="check-column"><span class="screen-reader-text"><?php echo esc_html__('Create', 'building-explorer'); ?></span></th>
                                    <th scope="col"><?php echo esc_html__('Storey', 'building-explorer'); ?></th>
                                    <th scope="col"><?php echo esc_html__('Name', 'building-explorer'); ?></th>
                                </tr></thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </template>
                    <template class="bexp-wizard-tpl-images">
                        <div class="bexp-wizard__level is-building">
                            <h4><span class="bexp-wizard__tag"><?php echo esc_html__('Building', 'building-explorer'); ?></span> <span class="bexp-wizard__bname"></span></h4>
                            <div class="bexp-wizard__images">
                                <div class="bexp-wizard__image" data-role="elevation">
                                    <?php echo wp_kses(\Bexp\Sample::example(PostTypes::BUILDING), \Bexp\Html::allowed()); ?>
                                    <span class="bexp-wizard__image-label"><?php echo esc_html__('Elevation view of the building', 'building-explorer'); ?></span>
                                    <span class="description"><?php echo esc_html__('Floors are outlined on this image.', 'building-explorer'); ?></span>
                                </div>
                            </div>
                            <h5><?php echo esc_html__('Floor plans', 'building-explorer'); ?></h5>
                            <?php echo wp_kses(\Bexp\Sample::example(PostTypes::FLOOR), \Bexp\Html::allowed()); ?>
                            <p class="description"><?php echo esc_html__('Units are outlined on these images.', 'building-explorer'); ?></p>
                            <div class="bexp-wizard__images bexp-wizard__plans"></div>
                        </div>
                    </template>

                    <?php // 5 – strona z blokiem planu. ?>
                    <section class="bexp-wizard__step" data-step="5" hidden>
                        <h3><?php echo esc_html__('Page with the investment plan', 'building-explorer'); ?></h3>
                        <p class="description"><?php echo esc_html__('This is the page where visitors see the interactive plan of your investment.', 'building-explorer'); ?></p>
                        <?php if ($can_page) : ?>
                            <p class="bexp-wizard__existing" hidden></p>
                            <fieldset class="bexp-wizard__choices">
                                <legend class="screen-reader-text"><?php echo esc_html__('Page with the investment plan', 'building-explorer'); ?></legend>
                                <label class="bexp-wizard__choice"><input type="radio" name="page_mode" value="new" checked>
                                    <span><strong><?php echo esc_html__('Create a new page', 'building-explorer'); ?></strong><?php echo esc_html__('With the interactive plan block. It becomes the “Investment page” – unit pages link back to it.', 'building-explorer'); ?></span></label>
                                <label class="bexp-wizard__choice"><input type="radio" name="page_mode" value="none">
                                    <span><strong><?php echo esc_html__('No page', 'building-explorer'); ?></strong><?php echo esc_html__('I will add the “Building Explorer” block to a page myself.', 'building-explorer'); ?></span></label>
                            </fieldset>
                            <div data-bexp-when="page-new">
                                <p class="bexp-wizard__field">
                                    <label for="bexp-wizard-page-title"><?php echo esc_html__('Page title', 'building-explorer'); ?></label>
                                    <input type="text" id="bexp-wizard-page-title" name="page_title" class="regular-text" maxlength="200">
                                </p>
                                <p data-bexp-relink hidden><label><input type="checkbox" name="relink" value="1" checked> <span></span></label></p>
                                <p><label><input type="checkbox" name="page_list" value="1" checked> <?php echo esc_html__('Show the list of units under the plan', 'building-explorer'); ?></label></p>
                                <?php if ($can_publish) : ?>
                                    <p class="bexp-wizard__check"><label><input type="checkbox" name="page_publish" value="1"> <?php echo esc_html__('Publish the page now', 'building-explorer'); ?></label>
                                        <span class="description"><?php echo esc_html__('Otherwise it is saved as a draft – to be published later.', 'building-explorer'); ?></span></p>
                                <?php endif; ?>
                            </div>
                        <?php else : ?>
                            <p><?php echo esc_html__('You cannot create pages – ask an administrator to add the “Building Explorer” block to a page.', 'building-explorer'); ?></p>
                            <input type="hidden" name="page_mode" value="none">
                        <?php endif; ?>
                    </section>

                    <?php // 6 – podsumowanie. ?>
                    <section class="bexp-wizard__step" data-step="6" hidden>
                        <h3><?php echo esc_html__('Summary', 'building-explorer'); ?></h3>
                        <p class="description"><?php echo esc_html__('Nothing has been saved yet. Check and click “Create”.', 'building-explorer'); ?></p>
                        <dl class="bexp-wizard__summary"></dl>
                    </section>

                    <?php // 7 – gotowe (linki z odpowiedzi serwera). ?>
                    <section class="bexp-wizard__step" data-step="7" hidden>
                        <h3><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php echo esc_html__('Done!', 'building-explorer'); ?></h3>
                        <p><?php echo esc_html__('What next:', 'building-explorer'); ?></p>
                        <ol class="bexp-wizard__next"></ol>
                    </section>

                    <p class="bexp-wizard__error notice notice-error" role="alert" hidden></p>
                </div>

                <footer class="bexp-wizard__foot">
                    <span class="bexp-wizard__count" aria-live="polite"></span>
                    <button type="button" class="button" data-bexp-wizard-back hidden><?php echo esc_html__('Back', 'building-explorer'); ?></button>
                    <button type="submit" class="button button-primary" data-bexp-wizard-next hidden><?php echo esc_html__('Next', 'building-explorer'); ?></button>
                    <button type="submit" class="button button-primary" data-bexp-wizard-create hidden><?php echo esc_html__('Create', 'building-explorer'); ?></button>
                    <button type="button" class="button button-primary" data-bexp-wizard-close data-bexp-wizard-done hidden><?php echo esc_html__('Close', 'building-explorer'); ?></button>
                </footer>
            </form>
        </dialog>
        <?php
    }

    private static function is_start_screen(): bool
    {
        $screen = get_current_screen();
        return $screen && strpos($screen->id, self::PAGE) !== false;
    }

    /**
     * Creates everything at once. Data checked as in the edit forms; on an error along the way removes what was already created.
     */
    public function ajax_create(): void
    {
        check_ajax_referer(self::NONCE, 'nonce');
        if (!self::can()) {
            wp_send_json_error(array('message' => __('Sorry, you are not allowed to do that.', 'building-explorer')), 403);
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above
        $in = array();
        foreach (array('mode', 'estate_id', 'estate_name', 'estate_image', 'buildings', 'attach', 'page_mode', 'page_list', 'page_title', 'page_publish', 'relink') as $key) {
            if (isset($_POST[$key])) {
                $in[$key] = map_deep(wp_unslash($_POST[$key]), 'sanitize_text_field');
            }
        }
        // phpcs:enable
        $text = function ($value) {
            return is_string($value) ? trim(sanitize_text_field($value)) : '';
        };
        $image = function ($value) {
            $id = is_scalar($value) ? absint($value) : 0;
            return $id && wp_attachment_is_image($id) && current_user_can('edit_post', $id) ? $id : 0;
        };
        $fail = function ($message) {
            wp_send_json_error(array('message' => $message), 400);
        };

        $mode = in_array($in['mode'] ?? '', array('building', 'estate', 'existing'), true) ? $in['mode'] : 'building';
        $estate_name = $text($in['estate_name'] ?? '');
        $estate_id   = absint($in['estate_id'] ?? 0);

        if ($mode === 'estate' && $estate_name === '') {
            $fail(__('Enter the estate name.', 'building-explorer'));
        }
        if ($mode === 'existing' && (get_post_type($estate_id) !== PostTypes::ESTATE || !current_user_can('edit_post', $estate_id))) {
            $fail(__('Select an estate.', 'building-explorer'));
        }

        // Existing buildings joining a new estate: only buildings without an estate that the person can edit.
        $attach = array();
        if ($mode === 'estate') {
            foreach ((array) ($in['attach'] ?? array()) as $id) {
                $id = is_scalar($id) ? absint($id) : 0;
                if ($id && get_post_type($id) === PostTypes::BUILDING && !(int) get_post_field('post_parent', $id) && current_user_can('edit_post', $id)) {
                    $attach[$id] = $id;
                }
            }
            $attach = array_values($attach);
        }

        // Buildings: [{name, above, below, image, floors: [{level, title, image}]}]; building alone (without an estate) – only the first one.
        $raw = array_values(array_filter((array) ($in['buildings'] ?? array()), 'is_array'));
        if ($mode === 'building') {
            $raw = array_slice($raw, 0, 1);
        }
        if (!$raw && !$attach) {
            $fail(__('Enter the building name.', 'building-explorer'));
        }
        if (count($raw) > self::MAX_BUILDINGS) {
            /* translators: %d: maximum number of buildings */
            $fail(sprintf(__('The wizard adds up to %d buildings at once.', 'building-explorer'), self::MAX_BUILDINGS));
        }
        $buildings = array();
        foreach ($raw as $b) {
            $name  = $text($b['name'] ?? '');
            $above = isset($b['above']) && is_numeric($b['above']) ? (int) $b['above'] : 0;
            $below = isset($b['below']) && is_numeric($b['below']) ? (int) $b['below'] : -1;
            if ($name === '') {
                $fail(__('Enter the building name.', 'building-explorer'));
            }
            if ($above < 1 || $above > self::MAX_ABOVE || $below < 0 || $below > self::MAX_BELOW) {
                /* translators: %s: building name */
                $fail(sprintf(__('Check the number of storeys: %s.', 'building-explorer'), $name));
            }
            // Storeys: [level => name] only within the building's range; empty name = default level label.
            $floors = array();
            foreach ((array) ($b['floors'] ?? array()) as $floor) {
                if (!is_array($floor) || !isset($floor['level']) || !is_numeric($floor['level'])) {
                    continue;
                }
                $level = (int) $floor['level'];
                if ($level > $above - 1 || $level < -$below || isset($floors[$level])) {
                    continue;
                }
                $title = $text($floor['title'] ?? '');
                $floors[$level] = array(
                    'title' => $title !== '' ? $title : Levels::label($level),
                    'image' => $image($floor['image'] ?? 0),
                );
            }
            if (!$floors) {
                /* translators: %s: building name */
                $fail(sprintf(__('Select at least one storey: %s.', 'building-explorer'), $name));
            }
            krsort($floors);
            $buildings[] = array('name' => $name, 'above' => $above, 'below' => $below, 'image' => $image($b['image'] ?? 0), 'floors' => $floors);
        }

        $page_mode  = ($in['page_mode'] ?? '') === 'new' && current_user_can('edit_pages') ? 'new' : 'none';
        $page_title = $text($in['page_title'] ?? '');

        $created  = array(); // to roll back on error
        $attached = array(); // existing buildings moved into the estate – back to no estate on error
        $insert = function (array $post) use (&$created, &$attached) {
            $id = wp_insert_post(wp_slash($post), true);
            if (is_wp_error($id) || !$id) {
                foreach ($attached as $done) {
                    wp_update_post(array('ID' => $done, 'post_parent' => 0));
                }
                foreach (array_reverse($created) as $done) {
                    wp_delete_post($done, true);
                }
                wp_send_json_error(array('message' => __('Something went wrong. Nothing was created – try again.', 'building-explorer')), 500);
            }
            $created[] = $id;
            return $id;
        };

        if ($mode === 'estate') {
            $estate_id = $insert(array('post_type' => PostTypes::ESTATE, 'post_title' => $estate_name, 'post_status' => 'publish'));
            if ($img = $image($in['estate_image'] ?? 0)) {
                update_post_meta($estate_id, 'bexp_plan_image', $img);
            }
        } elseif ($mode === 'building') {
            $estate_id = 0;
        }

        $made = array(); // [{id, name, floors: [poziom => ID]}]
        // A building added to an estate that is already on the site starts as a DRAFT (its floors and units stay hidden with
        // it) – nothing appears on a live plan until the person publishes it (with a confirmation) when it is ready.
        $building_status = $mode === 'existing' ? 'draft' : 'publish';
        foreach ($buildings as $i => $b) {
            $building_id = $insert(array(
                'post_type'   => PostTypes::BUILDING,
                'post_title'  => $b['name'],
                'post_status' => $building_status,
                'post_parent' => $estate_id,
                'menu_order'  => $i,
            ));
            update_post_meta($building_id, 'bexp_floors_above', $b['above']);
            update_post_meta($building_id, 'bexp_floors_below', $b['below']);
            if ($b['image']) {
                update_post_meta($building_id, 'bexp_plan_image', $b['image']);
            }
            $floor_ids = array();
            foreach ($b['floors'] as $level => $floor) {
                $id = $insert(array(
                    'post_type'   => PostTypes::FLOOR,
                    'post_title'  => $floor['title'],
                    'post_status' => 'publish',
                    'post_parent' => $building_id,
                    'menu_order'  => -$level,
                ));
                update_post_meta($id, 'bexp_level', $level);
                if ($floor['image']) {
                    update_post_meta($id, 'bexp_plan_image', $floor['image']);
                }
                $floor_ids[$level] = $id;
            }
            $made[] = array('id' => $building_id, 'name' => $b['name'], 'floors' => $floor_ids);
        }
        foreach ($attach as $j => $id) {
            wp_update_post(array('ID' => $id, 'post_parent' => $estate_id, 'menu_order' => count($made) + $j));
            $attached[] = $id;
        }

        // Page with the plan block: plan of the estate (new / existing) or of the building alone.
        $root    = $estate_id ?: $made[0]['id']; // no estate = a new building alone (always in $made)
        $page_id = 0;
        if ($page_mode === 'new') {
            // wide by default: in a block theme the normal content width (~650 px) is too narrow for a plan
            $attrs = array('id' => $root, 'align' => 'wide');
            if (!empty($in['page_list'])) {
                $attrs['list'] = true;
            }
            $page_id = $insert(array(
                'post_type'    => 'page',
                'post_title'   => $page_title !== '' ? $page_title : get_post_field('post_title', $root, 'raw'),
                'post_status'  => !empty($in['page_publish']) && current_user_can('publish_pages') ? 'publish' : 'draft',
                'post_content' => '<!-- wp:building-explorer/viewer ' . wp_json_encode($attrs) . ' /-->',
            ));
            // "Development page" ("Back to the development" link on the unit page) – of the estate or of the building alone.
            if (!(int) get_post_meta($root, 'bexp_investment_page', true)) {
                update_post_meta($root, 'bexp_investment_page', $page_id);
            }
            // Joined buildings with their own page: unit pages link to the new estate page instead (ticked by default).
            if (!empty($in['relink'])) {
                foreach ($attached as $id) {
                    delete_post_meta($id, 'bexp_investment_page');
                }
            }
        }

        wp_send_json_success(array('next' => self::next_steps($estate_id, $mode, $made, $page_id, count($attached))));
    }

    /** "What next" links after creation: outlines (estate → buildings → floors), units ("Add several units" of the first floor), page. */
    private static function next_steps(int $estate_id, string $mode, array $made, int $page_id, int $attached = 0): array
    {
        $box   = '#' . OutlineEditor::BOX;
        $next  = array();
        $multi = count($made) + $attached > 1;
        if ($estate_id) {
            $next[] = array(
                'text' => $multi ? __('Outline the buildings on the aerial view of the estate', 'building-explorer') : ($mode === 'existing' ? __('Outline the new building on the estate’s aerial view', 'building-explorer') : __('Outline the building on the aerial view of the estate', 'building-explorer')),
                'url'  => get_edit_post_link($estate_id, 'raw') . $box,
            );
        }
        foreach ($made as $b) {
            $next[] = array(
                /* translators: %s: building name */
                'text' => $multi ? sprintf(__('%s: outline the storeys on the elevation', 'building-explorer'), $b['name']) : __('Outline the storeys on the elevation of the building', 'building-explorer'),
                'url'  => get_edit_post_link($b['id'], 'raw') . $box,
            );
        }
        // Straight to "Add several units" of the first floor – the floor's outline editor had nothing to outline yet
        // (only existing buildings joined: they have their units already).
        if ($made) {
            $first  = $made[0]['floors']; // level => floor ID
            $levels = array_keys($first);
            usort($levels, function ($a, $b) {
                return Setup::start_rank((int) $a) <=> Setup::start_rank((int) $b);
            });
            $floor = (int) $first[$levels[0]];
            $next[] = array(
                /* translators: %s: storey name, e.g. Ground floor */
                'text' => sprintf(__('Add the units on storey “%s” and outline them on the floor plan', 'building-explorer'), get_post_field('post_title', $floor, 'raw')),
                'url'  => BulkUnits::url($floor),
            );
        }
        // The page: a line with two buttons (wizard.js renders `buttons`), "draft" as a badge.
        if ($page_id) {
            $published = get_post_status($page_id) === 'publish';
            $next[] = array(
                'text'    => __('Page with the plan', 'building-explorer'),
                'badge'   => $published ? '' : __('Draft', 'building-explorer'),
                'buttons' => array(
                    array('text' => __('Check how the page looks', 'building-explorer'), 'url' => $published ? get_permalink($page_id) : get_preview_post_link($page_id)),
                    array('text' => __('Edit the page with the embed', 'building-explorer'), 'url' => get_edit_post_link($page_id, 'raw')),
                ),
            );
        }
        $settings = \Bexp\Settings::get();
        if (current_user_can('manage_options') && ($settings['contact_mode'] ?? 'form') !== 'text' && trim((string) $settings['contact_shortcode']) === '') {
            $next[] = array(
                'text' => __('Set up enquiries – without it there is no “Ask about this unit” button', 'building-explorer'),
                'url'  => add_query_arg(array('page' => Settings::PAGE, 'tab' => 'general'), admin_url('admin.php')),
            );
        }
        if ($mode === 'existing') {
            $next[] = array(
                'text' => $multi ? __('The new buildings are drafts – not on the site yet. Publish each one when it is ready.', 'building-explorer') : __('The new building is a draft – not on the site yet. Publish it when it is ready.', 'building-explorer'),
                'url'  => get_edit_post_link($made[0]['id'], 'raw'),
            );
        }
        return $next;
    }
}
