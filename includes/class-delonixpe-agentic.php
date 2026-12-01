<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Agent-readiness: what AI agents and the Lighthouse "Agentic browsing" audits
 * look for on a site that never set any of it up.
 *
 * - /llms.txt generated from the site's own pages, shop and blog taxonomies.
 * - /.well-known/ard.json published only when something registers a real agent
 *   resource through the delonixpe_ard_entries filter; otherwise a fast 404 so
 *   the audit reads "not applicable" instead of timing out on a themed 404 page.
 * - A small script that repairs the accessibility tree agents navigate by:
 *   links and buttons without a name, dialogs without a name, and list roles
 *   that contain no list items.
 */
class DELONIXPE_Agentic {
    const LLMS_TRANSIENT = 'delonixpe_llms_txt';

    public static function boot() {
        add_action( 'template_redirect', array( __CLASS__, 'serve_machine_paths' ), -10000 );
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_accessibility_repair' ), 20 );
        foreach ( array( 'save_post', 'deleted_post', 'created_term', 'edited_term', 'delete_term', 'update_option_blogname', 'update_option_blogdescription' ) as $hook ) {
            add_action( $hook, array( __CLASS__, 'flush_llms_txt' ) );
        }
    }

    public static function flush_llms_txt() {
        delete_transient( self::LLMS_TRANSIENT );
    }

    /** Request path relative to the WordPress home, without query string, e.g. "llms.txt". */
    private static function request_path() {
        $uri  = delonixpe_request_uri( '' );
        $path = (string) wp_parse_url( $uri, PHP_URL_PATH );
        $home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
        if ( '' !== $home && 0 === strpos( $path, $home ) ) {
            $path = substr( $path, strlen( $home ) );
        }
        return ltrim( rawurldecode( $path ), '/' );
    }

    public static function serve_machine_paths() {
        if ( ! is_404() ) {
            return;
        }
        $path = self::request_path();

        if ( 'llms.txt' === $path && DELONIXPE_Settings::get( 'agent_llms_txt' ) && self::llms_txt_allowed() ) {
            $body = self::llms_txt();
            if ( '' !== $body ) {
                self::send( 200, 'text/markdown; charset=utf-8', $body );
            }
        }

        if ( '.well-known/ard.json' === $path && DELONIXPE_Settings::get( 'agent_ard' ) ) {
            $manifest = self::ard_manifest();
            if ( $manifest ) {
                self::send( 200, 'application/json; charset=utf-8', $manifest );
            }
        }

        // Machine-readable addresses (llms.txt, /.well-known/*, *.txt, *.json) that do
        // not exist get a plain 404. Rendering the theme's 404 page for them costs
        // seconds, long enough for crawlers and Lighthouse to time out.
        if ( DELONIXPE_Settings::get( 'agent_fast_404' ) && preg_match( '#^(?:\.well-known/.+|[^/]+\.(?:txt|json|md))$#i', $path ) ) {
            self::send( 404, 'text/plain; charset=utf-8', "Not Found\n", false );
        }
    }

    private static function send( $status, $type, $body, $cacheable = true ) {
        status_header( $status );
        header( 'Content-Type: ' . $type );
        // Plain text and JSON: never sniffed as HTML.
        header( 'X-Content-Type-Options: nosniff' );
        header( 'X-Robots-Tag: noindex' );
        header( 'Cache-Control: ' . ( $cacheable ? 'public, max-age=3600' : 'public, max-age=600' ) );
        if ( is_array( $body ) ) {
            echo wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
        } else {
            echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/plain or text/markdown, tags stripped in md(); HTML entities would corrupt it.
        }
        exit;
    }

    /**
     * A site that asked search engines to stay away gets no llms.txt either, and
     * an SEO plugin that already serves one keeps that job.
     */
    private static function llms_txt_allowed() {
        if ( ! get_option( 'blog_public' ) ) {
            return false;
        }
        return (bool) apply_filters( 'delonixpe_serve_llms_txt', true );
    }

