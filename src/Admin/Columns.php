<?php

namespace Bexp\Admin;

use Bexp\Accessories;
use Bexp\Availability;
use Bexp\Embeds;
use Bexp\Format;
use Bexp\Hierarchy;
use Bexp\Levels;
use Bexp\Outlines;
use Bexp\PostTypes;
use Bexp\Statuses;
use Bexp\UnitData;
use Bexp\UnitTypes;

defined('ABSPATH') || exit;

/**
 * Columns, sorting and filters on the post lists; bulk actions "Publish" / "Move to drafts" on units (bulk_publish()).
 * Pitfall: in the Quick Edit AJAX request there is no get_current_screen() – columns() takes the post type from the filter
 * name (otherwise the row came back without the plugin columns). The "ID" column shows only when some unit has
 * bexp_external_id.
 * - hidden_date(): the "Date" column is hidden by default on all plugin lists, and "No." on units (Screen Options can show them again).
 * - Salespeople: photo, position, contact, "Assigned to" (assigned() – each place links to its edit screen with the field
 *   highlighted (Setup::fix_url 'sellers' / 'standards'); up to 3 units by name, more counted).
 * - Finish options: extra charge per m² + "Assigned to".
 * - Estates: number of buildings, units on the site "N · X available" (Availability::counts()), the investment page
 *   (a link to it, or a red "missing" leading to the field, highlighted – Setup::FLASH 'investment').
 * - Buildings: estate, "Floors / units" (Hierarchy::descendant_counts(), drafts included), units on the site, the investment
 *   page (own, or the estate's shown in grey – unit pages use it), "Embedded on".
 * - Floors: building, units on the site; "Storey" only when some floor's name differs from its storey label
 *   (level_differs() – "Floor 2" named "Floor 2" repeated the name).
 * - Empty values: one grey dash (NONE). A missing outline: a red "missing" leading to the parent's plan with the item selected.
 * - Estates and buildings: "Embedded on" – the pages with its plan / units list (block or shortcode, Embeds::where()).
 * - A title "0" (e.g. a floor named after its storey) is not "(no title)": WP treats "0" as empty – zero_title().
 */
final class Columns
{
    /** An empty value: the same grey dash in every column. */
    const NONE = '<span class="bexp-list-none">—</span>';

    const SORTABLE = array(
        'bexp_area'  => 'bexp_area',
        'bexp_price' => 'bexp_price',
        'bexp_level' => 'bexp_level',
    );

    public function hooks(): void
    {
        // All plugin lists – also salespeople and finish options (PostTypes::all() = the hierarchy only).
        foreach (PostTypes::with_fields() as $post_type) {
            add_filter("manage_{$post_type}_posts_columns", array($this, 'columns'));
            add_action("manage_{$post_type}_posts_custom_column", array($this, 'cell'), 10, 2);
            add_filter("manage_edit-{$post_type}_sortable_columns", array($this, 'sortable'));
        }
        add_filter('default_hidden_columns', array($this, 'hidden_date'), 10, 2);
        add_action('restrict_manage_posts', array($this, 'filters'));
        add_action('pre_get_posts', array($this, 'query'));
        // Units list: "Publish" / "Move to drafts" as bulk actions (before: only Bulk edit › Status, easy to confuse
        // with the sale status). Estates / buildings / floors are published with a confirmation only (PublishGuard).
        add_filter('bulk_actions-edit-' . PostTypes::UNIT, array($this, 'bulk_actions'));
        add_filter('handle_bulk_actions-edit-' . PostTypes::UNIT, array($this, 'bulk_publish'), 10, 3);
        add_action('admin_notices', array($this, 'bulk_notice'));
        add_action('load-edit.php', array($this, 'zero_titles'));
        add_action('wp_ajax_inline-save', array($this, 'zero_titles'), 0);
    }

    /**
     * WP lists show "(no title)" for the title "0" (empty() in _draft_or_post_title()) – a floor named "0" in the wizard
     * looked nameless (user 2026-12-11). An invisible word joiner after it makes it non-empty; the saved title stays "0".
     */
    public function zero_title($title, $post_id = 0)
    {
        if ($title === '0' && in_array(get_post_type($post_id), PostTypes::with_fields(), true)) {
            return "0\u{2060}";
        }
        return wp_kses_post($title);
    }

    /** The filter works only on the lists of entries (and for a row saved in Quick edit). */
    public function zero_titles(): void
    {
        add_filter('the_title', array($this, 'zero_title'), 10, 2);
    }

