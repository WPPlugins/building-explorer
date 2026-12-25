<?php

namespace Bexp\Frontend;

use Bexp\Accessories;
use Bexp\Availability;
use Bexp\Embed;
use Bexp\Levels;
use Bexp\PostTypes;
use Bexp\Sample;
use Bexp\Settings;
use Bexp\Statuses;
use Bexp\UnitData;
use Bexp\UnitTypes;

defined('ABSPATH') || exit;

/**
 * Interactive plan on the site: shortcode [building_explorer id="…"] and block.
 * Data of the whole subtree (estate/building/floor/unit) is embedded in the page (tree() / add_node()) – moving between
 * levels needs no requests; unit details are fetched from REST (Rest: units/{id}).
 *
 * - Node data: tooltip params (UnitData::tip_params()), note (bexp_plan_note – tooltip only), locked (bexp_plan_lock:
 *   outline disabled, no entry also from the URL – isInteractive() / reachable() in viewer.js), tour (tour(): video /
 *   360° from bexp_video_url via Embed), typeLabel, availability counts (main units only – Availability).
 * - look() / look_classes(): plan navigation look from Appearance::LOOK_OPTIONS as classes on .bexp-viewer.
 * - list="1" appends the units list. root_error() = message for editors when the root is missing / trashed.
 * - sample_args(): the admin preview with the sample estate (Sample), printed by Appearance::render_preview().
 * - Assets registered once per request (register_assets()). Front JS: assets/front/viewer.js (plan, floor dots,
 *   unit window unitModal, lightbox, tour, price history window, .is-narrow = phone layout under 640 px of plan width –
 *   @media rules for the plan have a copy with .is-narrow: change both).
 */
final class Viewer
{
    const SHORTCODE = 'building_explorer';

    private static $instances = 0;

    public function hooks(): void
    {
        add_shortcode(self::SHORTCODE, array($this, 'shortcode'));
        add_action('wp_enqueue_scripts', array($this, 'register_assets'));
    }

