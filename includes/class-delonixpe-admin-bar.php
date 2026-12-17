<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Front-end and admin-bar purge controls: a "Delonix Cache" menu in the admin
 * bar and a "Purge cache" row action on posts and pages. Everything requires the
 * same capability as the Cache admin screen and a nonce, and never purges a URL
 * that is not on this site.
 */
class DELONIXPE_Admin_Bar {
    const CAPABILITY       = 'manage_options';
    const ACTION_PURGE_URL = 'delonixpe_purge_url';
    const ACTION_PURGE_ALL = 'delonixpe_purge_all_bar';
    const ACTION_PURGE_ANY = 'delonixpe_purge_any_url';
    const NOTICE_ARG       = 'delonixpe_purged';
    const RESULT_ARG       = 'delonixpe_purge_result';

    private $store;

    public function __construct( DELONIXPE_Cache_Store $store ) {
        $this->store = $store;
    }

    public function boot() {
        add_action( 'admin_bar_menu', array( $this, 'menu' ), 100 );
        add_action( 'admin_post_' . self::ACTION_PURGE_URL, array( $this, 'purge_url' ) );
        add_action( 'admin_post_' . self::ACTION_PURGE_ALL, array( $this, 'purge_all' ) );
        add_action( 'admin_post_' . self::ACTION_PURGE_ANY, array( $this, 'purge_any_url' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'styles' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'styles' ) );
        add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
        add_filter( 'page_row_actions', array( $this, 'row_actions' ), 10, 2 );
    }

    /**
     * @param WP_Admin_Bar $wp_admin_bar
     */
    public function menu( $wp_admin_bar ) {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            return;
        }

