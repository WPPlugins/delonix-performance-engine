<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Decides which cached pages a content change removes.
 *
 * A change to a post removes exactly the pages that show it: the post itself
 * (every pagination page, every device), its parent, the archives of its terms,
 * its post-type, author and date archives, the home/blog page and any URLs the
 * administrator listed under "always purge". Nothing else is touched -- not the
 * other posts in the same category, and not the rest of the site.
 *
 * Tag vocabulary written by DELONIXPE_Page_Cache::current_tags():
 *   post:<id>          a single post/page/CPT entry
 *   term:<id>          a single entry that displays this term (only a term rename touches it)
 *   termarchive:<id>   an archive page of this term (every page of it)
 *   archive:<type>     a post-type archive (the WooCommerce shop for products)
 *   author:<id>        an author archive
 *   home               the front page and the blog page
 */
class DELONIXPE_Invalidator {
    /**
     * Listing pages (home, shop, categories, author and date archives) only show a
     * post among many, so a post edit marks them stale instead of deleting them:
     * visitors keep the previous copy while one request rebuilds it. On a store
     * whose products change all day, deleting the home page made a visitor wait for
     * a full render after every product save. The window covers that rebuild on a
     * slow server; the post's own page is still removed outright.
     */
    const LISTING_STALE_WINDOW = 3600;

    private $store;
    /** Posts already invalidated in this request: save_post and transition_post_status both fire for one save. */
    private $handled = array();
    /** Permalink paths captured before an update, so a changed slug also removes the old URL. */
    private $old_paths = array();
    /** Term name/slug captured before an edit. */
    private $old_terms = array();
    /**
     * Previous/next post ids captured before an update, while the post is still
     * published. When a post is unpublished or trashed it no longer has neighbours
     * to look up afterwards, but its old neighbours still link to it.
     */
    private $old_adjacent = array();

    public function __construct(DELONIXPE_Cache_Store $store) { $this->store = $store; }

    public function boot() {
        add_action('pre_post_update', array($this, 'remember_post'), 10, 1);
        add_action('save_post', array($this, 'post_changed'), 20, 3);
        add_action('transition_post_status', array($this, 'status_changed'), 20, 3);
        add_action('before_delete_post', array($this, 'post_deleted'));
        add_action('set_object_terms', array($this, 'object_terms_changed'), 20, 6);
        add_action('edit_terms', array($this, 'remember_term'), 10, 1);
        add_action('edited_term', array($this, 'term_changed'), 20, 1);
        add_action('pre_delete_term', array($this, 'term_deleted'), 10, 1);
        add_action('switch_theme', array($this, 'expire_all'));
        add_action('customize_save_after', array($this, 'expire_all'));
        add_action('wp_update_nav_menu', array($this, 'expire_all'));
        // Elementor: header/footer/Theme Builder templates and Site Settings (the kit)
        // are elementor_library posts, which are not viewable and so are skipped by
        // post_changed(); they appear on every page. Regenerating Elementor's CSS
        // files also invalidates the asset copies referenced by cached pages.
        add_action('save_post_elementor_library', array($this, 'elementor_template_saved'), 20, 2);
        add_action('elementor/core/files/clear_cache', array($this, 'expire_all'));
        add_action('upgrader_process_complete', array($this, 'expire_all'));
        add_action('activated_plugin', array($this, 'expire_all'));
        add_action('deactivated_plugin', array($this, 'expire_all'));
        add_action('transition_comment_status', array($this, 'comment_status_changed'), 20, 3);
        add_action('wp_insert_comment', array($this, 'comment_inserted'), 20, 2);
        add_action('woocommerce_product_set_stock', array($this, 'wc_product_stock'));
        add_action('woocommerce_variation_set_stock', array($this, 'wc_product_stock'));
        add_action('woocommerce_product_set_stock_status', array($this, 'wc_stock_status'), 20, 3);
        add_action('woocommerce_variation_set_stock_status', array($this, 'wc_stock_status'), 20, 3);
        add_action('delonixpe_purge_trash', array($this->store, 'purge_trash'));
    }