    /** The publication date says nothing on these lists – hidden until someone turns it on in Screen Options. */
    public function hidden_date(array $hidden, \WP_Screen $screen): array
    {
        if ($screen->base === 'edit' && in_array($screen->post_type, PostTypes::with_fields(), true)) {
            $hidden[] = 'date';
        }
        // Units: "No." hidden by default – usually the same as the name (A1 | A1, user 2026-12-09); Screen Options bring it back.
        if ($screen->base === 'edit' && $screen->post_type === PostTypes::UNIT) {
            $hidden[] = 'bexp_number';
        }
        return $hidden;
    }

    public function bulk_actions(array $actions): array
    {
        $type = get_post_type_object(PostTypes::UNIT);
        if (current_user_can($type->cap->publish_posts)) {
            $actions = array('bexp_publish' => __('Publish', 'building-explorer')) + $actions;
        }
        if (current_user_can($type->cap->edit_posts)) {
            $actions['bexp_draft'] = __('Move to drafts (hide from the site)', 'building-explorer');
        }
        return $actions;
    }

    /** WP checked the nonce (bulk-posts) before this filter runs; each unit is checked for the user's rights. */
    public function bulk_publish(string $redirect, string $action, array $ids): string
    {
        if (!in_array($action, array('bexp_publish', 'bexp_draft'), true)) {
            return $redirect;
        }
        $status = $action === 'bexp_publish' ? 'publish' : 'draft';
        $done   = 0;
        foreach (array_map('intval', $ids) as $id) {
            if (get_post_type($id) !== PostTypes::UNIT || get_post_status($id) === $status) {
                continue;
            }
            $allowed = $status === 'publish' ? current_user_can('publish_post', $id) && current_user_can('edit_post', $id) : current_user_can('edit_post', $id);
            if ($allowed && !is_wp_error(wp_update_post(array('ID' => $id, 'post_status' => $status), true))) {
                $done++;
            }
        }
        return add_query_arg(array('bexp_bulk' => $status, 'bexp_bulk_n' => $done), remove_query_arg(array('bexp_bulk', 'bexp_bulk_n'), $redirect));
    }

    public function bulk_notice(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- message only
        if (!$screen || $screen->id !== 'edit-' . PostTypes::UNIT || !isset($_GET['bexp_bulk'], $_GET['bexp_bulk_n'])) {
            return;
        }
        $n = absint($_GET['bexp_bulk_n']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- message only
        $text = sanitize_key(wp_unslash($_GET['bexp_bulk'])) === 'publish' // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- message only
            /* translators: %d: number of units */
            ? sprintf(_n('%d unit published – it is on the site.', '%d units published – they are on the site.', $n, 'building-explorer'), $n)
            /* translators: %d: number of units */
            : sprintf(_n('%d unit moved to drafts – it is no longer on the site.', '%d units moved to drafts – they are no longer on the site.', $n, 'building-explorer'), $n);
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($text) . '</p></div>';
    }

    /** Whether some floor's name is not just its storey label ("Floor 2", "Ground floor") – then the Storey column says something. */
    public static function level_differs(): bool
    {
        static $differs = null;
        if ($differs === null) {
            $differs = false;
            foreach (get_posts(array('post_type' => PostTypes::FLOOR, 'post_status' => Hierarchy::LIVE, 'posts_per_page' => -1, 'no_found_rows' => true)) as $floor) {
                $level = get_post_meta($floor->ID, 'bexp_level', true);
                if ($level !== '' && mb_strtolower(trim($floor->post_title)) !== mb_strtolower(Levels::label((int) $level))) {
                    $differs = true;
                    break;
                }
            }
        }
        return $differs;
    }

    private static function has_external_ids(): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one cheap check per list screen
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' LIMIT 1", 'bexp_external_id'));
    }