    public function register_assets(): void
    {
        // Once per request: the unit page registers early (template_include, before wp_enqueue_scripts) – a second
        // run printed bexpViewer / bexpFav twice.
        if (wp_script_is('bexp-viewer', 'registered')) {
            return;
        }
        $css = 'assets/front/viewer.css';
        $js  = 'assets/front/viewer.js';
        wp_register_style('bexp-viewer', BEXP_URL . $css, array(), (string) filemtime(BEXP_DIR . $css));
        $deps = array();
        
        wp_register_script('bexp-viewer', BEXP_URL . $js, $deps, (string) filemtime(BEXP_DIR . $js), array('in_footer' => true, 'strategy' => 'defer'));
        wp_localize_script('bexp-viewer', 'bexpViewer', array(
            'unitUrl'     => esc_url_raw(rest_url('bexp/v1/units/')),
            'hash'        => Settings::hash_prefix(), // #hash-ID (Advanced › URLs); #bexp-ID always recognized
            'displayMode' => Settings::get()['display_mode'],
            'showCounts'  => Settings::show_counts(), // per building / floor: node.counts only where enabled
            'areaColor'   => Settings::get()['area_color'],
            'highlight'   => Settings::plan_highlight(), // area highlighting: buildings / floors / units
            'floorNav'    => self::look()['floor_nav'], // buttons | dots | elevator | tabs | select
            'navStyle'    => self::look()['nav_style'], // panel | bar | pill | above
            'legendStyle' => self::look()['legend_style'], // panel | chips | column | below
            'lookClass'   => self::look_classes(), // also on the root element in viewer.php (an overridden template: set by the script)
            'dotColor'    => sanitize_hex_color((string) Settings::get()['dot_color']) ?: Settings::defaults()['dot_color'],
            // Logged-in users only: REST recognizes the user ("Edit" button in the unit window). Guests – no nonce.
            'nonce'       => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
            'i18n'        => array(
                'noUnits'    => __('No units', 'building-explorer'),
                'enter'      => __('Show', 'building-explorer'),
                'details'    => __('See details', 'building-explorer'),
                'close'      => __('Close', 'building-explorer'),
                'loading'    => __('Loading…', 'building-explorer'),
                'loadError'  => __('Could not load the details. Try again.', 'building-explorer'),
                'floorUp'    => __('Floor up', 'building-explorer'),
                'floorDown'  => __('Floor down', 'building-explorer'),
                'buildingPrev' => __('Previous building', 'building-explorer'),
                'buildingNext' => __('Next building', 'building-explorer'),
                'floors'     => __('Floors', 'building-explorer'),
                'chooseFloor' => __('Choose a floor', 'building-explorer'),
                'buildings'  => __('Buildings', 'building-explorer'),
                'breadcrumb' => __('Navigation', 'building-explorer'),
                'noPlan'     => __('No plan has been added yet.', 'building-explorer'),
                'back'       => __('Back', 'building-explorer'),
                'gallery'    => __('Gallery', 'building-explorer'),
                'prevImage'  => __('Previous image', 'building-explorer'),
                'nextImage'  => __('Next image', 'building-explorer'),
                /* translators: %s: name of the unit this accessory belongs to */
                'belongsTo'  => __('Belongs to: %s', 'building-explorer'),
                /* translators: %s: name of the level to go back to */
                'backTo'     => __('Back to: %s', 'building-explorer'),
                'edit'       => __('Edit', 'building-explorer'),
                /* translators: %s: estate, building or floor name */
                'editItem'   => __('Edit: %s', 'building-explorer'),
                'tour'       => __('360° tour', 'building-explorer'),
                'video'      => __('Video', 'building-explorer'),
                'openNew'    => __('Open in a new window', 'building-explorer'),
                /* translators: %s: service name, e.g. YouTube or Matterport */
                'consentNote' => __('This content from %s needs your consent to marketing cookies.', 'building-explorer'),
                'consentOk'  => __('Agree and play', 'building-explorer'),
                /* translators: %s: unit name */
                'history'      => __('Price history: %s', 'building-explorer'),
                'historyDate'  => __('Date', 'building-explorer'),
                'historyPrice' => __('Price', 'building-explorer'),
                'historyM2'    => __('Price per m²', 'building-explorer'),
                'historyEmpty' => __('No price changes recorded yet.', 'building-explorer'),
            ),
        ));

        // Page with the shortcode/block – styles in <head> (no flash of unstyled content).
        $post = is_singular() ? get_post() : null;
        if ($post && (has_shortcode($post->post_content, self::SHORTCODE) || has_block('building-explorer/viewer', $post))) {
            wp_enqueue_style('bexp-viewer');
        }
    }

    public static function enqueue(): void
    {
        if (!wp_script_is('bexp-viewer', 'registered')) {
            (new self())->register_assets();
        }
        wp_enqueue_style('bexp-viewer');
        wp_enqueue_script('bexp-viewer');
    }

    public function shortcode($atts): string
    {
        // types / statuses apply to the list below the plan (list="1"); the plan shows all units.
        $given = (array) $atts;
        $atts = shortcode_atts(array('id' => 0, 'list' => '', 'types' => '', 'statuses' => '', 'default_type' => '', 'default_sort' => '', 'default_area' => '', 'default_price' => '', 'default_status' => '', 'list_pagination' => '', 'list_per_page' => '', 'list_follow' => ''), $atts, self::SHORTCODE);
        $layout = '';
        
        return self::render((int) $atts['id'], wp_validate_boolean($atts['list']), UnitsList::keys($atts['types']), UnitsList::keys($atts['statuses']), sanitize_key($atts['default_type']), (string) $atts['default_sort'], UnitsList::ranges($atts['default_area'], $atts['default_price'], $atts['default_status']), $layout, UnitsList::paging($atts['list_pagination'], $atts['list_per_page']), self::follow_value($atts['list_follow']));
    }