    /**
     * Only content a visitor can actually land on affects cached pages. Orders,
     * menu items, changesets, global styles, revisions and every other internal
     * post type used to purge the home page and all archives on each save; on a
     * busy shop that meant every order emptied the cache under live traffic.
     */
    public static function affects_cache($post) {
        if (!($post instanceof WP_Post)) { return false; }
        if (wp_is_post_revision($post) || wp_is_post_autosave($post)) { return false; }
        if (function_exists('is_post_type_viewable') && !is_post_type_viewable($post->post_type)) { return false; }
        return true;
    }

    public function remember_post($post_id) {
        $post = get_post($post_id);
        if (!self::affects_cache($post) || 'publish' !== $post->post_status) { return; }
        $this->old_paths[(int) $post_id] = $this->post_paths($post_id);
        $this->old_adjacent[(int) $post_id] = $this->adjacent_post_ids($post);
    }

    public function post_changed($post_id, $post, $update) {
        $post = $post instanceof WP_Post ? $post : get_post($post_id);
        // A save of a draft, pending or private post changes nothing a guest sees.
        // Publishing and unpublishing go through transition_post_status instead.
        if (!self::affects_cache($post) || 'publish' !== $post->post_status) { return; }
        $this->invalidate($post);
    }

    public function status_changed($new_status, $old_status, $post) {
        if (!($post instanceof WP_Post) || $new_status === $old_status) { return; }
        if ('publish' !== $new_status && 'publish' !== $old_status) { return; }
        if (!self::affects_cache($post)) { return; }
        $this->invalidate($post);
    }

    public function post_deleted($post_id) {
        $post = get_post($post_id);
        if (!self::affects_cache($post) || 'publish' !== $post->post_status) { return; }
        $this->invalidate($post);
    }

    /**
     * Terms are saved separately from the post (the block editor sends them in a
     * second REST request), and a term the post was removed from no longer lists
     * it either. Both the old and the new terms' archives are removed.
     */
    public function object_terms_changed($object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids) {
        $post = get_post($object_id);
        if (!self::affects_cache($post) || 'publish' !== $post->post_status) { return; }
        $old = array_map('intval', (array) $old_tt_ids);
        $new = array_map('intval', (array) $tt_ids);
        sort($old);
        sort($new);
        if ($old === $new) { return; }
        foreach (array_unique(array_merge($old, $new)) as $tt_id) {
            $term = get_term_by('term_taxonomy_id', $tt_id);
            if ($term && !is_wp_error($term)) { $this->purge_term_archive((int) $term->term_id); }
        }
    }

    private function invalidate(WP_Post $post) {
        $id = (int) $post->ID;
        if (isset($this->handled[$id])) { return; }
        $this->handled[$id] = true;

        $this->store->purge_tag('post:' . $id);
        $paths = $this->post_paths($id);
        if (isset($this->old_paths[$id])) { $paths = array_merge($paths, $this->old_paths[$id]); }
        foreach (array_unique($paths) as $path) { $this->store->purge_path($path); }

        if (!empty($post->post_parent)) {
            $this->store->purge_tag('post:' . (int) $post->post_parent);
            foreach ($this->post_paths((int) $post->post_parent) as $path) { $this->store->purge_path($path); }
        }

        $home = $this->store->mark_stale_tag('home', self::LISTING_STALE_WINDOW);
        $this->store->log_purge(
            $post->post_type . ' #' . $id . ($home ? ' (home marked stale)' : ''),
            sprintf('%s "%s" (%s) via %s', $post->post_type, mb_substr(wp_strip_all_tags(isset($post->post_title) ? (string) $post->post_title : ""), 0, 50), $post->post_status, function_exists('current_filter') ? current_filter() : '')
        );
        $this->store->mark_stale_tag('archive:' . sanitize_key($post->post_type), self::LISTING_STALE_WINDOW);
        $this->invalidate_related($post);
        $this->store->mark_stale_tag('author:' . (int) $post->post_author, self::LISTING_STALE_WINDOW);
        if ('post' === $post->post_type && $post->post_date && function_exists('get_year_link')) {
            $year = (int) substr($post->post_date, 0, 4);
            $month = (int) substr($post->post_date, 5, 2);
            $day = (int) substr($post->post_date, 8, 2);
            foreach (array(get_year_link($year), get_month_link($year, $month), get_day_link($year, $month, $day)) as $link) {
                $this->store->mark_stale_path(delonixpe_normalize_path((string) wp_parse_url($link, PHP_URL_PATH)), '', self::LISTING_STALE_WINDOW);
            }
        }
        $done_terms = array();
        foreach ($this->public_taxonomies($post->post_type) as $taxonomy) {
            $terms = get_the_terms($post, $taxonomy);
            if (!is_array($terms)) { continue; }
            $hierarchical = function_exists('is_taxonomy_hierarchical') && is_taxonomy_hierarchical($taxonomy);
            foreach ($terms as $term) {
                $term_ids = array((int) $term->term_id);
                if ($hierarchical && function_exists('get_ancestors')) {
                    $term_ids = array_merge($term_ids, array_map('intval', (array) get_ancestors((int) $term->term_id, $taxonomy, 'taxonomy')));
                }
                foreach ($term_ids as $term_id) {
                    if ($term_id <= 0 || isset($done_terms[$term_id])) { continue; }
                    $done_terms[$term_id] = true;
                    $this->stale_term_archive($term_id);
                }
                if (function_exists('get_term_feed_link')) { $this->purge_link(get_term_feed_link((int) $term->term_id, $taxonomy)); }
            }
        }
        $this->purge_always_list();

        DELONIXPE_Warmer::schedule_for_post($id);
    }