        $early     = $this->early_cache_active();
        $purged    = ! empty( $_GET[ self::NOTICE_ARG ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
        $result    = isset( $_GET[ self::RESULT_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::RESULT_ARG ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
        $state     = $early ? __( 'Early cache active', 'delonix-performance-engine' ) : __( 'Fallback cache active', 'delonix-performance-engine' );
        $readiness = ( ! is_admin() ) ? $this->current_page_readiness() : null;
        $wp_admin_bar->add_node( array(
            'id'    => 'delonixpe',
            'title' => '<span class="ab-icon delonixpe-ab-icon" aria-hidden="true"><svg viewBox="' . DELONIXPE_Admin::MARK_VIEWBOX . '" width="18" height="18" focusable="false">' . DELONIXPE_Admin::mark_group() . '</svg></span>'
                . '<span class="ab-label">' . esc_html__( 'Delonix Cache', 'delonix-performance-engine' ) . '</span>'
                . '<span class="delonixpe-ab-dot ' . ( $early ? 'is-on' : 'is-off' ) . '" title="' . esc_attr( $state ) . '"></span>'
                . ( $readiness ? $this->readiness_badge( $readiness ) : '' )
                . $this->result_badge( $purged, $result ),
            'href'  => admin_url( 'admin.php?page=delonix-performance-cache' ),
            'meta'  => array( 'title' => $state ),
        ) );

        // Purge group.
        $wp_admin_bar->add_group( array( 'id' => 'delonixpe-purge', 'parent' => 'delonixpe' ) );

        if ( $readiness ) {
            $wp_admin_bar->add_node( array(
                'id'     => 'delonixpe-page-readiness',
                'parent' => 'delonixpe-purge',
                'title'  => $this->readiness_summary_html( $readiness ),
                'meta'   => array( 'class' => 'delonixpe-ab-readiness-item' ),
            ) );
        }

        if ( ! is_admin() && ( is_singular() || is_archive() || is_home() || is_front_page() ) ) {
            $wp_admin_bar->add_node( array(
                'id'     => 'delonixpe-purge-page',
                'parent' => 'delonixpe-purge',
                'title'  => esc_html__( 'Purge this page', 'delonix-performance-engine' ),
                'href'   => $this->purge_url_link( $this->current_url() ),
            ) );
        }

        $edited = $this->edited_post_permalink();
        if ( '' !== $edited ) {
            $wp_admin_bar->add_node( array(
                'id'     => 'delonixpe-purge-post',
                'parent' => 'delonixpe-purge',
                'title'  => esc_html__( 'Purge this post\'s cache', 'delonix-performance-engine' ),
                'href'   => $this->purge_url_link( $edited ),
            ) );
        }

        $wp_admin_bar->add_node( array(
            'id'     => 'delonixpe-purge-any',
            'parent' => 'delonixpe-purge',
            'title'  => $this->purge_any_form(),
            'meta'   => array( 'class' => 'delonixpe-ab-form-item' ),
        ) );

        $wp_admin_bar->add_node( array(
            'id'     => 'delonixpe-purge-all',
            'parent' => 'delonixpe-purge',
            'title'  => esc_html__( 'Purge all cache', 'delonix-performance-engine' ),
            'href'   => wp_nonce_url( add_query_arg( 'action', self::ACTION_PURGE_ALL, admin_url( 'admin-post.php' ) ), self::ACTION_PURGE_ALL ),
        ) );

        $wp_admin_bar->add_node( array(
            'id'     => 'delonixpe-purge-assets',
            'parent' => 'delonixpe-purge',
            'title'  => esc_html__( 'Purge Local Edge assets', 'delonix-performance-engine' ),
            'href'   => wp_nonce_url( add_query_arg( 'action', 'delonixpe_purge_assets', admin_url( 'admin-post.php' ) ), 'delonixpe_purge_assets' ),
        ) );

        $wp_admin_bar->add_node( array(
            'id'     => 'delonixpe-warm',
            'parent' => 'delonixpe-purge',
            'title'  => esc_html__( 'Warm cache now', 'delonix-performance-engine' ),
            'href'   => wp_nonce_url( add_query_arg( 'action', 'delonixpe_warm', admin_url( 'admin-post.php' ) ), 'delonixpe_warm' ),
        ) );

        // Navigation group.
        $wp_admin_bar->add_group( array( 'id' => 'delonixpe-pages', 'parent' => 'delonixpe', 'meta' => array( 'class' => 'ab-sub-secondary' ) ) );
        $pages = array(
            'delonix-performance'          => __( 'Dashboard', 'delonix-performance-engine' ),
            'delonix-performance-cache'    => __( 'Cache workspace', 'delonix-performance-engine' ),
            'delonix-performance-settings' => __( 'Settings', 'delonix-performance-engine' ),
        );
        foreach ( $pages as $slug => $label ) {
            $wp_admin_bar->add_node( array(
                'id'     => 'delonixpe-go-' . $slug,
                'parent' => 'delonixpe-pages',
                'title'  => esc_html( $label ),
                'href'   => admin_url( 'admin.php?page=' . $slug ),
            ) );
        }
    }

    /**
     * Read this page's cache readiness in O(1) from its single .json metadata file.
     *
     * @return array{cached:bool,state:string,percent:int,complete:bool,images_ready:int,images_total:int,assets_ready:int,assets_total:int,has_detail:bool}
     */
    public function current_page_readiness( $url = null, $device = null ) {
        $empty = array(
            'cached'       => false,
            'state'        => 'miss',
            'percent'      => 0,
            'complete'     => false,
            'images_ready' => 0,
            'images_total' => 0,
            'assets_ready' => 0,
            'assets_total' => 0,
            'budget_hit'   => false,
            'has_detail'   => false,
        );
        if ( ! method_exists( $this->store, 'read_meta' ) || ! class_exists( 'DELONIXPE_Cache_Key' ) ) {
            return $empty;
        }
        $target_url = is_string( $url ) && '' !== $url ? $url : $this->current_url();
        $bucket     = is_string( $device ) && '' !== $device ? $device : delonixpe_current_device_bucket();
        $key        = DELONIXPE_Cache_Key::build_for( $target_url, $bucket );
        if ( ! $key ) { return $empty; }
        $meta = $this->store->read_meta( $key );
        if ( ! is_array( $meta ) ) { return $empty; }
        $r = isset( $meta['readiness'] ) && is_array( $meta['readiness'] ) ? $meta['readiness'] : null;
        if ( ! $r ) {
            return array(
                'cached'       => true,
                'state'        => (string) delonixpe_array_get( $meta, 'state', 'fresh' ),
                'percent'      => 100,
                'complete'     => true,
                'images_ready' => 0,
                'images_total' => 0,
                'assets_ready' => 0,
                'assets_total' => 0,
                'budget_hit'   => false,
                'has_detail'   => false,
            );
        }
        $pct = max( 0, min( 100, (int) delonixpe_array_get( $r, 'percent', 0 ) ) );
        return array(
            'cached'       => true,
            'state'        => (string) delonixpe_array_get( $meta, 'state', 'fresh' ),
            'percent'      => $pct,
            'complete'     => ! empty( $r['complete'] ) && 100 === $pct,
            'images_ready' => max( 0, (int) delonixpe_array_get( $r, 'images_ready', 0 ) ),
            'images_total' => max( 0, (int) delonixpe_array_get( $r, 'images_total', 0 ) ),
            'assets_ready' => max( 0, (int) delonixpe_array_get( $r, 'assets_ready', 0 ) ),
            'assets_total' => max( 0, (int) delonixpe_array_get( $r, 'assets_total', 0 ) ),
            'budget_hit'   => ! empty( $r['budget_hit'] ),
            'has_detail'   => true,
        );
    }

    protected function readiness_badge( $r ) {
        $pct = (int) $r['percent'];
        if ( $r['complete'] ) {
            $label = $r['has_detail']
                ? __( 'Full 100%', 'delonix-performance-engine' )
                : __( 'Cached', 'delonix-performance-engine' );
            $tip   = __( 'This page and all its images are cached.', 'delonix-performance-engine' );
            return '<span class="delonixpe-ab-pct is-full" title="' . esc_attr( $tip ) . '">' . esc_html( $label ) . '</span>';
        }
        if ( $r['cached'] && $pct > 0 ) {
            /* translators: %d: percentage of the current page cached (1-99). */
            $tip = sprintf( __( 'Page is cached (%d%%). Remaining images are finishing in the background.', 'delonix-performance-engine' ), $pct );
            return '<span class="delonixpe-ab-pct is-partial" title="' . esc_attr( $tip ) . '">' . esc_html( $pct . '%' ) . '</span>';
        }
        $tip = __( 'Not cached yet.', 'delonix-performance-engine' );
        return '<span class="delonixpe-ab-pct is-miss" title="' . esc_attr( $tip ) . '">0%</span>';
    }

    protected function readiness_summary_html( $r ) {
        $pct = (int) $r['percent'];
        if ( $r['complete'] ) {
            $headline = $r['has_detail']
                ? __( 'Fully cached (100%)', 'delonix-performance-engine' )
                : __( 'Page cached', 'delonix-performance-engine' );
            $cls = 'is-full';
        } elseif ( $r['cached'] ) {
            /* translators: %d: cache readiness percentage. */
            $headline = sprintf( __( '%d%% cached. Finishing in background.', 'delonix-performance-engine' ), $pct );
            $cls = 'is-partial';
        } else {
            $headline = __( 'Not cached yet', 'delonix-performance-engine' );
            $cls = 'is-miss';
        }
        $meta_lines = '';
        if ( $r['has_detail'] ) {
            $parts = array();
            if ( $r['images_total'] > 0 ) {
                /* translators: 1: optimized images count, 2: total images count. */
                $parts[] = sprintf( __( 'Images: %1$d / %2$d', 'delonix-performance-engine' ), $r['images_ready'], $r['images_total'] );
            }
            if ( $r['assets_total'] > 0 ) {
                /* translators: 1: cached assets count, 2: total assets count. */
                $parts[] = sprintf( __( 'Assets: %1$d / %2$d', 'delonix-performance-engine' ), $r['assets_ready'], $r['assets_total'] );
            }
            if ( $parts ) {
                $meta_lines = '<span class="delonixpe-ab-readiness-meta">' . esc_html( implode( ' · ', $parts ) ) . '</span>';
            }
        }
        $extra = (string) apply_filters( 'delonixpe_admin_bar_readiness_footer', '', $r, $this->current_url(), delonixpe_current_device_bucket() );
        return '<div class="delonixpe-ab-readiness ' . $cls . '">'
            . '<span class="delonixpe-ab-readiness-title">' . esc_html( $headline ) . '</span>'
            . '<span class="delonixpe-ab-bar"><span style="width:' . esc_attr( (string) $pct ) . '%"></span></span>'
            . $meta_lines
            . $extra
            . '</div>';
    }

    /** Admin-bar styling for the icon, status dot and inline URL form. */
    public function styles() {
        if ( ! function_exists( 'is_admin_bar_showing' ) || ! is_admin_bar_showing() || ! current_user_can( self::CAPABILITY ) ) {
            return;
        }
        $m   = '#wpadminbar #wp-admin-bar-delonixpe';
        $css = $m . '>.ab-item{display:flex!important;align-items:center;gap:7px}'
            . $m . ' .delonixpe-ab-icon{float:none!important;display:flex!important;align-items:center;justify-content:center;width:18px;height:18px;margin:0!important;padding:0!important;color:#a7aaad}'
            . $m . ' .delonixpe-ab-icon:before{content:none!important}'
            . $m . ' .delonixpe-ab-icon svg{display:block;width:18px;height:18px}'
            . $m . ':hover .delonixpe-ab-icon,' . $m . '.hover .delonixpe-ab-icon{color:#ff5a4f}'
            . $m . ' .delonixpe-ab-dot{flex:none;width:7px;height:7px;border-radius:50%;background:#f0b849}'
            . $m . ' .delonixpe-ab-dot.is-on{background:#2fbf71;box-shadow:0 0 0 2px rgba(47,191,113,.25)}'
            . $m . ' .delonixpe-ab-done{padding:0 7px;border-radius:9px;background:#2fbf71;color:#fff;font-size:11px;line-height:18px}'
            . $m . ' .delonixpe-ab-pct{padding:0 7px;border-radius:9px;font-size:11px;font-weight:600;line-height:18px;letter-spacing:.01em}'
            . $m . ' .delonixpe-ab-pct.is-full{background:rgba(47,191,113,.2);color:#5ce096}'
            . $m . ' .delonixpe-ab-pct.is-partial{background:rgba(240,184,73,.2);color:#f5c96b}'
            . $m . ' .delonixpe-ab-pct.is-miss{background:rgba(167,170,173,.18);color:#c3c4c7}'
            // Dropdown: one width, one padding rhythm.
            . $m . ' .ab-sub-wrapper{min-width:290px}'
            . $m . ' .ab-submenu{padding:6px 0}'
            . $m . ' .ab-submenu .ab-item{height:auto!important;padding:6px 14px!important;line-height:20px!important;white-space:nowrap}'
            . $m . ' #wp-admin-bar-delonixpe-page-readiness{margin:0 0 6px;padding:0 0 8px;border-bottom:1px solid #3c434a}'
            . $m . ' #wp-admin-bar-delonixpe-page-readiness>.ab-item{white-space:normal!important;cursor:default}'
            . $m . ' #wp-admin-bar-delonixpe-page-readiness:hover>.ab-item{background:none!important}'
            . '#wpadminbar .delonixpe-ab-readiness{display:flex;flex-direction:column;gap:5px}'
            . '#wpadminbar .delonixpe-ab-readiness-title{font-size:12px!important;font-weight:600;line-height:16px!important;color:#f0f0f1!important}'
            . '#wpadminbar .delonixpe-ab-readiness.is-full .delonixpe-ab-readiness-title{color:#5ce096!important}'
            . '#wpadminbar .delonixpe-ab-readiness.is-partial .delonixpe-ab-readiness-title{color:#f5c96b!important}'
            . '#wpadminbar .delonixpe-ab-bar{display:block;height:4px;border-radius:2px;background:#3c434a;overflow:hidden}'
            . '#wpadminbar .delonixpe-ab-bar>span{display:block;height:100%;background:#2fbf71;border-radius:2px}'
            . '#wpadminbar .delonixpe-ab-readiness.is-partial .delonixpe-ab-bar>span{background:#f0b849}'
            . '#wpadminbar .delonixpe-ab-readiness-meta{font-size:11px!important;line-height:15px!important;color:#a7aaad!important}'
            . $m . ' #wp-admin-bar-delonixpe-pages{border-top:1px solid #3c434a}'
            // Inline URL form.
            . $m . ' #wp-admin-bar-delonixpe-purge-any{margin:2px 0 6px;padding:0 0 8px;border-bottom:1px solid #3c434a}'
            . $m . ' #wp-admin-bar-delonixpe-purge-any>.ab-item{padding:4px 14px 0!important}'
            . $m . ' #wp-admin-bar-delonixpe-purge-any:hover>.ab-item{background:none!important}'
            . '#wpadminbar .delonixpe-ab-form{display:flex;flex-direction:column;gap:6px;margin:0;padding:0}'
            . '#wpadminbar .delonixpe-ab-form label{display:block;color:#a7aaad!important;font-size:11px!important;line-height:16px!important;text-transform:uppercase;letter-spacing:.04em}'
            . '#wpadminbar .delonixpe-ab-form span{display:flex;gap:6px;align-items:stretch}'
            . '#wpadminbar .delonixpe-ab-form input[type=text]{flex:1;box-sizing:border-box;min-width:0;height:30px!important;margin:0!important;padding:0 10px!important;border:1px solid #50575e!important;border-radius:6px!important;background:#1d2327!important;color:#f0f0f1!important;font-size:13px!important;line-height:28px!important;box-shadow:none!important;direction:ltr;text-align:left}'
            . '#wpadminbar .delonixpe-ab-form input[type=text]:focus{border-color:#ff5a4f!important;outline:0}'
            . '#wpadminbar .delonixpe-ab-form button{flex:none;box-sizing:border-box;height:30px!important;margin:0;padding:0 14px!important;border:0;border-radius:6px;background:#e3342f;color:#fff!important;font-size:13px!important;font-weight:500;line-height:30px!important;cursor:pointer}'
            . '#wpadminbar .delonixpe-ab-form button:hover{background:#c8241f}';
        if ( is_rtl() && ! is_textdomain_loaded( 'delonix-performance-engine' ) ) {
            // English copy in a right-to-left admin: keep the dropdown left-to-right
            // like the plugin screens, anchored to the right edge of its toggle.
            $css .= $m . '>.ab-item,' . $m . '>.ab-item *,' . $m . ' .ab-sub-wrapper,' . $m . ' .ab-sub-wrapper *{direction:ltr!important}'
                . $m . ' .ab-submenu .ab-item,' . $m . ' .ab-submenu .ab-item *{text-align:left!important}'
                . $m . ' .ab-sub-wrapper{right:0;left:auto}';
        }
        $css .= '#wpadminbar .delonixpe-ab-form input[type=text]{min-height:0!important;max-height:30px}'
            . '#wpadminbar .delonixpe-ab-form.is-invalid input[type=text]{border-color:#f86368!important}'
            . '#wpadminbar .delonixpe-ab-msg{display:none;color:#f86368!important;font-size:12px!important;line-height:16px!important;white-space:normal;max-width:252px}'
            . '#wpadminbar .delonixpe-ab-form.is-invalid .delonixpe-ab-msg{display:block}'
            . $m . ' .delonixpe-ab-done.is-bad{background:#d63638}'
            . $m . ' .delonixpe-ab-done.is-muted{background:#50575e}';
        wp_add_inline_style( 'admin-bar', $css );
        wp_add_inline_script( 'admin-bar', $this->form_script() );
    }

    /** Inline "purge a specific URL" form shown inside the dropdown. */
    private function purge_any_form() {
        $home = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
        return '<form class="delonixpe-ab-form" method="post" novalidate action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-home="' . esc_attr( strtolower( $home ) ) . '"'
            . ' data-msg-empty="' . esc_attr__( 'Enter a page path or URL.', 'delonix-performance-engine' ) . '"'
            . ' data-msg-format="' . esc_attr__( 'Start with / (e.g. /blog/post-name/) or paste a full URL.', 'delonix-performance-engine' ) . '"'
            . ' data-msg-host="' . esc_attr( sprintf( /* translators: %s: site host name. */ __( 'Only addresses on %s can be purged.', 'delonix-performance-engine' ), $home ) ) . '">'
            . '<label for="delonixpe-ab-url">' . esc_html__( 'Purge a specific page', 'delonix-performance-engine' ) . '</label>'
            . '<span><input type="text" id="delonixpe-ab-url" name="url" placeholder="/blog/post-name/" autocomplete="off" spellcheck="false" aria-describedby="delonixpe-ab-msg">'
            . '<button type="submit">' . esc_html__( 'Purge', 'delonix-performance-engine' ) . '</button></span>'
            . '<small id="delonixpe-ab-msg" class="delonixpe-ab-msg" aria-live="polite"></small>'
            . '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_PURGE_ANY ) . '">'
            . '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION_PURGE_ANY ) ) . '">'
            . '</form>';
    }

    /** Small status pill after the top label: purged, nothing cached, or invalid address. */
    private function result_badge( $purged, $result ) {
        if ( 'invalid' === $result ) {
            return '<span class="delonixpe-ab-done is-bad">' . esc_html__( 'Invalid address', 'delonix-performance-engine' ) . '</span>';
        }
        if ( 'empty' === $result ) {
            return '<span class="delonixpe-ab-done is-muted">' . esc_html__( 'Nothing cached', 'delonix-performance-engine' ) . '</span>';
        }
        return $purged ? '<span class="delonixpe-ab-done">' . esc_html__( 'Purged', 'delonix-performance-engine' ) . '</span>' : '';
    }

    /** Validates the URL form in the browser before it is sent. */
    private function form_script() {
        return <<<'JS'
(function(){
  var form=document.querySelector('#wpadminbar .delonixpe-ab-form');
  if(!form){return;}
  var input=form.querySelector('input[name=url]'),msg=form.querySelector('.delonixpe-ab-msg'),home=form.getAttribute('data-home');
  function check(v){
    v=v.trim();
    if(!v){return form.getAttribute('data-msg-empty');}
    if(/\s/.test(v)){return form.getAttribute('data-msg-format');}
    if(v.charAt(0)==='/'&&v.charAt(1)!=='/'){return '';}
    if(!/^https?:\/\//i.test(v)){return form.getAttribute('data-msg-format');}
    try{var u=new URL(v);}catch(e){return form.getAttribute('data-msg-format');}
    return u.hostname.toLowerCase()===home?'':form.getAttribute('data-msg-host');
  }
  function show(err){
    msg.textContent=err;
    form.classList.toggle('is-invalid',!!err);
    input.setAttribute('aria-invalid',err?'true':'false');
  }
  input.addEventListener('input',function(){ if(form.classList.contains('is-invalid')){show(check(input.value));} });
  input.addEventListener('keydown',function(e){e.stopPropagation();});
  form.addEventListener('submit',function(e){
    var err=check(input.value);
    if(err){e.preventDefault();show(err);input.focus();return;}
    input.value=input.value.trim();
  });
})();
JS;
    }

    /** Permalink of the published post open in the block/classic editor, or ''. */
    private function edited_post_permalink() {
        if ( ! is_admin() || ! function_exists( 'get_current_screen' ) ) {
            return '';
        }
        $screen = get_current_screen();
        if ( ! $screen || 'post' !== $screen->base ) {
            return '';
        }
        $post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only lookup.
        if ( ! $post_id || 'publish' !== get_post_status( $post_id ) ) {
            return '';
        }
        $link = get_permalink( $post_id );
        return $link ? (string) $link : '';
    }

    private function early_cache_active() {
        if ( ! class_exists( 'DELONIXPE_Dropin_Manager' ) ) {
            return false;
        }
        $drop = DELONIXPE_Dropin_Manager::status();
        return ! empty( $drop['dropin_ours'] ) && ! empty( $drop['wp_cache_defined'] );
    }

    /**
     * @param array   $actions
     * @param WP_Post $post
     */
    public function row_actions( $actions, $post ) {
        if ( ! current_user_can( self::CAPABILITY ) || ! is_object( $post ) || 'publish' !== $post->post_status ) {
            return $actions;
        }
        $permalink = get_permalink( $post );
        if ( ! $permalink ) {
            return $actions;
        }
        $actions['delonixpe_purge'] = '<a href="' . esc_url( $this->purge_url_link( $permalink ) ) . '">' . esc_html__( 'Purge cache', 'delonix-performance-engine' ) . '</a>';
        return $actions;
    }

    public function purge_url() {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            $this->deny( __( 'You are not allowed to purge the cache.', 'delonix-performance-engine' ), 403 );
            return;
        }
        check_admin_referer( self::ACTION_PURGE_URL );

        $url  = isset( $_GET['url'] ) ? esc_url_raw( wp_unslash( $_GET['url'] ) ) : '';
        $path = delonixpe_url_path_on_site( $url );
        if ( null === $path ) {
            $this->deny( __( 'That URL does not belong to this site, so it was not purged.', 'delonix-performance-engine' ), 400 );
            return;
        }

        $this->store->purge_path( $path );
        $this->finish( add_query_arg( self::NOTICE_ARG, '1', $url ) );
    }

    /**
     * Purge one page typed into the admin-bar form: a path ("/blog/post/") or a
     * full URL on this site. Returns to the screen the form was used on.
     */
    public function purge_any_url() {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            $this->deny( __( 'You are not allowed to purge the cache.', 'delonix-performance-engine' ), 403 );
            return;
        }
        check_admin_referer( self::ACTION_PURGE_ANY );

        $raw = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : ''; // The host is checked below.
        if ( '' !== $raw && '/' === $raw[0] && ( ! isset( $raw[1] ) || '/' !== $raw[1] ) ) {
            $raw = home_url( $raw );
        }
        $back = wp_get_referer();
        if ( ! $back ) {
            $back = admin_url( 'admin.php?page=delonix-performance-cache' );
        }
        $back = remove_query_arg( array( self::NOTICE_ARG, self::RESULT_ARG ), $back );

        $scheme = strtolower( (string) wp_parse_url( $raw, PHP_URL_SCHEME ) );
        $path   = ( preg_match( '/\s/', $raw ) || ! in_array( $scheme, array( 'http', 'https' ), true ) ) ? null : delonixpe_url_path_on_site( esc_url_raw( $raw ) );
        if ( null === $path ) {
            // Back to the same screen with a visible "Invalid address" state, not a dead-end error page.
            $this->finish( add_query_arg( self::RESULT_ARG, 'invalid', $back ) );
            return;
        }

        $removed = (int) $this->store->purge_path( $path );
        $this->finish( add_query_arg( $removed > 0 ? array( self::NOTICE_ARG => '1' ) : array( self::RESULT_ARG => 'empty' ), $back ) );
    }

    public function purge_all() {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            $this->deny( __( 'You are not allowed to purge the cache.', 'delonix-performance-engine' ), 403 );
            return;
        }
        check_admin_referer( self::ACTION_PURGE_ALL );

        $this->store->purge_all();
        $back = wp_get_referer();
        if ( ! $back ) {
            $back = admin_url();
        }
        $this->finish( add_query_arg( self::NOTICE_ARG, '1', $back ) );
    }

    /**
     * Redirect and stop. Kept as a method so tests can record the target
     * instead of exiting the process.
     */
    protected function finish( $location ) {
        wp_safe_redirect( $location );
        exit;
    }

    /**
     * Refuse the request. wp_die() ends the request in WordPress; the method is
     * overridable for the same reason as finish().
     */
    protected function deny( $message, $status ) {
        wp_die(
            esc_html( $message ),
            esc_html__( 'Delonix Cache', 'delonix-performance-engine' ),
            array( 'response' => (int) $status )
        );
    }

    private function purge_url_link( $url ) {
        return wp_nonce_url(
            add_query_arg( array( 'action' => self::ACTION_PURGE_URL, 'url' => $url ), admin_url( 'admin-post.php' ) ),
            self::ACTION_PURGE_URL
        );
    }

    /**
     * The request URL on this site's own scheme and host, so the purge handler's
     * host check always accepts it.
     */
    private function current_url() {
        $home   = wp_parse_url( home_url( '/' ) );
        $scheme = isset( $home['scheme'] ) ? $home['scheme'] : 'https';
        $host   = isset( $home['host'] ) ? $home['host'] : '';
        // Keep a non-default port (e.g. a local dev site on :10012); dropping it
        // sent the post-purge redirect to a different site.
        $port   = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
        $uri    = delonixpe_request_uri();
        return esc_url_raw( $scheme . '://' . $host . $port . '/' . ltrim( $uri, '/' ) );
    }
}
