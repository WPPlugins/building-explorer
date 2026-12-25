<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Data protection: from outside it is not possible to fetch the whole unit list or anything hidden.
 *
 * - WordPress REST (/wp/v2/bexp_*) only for logged-in users who can edit the type (the block editor still works);
 *   REST search (/wp/v2/search) skips the plugin types for everyone else.
 * - Units with a non-public status ("Hidden") do not reach the WP sitemap (also Yoast SEO / Rank Math), site search or oEmbed
 *   (their page returns 404 anyway – Frontend\Templates::hide_private_units).
 * - Plugin endpoints (bexp/v1/units) return only units that can be opened (UnitData::is_openable).
 * - Prices go out only through UnitData::public_price().
 *
 * What is visible on the page is not blocked (it can be copied anyway). Test: tools/test-privacy.php.
 */
final class Privacy
{
    public function hooks(): void
    {
        add_filter('rest_pre_dispatch', array($this, 'guard_wp_rest'), 10, 3);
        add_filter('rest_post_search_query', array($this, 'rest_search'));
        add_filter('wp_sitemaps_posts_query_args', array($this, 'sitemap'), 10, 2);
        // SEO plugins with their own sitemaps (Yoast SEO, Rank Math) – the same units left out.
        add_filter('wpseo_exclude_from_sitemap_by_post_ids', array($this, 'exclude_ids'));
        add_filter('rank_math/sitemap/posts_to_exclude', array($this, 'exclude_ids'));
        add_action('pre_get_posts', array($this, 'site_search'));
        add_filter('oembed_request_post_id', array($this, 'oembed'));
    }

    /**
     * Typy wtyczki widoczne w REST WP: rest_base => typ.
     */
    private static function rest_types(): array
    {
        $types = array();
        foreach (PostTypes::all() as $type) {
            $object = get_post_type_object($type);
            if ($object && $object->show_in_rest) {
                $types[$object->rest_base ? $object->rest_base : $type] = $type;
            }
        }
        return $types;
    }

    private static function can_edit(string $type): bool
    {
        $object = get_post_type_object($type);
        return $object && current_user_can($object->cap->edit_posts);
    }

    /**
     * /wp/v2/bexp_unit (and estates, buildings, floors) – 401/403 for guests and users without edit rights.
     */
    public function guard_wp_rest($result, $server, $request)
    {
        if ($result !== null || !preg_match('#^/wp/v2/([^/]+)#', $request->get_route(), $m)) {
            return $result;
        }
        $types = self::rest_types();
        if (!isset($types[$m[1]]) || self::can_edit($types[$m[1]])) {
            return $result;
        }
        return new \WP_Error(
            'rest_forbidden',
            __('Sorry, you are not allowed to do that.', 'building-explorer'),
            array('status' => rest_authorization_required_code())
        );
    }

    /**
     * /wp/v2/search – without the plugin types for users who cannot edit them.
     */
    public function rest_search(array $args): array
    {
        $types = array_values(array_filter(self::rest_types(), function ($type) {
            return !self::can_edit($type);
        }));
        if ($types && isset($args['post_type'])) {
            $args['post_type'] = array_values(array_diff((array) $args['post_type'], $types));
            if (!$args['post_type']) {
                $args['post__in'] = array(0); // nothing to search – an empty result instead of all types
            }
        }
        return $args;
    }

    /**
     * WP sitemap: without units with a non-public status.
     */
    public function sitemap(array $args, string $post_type): array
    {
        if ($post_type === PostTypes::UNIT && ($private = UnitData::private_ids())) {
            $args['post__not_in'] = array_merge((array) ($args['post__not_in'] ?? array()), $private);
        }
        return $args;
    }

    /**
     * Yoast SEO / Rank Math sitemaps: IDs to leave out + units with a non-public status.
     */
    public function exclude_ids($ids): array
    {
        return array_values(array_unique(array_merge(array_map('intval', (array) $ids), UnitData::private_ids())));
    }

    /**
     * /wp-json/oembed/1.0/embed?url=… – a hidden unit does not reveal its title or description (404).
     */
    public function oembed($post_id)
    {
        $post_id = (int) $post_id;
        if ($post_id && get_post_type($post_id) === PostTypes::UNIT && !UnitData::is_public($post_id)) {
            return 0;
        }
        return $post_id;
    }

    /**
     * Site search: without units with a non-public status (for users who cannot edit them).
     */
    public function site_search(\WP_Query $query): void
    {
        if (is_admin() || !$query->is_main_query() || !$query->is_search() || self::can_edit(PostTypes::UNIT)) {
            return;
        }
        if ($private = UnitData::private_ids()) {
            $query->set('post__not_in', array_merge((array) $query->get('post__not_in'), $private));
        }
    }
}
