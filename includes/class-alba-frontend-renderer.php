<?php
defined('ABSPATH') || exit;

class Alba_Frontend_Renderer {

    private static $injected = false;

    public static function init() {
        add_filter('the_content', [__CLASS__, 'capture_content'], 20);
        add_action('wp_footer',   [__CLASS__, 'inject_tabs_via_js']);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
    }

    public static function enqueue_assets() {
        $obj = get_queried_object();
        $is_match = is_singular('alba-matches')
            || ($obj instanceof WP_Post && $obj->post_type === 'alba-matches');
        if (!$is_match) return;

        $url = trailingslashit(plugin_dir_url(dirname(__FILE__)));
        $v   = defined('ALBA_MG_VERSION') ? ALBA_MG_VERSION : '1.0';

        wp_enqueue_style('alba-frontend',  $url . 'assets/frontend.css', [], $v);
        wp_enqueue_script('alba-frontend', $url . 'assets/frontend.js', [], $v, true);

        global $post;
        $queried = get_queried_object();
        $p = ($post instanceof WP_Post) ? $post
           : (($queried instanceof WP_Post) ? $queried : null);

        if (!$p) return;

        $mid = get_post_meta($p->ID, 'AlbaCardIdField', true)
            ?: get_post_meta($p->ID, 'matchId', true);

        $secs = self::enabled_sections();
        $js   = [];
        foreach ($secs as $k => $s) {
            $js[] = ['key' => $k, 'label' => $s['label'], 'icon' => $s['icon']];
        }

        wp_localize_script('alba-frontend', 'albaFrontend', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('alba_match_events_nonce'),
            'post_id'  => (int) $p->ID,
            'match_id' => (int) $mid,
            'sections' => $js,
            'debug'    => [
                'post_type' => $p->post_type,
                'post_id'   => $p->ID,
                'match_id'  => $mid,
                'sections'  => count($js),
            ],
        ]);

    }

    private static function enabled_sections(): array {
        return array_filter(alba_mg_get_frontend_sections(), fn($s) => $s['enabled']);
    }

    /**
     * the_content filter — يبني التابات ويحل محل المحتوى العادي.
     * لو القالب لا يستخدم the_content، inject_tabs_via_js تتولى الأمر.
     */
    public static function capture_content($content) {
        if (!is_singular('alba-matches')) return $content;
        if (self::$injected)              return $content;

        self::$injected = true;

        global $post;
        $events_html = get_post_meta($post->ID, 'aspi_cached_events', true);
        $lineup_html = get_post_meta($post->ID, 'aspi_cached_lineup', true);

        if ($events_html || $lineup_html) {
            return self::render_from_cache($content, $events_html, $lineup_html);
        }

        $secs = self::enabled_sections();
        if (empty($secs)) return $content;

        return self::render($secs, $content);
    }

    /**
     * Fallback: لو القالب ما نفّذ the_content، نحقن التابات عبر JS في wp_footer.
     */
    public static function inject_tabs_via_js() {
        if (!is_singular('alba-matches')) return;
        if (self::$injected)              return;

        self::$injected = true;

        global $post;
        $content     = $post->post_content ? apply_filters('the_content', $post->post_content) : '';
        $events_html = get_post_meta($post->ID, 'aspi_cached_events', true);
        $lineup_html = get_post_meta($post->ID, 'aspi_cached_lineup', true);

        if ($events_html || $lineup_html) {
            $html = self::render_from_cache($content, $events_html, $lineup_html);
        } else {
            $secs = self::enabled_sections();
            $html = empty($secs) ? '' : self::render($secs, $content);
        }

        if (!$html) return;

        $escaped = json_encode($html);
        echo "<script>
(function(){
    var html = {$escaped};
    var heading = document.querySelector('.entry-title, h1.post-title, h1.title, article h1');
    if (heading && heading.parentNode) {
        var wrap = document.createElement('div');
        wrap.innerHTML = html;
        heading.parentNode.insertBefore(wrap, heading.nextSibling);
    } else {
        var entry = document.querySelector('.entry-content, .post-content, article .content, main article');
        if (entry) { entry.insertAdjacentHTML('afterbegin', html); }
    }
})();
</script>";
    }

    /* ── Render من الكاش ──────────────────────────────── */
    private static function render_from_cache(string $content, string $events_html, string $lineup_html): string {
        $tabs   = [];
        $panels = [];

        // نبني pool من البيانات المتاحة
        $pool = [
            'content' => ['icon' => '📺', 'label' => 'التفاصيل',            'body' => self::details_body($content)],
            'lineup'  => ['icon' => '🧩', 'label' => 'التشكيلة',             'body' => $lineup_html],
            'events'  => ['icon' => '⚡', 'label' => 'أحداث المباراة',       'body' => $events_html],
        ];

        // نطبّق ترتيب الإعدادات المحفوظ
        $secs = self::enabled_sections();
        $order = array_keys($secs) ?: ['content', 'lineup', 'events'];

        foreach ($order as $key) {
            if (!isset($pool[$key])) continue;
            if (in_array($key, ['events', 'lineup']) && empty($pool[$key]['body'])) continue;
            $tabs[]   = ['key' => $key, 'icon' => $pool[$key]['icon'], 'label' => $pool[$key]['label']];
            $panels[] = ['key' => $key, 'body' => $pool[$key]['body']];
        }

        // fallback لو الكل فاضي
        if (empty($tabs)) {
            $tabs[]   = ['key' => 'content', 'icon' => '📺', 'label' => 'التفاصيل'];
            $panels[] = ['key' => 'content', 'body' => self::details_body($content)];
        }

        $first = $tabs[0]['key'];

        $nav = '<div class="alba-tabs-nav" role="tablist" dir="rtl">';
        foreach ($tabs as $t) {
            $active = $t['key'] === $first ? ' alba-tab-active' : '';
            $nav .= sprintf(
                '<button class="alba-tab-btn%s" data-tab="%s" type="button" onclick="return false;" aria-selected="%s">'
              . '<span class="alba-tab-icon">%s</span><span class="alba-tab-label">%s</span></button>',
                $active, esc_attr($t['key']),
                $t['key'] === $first ? 'true' : 'false',
                $t['icon'], esc_html($t['label'])
            );
        }
        $nav .= '</div>';

        $panels_html = '';
        foreach ($panels as $p) {
            $active = $p['key'] === $first;
            $panels_html .= sprintf(
                '<div class="alba-tab-panel%s" data-panel="%s"%s><div class="alba-section-body%s">%s</div></div>',
                $active ? ' alba-panel-active' : '',
                esc_attr($p['key']),
                $active ? '' : ' style="display:none"',
                $p['key'] === 'content' ? ' alba-details-panel' : '',
                $p['body']
            );
        }

        return '<div class="alba-match-sections" dir="rtl">'
             . $nav
             . '<div class="alba-panels-wrap">' . $panels_html . '</div>'
             . '</div>';
    }

    /* ── Render عادي (AJAX) ───────────────────────────── */
    private static function render(array $secs, string $content): string {
        $keys  = array_keys($secs);
        $first = $keys[0];

        $nav = '<div class="alba-tabs-nav" role="tablist" dir="rtl">';
        foreach ($secs as $k => $s) {
            $active = $k === $first;
            $nav .= sprintf(
                '<button class="alba-tab-btn%s" data-tab="%s" role="tab" aria-selected="%s" type="button" onclick="return false;">'
              . '<span class="alba-tab-icon">%s</span>'
              . '<span class="alba-tab-label">%s</span>'
              . '</button>',
                $active ? ' alba-tab-active' : '',
                esc_attr($k),
                $active ? 'true' : 'false',
                $s['icon'],
                esc_html($s['label'])
            );
        }
        $nav .= '</div>';

        $panels = '';
        foreach ($secs as $k => $s) {
            $active = $k === $first;
            $panels .= sprintf(
                '<div class="alba-tab-panel%s" data-panel="%s" role="tabpanel" style="%s">'
              . '<div class="alba-panel-content%s">%s</div>'
              . '</div>',
                $active ? ' alba-panel-active' : '',
                esc_attr($k),
                $active ? '' : 'display:none',
                $k === 'content' ? ' alba-details-panel' : '',
                self::panel_body($k, $content)
            );
        }

        return '<div class="alba-match-sections" dir="rtl">'
             . $nav
             . '<div class="alba-panels-wrap">' . $panels . '</div>'
             . '</div>';
    }

    /* ── محتوى كل تاب ────────────────────────────────── */
    private static function panel_body(string $k, string $content): string {
        $loader = '<div class="alba-loading-pulse"><span></span><span></span><span></span></div>';
        switch ($k) {
            case 'content':
                // التفاصيل فقط: المحتوى النصي + بطاقة الميتا
                return self::details_body($content);
            case 'events':
                // أحداث المباراة: بدون بطاقة الميتا
                return '<div id="alba-events-wrap">' . $loader . '</div>';
            case 'lineup':
                // التشكيلة: بدون بطاقة الميتا
                return '<div id="alba-lineup-wrap">' . $loader . '</div>';
            default:
                return apply_filters("alba_render_section_{$k}", '', $k);
        }
    }

    /**
     * تاب التفاصيل = المحتوى النصي (إن وجد) + بطاقة القناة/المعلق/الرابط
     * البطاقة لا تظهر في التشكيلة ولا في الأحداث
     */
    private static function details_body(string $content): string {
        $text_part = trim(strip_tags($content))
            ? '<div class="alba-details-text">' . $content . '</div>'
            : '';
        $meta_part = self::meta_block();

        if (!$text_part && !$meta_part) {
            return '<div class="alba-section-empty">'
                 . '<span class="alba-empty-icon">📺</span>'
                 . '<span>لا يوجد محتوى</span>'
                 . '</div>';
        }

        return $text_part . $meta_part;
    }

    /* ── بطاقة الميتا ────────────────────────────────── */
    private static function meta_block(): string {
        global $post;
        $channel     = get_post_meta($post->ID, 'channel_name', true);
        $commentator = get_post_meta($post->ID, 'commentator',  true);
        $alt_url     = get_post_meta($post->ID, 'alt_url',      true);

        if (!$alt_url) return '';

        $rows = '';
        if ($alt_url)     $rows .= self::mrow('🔗', 'رابط المشاهدة',
            '<a href="' . esc_url($alt_url) . '" target="_blank" rel="noopener">مشاهدة مباشرة ←</a>');

        return '<div class="alba-content-meta">' . $rows . '</div>';
    }

    private static function mrow(string $icon, string $label, string $val): string {
        return sprintf(
            '<div class="alba-meta-row">'
          . '<span class="alba-meta-icon">%s</span>'
          . '<span class="alba-meta-label">%s</span>'
          . '<span class="alba-meta-value">%s</span>'
          . '</div>',
            $icon, esc_html($label), $val
        );
    }
}