    /** A post edit leaves its term archives listable while they rebuild. */
    private function stale_term_archive($term_id) {
        $this->store->mark_stale_tag('termarchive:' . (int) $term_id, self::LISTING_STALE_WINDOW);
        $link = get_term_link((int) $term_id);
        if (!is_wp_error($link) && $link) {
            $path = delonixpe_normalize_path((string) wp_parse_url($link, PHP_URL_PATH));
            $this->store->mark_stale_path($path, '', self::LISTING_STALE_WINDOW);
            $this->stale_pages($path);
        }
    }

    /**
     * What WP Rocket also clears and a bare post purge misses: the neighbours'
     * prev/next links, the posts page, the post-type archive URL, paginated
     * listings and the feeds. Listings are marked stale, never deleted.
     */
    private function invalidate_related(WP_Post $post) {
        $id = (int) $post->ID;

        // Previous/next posts show a link to this one, so their HTML really changed.
        $neighbours = isset($this->old_adjacent[$id]) ? $this->old_adjacent[$id] : array();
        if ('publish' === $post->post_status) { $neighbours = array_merge($neighbours, $this->adjacent_post_ids($post)); }
        foreach (array_unique($neighbours) as $neighbour_id) {
            if ($neighbour_id !== $id) { $this->purge_post_paths($neighbour_id); }
        }

        // Home: page 1 is covered by the 'home' tag, the pagination is not.
        if (function_exists('home_url')) {
            $this->stale_pages(delonixpe_normalize_path((string) wp_parse_url(home_url('/'), PHP_URL_PATH)));
        }

        // The posts page when the front page is a static page.
        if ('post' === $post->post_type && 'page' === get_option('show_on_front')) {
            $posts_page = (int) get_option('page_for_posts');
            if ($posts_page > 0) {
                foreach ($this->post_paths($posts_page) as $path) {
                    $this->store->mark_stale_path($path, '', self::LISTING_STALE_WINDOW);
                    $this->stale_pages($path);
                }
            }
        }

        // The post-type archive by URL, in addition to the archive:<type> tag.
        if (function_exists('get_post_type_archive_link')) {
            $link = get_post_type_archive_link($post->post_type);
            if (!is_wp_error($link) && $link) {
                $path = delonixpe_normalize_path((string) wp_parse_url($link, PHP_URL_PATH));
                $this->store->mark_stale_path($path, '', self::LISTING_STALE_WINDOW);
                $this->stale_pages($path);
            }
        }

        // Feeds (usually bypassed by the cache, so this is cheap).
        $this->purge_link(home_url('/feed/'));
        if (function_exists('get_post_comments_feed_link')) { $this->purge_link(get_post_comments_feed_link($id)); }
        if (function_exists('get_author_feed_link')) { $this->purge_link(get_author_feed_link((int) $post->post_author)); }
    }

