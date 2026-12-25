<?php

namespace Bexp\Admin;

use Bexp\Outlines;
use Bexp\PostTypes;
use Bexp\Settings as Options;

defined('ABSPATH') || exit;

/**
 * What is still missing before the plan works for visitors: the "To do" card in Settings › General and the note on the
 * plan (editors only) when an image has nothing to click.
 */
final class Setup
{
    /** Where to look after "Go" / "Draw" / "Add the picture": bexp_flash key => selectors, the first one found wins. */
    const FLASH = array(
        'media'     => array('#bexp_media .bexp-field', '#bexp_media'),
        'outlines'  => array('.bexp-oe__item.is-selected', '#bexp_outlines'),
        'units'     => array('[data-bexp-bulk]'),
        'prices'    => array('.bexp-card:has([data-bexp-consent="prices"])'),
        'enquiries' => array('.bexp-card:has(.bexp-contact-mode)'), // the whole "Unit enquiries" section
        'location'  => array('#bexp_location'), // unit edit: the box with the floor / building
        'publish'   => array('#submitdiv'),
        // the salesperson / finish option field of an estate, building or unit (links from the lists' "Assigned to")
        'sellers'   => array('.bexp-field:has([name="bexp[bexp_sellers][]"])', '#bexp_details'),
        'investment' => array('.bexp-field:has([name="bexp[bexp_investment_page]"])', '#bexp_details'),
        'standards' => array('.bexp-field:has([name="bexp[bexp_standards][]"])', '#bexp_details', '#bexp_media'),
    );

    public function hooks(): void
    {
        add_action('admin_enqueue_scripts', array($this, 'flash'));
        add_action('admin_post_' . self::CONTACT_OK, array($this, 'contact_ok'));
    }

    /** Option: the sample contact text was checked ("The address is right") – a hash of the text, so a new sample asks again. */
    const CONTACT_OK = 'bexp_contact_checked';

