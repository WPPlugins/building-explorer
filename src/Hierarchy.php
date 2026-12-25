<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Parent/child relations between the types (post_parent) + saving the parent from the meta box.
 *
 * - Cascading trash (since 2026-12-04): an estate / building / floor moved to the trash takes its children with it
 *   (meta _bexp_trashed_with = parent ID). Restoring the parent restores only those, with their previous status
 *   (wp_untrash_post_status); deleting it permanently deletes them (no orphans). Children trashed earlier on their own stay
 *   in the trash; the same bulk action = $trashed_now. Warnings with counts: Admin\TrashWarning. Test: tools/test-trash.php.
 * - is_live() / reset_live(): an item is live only when it and all its ancestors are published (a draft hides the subtree);
 *   hidden_unit_ids() = units hidden that way.
 * - children(), ancestors(), location_label() ("Building A › Floor 2"), parent_options() (select in the meta box).
 */
final class Hierarchy
{
    const FIELD = 'bexp_parent';
    /** Child moved to the trash together with its parent (value = parent ID) – restored / deleted together with it. */
    const TRASHED_WITH = '_bexp_trashed_with';
    /** Types whose children follow them to the trash (units have no children). */
    const CONTAINERS = array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::FLOOR);
    /** Statuses of children that are moved to the trash with the parent. */
    const LIVE = array('publish', 'draft', 'pending', 'private', 'future');

    /** @var int[] items moved to the trash in this request (bulk action: a floor trashed just before its building) */
    private static $trashed_now = array();
    /** @var int nesting of the cascade – counters are invalidated once, at the end */
    private static $depth = 0;

    /** @var array<int,bool> memo of is_live() for the request */
    private static $live = array();

    public function hooks(): void
    {
        // The memo of is_live() must follow every change of a status or of the parent within the request (tests, cascades).
        add_action('transition_post_status', array(self::class, 'reset_live'));
        add_action('save_post', array(self::class, 'reset_live'));
        add_filter('wp_insert_post_data', array($this, 'save_parent'), 10, 2);
        add_action('trashed_post', array($this, 'trash_children'));
        add_action('untrashed_post', array($this, 'untrash_children'));
        add_filter('wp_untrash_post_status', array($this, 'untrash_status'), 10, 3);
        add_action('before_delete_post', array($this, 'delete_children'), 5);
        add_action('before_delete_post', array($this, 'detach_children'));
        add_action('admin_notices', array($this, 'rejected_notice'));
    }

    /**
     * Sets post_parent from the meta box field (without save_post recursion).
     */
    /**
     * Whether the current request is the edit form of THIS post (nonce + post_ID).
     * Protects against saving form fields to other posts created in the same request
     * (e.g. floors generated from the building screen).
     */
    public static function is_form_request(int $post_id): bool
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified below
        if ($post_id <= 0 || !isset($_POST['bexp_meta_nonce'], $_POST['post_ID']) || (int) $_POST['post_ID'] !== $post_id) {
            return false;
        }
        // phpcs:enable
        return (bool) wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bexp_meta_nonce'])), 'bexp_save_meta');
    }

    /**
     * Parent to show in the form: the saved one or – for a new post – from the ?bexp_parent= link
     * (e.g. "Add a unit on this floor" from the outline editor).
     */
    public static function current_parent(\WP_Post $post): int
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- only the initial selection in the form
        if ($post->post_status === 'auto-draft' && !$post->post_parent && isset($_GET[self::FIELD])) {
            $parent_id = absint($_GET[self::FIELD]);
            // phpcs:enable
            if (in_array(get_post_type($parent_id), PostTypes::parent_types($post->post_type), true)) {
                return $parent_id;
            }
        }
        return (int) $post->post_parent;
    }

    public function save_parent(array $data, array $postarr): array
    {
        if (!in_array($data['post_type'], PostTypes::all(), true) || !isset($_POST[self::FIELD])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in Hierarchy::is_form_request()
            return $data;
        }
        if (!self::is_form_request((int) ($postarr['ID'] ?? 0))) {
            return $data;
        }

        $parent_id = absint($_POST[self::FIELD]); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in Hierarchy::is_form_request()
        $allowed   = PostTypes::parent_types($data['post_type']);

        // A unit in a building with floors must have a storey – an assignment to the building itself is rejected (the previous parent stays).
        if ($parent_id && $data['post_type'] === PostTypes::UNIT && !Levels::unit_parent_allowed($parent_id)) {
            set_transient('bexp_parent_rejected_' . get_current_user_id(), get_the_title($parent_id), 60);
            return $data;
        }

        if ($parent_id === 0 || in_array(get_post_type($parent_id), $allowed, true)) {
            $data['post_parent'] = $parent_id;
        }

        return $data;
    }

    /**
     * Message after a rejected assignment of a unit to a building with floors.
     */
    public function rejected_notice(): void
    {
        $key      = 'bexp_parent_rejected_' . get_current_user_id();
        $building = get_transient($key);
        if ($building === false) {
            return;
        }
        delete_transient($key);
        ?>
        <div class="notice notice-error is-dismissible"><p>
            <?php
            /* translators: %s: building name */
            printf(esc_html__('“%s” has floors, so a unit cannot be assigned to the building itself – select a floor (level), e.g. the ground floor for outdoor parking spaces. The previous assignment was kept.', 'building-explorer'), esc_html($building));
            ?>
        </p></div>
        <?php
    }

    /**
     * After an item is permanently deleted its children lose the parent (instead of pointing to a missing post).
     */
    public function detach_children(int $post_id): void
    {
        if (!in_array(get_post_type($post_id), PostTypes::all(), true)) {
            return;
        }
        // "any" in WP skips the trash – children in the trash must not point to a missing post either.
        foreach (self::children($post_id, array('fields' => 'ids', 'post_status' => array_merge(self::LIVE, array('trash')))) as $child_id) {
            wp_update_post(array('ID' => $child_id, 'post_parent' => 0));
        }
    }

    /**
     * Moving an estate / building / floor to the trash moves its children there too (marked with TRASHED_WITH),
     * so they do not stay published under a parent nobody can see. Recursive through the same hook.
     */
    public function trash_children(int $post_id): void
    {
        if (!in_array(get_post_type($post_id), PostTypes::all(), true)) {
            return;
        }
        self::$trashed_now[] = $post_id;
        if (!in_array(get_post_type($post_id), self::CONTAINERS, true)) {
            return;
        }
        self::cascade(function () use ($post_id) {
            foreach (self::children($post_id, array('fields' => 'ids', 'post_status' => array_merge(self::LIVE, array('trash')))) as $child_id) {
                if (get_post_status($child_id) === 'trash') {
                    // Trashed a moment ago in the same bulk action (before its parent) – belongs to the parent now.
                    if (in_array($child_id, self::$trashed_now, true)) {
                        update_post_meta($child_id, self::TRASHED_WITH, $post_id);
                    }
                    continue;
                }
                update_post_meta($child_id, self::TRASHED_WITH, $post_id);
                wp_trash_post($child_id);
            }
        });
    }

    /**
     * Restoring the parent restores the children trashed together with it. Children trashed on their own earlier stay in the trash.
     */
    public function untrash_children(int $post_id): void
    {
        if (!in_array(get_post_type($post_id), PostTypes::all(), true)) {
            return;
        }
        delete_post_meta($post_id, self::TRASHED_WITH);
        self::cascade(function () use ($post_id) {
            foreach (self::trashed_with($post_id) as $child_id) {
                wp_untrash_post($child_id);
            }
        });
    }

    /**
     * Restored plugin items get their previous status back (WordPress 5.6+ restores everything as a draft – a restored building would hide all its units).
     */
    public function untrash_status(string $new_status, int $post_id, string $previous_status): string
    {
        return $previous_status !== '' && in_array(get_post_type($post_id), PostTypes::all(), true) ? $previous_status : $new_status;
    }

    /**
     * Permanently deleting a parent from the trash also deletes the children trashed together with it (no orphans left behind).
     */
    public function delete_children(int $post_id): void
    {
        if (!in_array(get_post_type($post_id), self::CONTAINERS, true)) {
            return;
        }
        self::cascade(function () use ($post_id) {
            foreach (self::trashed_with($post_id) as $child_id) {
                wp_delete_post($child_id, true);
            }
        });
    }

    /**
     * Children in the trash moved there together with the given parent.
     *
     * @return int[]
     */
    public static function trashed_with(int $parent_id): array
    {
        return array_map('intval', self::children($parent_id, array(
            'fields'      => 'ids',
            'post_status' => 'trash',
            'meta_key'    => self::TRASHED_WITH, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- children of one parent only
            'meta_value'  => $parent_id,       // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
        )));
    }

    /**
     * Everything below an item, by type (for the warnings). $trashed = only what was trashed together with it.
     *
     * @return array<string, int> post type => count
     */
    public static function descendant_counts(int $post_id, bool $trashed = false): array
    {
        $counts = array();
        $level  = array($post_id);
        for ($depth = 0; $level && $depth < 4; $depth++) {
            $args = array(
                'post_type'      => PostTypes::all(),
                'post_parent__in' => $level,
                'post_status'    => $trashed ? 'trash' : self::LIVE,
                'posts_per_page' => -1,
                'no_found_rows'  => true,
            );
            if ($trashed) {
                $args['meta_key'] = self::TRASHED_WITH; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- warning for one item
            }
            $posts = get_posts($args);
            $level = array();
            foreach ($posts as $post) {
                $counts[$post->post_type] = ($counts[$post->post_type] ?? 0) + 1;
                $level[] = $post->ID;
            }
        }
        return $counts;
    }

    /** Runs a cascade step; availability counters are invalidated once, after the outermost step. */
    private static function cascade(callable $step): void
    {
        if (self::$depth++ === 0) {
            Availability::pause(true);
        }
        try {
            $step();
        } finally {
            if (--self::$depth === 0) {
                Availability::pause(false);
            }
        }
    }

    public static function reset_live(): void
    {
        self::$live = array();
    }

    /**
     * Whether an item is really on the site: it is published AND so is every item above it (estate › building › floor).
     * A draft building hides its floors and units – whatever their own status is – until the building is published.
     * This is the one place that decides it; every public place (plan, list, unit page, REST, search, sitemap) asks it.
     */
    public static function is_live(int $post_id): bool
    {
        if (isset(self::$live[$post_id])) {
            return self::$live[$post_id];
        }
        $post  = get_post($post_id);
        $ok    = $post && $post->post_status === 'publish';
        $guard = 0;
        while ($ok && $post->post_parent && $guard++ < 6) {
            $post = get_post($post->post_parent);
            $ok   = $post && $post->post_status === 'publish';
        }
        return self::$live[$post_id] = (bool) $ok;
    }

    /**
     * Published units hidden only because an item above them is not published (draft, pending, private, future, trash) –
     * to leave out of the sitemap and the site search.
     *
     * @return int[]
     */
    public static function hidden_unit_ids(): array
    {
        $level = get_posts(array(
            'post_type'      => array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::FLOOR),
            'post_status'    => array('draft', 'pending', 'private', 'future', 'trash'),
            'fields'         => 'ids',
            'posts_per_page' => -1,
            'no_found_rows'  => true,
        ));
        $units = array();
        for ($depth = 0; $level && $depth < 4; $depth++) {
            $children = get_posts(array(
                'post_type'       => PostTypes::all(),
                'post_parent__in' => $level,
                'post_status'     => 'publish',
                'posts_per_page'  => -1,
                'no_found_rows'   => true,
            ));
            $level = array();
            foreach ($children as $child) {
                if ($child->post_type === PostTypes::UNIT) {
                    $units[] = (int) $child->ID;
                } else {
                    $level[] = $child->ID;
                }
            }
        }
        return $units;
    }

    /**
     * Direct children of an item (all plugin types).
     */
    public static function children(int $parent_id, array $args = array()): array
    {
        return get_posts(array_merge(array(
            'post_type'      => PostTypes::all(),
            'post_parent'    => $parent_id,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => 'menu_order title',
            'order'          => 'ASC',
            'no_found_rows'  => true,
        ), $args));
    }

    /**
     * Chain of ancestors from the top level (without the item itself).
     *
     * @return \WP_Post[]
     */
    public static function ancestors(int $post_id): array
    {
        $chain = array();
        $post  = get_post($post_id);
        $guard = 0;

        while ($post && $post->post_parent && $guard++ < 5) {
            $post = get_post($post->post_parent);
            if (!$post || !in_array($post->post_type, PostTypes::all(), true)) {
                break;
            }
            array_unshift($chain, $post);
        }

        return $chain;
    }

    /**
     * E.g. "Building A › Floor 2".
     */
    public static function location_label(int $post_id): string
    {
        $titles = array_map(function ($post) {
            return get_the_title($post);
        }, self::ancestors($post_id));

        return implode(' › ', $titles);
    }

    /**
     * List of possible parents for a select: [ID => label], grouped by building for floors.
     *
     * @return array<string, array<int, string>> group => [ID => label]
     */
    public static function parent_options(string $post_type, int $exclude_id = 0): array
    {
        $groups = array();

        foreach (PostTypes::parent_types($post_type) as $parent_type) {
            $posts = get_posts(array(
                'post_type'      => $parent_type,
                'post_status'    => array('publish', 'draft', 'pending', 'private', 'future'),
                'posts_per_page' => -1,
                'orderby'        => 'title',
                'order'          => 'ASC',
                'exclude'        => $exclude_id ? array($exclude_id) : array(),
                'no_found_rows'  => true,
            ));

            if ($parent_type === PostTypes::FLOOR) {
                usort($posts, function ($a, $b) {
                    return (int) get_post_meta($b->ID, 'bexp_level', true) <=> (int) get_post_meta($a->ID, 'bexp_level', true);
                });
            }

            $type_object = get_post_type_object($parent_type);
            foreach ($posts as $post) {
                $location = self::location_label($post->ID);
                $group    = $location !== '' ? $location : $type_object->labels->name;
                $groups[$group][$post->ID] = get_the_title($post) . ($post->post_status !== 'publish' ? ' (' . __('draft', 'building-explorer') . ')' : '');
            }
        }

        ksort($groups);
        return $groups;
    }
}