    /** Mark /page/2/ .. /page/N/ under a listing path stale; bounded, no filesystem walk. */
    private function stale_pages($path) {
        $max = (int) apply_filters('delonixpe_invalidator_max_pages', 10, $path);
        if ($max > 100) { $max = 100; }
        $base = trailingslashit($path) . 'page/';
        for ($n = 2; $n <= $max; $n++) {
            $this->store->mark_stale_path($base . $n . '/', '', self::LISTING_STALE_WINDOW);
        }
    }

    private function purge_link($link) {
        if (is_wp_error($link) || !is_string($link) || $link === '') { return; }
        $path = delonixpe_normalize_path((string) wp_parse_url($link, PHP_URL_PATH));
        $this->store->purge_path($path);
    }

    private function public_taxonomies($post_type) {
        $out = array();
        foreach ((array) get_object_taxonomies($post_type) as $taxonomy) {
            if (function_exists('get_taxonomy')) {
                $object = get_taxonomy($taxonomy);
                if (!$object || empty($object->public)) { continue; }
            }
            $out[] = $taxonomy;
        }
        return $out;
    }

    /**
     * Ids of the previous and next post, overall and within each of the post's
     * taxonomies. get_adjacent_post() reads the global $post, so it is swapped in
     * and restored.
     */
    private function adjacent_post_ids($post) {
        if (!self::affects_cache($post) || 'publish' !== $post->post_status || !function_exists('get_adjacent_post')) { return array(); }
        $ids = array();
        $previous_global = isset($GLOBALS['post']) ? $GLOBALS['post'] : null;
        $GLOBALS['post'] = $post;
        try {
            $queries = array(array(false, ''));
            foreach ($this->public_taxonomies($post->post_type) as $taxonomy) { $queries[] = array(true, $taxonomy); }
            foreach ($queries as $query) {
                foreach (array(true, false) as $is_previous) {
                    $found = $query[0] ? get_adjacent_post(true, '', $is_previous, $query[1]) : get_adjacent_post(false, '', $is_previous);
                    if (is_object($found) && !empty($found->ID) && (int) $found->ID !== (int) $post->ID) { $ids[(int) $found->ID] = (int) $found->ID; }
                }
            }
        } finally {
            if (null === $previous_global) { unset($GLOBALS['post']); } else { $GLOBALS['post'] = $previous_global; }
        }
        return array_values($ids);
    }

    private function purge_term_archive($term_id) {
        $this->store->purge_tag('termarchive:' . (int) $term_id);
        $link = get_term_link((int) $term_id);
        if (!is_wp_error($link) && $link) {
            $this->store->purge_path(delonixpe_normalize_path((string) wp_parse_url($link, PHP_URL_PATH)));
        }
    }

    /** URLs the administrator wants removed whenever any content changes. */
    private function purge_always_list() {
        foreach ((array) DELONIXPE_Settings::get('always_purge_urls', array()) as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') { continue; }
            $path = (string) wp_parse_url($entry, PHP_URL_PATH);
            $this->store->purge_path(delonixpe_normalize_path($path === '' ? '/' : $path));
        }
    }

    public function remember_term($term_id) {
        $term = get_term((int) $term_id);
        if ($term && !is_wp_error($term)) {
            $this->old_terms[(int) $term_id] = array('name' => $term->name, 'slug' => $term->slug);
        }
    }

    /**
     * The archive is always removed. The posts showing the term are only touched
     * when its name or slug changed, since that is all a single post displays; a
     * description edit leaves them alone. They are marked stale rather than
     * deleted, because a busy term can be attached to thousands of posts.
     */
    public function term_changed($term_id) {
        $term_id = (int) $term_id;
        $this->purge_term_archive($term_id);
        $term = get_term($term_id);
        $before = isset($this->old_terms[$term_id]) ? $this->old_terms[$term_id] : null;
        if ($before && $term && !is_wp_error($term) && ($before['name'] !== $term->name || $before['slug'] !== $term->slug)) {
            $this->store->mark_stale_tag('term:' . $term_id);
        }
    }

    public function term_deleted($term_id) {
        $this->purge_term_archive((int) $term_id);
        $this->store->mark_stale_tag('term:' . (int) $term_id);
    }

    public function purge_all() { $this->store->purge_all(); DELONIXPE_Warmer::schedule_default(); }