    public static function llms_txt() {
        $cached = get_transient( self::LLMS_TRANSIENT );
        if ( is_string( $cached ) && '' !== $cached ) {
            return $cached;
        }
        $body = self::build_llms_txt();
        set_transient( self::LLMS_TRANSIENT, $body, 12 * HOUR_IN_SECONDS );
        return $body;
    }

    private static function md( $text ) {
        $text = wp_strip_all_tags( html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ) );
        $text = trim( preg_replace( '/\s+/u', ' ', $text ) );
        return str_replace( array( '[', ']' ), array( '(', ')' ), $text );
    }

    private static function link_line( $title, $url, $note = '' ) {
        $title = self::md( $title );
        if ( '' === $title || ! $url ) {
            return '';
        }
        $note = self::md( $note );
        if ( strlen( $note ) > 160 ) {
            $note = rtrim( mb_substr( $note, 0, 157 ) ) . '...';
        }
        return '- [' . $title . '](' . esc_url_raw( $url ) . ')' . ( '' !== $note ? ': ' . $note : '' );
    }

    private static function build_llms_txt() {
        $name = self::md( get_bloginfo( 'name' ) );
        if ( '' === $name ) {
            $name = (string) wp_parse_url( home_url(), PHP_URL_HOST );
        }
        $lines   = array( '# ' . $name, '' );
        $summary = self::md( get_bloginfo( 'description' ) );
        if ( '' !== $summary ) {
            $lines[] = '> ' . $summary;
            $lines[] = '';
        }
        $lines[] = sprintf( 'Website: %s', esc_url_raw( home_url( '/' ) ) );
        $lines[] = sprintf( 'Language: %s', get_bloginfo( 'language' ) );
        $lines[] = '';

        $sections = array();

        // Pages: the front page and the most important published pages.
        $pages   = array();
        $front   = (int) get_option( 'page_on_front' );
        $exclude = array();
        foreach ( array( 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id', 'wp_page_for_privacy_policy' ) as $option ) {
            $exclude[] = (int) get_option( $option );
        }
        $pages[] = self::link_line( __( 'Home', 'delonix-performance-engine' ), home_url( '/' ), $summary );
        $page_posts = get_posts( array(
            'post_type'      => 'page',
            'post_status'    => 'publish',
            'posts_per_page' => 25,
            'orderby'        => array( 'menu_order' => 'ASC', 'date' => 'DESC' ),
            'has_password'   => false,
            'exclude'        => array_filter( array_merge( array( $front ), $exclude ) ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- at most a few ids on a 25-page list, generated once per llms.txt request.
            'no_found_rows'  => true,
        ) );
        foreach ( $page_posts as $page ) {
            $pages[] = self::link_line( get_the_title( $page ), get_permalink( $page ), get_the_excerpt( $page ) );
        }
        $sections[ __( 'Pages', 'delonix-performance-engine' ) ] = $pages;

        if ( taxonomy_exists( 'product_cat' ) ) {
            $items = array();
            if ( function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'shop' ) > 0 ) {
                $items[] = self::link_line( __( 'Shop', 'delonix-performance-engine' ), get_permalink( wc_get_page_id( 'shop' ) ) );
            }
            $terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => true, 'orderby' => 'count', 'order' => 'DESC', 'number' => 30 ) );
            foreach ( is_array( $terms ) ? $terms : array() as $term ) {
                $link = get_term_link( $term );
                if ( ! is_wp_error( $link ) ) {
                    $items[] = self::link_line( $term->name, $link, $term->description );
                }
            }
            $sections[ __( 'Product categories', 'delonix-performance-engine' ) ] = $items;
        }

        $terms = get_terms( array( 'taxonomy' => 'category', 'hide_empty' => true, 'orderby' => 'count', 'order' => 'DESC', 'number' => 15 ) );
        $items = array();
        foreach ( is_array( $terms ) ? $terms : array() as $term ) {
            $link = get_term_link( $term );
            if ( ! is_wp_error( $link ) ) {
                $items[] = self::link_line( $term->name, $link, $term->description );
            }
        }
        $sections[ __( 'Blog', 'delonix-performance-engine' ) ] = $items;

        $optional = array();
        $sitemap  = self::sitemap_url();
        if ( $sitemap ) {
            $optional[] = self::link_line( __( 'Sitemap', 'delonix-performance-engine' ), $sitemap, __( 'Complete list of public URLs', 'delonix-performance-engine' ) );
        }
        $privacy = (int) get_option( 'wp_page_for_privacy_policy' );
        if ( $privacy && 'publish' === get_post_status( $privacy ) ) {
            $optional[] = self::link_line( get_the_title( $privacy ), get_permalink( $privacy ) );
        }
        $sections['Optional'] = $optional;

        $sections = (array) apply_filters( 'delonixpe_llms_txt_sections', $sections );
        foreach ( $sections as $heading => $items ) {
            $items = array_values( array_filter( (array) $items ) );
            if ( ! $items ) {
                continue;
            }
            $lines[] = '## ' . self::md( $heading );
            $lines[] = '';
            foreach ( $items as $item ) {
                $lines[] = $item;
            }
            $lines[] = '';
        }
        return (string) apply_filters( 'delonixpe_llms_txt', implode( "\n", $lines ) );
    }

    private static function sitemap_url() {
        if ( defined( 'WPSEO_VERSION' ) || class_exists( 'RankMath' ) ) {
            return home_url( '/sitemap_index.xml' );
        }
        if ( function_exists( 'wp_sitemaps_get_server' ) && apply_filters( 'wp_sitemaps_enabled', (bool) get_option( 'blog_public' ) ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core/WPML filter, not ours.
            return home_url( '/wp-sitemap.xml' );
        }
        return '';
    }

    /**
     * An ARD manifest only means something when it lists a real agent resource
     * (an MCP server card, A2A agent card, skills bundle...). Plugins that expose
     * one add it here; entries that fail the required-field checks are dropped so
     * the published manifest always validates.
     */
    public static function ard_manifest() {
        $entries = array();
        foreach ( (array) apply_filters( 'delonixpe_ard_entries', array() ) as $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }
            $has_url  = isset( $entry['url'] ) && is_string( $entry['url'] ) && '' !== $entry['url'];
            $has_data = isset( $entry['data'] );
            if ( empty( $entry['identifier'] ) || 0 !== strpos( (string) $entry['identifier'], 'urn:air:' ) ) {
                continue;
            }
            if ( empty( $entry['displayName'] ) || empty( $entry['type'] ) || $has_url === $has_data ) {
                continue;
            }
            foreach ( array( 'representativeQueries', 'capabilities', 'tags' ) as $list ) {
                if ( isset( $entry[ $list ] ) ) {
                    $entry[ $list ] = array_values( array_map( 'strval', (array) $entry[ $list ] ) );
                }
            }
            $entries[] = $entry;
        }
        return $entries ? array( 'entries' => $entries ) : null;
    }

    public static function enqueue_accessibility_repair() {
        if ( is_admin() || ! DELONIXPE_Settings::get( 'agent_accessibility' ) ) {
            return;
        }
        wp_enqueue_script( 'delonixpe-agent-a11y', DELONIXPE_URL . 'assets/agent-a11y.js', array(), DELONIXPE_VERSION, delonixpe_script_args() );
        wp_localize_script( 'delonixpe-agent-a11y', 'delonixpeA11y', array(
            'search' => __( 'Search', 'delonix-performance-engine' ),
            'cart'   => __( 'Cart', 'delonix-performance-engine' ),
            'menu'   => __( 'Menu', 'delonix-performance-engine' ),
            'close'  => __( 'Close', 'delonix-performance-engine' ),
            'next'   => __( 'Next', 'delonix-performance-engine' ),
            'prev'   => __( 'Previous', 'delonix-performance-engine' ),
            'home'   => __( 'Home', 'delonix-performance-engine' ),
            'dialog' => __( 'Dialog', 'delonix-performance-engine' ),
            'host'   => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
        ) );
    }
}