    /** Whether visitors see the untouched sample contact text (with the WordPress admin e-mail) nobody has confirmed yet. */
    public static function sample_contact_unchecked(): bool
    {
        $settings = Options::get();
        if (($settings['contact_mode'] ?? 'form') !== 'text') {
            return false;
        }
        $sample = Options::sample_contact_text();
        $text   = (string) (Options::saved()['contact_text'] ?? '');
        $norm   = function (string $html) { return trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($html))); };
        // never saved, or saved exactly as suggested (saving the General tab stores the text of the editor as it is)
        $is_sample = $sample !== '' && ($norm($text) === '' || $norm($text) === $norm($sample));
        return $is_sample && get_option(self::CONTACT_OK) !== md5($sample);
    }

    public static function contact_ok_url(): string
    {
        return wp_nonce_url(admin_url('admin-post.php?action=' . self::CONTACT_OK), self::CONTACT_OK);
    }

    public function contact_ok(): void
    {
        check_admin_referer(self::CONTACT_OK);
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to do that.', 'building-explorer'), 403);
        }
        update_option(self::CONTACT_OK, md5(Options::sample_contact_text()), false);
        wp_safe_redirect(wp_get_referer() ?: add_query_arg(array('page' => Settings::PAGE, 'tab' => 'general'), admin_url('admin.php')));
        exit;
    }

    /** Highlights for a few seconds the place the person came for (?bexp_flash=… or a link with data-bexp-flash on the page). */
    public function flash(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $ours   = $screen && (in_array($screen->post_type, PostTypes::all(), true) || strpos((string) $screen->id, 'bexp') !== false);
        if (!$ours) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses what to highlight
        $key = isset($_GET['bexp_flash']) ? sanitize_key(wp_unslash($_GET['bexp_flash'])) : '';
        $css = 'assets/admin/flash.css';
        $js  = 'assets/admin/flash.js';
        wp_enqueue_style('bexp-flash', BEXP_URL . $css, array(), (string) filemtime(BEXP_DIR . $css));
        wp_enqueue_script('bexp-flash', BEXP_URL . $js, array(), (string) filemtime(BEXP_DIR . $js), true);
        wp_localize_script('bexp-flash', 'bexpFlash', array('targets' => self::FLASH, 'open' => $key));
    }

    /** Link to the edit screen that highlights a place: 'media' (the image), 'outlines' (+ the element to select), or a FLASH key ('sellers', …). */
    public static function fix_url(int $post_id, string $what, int $select = 0): string
    {
        $args = array('bexp_flash' => $what);
        if ($select) {
            $args['bexp_select'] = $select;
        }
        $hash = array('media' => '#bexp_media', 'outlines' => '#' . OutlineEditor::BOX)[$what] ?? '';
        return add_query_arg($args, (string) get_edit_post_link($post_id, 'raw')) . $hash;
    }

    /** Estates, buildings and floors (not trashed), parents first. */
    private static function parents(): array
    {
        $out = array();
        foreach (array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::FLOOR) as $type) {
            $out = array_merge($out, get_posts(array('post_type' => $type, 'post_status' => array('publish', 'draft', 'pending', 'private', 'future'), 'numberposts' => -1, 'orderby' => 'menu_order title', 'order' => 'ASC')));
        }
        return $out;
    }

    private static function name(\WP_Post $post): string
    {
        $above = $post->post_parent ? get_post_field('post_title', $post->post_parent, 'raw') : '';
        return ($above !== '' ? $above . ' › ' : '') . get_post_field('post_title', $post, 'raw');
    }

    /** "A1, A2, A3 and 4 more" */
    private static function names_list(array $posts): string
    {
        $names = array_map(function ($post) { return get_post_field('post_title', $post, 'raw'); }, array_slice($posts, 0, 5));
        $list  = implode(', ', $names);
        if (count($posts) > 5) {
            /* translators: %d: number of further items */
            $list .= ' ' . sprintf(__('and %d more', 'building-explorer'), count($posts) - 5);
        }
        return $list;
    }

    private static function edit(\WP_Post $post, string $anchor, array $args = array()): string
    {
        return add_query_arg($args, (string) get_edit_post_link($post->ID, 'raw')) . $anchor;
    }

    /** Title of a published page (or post) with the plan; null = there is none. */
    private static function plan_page(): ?string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one small check on the settings screen
        $title = $wpdb->get_var($wpdb->prepare(
            "SELECT post_title FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ('revision') AND (post_content LIKE %s OR post_content LIKE %s) LIMIT 1",
            '%' . $wpdb->esc_like('wp:building-explorer/viewer') . '%',
            '%' . $wpdb->esc_like('[building_explorer ') . '%'
        ));
        return $title === null ? null : (string) $title;
    }

    /** A page with the plan that is not published yet (draft / pending / scheduled) – e.g. made by the wizard as a draft. */
    private static function draft_plan_page(): ?\WP_Post
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one small check on the settings screen
        $id = $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_status IN ('draft', 'pending', 'future') AND post_type NOT IN ('revision') AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY post_modified DESC LIMIT 1",
            '%' . $wpdb->esc_like('wp:building-explorer/viewer') . '%',
            '%' . $wpdb->esc_like('[building_explorer ') . '%'
        ));
        return $id ? get_post((int) $id) : null;
    }

    /**
     * Every step with its state: "text" = what is done / what is missing, "where" = where in the dashboard,
     * "places" = the items still missing something [name, link].
     *
     * @return array<int, array{label: string, done: bool, optional: bool, text: string, where: string, url: string, places: array}>
     */
    /**
     * Which storey to start adding units on (lower = earlier): ground floor 0, then 1, 2… above it, then -1, -2… below.
     * The same choice after the wizard (Wizard::next_steps()) and in the "Units" step (user 2026-12-09: the two links
     * went to different floors).
     */
    public static function start_rank(int $level): int
    {
        return $level >= 0 ? $level : 1000 - $level;
    }

    public static function steps(): array
    {
        $no_image = $no_outline = array();
        $floor = null;
        $images = $outlines = $units = 0;
        $drafts = $no_area = array(); // units not on the site yet / without the area (bulk add creates both)
        foreach (self::parents() as $post) {
            $children = Outlines::children($post->ID);
            if ($post->post_type === PostTypes::FLOOR) {
                // "Add several units" goes to the same storey as after the wizard: the ground floor (or the lowest above it).
                if (!$floor || self::start_rank((int) get_post_meta($post->ID, 'bexp_level', true)) < self::start_rank((int) get_post_meta($floor->ID, 'bexp_level', true))) {
                    $floor = $post;
                }
                $units += count($children);
                foreach ($children as $child) {
                    if ($child->post_status !== 'publish') {
                        $drafts[] = $child;
                    }
                    if (\Bexp\UnitTypes::uses($child->ID, 'bexp_area') && get_post_meta($child->ID, 'bexp_area', true) === '') {
                        $no_area[] = $child;
                    }
                }
            }
            if (!(int) get_post_meta($post->ID, 'bexp_plan_image', true)) {
                $what = array(
                    /* translators: %s: estate name */
                    PostTypes::ESTATE   => __('%s: add a view of the estate from above', 'building-explorer'),
                    /* translators: %s: building name */
                    PostTypes::BUILDING => __('%s: add a picture of the front of the building', 'building-explorer'),
                    /* translators: %s: floor name */
                    PostTypes::FLOOR    => __('%s: add the floor plan', 'building-explorer'),
                );
                $no_image[] = array(sprintf($what[$post->post_type], self::name($post)), self::edit($post, '#bexp_media', array('bexp_flash' => 'media')), __('Add the picture', 'building-explorer'));
                continue;
            }
            $images++;
            $missing = array();
            foreach ($children as $child) {
                if (Outlines::has_outline($child->ID)) {
                    $outlines++;
                } else {
                    $missing[$child->ID] = get_post_field('post_title', $child, 'raw');
                }
            }
            if ($missing) {
                $list = implode(', ', array_slice($missing, 0, 5));
                if (count($missing) > 5) {
                    /* translators: %d: number of further items */
                    $list .= ' ' . sprintf(__('and %d more', 'building-explorer'), count($missing) - 5);
                }
                $what = array(
                    /* translators: 1: estate name, 2: names of buildings */
                    PostTypes::ESTATE   => __('%1$s: on the view of the estate, draw the area for: %2$s', 'building-explorer'),
                    /* translators: 1: building name, 2: names of floors */
                    PostTypes::BUILDING => __('%1$s: on the picture of the building, draw the area for: %2$s', 'building-explorer'),
                    /* translators: 1: floor name, 2: names of units */
                    PostTypes::FLOOR    => __('%1$s: on the floor plan, draw the area for: %2$s', 'building-explorer'),
                );
                $no_outline[] = array(sprintf($what[$post->post_type], self::name($post), $list), self::edit($post, '#' . OutlineEditor::BOX, array('bexp_flash' => 'outlines', 'bexp_select' => key($missing))), __('Draw', 'building-explorer'));
            }
        }
        $settings = Options::get();
        $by_text  = ($settings['contact_mode'] ?? 'form') === 'text';
        $enquiry  = $by_text
            ? trim(wp_strip_all_tags((string) ($settings['contact_text'] ?? ''))) !== ''
            : trim((string) $settings['contact_shortcode']) !== '';
        // The sample text with the WordPress admin e-mail is on the site (often a technical or agency address) – the
        // step asks to check it instead of being green, until the text is changed or "The address is right" is clicked.
        $sample   = $enquiry && self::sample_contact_unchecked();
        $page     = self::plan_page();
        $draft_page = $page === null ? self::draft_plan_page() : null;
        $prices   = !empty($settings['show_prices']);
        $page_of  = function (string $tab) {
            return add_query_arg(array('page' => Settings::PAGE, 'tab' => $tab), admin_url('admin.php'));
        };
        $step = function (string $label, bool $done, string $text, string $where, string $url, array $places = array(), bool $optional = false) {
            return compact('label', 'done', 'optional', 'text', 'where', 'url', 'places');
        };
        $target = $floor; // used only while there are no units at all – every floor is empty then

        $steps = array(
            $step(
                __('Images of the plans', 'building-explorer'),
                !$no_image,
                /* translators: %d: number of images */
                $no_image ? sprintf(__('Missing pictures: %d', 'building-explorer'), count($no_image)) : sprintf(__('All added: %d', 'building-explorer'), $images),
                '',
                '',
                $no_image
            ),
            $step(
                __('Units', 'building-explorer'),
                $units > 0 && !$drafts && !$no_area,
                /* translators: %d: number of units */
                $units ? sprintf(__('Units added: %d', 'building-explorer'), $units) : __('No units yet', 'building-explorer'),
                /* translators: %s: storey name */
                $units ? '' : ($target ? sprintf(__('%s › Add several units', 'building-explorer'), self::name($target)) : __('Edit a floor › Add several units', 'building-explorer')),
                $units ? '' : ($target ? add_query_arg('bexp_flash', 'units', BulkUnits::url($target->ID)) : ''),
                array_merge(
                    $drafts ? array(array(
                        /* translators: %d: number of units */
                        sprintf(_n('%d unit is not published – visitors do not see it.', '%d units are not published – visitors do not see them.', count($drafts), 'building-explorer'), count($drafts)),
                        admin_url('edit.php?post_type=' . PostTypes::UNIT . '&post_status=draft'),
                        __('Show them', 'building-explorer'),
                    )) : array(),
                    $no_area ? array(array(
                        /* translators: 1: number of units, 2: unit names */
                        sprintf(_n('%1$d unit has no area: %2$s', '%1$d units have no area: %2$s', count($no_area), 'building-explorer'), count($no_area), self::names_list($no_area)),
                        self::edit($no_area[0], '#bexp-bexp_area'),
                        __('Fill in', 'building-explorer'),
                    )) : array()
                )
            ),
            $step(
                __('Clickable areas on the pictures (outlines)', 'building-explorer'),
                !$no_outline && $outlines > 0,
                /* translators: %d: number of outlines */
                $no_outline ? __('An outline is a shape you draw on a picture. Visitors click it to go further – without it nothing happens.', 'building-explorer') : ($outlines ? sprintf(__('All drawn: %d', 'building-explorer'), $outlines) : __('Add an image first, then draw on it', 'building-explorer')),
                '',
                '',
                $no_outline
            ),
            $step(
                __('Page with the plan', 'building-explorer'),
                $page !== null,
                /* translators: %s: page title */
                $page !== null ? sprintf(__('Published: “%s”', 'building-explorer'), $page) : __('No published page with the plan', 'building-explorer'),
                $draft_page ? '' : __('Pages › add the “Building Explorer” block and publish', 'building-explorer'),
                admin_url('edit.php?post_type=page'),
                // The plan is already on a page that is only a draft: name it, link straight to it.
                $draft_page ? array(array(
                    /* translators: %s: page title */
                    sprintf(__('The page “%s” has the plan but is a draft – publish it', 'building-explorer'), get_the_title($draft_page)),
                    (string) get_edit_post_link($draft_page->ID, 'raw'),
                    __('Open and publish', 'building-explorer'),
                )) : array()
            ),
            $step(
                __('Prices on the site', 'building-explorer'),
                $prices,
                $prices ? __('Visitors see the prices', 'building-explorer') : __('Prices are hidden until you switch them on.', 'building-explorer'),
                __('Settings › Prices', 'building-explorer'),
                add_query_arg('bexp_flash', 'prices', $page_of('prices')),
                array(),
                true
            ),
            $step(
                __('Enquiries about a unit', 'building-explorer'),
                $enquiry && !$sample,
                $enquiry ? __('The “Ask about this unit” button works', 'building-explorer') : '',
                __('Settings › General › Unit enquiries', 'building-explorer'),
                '',
                $sample ? array(array(
                    /* translators: %s: e-mail address */
                    sprintf(__('Visitors see the sample text with %s – the administration e-mail of WordPress. Check that customers should write there, correct the text if needed and save.', 'building-explorer'), sanitize_email((string) get_option('admin_email'))),
                    add_query_arg('bexp_flash', 'enquiries', $page_of('general')),
                    __('Check the text', 'building-explorer'),
                ), array(
                    __('Customers should write to this address – it can stay.', 'building-explorer'),
                    self::contact_ok_url(),
                    __('The address is right', 'building-explorer'),
                )) : ($enquiry ? array() : array_merge(array(array(
                    $by_text
                        ? __('The contact text is empty – there is no “Ask about this unit” button.', 'building-explorer')
                        : __('No form is selected – there is no “Ask about this unit” button.', 'building-explorer'),
                    add_query_arg('bexp_flash', 'enquiries', $page_of('general')),
                    $by_text ? __('Write the text', 'building-explorer') : __('Choose a form', 'building-explorer'),
                )), !$by_text && ContactForms::can_create() ? array(array(
                    // a form in another plugin – only when the person clicks (never created on its own)
                    __('No form yet? Create a ready Contact Form 7 form with one click – it is set here at once.', 'building-explorer'),
                    ContactForms::create_url(),
                    __('Create a ready form', 'building-explorer'),
                )) : array())),
                true
            ),
        );
        foreach (array('images', 'units', 'outlines', 'page', 'prices', 'enquiries') as $i => $art) {
            $steps[$i]['art'] = $art;
        }
        return $steps;
    }

    /** Small picture of a step (fixed SVG). */
    private static function art(string $key): string
    {
        $blue = 'fill="#2271b1" fill-opacity=".25" stroke="#2271b1" stroke-width="1.5"';
        $art  = array(
            // a photo of a building
            'images'    => '<circle cx="18" cy="17" r="6" fill="#f0c33c"/><path d="M34 18h32v38H34z" fill="#8c8f94"/><path d="M40 24h6v6h-6zM54 24h6v6h-6zM40 36h6v6h-6zM54 36h6v6h-6z" fill="#fff"/><path d="M2 56l20-18 18 18z" fill="#c3c4c7"/>',
            // a floor plan with a new unit
            'units'     => '<path d="M10 12h60v40H10zM30 12v40M50 12v40" fill="none" stroke="#8c8f94" stroke-width="2"/><circle cx="74" cy="46" r="12" fill="#2271b1"/><path d="M74 40v12M68 46h12" stroke="#fff" stroke-width="2.5"/>',
            // a marked floor and a cursor
            'outlines'  => '<path d="M24 10h48v48H24z" fill="#dcdcde"/><path d="M24 24h48v12H24z" ' . $blue . ' stroke-dasharray="3 2"/><path d="M60 30l12 9-6 1 4 8-4 2-4-8-4 4z" fill="#1d2327" stroke="#fff"/>',
            // a browser window with the plan
            'page'      => '<path d="M10 10h76v46H10z" fill="#fff" stroke="#8c8f94" stroke-width="2"/><path d="M10 18h76" stroke="#8c8f94" stroke-width="2"/><path d="M32 26h32v24H32z" fill="#dcdcde"/><path d="M32 34h32v8H32z" ' . $blue . '/>',
            // a price tag
            'prices'    => '<path d="M14 32l24-20h40v40H38z" ' . $blue . '/><circle cx="36" cy="32" r="4" fill="#fff" stroke="#2271b1"/><path d="M50 26h18M50 34h18M50 42h10" stroke="#2271b1" stroke-width="3"/>',
            // an envelope
            'enquiries' => '<path d="M14 16h68v36H14z" fill="#fff" stroke="#8c8f94" stroke-width="2"/><path d="M14 16l34 22 34-22" fill="none" stroke="#2271b1" stroke-width="2"/>',
        );
        return '<svg viewBox="0 0 96 64" width="96" height="64" focusable="false"><rect x="1" y="1" width="94" height="62" rx="3" fill="#f6f7f7" stroke="#dcdcde"/>' . $art[$key] . '</svg>';
    }

    /** The "To do" card: shown while something is missing and there is at least one building. */
    public static function card(): string
    {
        if (!Wizard::has_buildings()) {
            return '';
        }
        $steps = self::steps();
        $open  = array_filter($steps, function ($step) {
            return !$step['done'];
        });
        if (!$open) {
            return '';
        }
        $done   = array_filter($steps, function ($step) {
            return $step['done'];
        });
        $must = array_filter($open, function ($step) {
            return !$step['optional'];
        });
        $required = count(array_filter($steps, function ($step) {
            return !$step['optional'];
        }));
        // Optional steps last, under the done ones (walkthrough 2026-12-11).
        $groups = array(
            'open' => array(__('You have to do', 'building-explorer'), $must),
            'done' => array(__('Already done', 'building-explorer'), $done),
            'optional' => array(__('You can do (optional)', 'building-explorer'), array_diff_key($open, $must)),
        );
        ob_start();
        ?>
        <section class="bexp-card bexp-todo">
            <header class="bexp-card__head">
                <span class="dashicons dashicons-list-view" aria-hidden="true"></span>
                <h2><?php echo esc_html__('Your plan, step by step', 'building-explorer'); ?></h2>
                <?php /* translators: 1: number of required steps done, 2: number of required steps */ ?>
                <span class="bexp-todo__count"><?php echo esc_html(sprintf(__('Required: %1$d of %2$d done', 'building-explorer'), $required - count($must), $required)); ?></span>
                <progress class="bexp-todo__bar" max="<?php echo (int) $required; ?>" value="<?php echo (int) ($required - count($must)); ?>" aria-hidden="true"></progress>
            </header>
            <?php foreach ($groups as $group => $data) : ?>
                <?php if ($data[1]) : ?>
                    <h3 class="bexp-todo__heading is-<?php echo esc_attr($group); ?>"><?php echo esc_html($data[0]); ?> (<?php echo (int) count($data[1]); ?>)</h3>
                    <ul class="bexp-todo__list is-<?php echo esc_attr($group); ?>">
                        <?php foreach ($data[1] as $step) : ?>
                            <?php
                            if (!$step['done'] && !$step['places'] && $step['url'] !== '') {
                                $step['places'] = array(array($step['text'], $step['url'], __('Go', 'building-explorer')));
                                $step['text']   = '';
                            }
                            ?>
                            <li>
                                <span class="dashicons dashicons-<?php echo $step['done'] ? 'yes-alt' : 'marker'; ?>" aria-hidden="true"></span>
                                <span class="bexp-todo__art" aria-hidden="true">
                                    <?php echo wp_kses(self::art($step['art']), \Bexp\Html::allowed()); ?>
                                </span>
                                <div class="bexp-todo__text">
                                    <strong><?php echo esc_html($step['label']); ?></strong>
                                    <?php if (!$step['done'] && !$step['optional']) : ?><span class="bexp-todo__missing"><?php echo esc_html_x('Missing', 'state of a setup step', 'building-explorer'); ?></span><?php endif; ?>
                                    <span class="bexp-todo__state"><?php echo esc_html($step['text']); ?></span>
                                    <?php if ($step['places']) : ?>
                                        <ul class="bexp-todo__places">
                                            <?php foreach (array_slice($step['places'], 0, 4) as $place) : ?>
                                                <li><span><?php echo esc_html($place[0]); ?></span> <a class="button button-small" href="<?php echo esc_url($place[1]); ?>"><?php echo esc_html($place[2]); ?> →</a></li>
                                            <?php endforeach; ?>
                                        </ul>
                                        <?php if (count($step['places']) > 4) : ?>
                                            <?php /* translators: %d: number of further items */ ?>
                                            <em><?php echo esc_html(sprintf(__('and %d more', 'building-explorer'), count($step['places']) - 4)); ?></em>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if ($step['where'] !== '') : ?><small><?php echo esc_html__('Where:', 'building-explorer'); ?> <?php echo esc_html($step['where']); ?></small><?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endforeach; ?>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Note above the plan for editors: levels under $root_id with an image and published items but not a single outline –
     * visitors see a picture with nothing to click.
     */
    public static function plan_warning(int $root_id): string
    {
        if (!current_user_can('edit_post', $root_id) || Options::is_preview()) {
            return '';
        }
        $links = array();
        $queue = array(get_post($root_id));
        while ($queue && count($links) < 5) {
            $post = array_shift($queue);
            $children = array_filter(Outlines::children($post->ID), function ($child) {
                return $child->post_status === 'publish';
            });
            if ($post->post_type !== PostTypes::FLOOR) {
                $queue = array_merge($queue, $children);
            }
            if (!$children || !(int) get_post_meta($post->ID, 'bexp_plan_image', true)) {
                continue;
            }
            foreach ($children as $child) {
                if (Outlines::has_outline($child->ID)) {
                    continue 2;
                }
            }
            $links[] = '<a href="' . esc_url(self::edit($post, '#' . OutlineEditor::BOX)) . '">' . esc_html(self::name($post)) . '</a>';
        }
        if (!$links) {
            return '';
        }
        return '<p class="bexp-viewer-error">' . esc_html__('Building Explorer: nothing can be clicked on these plans yet – draw the outlines:', 'building-explorer') . ' '
            . implode(', ', $links) . ' <small>' . esc_html__('(Only editors see this message.)', 'building-explorer') . '</small></p>';
    }
}