    /**
     * Menus, the customizer, the theme and plugins change every page, but the old
     * copy is still a working page. Expiring everything lets each page rebuild on
     * its next view behind the regeneration lock, instead of a purge turning the
     * next minute of traffic into simultaneous cold renders of the whole site.
     */
    public function elementor_template_saved($post_id, $post = null) {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) { return; }
        if (!$post || 'auto-draft' === $post->post_status) { return; }
        $this->expire_all();
    }

    public function expire_all() { $this->store->expire_all(); DELONIXPE_Warmer::schedule_default(); }

    public function wc_product_stock($product) {
        if (!is_object($product) || !method_exists($product, 'get_id')) { return; }
        $id = (int) $product->get_id();
        $parent_id = method_exists($product, 'get_parent_id') ? (int) $product->get_parent_id() : 0;
        $this->wc_product_id($parent_id > 0 ? $parent_id : $id, false);
    }

    public function wc_stock_status($product_id, $status = '', $product = null) {
        $id = (int) $product_id;
        $parent_id = 0;
        if (is_object($product) && method_exists($product, 'get_parent_id')) {
            $parent_id = (int) $product->get_parent_id();
        } elseif ($id > 0 && function_exists('wp_get_post_parent_id')) {
            $parent_id = (int) wp_get_post_parent_id($id);
        }
        $this->wc_product_id($parent_id > 0 ? $parent_id : $id, true);
    }

    /**
     * A stock quantity change alters the product's own page (or parent variable
     * product page). A stock status transition (instock <-> outofstock) also affects
     * shop and category badges/visibility, so those listings are marked stale.
     */
    public function wc_product_id($product_id, $stale_listings = false) {
        $product_id = (int) $product_id;
        if ($product_id <= 0) { return; }
        $removed = $this->store->purge_tag('post:' . $product_id);
        $this->purge_post_paths($product_id);
        if ($stale_listings) {
            $this->store->mark_stale_tag('archive:product', self::LISTING_STALE_WINDOW);
            $this->store->mark_stale_tag('home', self::LISTING_STALE_WINDOW);
            foreach (array('product_cat', 'product_tag') as $taxonomy) {
                $terms = function_exists('get_the_terms') ? get_the_terms($product_id, $taxonomy) : false;
                if (!is_array($terms)) { continue; }
                foreach ($terms as $term) {
                    if (!empty($term->term_id)) {
                        $this->stale_term_archive((int) $term->term_id);
                    }
                }
            }
        }
        if ($removed || $stale_listings) { $this->store->log_purge('product #' . $product_id, 'stock change via ' . (function_exists('current_filter') ? current_filter() : '')); }
    }

    public function comment_status_changed($new_status, $old_status, $comment) {
        if ($new_status === $old_status || !is_object($comment) || empty($comment->comment_post_ID)) { return; }
        if ('approved' !== $new_status && 'approved' !== $old_status) { return; }
        $this->purge_post_paths((int) $comment->comment_post_ID);
    }

    public function comment_inserted($id, $comment) {
        if (!is_object($comment) || empty($comment->comment_post_ID) || '1' !== (string) $comment->comment_approved) { return; }
        $this->purge_post_paths((int) $comment->comment_post_ID);
    }

    /**
     * Every cached device/pagination variant of a post's own permalink, removed by
     * path in addition to the tag. purge_tag() depends on tag references written at
     * cache time; if that bookkeeping ever failed, a path purge still finds them.
     */
    private function purge_post_paths($post_id) {
        foreach ($this->post_paths($post_id) as $path) { $this->store->purge_path($path); }
    }

    private function post_paths($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) { return array(); }
        $permalink = get_permalink($post_id);
        if (!$permalink) { return array(); }
        $path = delonixpe_normalize_path((string) wp_parse_url($permalink, PHP_URL_PATH));
        $paths = array($path);
        $post = get_post($post_id);
        $page_count = ($post && !empty($post->post_content)) ? (substr_count($post->post_content, '<!--nextpage-->') + 1) : 1;
        for ($page = 2; $page <= $page_count; $page++) {
            $paths[] = trailingslashit($path) . $page . '/';
        }
        return $paths;
    }
}