    public function columns(array $columns): array
    {
        // Post type from the filter name (manage_{type}_posts_columns): Quick Edit redraws the row over AJAX,
        // where there is no current screen – the row came back without the plugin's columns
        $post_type = preg_match('/^manage_(.+)_posts_columns$/', (string) current_filter(), $m) ? $m[1] : '';
        if ($post_type === '' && get_current_screen()) {
            $post_type = get_current_screen()->post_type;
        }
        $date      = $columns['date'] ?? null;
        unset($columns['date']);

        switch ($post_type) {
            case PostTypes::UNIT:
                $columns['bexp_number']   = __('No.', 'building-explorer');
                // "ID" (number from the sales system / CSV) only when some unit has one – otherwise it was an empty column
                if (self::has_external_ids()) {
                    $columns['bexp_external_id'] = __('ID', 'building-explorer');
                }
                $columns['bexp_location'] = __('Location', 'building-explorer');
                $columns['bexp_type']     = __('Type', 'building-explorer');
                $columns['bexp_area']     = __('Area', 'building-explorer');
                $columns['bexp_rooms']    = __('Rooms', 'building-explorer');
                $columns['bexp_price']    = __('Price', 'building-explorer');
                $columns['bexp_status']   = __('Status', 'building-explorer');
                $columns['bexp_belongs']  = __('Accessory units', 'building-explorer');
                break;
            case PostTypes::FLOOR:
                $columns['bexp_location'] = __('Building', 'building-explorer');
                if (self::level_differs()) {
                    $columns['bexp_level'] = __('Storey', 'building-explorer');
                }
                $columns['bexp_units'] = __('Units on the site', 'building-explorer');
                break;
            case PostTypes::BUILDING:
                $columns['bexp_location'] = __('Estate', 'building-explorer');
                $columns['bexp_tree']     = __('Floors / units', 'building-explorer');
                $columns['bexp_units']    = __('Units on the site', 'building-explorer');
                $columns['bexp_page']     = __('Investment page', 'building-explorer');
                $columns['bexp_embeds']   = self::embeds_heading();
                break;
            case PostTypes::ESTATE:
                $columns['bexp_buildings'] = __('Buildings', 'building-explorer');
                $columns['bexp_units']     = __('Units on the site', 'building-explorer');
                $columns['bexp_page']      = __('Investment page', 'building-explorer');
                $columns['bexp_embeds']    = self::embeds_heading();
                break;
            case PostTypes::SELLER:
                // The photo right after the checkbox, before the name.
                $cb      = isset($columns['cb']) ? array('cb' => $columns['cb']) : array();
                $columns = $cb + array('bexp_photo' => '<span class="screen-reader-text">' . esc_html__('Photo', 'building-explorer') . '</span>') + array_diff_key($columns, $cb);
                $columns['bexp_position'] = __('Position', 'building-explorer');
                $columns['bexp_contact']  = __('Contact', 'building-explorer');
                $columns['bexp_assigned'] = __('Assigned to', 'building-explorer');
                break;
            case PostTypes::STANDARD:
                $columns['bexp_price_m2'] = __('Extra charge per m²', 'building-explorer');
                $columns['bexp_assigned'] = __('Assigned to', 'building-explorer');
                break;
        }

        if (in_array($post_type, array(PostTypes::UNIT, PostTypes::FLOOR, PostTypes::BUILDING), true)) {
            $columns['bexp_outline'] = __('Outline', 'building-explorer');
        }
        if ($date) {
            $columns['date'] = $date;
        }
        return $columns;
    }