    /** list_follow="1" / "0" (shortcode) or "yes" / "no" (block) → 'yes' | 'no'; anything else = '' (as in settings). */
    public static function follow_value($value): string
    {
        $value = strtolower(trim((string) $value));
        if (in_array($value, array('1', 'yes', 'true', 'on'), true)) {
            return 'yes';
        }
        return in_array($value, array('0', 'no', 'false', 'off'), true) ? 'no' : '';
    }


    /**
     * View HTML for an item (estate / building / floor). Empty when the item does not exist or is not published.
     *
     * @param bool     $with_list  units list below the plan, linked to it (shows the units of the current level)
     * @param string[] $list_types unit types in the list (empty = all)
     * @param string[] $list_statuses statuses in the list (empty = all visible)
     * @param string   $list_default_type type selected at start in the list filter
     * @param string   $list_default_sort starting list sort order (e.g. price-asc)
     * @param array    $list_default_ranges starting list ranges (UnitsList::ranges())
     */
    /**
     * Message for editors when the chosen estate / building / floor cannot be shown (deleted, in the trash, not published).
     * Visitors get nothing – the block simply disappears for them.
     */
    public static function root_error(int $root_id, string $fallback): string
    {
        if (!current_user_can('edit_posts')) {
            return '';
        }
        $root  = $root_id ? get_post($root_id) : null;
        $types = array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::FLOOR);
        if ($root_id && (!$root || !in_array($root->post_type, array_merge($types, array(PostTypes::UNIT, PostTypes::STANDARD)), true))) {
            $text = __('Building Explorer: the selected estate, building or floor no longer exists (it was deleted). Choose another one in the block settings.', 'building-explorer');
        } elseif ($root && in_array($root->post_type, $types, true) && $root->post_status === 'trash') {
            /* translators: %s: estate / building / floor name */
            $text = sprintf(__('Building Explorer: “%s” is in the trash. Restore it or choose another one in the block settings.', 'building-explorer'), get_post_field('post_title', $root, 'raw'));
        } elseif ($root && in_array($root->post_type, $types, true) && $root->post_status === 'publish') {
            // Published itself, hidden by an item above it.
            $hidden_by = '';
            foreach (array_reverse(\Bexp\Hierarchy::ancestors($root->ID)) as $above) {
                if ($above->post_status !== 'publish') {
                    $hidden_by = get_post_field('post_title', $above, 'raw');
                }
            }
            /* translators: 1: estate / building / floor name, 2: name of the item above it that is not published */
            $text = sprintf(__('Building Explorer: “%1$s” is hidden because “%2$s” above it is not published yet – publish that one first.', 'building-explorer'), get_post_field('post_title', $root, 'raw'), $hidden_by);
        } elseif ($root && in_array($root->post_type, $types, true)) {
            /* translators: %s: estate / building / floor name */
            $text = sprintf(__('Building Explorer: “%s” is not published yet – publish it to show it here.', 'building-explorer'), get_post_field('post_title', $root, 'raw'));
        } else {
            $text = $fallback;
        }
        return '<p class="bexp-viewer-error">' . esc_html($text) . ' <small>' . esc_html__('(Only editors see this message.)', 'building-explorer') . '</small></p>';
    }

    public static function render(int $root_id, bool $with_list = false, array $list_types = array(), array $list_statuses = array(), string $list_default_type = '', string $list_default_sort = '', array $list_default_ranges = array(), string $list_view = '', array $list_paging = array(), string $list_follow = ''): string
    {
        $root = get_post($root_id);
        if (!$root || !\Bexp\Hierarchy::is_live($root->ID) || !in_array($root->post_type, array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::FLOOR), true)) {
            return self::root_error($root_id, __('Building Explorer: select a published estate, building or floor.', 'building-explorer'));
        }

        self::enqueue();
        self::$instances++;
        Contact::require_dialog();
        $with_list = $with_list && !Settings::is_preview(); // Plan tab preview: the plan only

        $id        = 'bexp-viewer-' . self::$instances;
        $ids       = array('bexp-viewer' => self::$instances);
        $templates = array('viewer.php');
        if ($with_list) {
            $ids['bexp-units'] = UnitsList::next_instance();
            $templates[]       = 'units-list.php';
        }
        
        $list_paging = $with_list ? UnitsList::paging($list_paging['mode'] ?? '', $list_paging['per'] ?? 0) : array();
        // List below the plan follows the plan level: block / shortcode "yes" / "no", '' = Settings › Units list.
        $follow = $list_follow === '' ? !empty(Settings::get()['list_follow_plan']) : $list_follow === 'yes';
        $args = array($root_id, $with_list, $list_types, $list_statuses, $list_default_type, $list_default_sort, $list_default_ranges, $list_view, $list_paging, $follow);

        // Guests: ready HTML from the cache (RenderCache); on a hit the list still has to enqueue its scripts.
        return \Bexp\Admin\Setup::plan_warning($root_id) . RenderCache::remember('viewer', $args, $templates, $ids, function () use ($root, $root_id, $id, $with_list, $list_types, $list_statuses, $list_default_type, $list_default_sort, $list_default_ranges, $list_view, $list_paging, $follow) {
            $data = array(
                'root'     => $root_id,
                'followList' => $follow, // viewer.js: the linked list gets the scope of the open level (true) or always of the root
                'nodes'    => self::tree($root_id),
                'statuses' => self::legend(),
            );

            $html = Templates::render('viewer.php', array(
                'id'   => $id,
                'root' => $root,
                'data' => $data,
            ));

            // List after the plan (outside the viewer.php template – also works with its older overrides in themes).
            if ($with_list) {
                $html .= UnitsList::render($root_id, $list_types, $id, $list_statuses, $list_default_type, $list_default_sort, $list_default_ranges, $list_view, $list_paging, false);
            }
            return $html;
        }, $with_list ? array(UnitsList::class, 'reserve') : null);
    }

    /** Plan navigation look from the settings (Appearance::LOOK_OPTIONS; unknown value = the default). */
    public static function look(): array
    {
        $settings = Settings::get();
        $out      = array();
        foreach (\Bexp\Appearance::LOOK_OPTIONS as $key => $allowed) {
            $out[$key] = in_array($settings[$key] ?? '', $allowed, true) ? $settings[$key] : $allowed[0];
        }
        $out['floor_nav_pos'] = \Bexp\Appearance::floor_pos($out['floor_nav'], $out['floor_nav_pos']);
        return $out;
    }

    /** Classes of the look on .bexp-viewer (viewer.css): is-nav-bar, is-floors-left, is-shape-pill, is-legend-center… */
    public static function look_classes(): string
    {
        $look    = self::look();
        $classes = array(
            'is-nav-' . $look['nav_style'],
            'is-nav-align-' . $look['nav_align'],
            'is-floors-' . $look['floor_nav'],
            'is-floors-side-' . $look['floor_nav_side'],
            'is-floors-pos-' . $look['floor_nav_pos'],
            'is-floors-size-' . $look['floor_nav_size'],
            'is-dots-' . $look['floor_dot_shape'],
            'is-legend-style-' . $look['legend_style'],
            'is-shape-' . $look['nav_shape'],
            'is-size-' . $look['nav_size'],
            'is-legend-' . $look['legend_align'],
        );
        return implode(' ', $classes);
    }

    /**
     * The sample estate (previews in Settings): the plan only, nothing from the site data, no cache. Enqueues the assets
     * and returns the arguments of viewer.php – the preview page prints it with Templates::output().
     */
    public static function sample_args(): array
    {
        self::enqueue();
        self::$instances++;
        Contact::require_dialog();
        return array(
            'id'   => 'bexp-viewer-' . self::$instances,
            'root' => Sample::root(),
            'data' => array('root' => Sample::BASE, 'nodes' => Sample::tree(), 'statuses' => self::legend()),
        );
    }

    /**
     * Flat map of the subtree nodes: [ID => node].
     */
    public static function tree(int $root_id): array
    {
        $nodes = array();
        self::add_node(get_post($root_id), 0, $nodes);
        return $nodes;
    }

    private static function add_node(\WP_Post $post, int $parent_id, array &$nodes): void
    {
        $type = self::type($post->post_type);
        $node = array(
            'id'     => $post->ID,
            'type'   => $type,
            'title'  => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
            'parent' => $parent_id,
        );

        $polygon = json_decode((string) get_post_meta($post->ID, 'bexp_polygon', true), true);
        if (is_array($polygon) && $parent_id) {
            $node['polygon'] = $polygon;
        }

        if ($type === 'unit') {
            $status_key       = UnitData::status_key($post->ID);
            $status           = Statuses::get($status_key);
            $node['status']   = $status_key;
            $node['visible']  = !empty($status['visible']);
            $node['clickable'] = !empty($status['clickable']);
            $node['summary']  = array_values(UnitData::summary($post->ID)); // one line – list without a plan image
            $node['params']   = UnitData::tip_params($post->ID); // [label, value(, key)] – table in the tooltip
            // Unit type badge in the tooltip – only for types other than apartments (a shop, garage… among the apartments).
            $unit_type = (string) get_post_meta($post->ID, 'bexp_unit_type', true);
            if ($unit_type !== '' && $unit_type !== 'apartment' && isset(UnitTypes::options()[$unit_type])) {
                $node['typeLabel'] = UnitTypes::options()[$unit_type];
            }
            $node['url']      = get_permalink($post);
            $note             = trim((string) get_post_meta($post->ID, 'bexp_plan_note', true));
            if ($note !== '') {
                $node['note'] = $note; // extra information in the tooltip
            }
            // Garage / storage room assigned to an apartment: a click opens the apartment (not sold separately).
            $owner = Accessories::owner($post->ID);
            if ($owner && UnitData::is_public($owner)) {
                $node['owner'] = array('id' => $owner, 'title' => html_entity_decode(get_the_title($owner), ENT_QUOTES, 'UTF-8'), 'url' => get_permalink($owner));
            }
            $nodes[$post->ID] = $node;
            return;
        }

        // Discreet "Edit" button on the plan – the URL only for users who can edit the item (guests do not get it).
        if (is_user_logged_in() && current_user_can('edit_post', $post->ID)) {
            $node['edit'] = get_edit_post_link($post->ID, 'raw');
        }

        // Building / floor: extra information in the tooltip; building: "locked" (shown on the plan, cannot be entered).
        if ($type === 'building' || $type === 'floor') {
            $note = trim((string) get_post_meta($post->ID, 'bexp_plan_note', true));
            if ($note !== '') {
                $node['note'] = $note;
            }
        }
        if ($type === 'building') {
            if (get_post_meta($post->ID, 'bexp_plan_lock', true) === 'locked') {
                $node['locked'] = true;
            }
        }

        // 360° tour / video of the estate or building – button above the plan (viewer.js renderTour).
        if ($type === 'estate' || $type === 'building') {
            $tour = self::tour($post->ID);
            if ($tour) {
                $node['tour'] = $tour;
            }
        }

        if ($type === 'floor') {
            $level = get_post_meta($post->ID, 'bexp_level', true);
            $node['level'] = $level === '' ? null : (int) $level;
        }

        $image_id = (int) get_post_meta($post->ID, 'bexp_plan_image', true);
        $src      = $image_id ? wp_get_attachment_image_src($image_id, 'full') : false;
        if ($src) {
            $node['image'] = array(
                'url'    => $src[0],
                'width'  => (int) $src[1],
                'height' => (int) $src[2],
                'srcset' => (string) wp_get_attachment_image_srcset($image_id, 'full'),
                'alt'    => (string) get_post_meta($image_id, '_wp_attachment_image_alt', true),
            );
        }

        // Availability counters (tooltips) – only where enabled (Plan › Buildings / Floors); disabled = not even in the page data.
        if (Settings::show_counts($type === 'estate' ? '' : $type)) {
            $counts         = Availability::counts($post->ID);
            $node['counts'] = array('available' => $counts['available'], 'total' => $counts['total'], 'byStatus' => (object) $counts['by_status']);
        }
        // Coloring by availability: only the state (available / reserved / sold), no numbers.
        if (Settings::areas_by_availability()) {
            $node['availability'] = self::availability_state($post->ID);
        }
        $node['children'] = array();

        foreach (self::children($post) as $child) {
            if ($child->post_type === PostTypes::UNIT && !UnitData::is_public($child->ID)) {
                continue;
            }
            $node['children'][] = $child->ID;
            self::add_node($child, $post->ID, $nodes);
        }

        $nodes[$post->ID] = $node;
    }

    /**
     * Published children: floors from the highest, the rest naturally by name.
     *
     * @return \WP_Post[]
     */
    private static function children(\WP_Post $post): array
    {
        $children = get_posts(array(
            'post_type'      => PostTypes::all(),
            'post_parent'    => $post->ID,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'no_found_rows'  => true,
        ));

        usort($children, function ($a, $b) {
            if ($a->post_type === PostTypes::FLOOR && $b->post_type === PostTypes::FLOOR) {
                return (int) get_post_meta($b->ID, 'bexp_level', true) <=> (int) get_post_meta($a->ID, 'bexp_level', true);
            }
            if ($a->post_type !== $b->post_type) {
                return $a->post_type === PostTypes::FLOOR ? -1 : 1;
            }
            return strnatcasecmp($a->post_title, $b->post_title);
        });

        return $children;
    }

    /**
     * Tour / video from the bexp_video_url field: embeddable (src = frame URL from Embed) or a plain link (empty src – new tab).
     *
     * @return array{src: string, url: string, kind: string, provider: string}|null
     */
    public static function tour(int $post_id): ?array
    {
        $url = trim((string) get_post_meta($post_id, 'bexp_video_url', true));
        if (!preg_match('~^https?://[^\s/]+~i', $url)) { // syntax only – no DNS (wp_http_validate_url)
            return null;
        }
        $embed = Embed::parse($url);
        return array(
            'src'      => $embed ? $embed['src'] : '',
            'url'      => $embed ? $embed['url'] : esc_url_raw($url),
            'kind'     => $embed ? $embed['kind'] : 'link',
            'provider' => $embed ? $embed['provider'] : '',
        );
    }

    private static function type(string $post_type): string
    {
        $map = array(
            PostTypes::ESTATE   => 'estate',
            PostTypes::BUILDING => 'building',
            PostTypes::FLOOR    => 'floor',
            PostTypes::UNIT     => 'unit',
        );
        return $map[$post_type] ?? '';
    }

    /**
     * Availability state of a building / floor: free units -> available; only reserved -> reserved;
     * no free ones -> sold; no units -> '' (color from the settings).
     */
    private static function availability_state(int $post_id): string
    {
        $counts = Availability::counts($post_id);
        if ($counts['total'] === 0) {
            return '';
        }
        if ($counts['available'] > 0) {
            return 'available';
        }
        return !empty($counts['by_status']['reserved']) ? 'reserved' : 'sold';
    }

    /** Statuses for the legend, colors and tooltips (public only). */
    private static function legend(): array
    {
        $legend = array();
        foreach (Statuses::all() as $key => $status) {
            if (!empty($status['public'])) {
                $legend[$key] = array(
                    'label'     => $status['label'],
                    'color'     => $status['color'],
                    'available' => !empty($status['available']),
                    'visible'   => !empty($status['visible']), // "visible on the plan" – without outline, legend and tooltip row
                );
            }
        }
        return $legend;
    }

    /**
     * Floor level label (e.g. "Ground floor") – used by the templates.
     */
    public static function level_label(?int $level): string
    {
        return $level === null ? '' : Levels::label($level);
    }
}