    public function cell(string $column, int $post_id): void
    {
        switch ($column) {
            case 'bexp_level':
                $value = get_post_meta($post_id, 'bexp_level', true);
                echo $value !== '' ? esc_html(Levels::label((int) $value)) : wp_kses_post(self::NONE);
                break;

            case 'bexp_number':
            case 'bexp_external_id':
            case 'bexp_rooms':
                $value = get_post_meta($post_id, $column, true);
                echo $value !== '' ? esc_html($value) : wp_kses_post(self::NONE);
                break;

            case 'bexp_location':
                $label = Hierarchy::location_label($post_id);
                echo $label !== '' ? esc_html($label) : '<span class="bexp-warning">' . esc_html__('not assigned', 'building-explorer') . '</span>';
                break;

            case 'bexp_type':
                $types = UnitTypes::options();
                $value = (string) get_post_meta($post_id, 'bexp_unit_type', true);
                echo esc_html($types[$value] ?? $types[UnitTypes::DEFAULT]);
                break;

            case 'bexp_area':
                $value = get_post_meta($post_id, 'bexp_area', true);
                echo $value !== '' ? esc_html(Format::area((float) $value)) : wp_kses_post(self::NONE);
                break;

            case 'bexp_price':
                $value = get_post_meta($post_id, 'bexp_price', true);
                echo $value !== '' ? esc_html(Format::price((float) $value)) : wp_kses_post(self::NONE);
                break;

            case 'bexp_status':
                $status = Statuses::get((string) get_post_meta($post_id, 'bexp_status', true));
                echo '<span class="bexp-dot" style="background:' . esc_attr($status['color']) . '"></span>' . esc_html($status['label']);
                break;

            case 'bexp_buildings':
                $n = Hierarchy::descendant_counts($post_id)[PostTypes::BUILDING] ?? 0;
                echo $n ? esc_html((string) (int) $n) : wp_kses_post(self::NONE);
                break;

            case 'bexp_units':
                $counts = Availability::counts($post_id);
                if (!$counts['total']) {
                    echo wp_kses_post(self::NONE);
                    break;
                }
                echo '<span title="' . esc_attr__('Units on the site (published) · of them available now', 'building-explorer') . '"><strong>' . (int) $counts['total'] . '</strong> · '
                    /* translators: %d: number of available units */
                    . esc_html(sprintf(_n('%d available', '%d available', (int) $counts['available'], 'building-explorer'), (int) $counts['available'])) . '</span>';
                break;

            case 'bexp_tree':
                $n = Hierarchy::descendant_counts($post_id);
                $floors = (int) ($n[PostTypes::FLOOR] ?? 0);
                $units  = (int) ($n[PostTypes::UNIT] ?? 0);
                echo $floors || $units
                    ? '<span title="' . esc_attr__('Floors / all units (drafts included)', 'building-explorer') . '">' . esc_html($floors . ' / ' . $units) . '</span>'
                    : wp_kses_post(self::NONE);
                break;

            case 'bexp_page':
                $page   = (int) get_post_meta($post_id, 'bexp_investment_page', true);
                $status = $page ? get_post_status($page) : '';
                // A building without its own page: unit pages link to the estate's page.
                $estate = !$page && get_post_type($post_id) === PostTypes::BUILDING ? (int) wp_get_post_parent_id($post_id) : 0;
                $shared = $estate ? (int) get_post_meta($estate, 'bexp_investment_page', true) : 0;
                if ($shared && get_post_status($shared) === 'publish') {
                    echo '<span class="bexp-list-none">' . esc_html__('from the estate:', 'building-explorer') . '</span> <a href="' . esc_url((string) get_permalink($shared)) . '" target="_blank">' . esc_html(get_the_title($shared)) . '<span class="dashicons dashicons-external bexp-list-ext" aria-hidden="true"></span></a>';
                } elseif ($status === 'publish') {
                    echo '<a href="' . esc_url((string) get_permalink($page)) . '" target="_blank">' . esc_html(get_the_title($page)) . '<span class="dashicons dashicons-external bexp-list-ext" aria-hidden="true"></span></a>';
                } elseif ($status && $status !== 'trash') {
                    echo esc_html(get_the_title($page)) . ' <span class="bexp-list-none">(' . esc_html__('draft', 'building-explorer') . ')</span>';
                } else {
                    echo '<a class="bexp-list-missing" href="' . esc_url(Setup::fix_url($post_id, 'investment')) . '" title="' . esc_attr(get_post_type($post_id) === PostTypes::BUILDING ? __('Unit pages have no link back to the plan. Choose the page with the plan of this building (or of its estate).', 'building-explorer') : __('Unit pages have no link back to the plan. Choose the page with the plan of this estate.', 'building-explorer')) . '">' . esc_html__('missing', 'building-explorer') . '</a>';
                }
                break;

            case 'bexp_embeds':
                $links = array();
                foreach (Embeds::where($post_id) as $page) {
                    $links[] = $page->post_status === 'publish'
                        ? '<a href="' . esc_url((string) get_permalink($page)) . '" target="_blank">' . esc_html(get_the_title($page)) . '<span class="dashicons dashicons-external bexp-list-ext" aria-hidden="true"></span></a>'
                        : '<a href="' . esc_url((string) get_edit_post_link($page->ID)) . '">' . esc_html(get_the_title($page)) . '</a> <span class="bexp-list-none">(' . esc_html__('draft', 'building-explorer') . ')</span>';
                }
                echo wp_kses($links ? implode('<br>', $links) : '<span class="bexp-list-none" title="' . esc_attr(self::embeds_note()) . '">' . esc_html__('not embedded', 'building-explorer') . '</span>', \Bexp\Html::allowed());
                break;

            case 'bexp_belongs':
                // Garage / storage room: what it belongs to. Apartment: its accessory units.
                if (UnitTypes::is_accessory($post_id)) {
                    $owner = Accessories::owner($post_id);
                    echo $owner ? '↳ <a href="' . esc_url(get_edit_post_link($owner)) . '">' . esc_html(get_the_title($owner)) . '</a>' : '<span class="description">' . esc_html__('free', 'building-explorer') . '</span>';
                } else {
                    $titles = array_map('get_the_title', Accessories::of($post_id, 'any'));
                    echo wp_kses($titles ? esc_html(implode(', ', $titles)) : wp_kses_post(self::NONE), \Bexp\Html::allowed());
                }
                break;

            case 'bexp_photo':
                $photo = get_the_post_thumbnail($post_id, array(36, 36), array('class' => 'bexp-list-avatar', 'loading' => 'lazy'));
                echo wp_kses($photo ?: '<span class="bexp-list-avatar is-empty dashicons dashicons-admin-users" aria-hidden="true"></span>', \Bexp\Html::allowed());
                break;

            case 'bexp_position':
                $value = (string) get_post_meta($post_id, 'bexp_position', true);
                echo $value !== '' ? esc_html($value) : wp_kses_post(self::NONE);
                break;

            case 'bexp_contact':
                $phone = (string) get_post_meta($post_id, 'bexp_phone', true);
                $mail  = (string) get_post_meta($post_id, 'bexp_email', true);
                $parts = array();
                if ($phone !== '') {
                    $parts[] = '<span class="dashicons dashicons-phone" aria-hidden="true"></span>' . esc_html($phone);
                }
                if ($mail !== '') {
                    $parts[] = '<span class="dashicons dashicons-email" aria-hidden="true"></span><a href="' . esc_url('mailto:' . $mail) . '">' . esc_html($mail) . '</a>';
                }
                echo wp_kses($parts ? '<span class="bexp-list-contact">' . implode('<br>', $parts) . '</span>' : wp_kses_post(self::NONE), \Bexp\Html::allowed());
                break;

            case 'bexp_price_m2':
                $value = (float) get_post_meta($post_id, 'bexp_price_m2', true);
                echo $value > 0
                    ? '+' . esc_html(Format::price($value, floor($value) == $value ? 0 : 2)) . '/m²'
                    : wp_kses_post(self::NONE);
                break;

            case 'bexp_assigned':
                echo wp_kses(self::assigned($post_id, get_post_type($post_id) === PostTypes::STANDARD ? 'bexp_standards' : 'bexp_sellers'), \Bexp\Html::allowed());
                break;

            case 'bexp_outline':
                if (Outlines::has_outline($post_id)) {
                    echo '<span class="dashicons dashicons-yes-alt" style="color:#00a32a" title="' . esc_attr__('Outline is drawn.', 'building-explorer') . '"></span>';
                    break;
                }
                // Drawn on the plan of the item above (a unit on its floor, a floor on its building) – open it with this one selected.
                $parent = (int) wp_get_post_parent_id($post_id);
                echo wp_kses($parent
                    ? '<a class="bexp-list-missing" href="' . esc_url(Setup::fix_url($parent, 'outlines', $post_id)) . '" title="' . esc_attr__('Not marked on the plan yet – click to draw the outline.', 'building-explorer') . '">' . esc_html__('missing', 'building-explorer') . '</a>'
                    : '<span class="bexp-list-missing">' . esc_html__('missing', 'building-explorer') . '</span>', \Bexp\Html::allowed());
                break;
        }
    }

    /** Elementor and other page builders keep the page outside the normal content – a plan placed there is not found. */
    private static function embeds_note(): string
    {
        return __('Found in pages and posts with the Building Explorer block or shortcode. A plan placed with Elementor or another page builder (or a plugin that stores the page its own way) may not show here – it still works on the site.', 'building-explorer');
    }

    /** Column heading with an info icon: the note in a CSS bubble on hover / focus (a title tooltip showed late or never). */
    private static function embeds_heading(): string
    {
        return esc_html__('Embedded on', 'building-explorer') . ' <span class="bexp-list-info" tabindex="0" data-bexp-hint="' . esc_attr(self::embeds_note()) . '" aria-label="' . esc_attr(self::embeds_note()) . '"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span></span>';
    }

    /**
     * Where a salesperson / finish option is assigned (meta bexp_sellers / bexp_standards of estates, buildings, units):
     * each estate / building (and up to 3 units) as a link to its edit screen that scrolls to the field and highlights it;
     * more units are counted. One query per list (the map is kept for the request).
     */
    private static function assigned(int $id, string $meta): string
    {
        static $maps = array();
        if (!isset($maps[$meta])) {
            $maps[$meta] = array();
            $posts = get_posts(array(
                'post_type'      => array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::UNIT),
                'post_status'    => array('publish', 'draft', 'pending', 'private'),
                'posts_per_page' => -1,
                'meta_key'       => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one query per list screen
                'no_found_rows'  => true,
            ));
            foreach ($posts as $post) {
                foreach (array_filter(array_map('absint', (array) get_post_meta($post->ID, $meta, true))) as $item) {
                    $maps[$meta][$item][] = $post;
                }
            }
        }
        $places = $maps[$meta][$id] ?? array();
        if (!$places) {
            return '<span class="bexp-list-none">' . esc_html__('not assigned', 'building-explorer') . '</span>';
        }
        $flash = $meta === 'bexp_standards' ? 'standards' : 'sellers';
        $link  = function (\WP_Post $post) use ($flash) {
            return '<a href="' . esc_url(Setup::fix_url($post->ID, $flash)) . '">' . esc_html(get_the_title($post)) . '</a>';
        };
        $units = array_values(array_filter($places, function ($post) { return $post->post_type === PostTypes::UNIT; }));
        $names = array_map($link, array_filter($places, function ($post) { return $post->post_type !== PostTypes::UNIT; }));
        if (count($units) <= 3) {
            $names = array_merge($names, array_map($link, $units));
            $units = 0;
        } else {
            $units = count($units);
        }
        if ($units) {
            /* translators: %d: number of units */
            $names[] = esc_html(sprintf(_n('%d unit', '%d units', $units, 'building-explorer'), $units));
        }
        return implode(', ', $names);
    }

    public function sortable(array $columns): array
    {
        foreach (self::SORTABLE as $column => $meta_key) {
            $columns[$column] = $column;
        }
        return $columns;
    }

    public function filters(string $post_type): void
    {
        if ($post_type !== PostTypes::UNIT) {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- list filters (GET, read only)
        $status = isset($_GET['bexp_filter_status']) ? sanitize_key(wp_unslash($_GET['bexp_filter_status'])) : '';
        $type   = isset($_GET['bexp_filter_type']) ? sanitize_key(wp_unslash($_GET['bexp_filter_type'])) : '';
        // phpcs:enable
        ?>
        <select name="bexp_filter_status">
            <option value=""><?php echo esc_html__('All statuses', 'building-explorer'); ?></option>
            <?php foreach (Statuses::options() as $key => $label) : ?>
                <option value="<?php echo esc_attr($key); ?>" <?php selected($status, $key); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select>
        <select name="bexp_filter_type">
            <option value=""><?php echo esc_html__('All types', 'building-explorer'); ?></option>
            <?php foreach (UnitTypes::options() as $key => $label) : ?>
                <option value="<?php echo esc_attr($key); ?>" <?php selected($type, $key); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    public function query(\WP_Query $query): void
    {
        if (!is_admin() || !$query->is_main_query() || !in_array($query->get('post_type'), PostTypes::all(), true)) {
            return;
        }

        // Search by unit ID: exact match -> show that unit.
        $search = (string) $query->get('s');
        if ($search !== '' && $query->get('post_type') === PostTypes::UNIT && ($unit_id = UnitData::by_external_id($search))) {
            $query->set('s', '');
            $query->set('post__in', array($unit_id));
        }

        $orderby = $query->get('orderby');
        if (is_string($orderby) && isset(self::SORTABLE[$orderby])) {
            $query->set('meta_key', self::SORTABLE[$orderby]);
            $query->set('orderby', 'meta_value_num');
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $meta_query = array();
        if (!empty($_GET['bexp_filter_status'])) {
            $status = sanitize_key(wp_unslash($_GET['bexp_filter_status']));
            // A unit without a saved status is treated as the default one.
            $meta_query[] = $status === Statuses::DEFAULT
                ? array('relation' => 'OR', array('key' => 'bexp_status', 'value' => $status), array('key' => 'bexp_status', 'compare' => 'NOT EXISTS'))
                : array('key' => 'bexp_status', 'value' => $status);
        }
        if (!empty($_GET['bexp_filter_type'])) {
            $type = sanitize_key(wp_unslash($_GET['bexp_filter_type']));
            $meta_query[] = $type === UnitTypes::DEFAULT
                ? array('relation' => 'OR', array('key' => 'bexp_unit_type', 'value' => $type), array('key' => 'bexp_unit_type', 'compare' => 'NOT EXISTS'))
                : array('key' => 'bexp_unit_type', 'value' => $type);
        }
        // phpcs:enable

        if ($meta_query) {
            $query->set('meta_query', array_merge(array('relation' => 'AND'), $meta_query));
        }
    }
}
