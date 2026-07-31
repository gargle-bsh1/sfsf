<?php
/**
 * Plugin Name: Alba Matches Generator
 * Description: مولد مقالات المباريات من API ysscores
 * Version: 1.0.0
 * Author: AlbaYallaShoot
 * Text Domain: alba-mg
 */

defined('ABSPATH') || exit;

define('ALBA_MG_VERSION', '1.9.3');

// Migration: reset section order if it was saved with the old ordering
add_action('init', function() {
    $migrated = get_option('alba_mg_section_order_migrated_191');
    if (!$migrated) {
        delete_option('alba_mg_section_order');
        update_option('alba_mg_section_order_migrated_191', '1');
    }
});

// Load modular includes
require_once plugin_dir_path(__FILE__) . 'includes/class-alba-display-settings.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-alba-frontend-renderer.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-alba-365scores-source.php';

// Boot frontend renderer
Alba_Frontend_Renderer::init();
Alba_365Scores_Source::init(); // Boot 365Scores external source
define('ALBA_MG_API_BASE', 'https://api-ar.ysscores.com/api/matches/matches_date_get/');
define('ALBA_MG_LEAGUES', '["58553","58881","560100","556132","75166","888111","79123","13178","970117","690345","41019","370347","78989","39714"]');

// ─────────────────────────────────────────────
//  Admin Menu
// ─────────────────────────────────────────────
add_action('admin_menu', function() {
    add_menu_page(
        'مولد المباريات',
        'مولد المباريات',
        'manage_options',
        'alba-matches-generator',
        'alba_mg_page',
        'dashicons-football',
        30
    );
    add_submenu_page(
        'alba-matches-generator',
        'إعدادات المولد',
        '⚙️ الإعدادات',
        'manage_options',
        'alba-mg-settings',
        'alba_mg_settings_page'
    );
});

// ─────────────────────────────────────────────
//  Register Settings
// ─────────────────────────────────────────────
add_action('admin_init', function() {
    register_setting('alba_mg_settings', 'alba_mg_post_status');
    register_setting('alba_mg_settings', 'alba_mg_title_template');
    register_setting('alba_mg_settings', 'alba_mg_slug_template');
    register_setting('alba_mg_settings', 'alba_mg_slug_lang');
    register_setting('alba_mg_settings', 'alba_mg_alt_url_default');
    register_setting('alba_mg_settings', 'alba_mg_content_template');
    register_setting('alba_mg_settings', 'alba_mg_content_enabled');
    register_setting('alba_mg_settings', Alba_Display_Settings::OPTION_SECTION_ORDER);
    register_setting('alba_mg_settings', Alba_Display_Settings::OPTION_LAYOUT);
    register_setting('alba_mg_settings', Alba_Display_Settings::OPTION_FEATURES);
    register_setting('alba_mg_settings', Alba_365Scores_Source::OPTION_EXTERNAL_COMPS,
        ['sanitize_callback' => [Alba_365Scores_Source::class, 'sanitize_competitions']]);
});

// ─────────────────────────────────────────────
//  Settings Page
// ─────────────────────────────────────────────
function alba_mg_settings_page() {
    if (!current_user_can('manage_options')) return;
    $saved = false;
    if (isset($_POST['alba_mg_save_settings']) && check_admin_referer('alba_mg_settings_nonce')) {
        update_option('alba_mg_post_status',      sanitize_text_field($_POST['alba_mg_post_status'] ?? 'publish'));
        update_option('alba_mg_title_template',   sanitize_text_field($_POST['alba_mg_title_template'] ?? ''));
        update_option('alba_mg_slug_template',    sanitize_text_field($_POST['alba_mg_slug_template'] ?? ''));
        update_option('alba_mg_slug_lang',        in_array($_POST['alba_mg_slug_lang'] ?? 'ar', ['ar','en']) ? $_POST['alba_mg_slug_lang'] : 'ar');
        update_option('alba_mg_alt_url_default',  esc_url_raw($_POST['alba_mg_alt_url_default'] ?? ''));
        update_option('alba_mg_content_template', wp_kses_post($_POST['alba_mg_content_template'] ?? ''));
        update_option('alba_mg_content_enabled',  isset($_POST['alba_mg_content_enabled']) ? '1' : '0');
        Alba_Display_Settings::save_from_post();
        // حفظ بطولات 365scores الخارجية
        $comps_raw = isset($_POST[Alba_365Scores_Source::OPTION_EXTERNAL_COMPS])
                     ? stripslashes($_POST[Alba_365Scores_Source::OPTION_EXTERNAL_COMPS])
                     : '[]';
        update_option(Alba_365Scores_Source::OPTION_EXTERNAL_COMPS,
                      Alba_365Scores_Source::sanitize_competitions($comps_raw));
        $saved = true;
    }
    $status          = get_option('alba_mg_post_status', 'publish');
    $title           = get_option('alba_mg_title_template', 'مباراة {HomeTeam} و{AwayTeam} في {Championship} بتاريخ {MatchDate}');
    $slug            = get_option('alba_mg_slug_template', 'مباراة-{HomeTeam}-و{AwayTeam}-في-{Championship}');
    $slug_lang       = get_option('alba_mg_slug_lang', 'ar');
    $alt_url         = get_option('alba_mg_alt_url_default', '');
    $content         = get_option('alba_mg_content_template', '');
    $content_enabled = get_option('alba_mg_content_enabled', '1');
    ?>
    <style>#wpcontent,#wpbody-content{background:#0f1117!important;}</style>
    <div class="alba-settings-wrap" dir="rtl">
        <div class="alba-settings-header">
            <div>
                <div class="alba-settings-header-title">⚙️ إعدادات مولد المباريات</div>
                <div class="alba-settings-header-sub">تخصيص سلوك النشر التلقائي للمباريات</div>
            </div>
            <div class="alba-settings-header-icon">⚽</div>
        </div>
        <?php if ($saved): ?>
        <div class="alba-settings-notice">✅ تم حفظ الإعدادات بنجاح</div>
        <?php endif; ?>
        <form method="POST">
            <?php wp_nonce_field('alba_mg_settings_nonce'); ?>
            <div class="alba-settings-layout">
                <div class="alba-vars-panel">
                    <div class="alba-vars-panel-header">📋 المتغيرات المتاحة</div>
                    <div class="alba-vars-panel-body">
                        <p class="alba-vars-hint">يمكن استخدامها في العنوان أو الرابط أو المحتوى التلقائي</p>
                        <table class="alba-vars-table">
                            <thead><tr><th>الكود</th><th>سيتم استبداله بـ</th></tr></thead>
                            <tbody>
                                <tr><td><code>{HomeTeam}</code></td><td>اسم الفريق الأول</td></tr>
                                <tr><td><code>{AwayTeam}</code></td><td>اسم الفريق الثاني</td></tr>
                                <tr><td><code>{Championship}</code></td><td>البطولة</td></tr>
                                <tr><td><code>{TvChannel}</code></td><td>القناة</td></tr>
                                <tr><td><code>{Commenter}</code></td><td>المعلق</td></tr>
                                <tr><td><code>{MatchDate}</code></td><td>تاريخ المباراة</td></tr>
                                <tr><td><code>{MatchTime}</code></td><td>توقيت المباراة</td></tr>
                                <tr><td><code>{Stadium}</code></td><td>الملعب</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="alba-settings-fields">
                    <div class="alba-settings-card">
                        <div class="alba-settings-card-header">📄 حالة المقال عند النشر</div>
                        <div class="alba-settings-card-body">
                            <select name="alba_mg_post_status" class="alba-settings-select">
                                <option value="publish" <?php selected($status,'publish'); ?>>منشور</option>
                                <option value="draft"   <?php selected($status,'draft'); ?>>مسودة</option>
                                <option value="pending" <?php selected($status,'pending'); ?>>في الانتظار</option>
                            </select>
                        </div>
                    </div>
                    <div class="alba-settings-card">
                        <div class="alba-settings-card-header">✏️ العنوان التلقائي للمباراة</div>
                        <div class="alba-settings-card-body">
                            <input type="text" name="alba_mg_title_template" class="alba-settings-input"
                                   value="<?php echo esc_attr($title); ?>"
                                   placeholder="مباراة {HomeTeam} و{AwayTeam} في {Championship} بتاريخ {MatchDate}" />
                        </div>
                    </div>
                    <div class="alba-settings-card">
                        <div class="alba-settings-card-header">🔗 الرابط التلقائي للمباراة</div>
                        <div class="alba-settings-card-body">
                            <input type="text" name="alba_mg_slug_template" class="alba-settings-input"
                                   value="<?php echo esc_attr($slug); ?>"
                                   placeholder="{HomeTeam}-و-{AwayTeam}" />
                            <div style="margin-top:10px;display:flex;align-items:center;gap:12px;">
                                <span style="font-size:.85em;color:#aaa;">لغة الرابط:</span>
                                <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
                                    <input type="radio" name="alba_mg_slug_lang" value="ar" <?php checked($slug_lang,'ar'); ?>>
                                    <span style="font-size:.85em;">عربي</span>
                                </label>
                                <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
                                    <input type="radio" name="alba_mg_slug_lang" value="en" <?php checked($slug_lang,'en'); ?>>
                                    <span style="font-size:.85em;">English</span>
                                </label>
                            </div>
                            <p class="alba-settings-card-hint">عند اختيار English سيتم جلب أسماء الفرق والبطولة بالإنجليزية من API منفصل لبناء الرابط</p>
                        </div>
                    </div>
                    <div class="alba-settings-card">
                        <div class="alba-settings-card-header">🌐 الرابط الافتراضي للرابط البديل</div>
                        <div class="alba-settings-card-body">
                            <input type="text" name="alba_mg_alt_url_default" class="alba-settings-input"
                                   value="<?php echo esc_attr($alt_url); ?>"
                                   placeholder="https://..." />
                            <p class="alba-settings-card-hint">في حال وضعت رابط بديل هنا سيتم سحبه تلقائياً لكل المباريات كرابط بديل، وسيتم تخصيص الرابط البديل لكل مباراة عند زيارة موقعك</p>
                        </div>
                    </div>
                    <div class="alba-settings-card">
                        <div class="alba-settings-card-header">
                            <span>📝 إنشاء محتوى تلقائي للمباراة</span>
                            <label class="alba-toggle">
                                <input type="checkbox" name="alba_mg_content_enabled" id="content-toggle" value="1" <?php checked($content_enabled,'1'); ?>>
                                <span class="alba-toggle-slider"></span>
                            </label>
                        </div>
                        <div class="alba-settings-card-body" id="content-body" style="<?php echo $content_enabled==='1' ? '' : 'display:none'; ?>">
                            <?php
                            if (function_exists('wp_editor')) {
                                wp_editor($content, 'alba_mg_content_template', [
                                    'textarea_name' => 'alba_mg_content_template',
                                    'textarea_rows' => 12,
                                    'media_buttons' => false,
                                    'teeny'         => false,
                                    'tinymce'       => true,
                                    'quicktags'     => true,
                                ]);
                            } else { ?>
                            <textarea name="alba_mg_content_template" class="alba-settings-textarea"
                                      placeholder="اتركه فارغاً لعدم إضافة محتوى تلقائي..."><?php echo esc_textarea($content); ?></textarea>
                            <?php } ?>
                        </div>
                    </div>
                    <script>
                    document.getElementById('content-toggle').addEventListener('change', function() {
                        document.getElementById('content-body').style.display = this.checked ? '' : 'none';
                        if (this.checked && typeof tinymce !== 'undefined') {
                            setTimeout(function() {
                                if (tinymce.get('alba_mg_content_template')) tinymce.get('alba_mg_content_template').show();
                            }, 100);
                        }
                    });
                    </script>
                    <?php Alba_Display_Settings::render_panel(); ?>
                    <?php Alba_365Scores_Source::render_settings_panel(); ?>
                    <div class="alba-settings-save-row">
                        <button type="submit" name="alba_mg_save_settings" class="alba-btn alba-btn-primary">💾 حفظ الإعدادات</button>
                    </div>
                </div>
            </div>
        </form>
    </div>
    <?php
}

// ─────────────────────────────────────────────
//  Enqueue Admin Assets
// ─────────────────────────────────────────────
add_action('admin_enqueue_scripts', function($hook) {
    $page = $_GET['page'] ?? '';
    if (!in_array($page, ['alba-matches-generator','alba-mg-settings'])) {
        if (strpos($hook,'alba') === false) return;
    }
    wp_enqueue_style('alba-mg-style',  plugin_dir_url(__FILE__).'assets/style.css',  [], ALBA_MG_VERSION);
    wp_enqueue_script('alba-mg-script',plugin_dir_url(__FILE__).'assets/app.js',['jquery'],ALBA_MG_VERSION,true);
    wp_localize_script('alba-mg-script','albaMG',[
        'ajax_url'         => admin_url('admin-ajax.php'),
        'nonce'            => wp_create_nonce('alba_mg_nonce'),
        'api_base'         => ALBA_MG_API_BASE,
        'leagues'          => ALBA_MG_LEAGUES,
        'competitions_365' => Alba_365Scores_Source::get_competitions(),
        'settings_url'     => admin_url('admin.php?page=alba-mg-settings#alba-365scores-panel'),
    ]);
    if ($page === 'alba-mg-settings') {
        wp_enqueue_style('alba-mg-settings-css',plugin_dir_url(__FILE__).'assets/settings.css',[],ALBA_MG_VERSION);
        wp_enqueue_script('sortablejs','https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js',[],'1.15.2',true);
        wp_enqueue_script('alba-mg-settings-js',plugin_dir_url(__FILE__).'assets/settings.js',['jquery','sortablejs'],ALBA_MG_VERSION,true);
    }
});

// ─────────────────────────────────────────────
//  AJAX: Get Display Settings (public)
// ─────────────────────────────────────────────
add_action('wp_ajax_alba_mg_get_display_settings',        'alba_mg_ajax_get_display_settings');
add_action('wp_ajax_nopriv_alba_mg_get_display_settings', 'alba_mg_ajax_get_display_settings');
function alba_mg_ajax_get_display_settings() {
    wp_send_json_success([
        'section_order' => Alba_Display_Settings::get_section_order(),
        'layout'        => Alba_Display_Settings::get_layout(),
        'features'      => Alba_Display_Settings::get_features(),
    ]);
}

// ─────────────────────────────────────────────
//  Helper: get ordered frontend sections
// ─────────────────────────────────────────────
function alba_mg_get_frontend_sections() {
    $defaults    = Alba_Display_Settings::default_sections();
    $order       = Alba_Display_Settings::get_section_order();
    $features    = Alba_Display_Settings::get_features();
    $feature_map = ['events'=>'fetch_events','lineup'=>'fetch_lineup','content'=>null];
    $result = [];
    foreach ($order as $key) {
        if (!isset($defaults[$key])) continue;
        $fk      = $feature_map[$key] ?? null;
        $enabled = $fk ? ($features[$fk] ?? '1') === '1' : true;
        $result[$key] = array_merge($defaults[$key], ['enabled' => $enabled]);
    }
    return $result;
}

// ─────────────────────────────────────────────
//  Main Admin Page
// ─────────────────────────────────────────────
function alba_mg_page() {
    $today = date('Y-m-d');
    ?>
    <div class="alba-mg-wrap" dir="rtl">
        <div class="alba-mg-header">
            <div class="alba-mg-logo">
                <span class="alba-mg-icon">⚽</span>
                <div>
                    <h1>مولد مقالات المباريات</h1>
                    <p>سحب المباريات من API ونشرها في ووردبريس</p>
                </div>
            </div>
        </div>
        <div class="alba-mg-toolbar">
            <div class="alba-mg-date-nav">
                <button class="alba-btn alba-btn-ghost" id="btn-yesterday"><span>▶</span> الأمس</button>
                <div class="alba-date-display">
                    <label>تاريخ المباريات</label>
                    <input type="date" id="match-date" value="<?php echo $today; ?>" />
                </div>
                <button class="alba-btn alba-btn-ghost" id="btn-tomorrow">الغد <span>◀</span></button>
            </div>
            <div class="alba-mg-toolbar-actions">
                <button class="alba-btn alba-btn-primary" id="btn-fetch">
                    <span class="btn-icon">🔄</span>
                    <span class="btn-text">جلب المباريات</span>
                </button>
                <button class="alba-btn alba-btn-danger" id="btn-force-fetch" title="تحديث وتجاهل الكاش">
                    🔃 تحديث الجلسة
                </button>
                <!-- 365scores auto-merged on fetch — no manual buttons needed -->
            </div>
        </div>
        <div id="alba-mg-status" class="alba-mg-status" style="display:none;"></div>
        <div id="alba-mg-results" style="display:none;">
            <div class="alba-mg-results-header">
                <div class="results-info">
                    <span id="results-count"></span>
                    <span id="existing-count" class="badge-exists"></span>
                </div>
                <div class="results-actions">
                    <button class="alba-btn alba-btn-sm" id="btn-select-all">تحديد الكل</button>
                    <button class="alba-btn alba-btn-sm" id="btn-deselect-all">إلغاء الكل</button>
                    <button class="alba-btn alba-btn-publish" id="btn-publish">🚀 نشر المحدد</button>
                </div>
            </div>
            <div class="alba-matches-table-wrap">
                <table class="alba-matches-table">
                    <thead>
                        <tr>
                            <th class="col-check">#</th>
                            <th class="col-teams">المباراة</th>
                            <th class="col-time">التوقيت</th>
                            <th class="col-channel">القناة <small style="font-weight:400;opacity:.6;font-size:10px;">✎ قابل للتعديل</small></th>
                            <th class="col-comm">المعلق <small style="font-weight:400;opacity:.6;font-size:10px;">✎ قابل للتعديل</small></th>
                            <th class="col-status">الحالة</th>
                            <th class="col-actions">إجراءات</th>
                        </tr>
                    </thead>
                    <tbody id="matches-tbody"></tbody>
                </table>
            </div>
        </div>
        <!-- Modal: Edit alt_url -->
        <div id="alba-meta-modal" class="alba-modal" style="display:none;">
            <div class="alba-modal-box">
                <div class="alba-modal-header">
                    <h3>✏️ تعديل الرابط البديل</h3>
                    <button class="alba-modal-close" id="btn-modal-close">✕</button>
                </div>
                <div class="alba-modal-body">
                    <input type="hidden" id="meta-post-id" value="" />
                    <input type="hidden" id="meta-match-id" value="" />
                    <div class="alba-field">
                        <label>الرابط البديل (alt_url)</label>
                        <input type="text" id="meta-alt-url" placeholder="https://..." />
                        <small style="color:#6b7280;margin-top:4px;display:block;">اتركه فارغاً لحذف الرابط البديل</small>
                    </div>
                </div>
                <div class="alba-modal-footer">
                    <button class="alba-btn alba-btn-primary" id="btn-save-meta">💾 حفظ</button>
                    <button class="alba-btn alba-btn-ghost" id="btn-modal-cancel">إلغاء</button>
                </div>
            </div>
        </div>
        <div id="alba-mg-publish-log" class="alba-mg-log" style="display:none;">
            <h3>📋 سجل النشر</h3>
            <div id="log-entries"></div>
        </div>
    </div>
    <?php
}

// ─────────────────────────────────────────────
//  AJAX: Fetch matches from API
// ─────────────────────────────────────────────
add_action('wp_ajax_alba_mg_fetch', function() {
    check_ajax_referer('alba_mg_nonce','nonce');
    @set_time_limit(60);

    $date      = sanitize_text_field($_POST['date'] ?? date('Y-m-d'));
    $force     = !empty($_POST['force']);
    $cache_key = 'alba_mg_matches_' . $date;

    // Return cached result if available and not forced
    if (!$force) {
        $cached = get_transient($cache_key);
        if ($cached !== false) {
            global $wpdb;
            foreach ($cached as &$match) {
                $pid = $wpdb->get_var($wpdb->prepare(
                    "SELECT p.ID FROM {$wpdb->posts} p
                     INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
                     WHERE ((pm.meta_key='AlbaCardIdField' OR pm.meta_key='matchId') AND pm.meta_value=%s)
                     AND p.post_status NOT IN ('trash','auto-draft') LIMIT 1",
                    $match['match_id']
                ));
                if ($pid) {
                    $match['already_published'] = true;
                    $match['post_id']           = (int)$pid;
                    $match['post_url']          = get_permalink($pid);
                    $match['channel_name']      = get_post_meta($pid,'channel_name',true) ?: ($match['channel_name'] ?? '');
                    $match['commentator']       = get_post_meta($pid,'commentator', true) ?: ($match['commentator']  ?? '');
                    $match['alt_url']           = get_post_meta($pid,'alt_url',     true) ?: '';
                    alba_mg_fix_event_start($pid);
                } else {
                    $match['already_published'] = false;
                    $match['post_id']           = null;
                    $match['post_url']          = null;
                }
            }
            unset($match);
            wp_send_json_success($cached);
            return;
        }
    }

    $leagues  = ALBA_MG_LEAGUES;
    $url      = ALBA_MG_API_BASE . $date . '/' . $leagues . '/%5B%5D/%5B%5D/L/120';
    $response = wp_remote_get($url, [
        'timeout' => 20,
        'headers' => [
            'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            'Accept'          => 'application/json, text/plain, */*',
            'Accept-Language' => 'ar,en;q=0.9',
            'Referer'         => 'https://www.ysscores.com/',
            'Origin'          => 'https://www.ysscores.com',
        ],
        'sslverify' => false,
    ]);

    if (is_wp_error($response)) wp_send_json_error('فشل الاتصال بالـ API: '.$response->get_error_message());

    $http_code = wp_remote_retrieve_response_code($response);
    $body      = wp_remote_retrieve_body($response);
    $data      = json_decode($body, true);

    if (!$data || !isset($data['status'])) wp_send_json_error('خطأ HTTP '.$http_code.' - '.$body);
    if (!$data['status']) wp_send_json_error('API status=false - '.($data['message'] ?? ''));

    $matches = $data['data'] ?? [];
    global $wpdb;

    foreach ($matches as &$match) {
        if (!empty($match['home_team']['title']))     $match['home_team']['title']     = alba_mg_fix_team_name_by_id($match['home_team']['title'], $match['home_team']['row_id'] ?? 0);
        if (!empty($match['away_team']['title']))     $match['away_team']['title']     = alba_mg_fix_team_name_by_id($match['away_team']['title'], $match['away_team']['row_id'] ?? 0);
        if (!empty($match['championship']['title']))  $match['championship']['title']  = alba_mg_fix_championship_name($match['championship']['title']);

        $pid = $wpdb->get_var($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             WHERE ((pm.meta_key='AlbaCardIdField' OR pm.meta_key='matchId') AND pm.meta_value=%s)
             AND p.post_status NOT IN ('trash','auto-draft') LIMIT 1",
            $match['match_id']
        ));

        if ($pid) {
            $match['already_published'] = true;
            $match['post_id']           = (int)$pid;
            $match['post_url']          = get_permalink($pid);
            $match['channel_name']      = get_post_meta($pid,'channel_name',true) ?: '';
            $match['commentator']       = get_post_meta($pid,'commentator', true) ?: '';
            $match['alt_url']           = get_post_meta($pid,'alt_url',     true) ?: '';
            alba_mg_fix_event_start($pid);
        } else {
            $match['already_published'] = false;
            $match['post_id']           = null;
            $match['post_url']          = null;
        }
    }
    unset($match);

    // Fetch match details in parallel using curl_multi
    $detail_base = 'https://www.ysscores.com/ar/get_match_detail?home=&away=&home_img=&away_img=&match_id=%d&home_link=&away_link=&_='.time();
    $mh = curl_multi_init();
    $handles = [];
    foreach ($matches as $i => $match) {
        $ch = curl_init(sprintf($detail_base, $match['match_id']));
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_USERAGENT      => 'Mozilla/5.0',
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        curl_multi_add_handle($mh,$ch);
        $handles[$i] = $ch;
    }
    $running   = null;
    $startTime = microtime(true);
    do {
        curl_multi_exec($mh,$running);
        curl_multi_select($mh,0.5);
        if ((microtime(true)-$startTime) > 12) break;
    } while ($running > 0);

    foreach ($handles as $i => $ch) {
        $html = curl_multi_getcontent($ch);
        curl_multi_remove_handle($mh,$ch);
        curl_close($ch);
        if (!$html) continue;
        $details = alba_mg_parse_detail_html($html);
        if (!empty($details['channel']))      $matches[$i]['channel_name'] = $matches[$i]['channel_name'] ?: $details['channel'];
        if (!empty($details['commentator']))  $matches[$i]['commentator']  = $matches[$i]['commentator']  ?: $details['commentator'];
        if (isset($details['home_score']))    $matches[$i]['home_scores']  = $details['home_score'];
        if (isset($details['away_score']))    $matches[$i]['away_scores']  = $details['away_score'];
        if (!empty($details['event_status'])) $matches[$i]['event_status'] = $details['event_status'];
    }
    curl_multi_close($mh);

    // ── Auto-merge 365scores external matches ──────────────────────────────
    $comps_365 = Alba_365Scores_Source::get_competitions();
    if (!empty($comps_365)) {
        $comp_ids_365 = array_column($comps_365, 'id');
        $cache_key_365 = 'alba_365_' . $date . '_' . md5(implode(',', $comp_ids_365));
        $force_365 = $force; // same force flag as main fetch

        $cached_365 = $force_365 ? false : get_transient($cache_key_365);
        if ($cached_365 !== false) {
            $ext_matches = $cached_365;
        } else {
            $ext_matches = array();
            foreach ($comp_ids_365 as $cid) {
                $raw_365 = Alba_365Scores_Source::fetch_from_365($date, $cid, 27);
                if (is_wp_error($raw_365)) continue;
                $norm = Alba_365Scores_Source::normalize_games($raw_365, $cid, $date);
                $ext_matches = array_merge($ext_matches, $norm);
            }
            if (!empty($ext_matches)) {
                set_transient($cache_key_365, $ext_matches, 300);
            }
        }

        if (!empty($ext_matches)) {
            $existing_ids = array_column($matches, 'match_id');
            $existing_ids = array_flip($existing_ids);
            foreach ($ext_matches as $em) {
                if (!isset($existing_ids[$em['match_id']])) {
                    $matches[] = $em;
                }
            }
        }
    }

    set_transient($cache_key, $matches, 300);
    wp_send_json_success($matches);
});

// ─────────────────────────────────────────────
//  Helper: fix event_start timezone
// ─────────────────────────────────────────────
function alba_mg_fix_event_start($post_id) {
    $es        = get_post_meta($post_id,'event_start',true);
    $tz_str    = alba_mg_tz_string();
    if (!$es || $es === '0' || $es === ' ') {
        $ed = get_post_meta($post_id,'event_date',true);
        $et = get_post_meta($post_id,'event_time',true);
        if ($ed && $et) {
            update_post_meta($post_id,'event_start', date('Y-m-d',strtotime($ed)).' '.$et.$tz_str);
        }
    } elseif (!preg_match('/[+-]\d{2}:\d{2}$/', $es)) {
        update_post_meta($post_id,'event_start', $es.$tz_str);
    }
}

function alba_mg_tz_string() {
    $tz_offset = get_option('gmt_offset');
    $tz_sign   = $tz_offset >= 0 ? '+' : '-';
    $tz_abs    = abs($tz_offset);
    return $tz_sign.sprintf('%02d',intval($tz_abs)).':'.sprintf('%02d',($tz_abs-intval($tz_abs))*60);
}

// ─────────────────────────────────────────────
//  Helper: apply template variables
// ─────────────────────────────────────────────
// ─────────────────────────────────────────────
//  Helper: fetch English team/league names from api-en
// ─────────────────────────────────────────────
function alba_mg_fetch_en_names($match_id, $match_date) {
    $leagues  = ALBA_MG_LEAGUES;
    $url      = 'https://api-en.ysscores.com/api/matches/matches_date_get/' . $match_date . '/' . $leagues . '/%5B%5D/%5B%5D/L/120';
    $response = wp_remote_get($url, [
        'timeout'   => 10,
        'sslverify' => false,
        'headers'   => [
            'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            'Accept'          => 'application/json, text/plain, */*',
            'Accept-Language' => 'en-US,en;q=0.9',
            'Referer'         => 'https://www.ysscores.com/',
            'Origin'          => 'https://www.ysscores.com',
        ],
    ]);
    if (is_wp_error($response)) return null;
    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (empty($data['data'])) return null;
    foreach ($data['data'] as $m) {
        if ((int)$m['match_id'] === (int)$match_id) {
            return [
                'home'   => $m['home_team']['title']    ?? '',
                'away'   => $m['away_team']['title']    ?? '',
                'league' => $m['championship']['title'] ?? '',
            ];
        }
    }
    return null;
}

function alba_mg_apply_template($template, $home, $away, $league, $match_date, $match_time='', $extra=[]) {
    $date_ar = $match_date ? date('j/n/Y', strtotime($match_date)) : '';
    return str_replace(
        ['{HomeTeam}','{AwayTeam}','{Championship}','{MatchDate}','{MatchTime}','{Stadium}','{TvChannel}','{Commenter}'],
        [$home,$away,$league,$date_ar,substr($match_time,0,5),$extra['stadium']??'',$extra['channel']??'',$extra['commentator']??''],
        $template
    );
}

// ─────────────────────────────────────────────
//  Helper: normalize team names
// ─────────────────────────────────────────────
function alba_mg_fix_team_name_by_id($name, $row_id) {
    $map = [
        608449 => 'سيراميكا كليوباترا',
        101766 => 'الإتحاد السكندري',
        2530   => 'الأهلي السعودي',
        9810   => 'آينتراخت فرانكفورت',
        101688 => 'الحسين إربد',
    ];
    $row_id = intval($row_id);
    return isset($map[$row_id]) ? $map[$row_id] : alba_mg_fix_team_name($name);
}

function alba_mg_fix_team_name($name) {
    $map = [
        'مان سيتي'     => 'مانشستر سيتي',
        'وست هام'      => 'وست هام يونايتد',
        'نيوكاسل'      => 'نيوكاسل يونايتد',
        'دورتموند'     => 'بوروسيا دورتموند',
        'توتنهام'      => 'توتنهام هوتسبر',
        'نوتينغهام'    => 'نوتينغهام فورست',
        'مارسيليا'     => 'أولمبيك مارسيليا',
        'نادي ليل'     => 'ليل',
        'ليون'         => 'أولمبيك ليون',
        'باريس'        => 'باريس سان جيرمان',
        'مان يونايتد'  => 'مانشستر يونايتد',
        'أمريكا'       => 'الولايات المتحدة الأمريكية',
    ];
    return $map[trim($name)] ?? $name;
}

// ─────────────────────────────────────────────
//  Helper: normalize championship names
// ─────────────────────────────────────────────
function alba_mg_fix_championship_name($name) {
    $map = [
        'مباراة ودية'              => 'مباراة ودية دولية',
        'دوري Nile'                => 'الدوري المصري',
        'دوري أبطال آسيا للنخبة'  => 'دوري النخبة الأسيوي',
    ];
    return $map[trim($name)] ?? $name;
}

// ─────────────────────────────────────────────
//  Helper: normalize channel names
// ─────────────────────────────────────────────
function alba_mg_fix_channel_name($name) {
    if (empty($name)) return $name;
    $name = trim($name);
    if (preg_match('/bein\s*max/iu', $name)) {
        preg_match('/(\d+)/', $name, $num);
        return 'beIN SPORTS MAX'.(!empty($num[1]) ? ' '.$num[1] : '');
    }
    if (preg_match('/bein\s*xtra/iu', $name)) {
        preg_match('/(\d+)/', $name, $num);
        return 'beIN SPORTS XTRA'.(!empty($num[1]) ? ' '.$num[1] : '');
    }
    if (preg_match('/بي\s*إن\s*سبورت|بين\s*سبورت|bein\s*sport/iu', $name)) {
        preg_match('/(\d+)/', $name, $num);
        return 'beIN SPORTS'.(!empty($num[1]) ? ' '.$num[1] : '');
    }
    if (preg_match('/أبو\s*ظبي\s*الرياضية|abu\s*dhabi\s*sport/iu', $name)) {
        preg_match('/(\d+)/', $name, $num);
        return 'AD SPORTS'.(!empty($num[1]) ? ' '.$num[1] : '');
    }
    if (preg_match('/mbc.*شاهد|mbc.*رياضة|شاهد.*رياضة/iu', $name)) {
        preg_match('/(\d+)/', $name, $num);
        return 'MBC SHAHID'.(!empty($num[1]) ? ' '.$num[1] : '');
    }
    return $name;
}

// ─────────────────────────────────────────────
//  Helper: get or create team taxonomy term
// ─────────────────────────────────────────────
function alba_mg_get_or_create_team($name, $image_file='', $row_id=0) {
    if (empty($name)) return null;

    if ($row_id) {
        $terms = get_terms(['taxonomy'=>'teams','hide_empty'=>false,'meta_query'=>[['key'=>'api_row_id','value'=>$row_id]]]);
        if (!empty($terms) && !is_wp_error($terms)) {
            $term = $terms[0];
            $name_changed = ($term->name !== $name);
            if ($name_changed) {
                wp_update_term($term->term_id, 'teams', ['name' => $name]);
            }
            if (!empty($image_file) && (!get_term_meta($term->term_id,'brand_image',true) || $name_changed)) {
                $uploaded = alba_mg_sideload_image_url(((strpos($image_file, 'http') === 0) ? $image_file : 'https://imgs.ysscores.com/teams/150/'.$image_file), $name);
                if ($uploaded) update_term_meta($term->term_id,'brand_image',$uploaded);
            }
            return $term->term_id;
        }
    }

    $term = get_term_by('name', $name, 'teams');
    if ($term) {
        if ($row_id && !get_term_meta($term->term_id,'api_row_id',true)) update_term_meta($term->term_id,'api_row_id',$row_id);
        if (!empty($image_file) && !get_term_meta($term->term_id,'brand_image',true)) {
            $uploaded = alba_mg_sideload_image_url(((strpos($image_file, 'http') === 0) ? $image_file : 'https://imgs.ysscores.com/teams/150/'.$image_file), $name);
            if ($uploaded) update_term_meta($term->term_id,'brand_image',$uploaded);
        }
        return $term->term_id;
    }

    $slug   = sanitize_title($name);
    $result = wp_insert_term($name,'teams',['slug'=>$slug]);
    if (is_wp_error($result)) $result = wp_insert_term($name,'teams',['slug'=>$slug.'-'.time()]);
    if (is_wp_error($result)) return null;

    $term_id = $result['term_id'];
    if ($row_id) update_term_meta($term_id,'api_row_id',$row_id);
    if (!empty($image_file)) {
        $uploaded = alba_mg_sideload_image_url(((strpos($image_file, 'http') === 0) ? $image_file : 'https://imgs.ysscores.com/teams/150/'.$image_file), $name);
        if ($uploaded) update_term_meta($term_id,'brand_image',$uploaded);
    }
    return $term_id;
}

// ─────────────────────────────────────────────
//  Helper: sideload image from URL
// ─────────────────────────────────────────────
function alba_mg_sideload_image_url($url, $title='') {
    if (empty($url)) return false;
    require_once ABSPATH.'wp-admin/includes/media.php';
    require_once ABSPATH.'wp-admin/includes/file.php';
    require_once ABSPATH.'wp-admin/includes/image.php';
    $tmp = download_url($url, 15);
    if (is_wp_error($tmp)) return false;
    $ext          = pathinfo(parse_url($url,PHP_URL_PATH),PATHINFO_EXTENSION) ?: 'png';
    $file_array   = ['name'=>sanitize_title($title).'.'.$ext,'tmp_name'=>$tmp];
    $attachment_id = media_handle_sideload($file_array, 0, $title);
    @unlink($tmp);
    return is_wp_error($attachment_id) ? false : wp_get_attachment_url($attachment_id);
}

// ─────────────────────────────────────────────
//  Helper: get or create championship term
// ─────────────────────────────────────────────
function alba_mg_get_or_create_championship($name, $champ_id) {
    if (empty($name)) return null;
    $term = get_term_by('name',$name,'championship');
    if ($term) return $term->term_id;
    $slug   = sanitize_title($name.'-'.$champ_id);
    $term   = get_term_by('slug',$slug,'championship');
    if ($term) return $term->term_id;
    $result = wp_insert_term($name,'championship',['slug'=>$slug]);
    return is_wp_error($result) ? null : $result['term_id'];
}

// ─────────────────────────────────────────────
//  AJAX: Publish selected matches
// ─────────────────────────────────────────────
add_action('wp_ajax_alba_mg_publish', function() {
    check_ajax_referer('alba_mg_nonce','nonce');
    $matches = json_decode(stripslashes($_POST['matches'] ?? '[]'), true);
    if (empty($matches)) wp_send_json_error('لا توجد مباريات للنشر');

    $results = [];
    foreach ($matches as $match) {
        $match_id    = sanitize_text_field((string)($match['match_id'] ?? ''));
        $home_row_id = intval($match['home_team']['row_id'] ?? 0);
        $away_row_id = intval($match['away_team']['row_id'] ?? 0);
        $home        = sanitize_text_field(alba_mg_fix_team_name_by_id($match['home_team']['title'] ?? '', $home_row_id));
        $away        = sanitize_text_field(alba_mg_fix_team_name_by_id($match['away_team']['title'] ?? '', $away_row_id));
        $home_img    = sanitize_text_field($match['home_team']['image'] ?? '');
        $away_img    = sanitize_text_field($match['away_team']['image'] ?? '');
        $league      = sanitize_text_field($match['championship']['title'] ?? '');
        $champ_id    = intval($match['championship']['id'] ?? 0);
        // Custom league name overrides
        $league_name_overrides = [ 77059 => 'كأس العالم 2026™' ];
        if ( isset($league_name_overrides[$champ_id]) ) {
            $league = $league_name_overrides[$champ_id];
        }
        $match_date  = sanitize_text_field($match['match_date'] ?? '');
        $match_time  = sanitize_text_field($match['match_time'] ?? '');
        $channel     = sanitize_text_field($match['channel'] ?? '');
        $commentator = sanitize_text_field($match['commentator'] ?? '');

        // Check if already exists
        $existing = get_posts([
            'post_type'   => 'alba-matches',
            'meta_query'  => ['relation'=>'OR',['key'=>'AlbaCardIdField','value'=>$match_id],['key'=>'matchId','value'=>$match_id]],
            'post_status' => 'any',
            'numberposts' => 1,
        ]);

        $home_team_id  = alba_mg_get_or_create_team($home, $home_img, $home_row_id);
        $away_team_id  = alba_mg_get_or_create_team($away, $away_img, $away_row_id);
        $champ_term_id = alba_mg_get_or_create_championship($league, $champ_id);

        $post_status     = get_option('alba_mg_post_status','publish');
        $title_tpl       = get_option('alba_mg_title_template','مباراة {HomeTeam} و{AwayTeam} في {Championship} بتاريخ {MatchDate}');
        $slug_tpl        = get_option('alba_mg_slug_template','');
        $slug_lang       = get_option('alba_mg_slug_lang','ar');
        $alt_url_default = get_option('alba_mg_alt_url_default','');
        $content_tpl     = get_option('alba_mg_content_template','');

        if (strpos((string)$match_id, '365_') === 0) {
            $details_early = [
                'home_score'   => intval($match['home_scores'] ?? 0),
                'away_score'   => intval($match['away_scores'] ?? 0),
                'event_status' => $match['event_status'] ?? 'not_ended',
                'stadium'      => '',
                'channel'      => '',
                'commentator'  => '',
            ];
        } else {
            $details_early = alba_mg_fetch_match_details($match_id);
        }
        $extra_tpl = [
            'stadium'     => $details_early['stadium']     ?? '',
            'channel'     => $details_early['channel']     ?? $channel,
            'commentator' => $details_early['commentator'] ?? $commentator,
        ];

        $title     = alba_mg_apply_template($title_tpl, $home, $away, $league, $match_date, $match_time, $extra_tpl);
        $post_name = '';
        if (!empty($slug_tpl)) {
            // لو اللغة إنجليزي، اجلب الأسماء من api-en
            $slug_home   = $home;
            $slug_away   = $away;
            $slug_league = $league;
            if ($slug_lang === 'en') {
                $en_names = alba_mg_fetch_en_names($match_id, $match_date);
                if ($en_names) {
                    $slug_home   = $en_names['home'];
                    $slug_away   = $en_names['away'];
                    $slug_league = $en_names['league'];
                }
            }
            $slug_raw  = alba_mg_apply_template($slug_tpl,$slug_home,$slug_away,$slug_league,$match_date,$match_time,$extra_tpl);
            if ($slug_lang === 'en') $slug_raw = str_replace('و', 'vs', $slug_raw);
            $post_name = sanitize_title($slug_raw);
        }
        $content   = !empty($content_tpl) ? alba_mg_apply_template($content_tpl,$home,$away,$league,$match_date,$match_time,$extra_tpl) : alba_mg_build_content($home,$away,$league,$match_date,$match_time);

        // If already exists → UPDATE meta only
        if (!empty($existing)) {
            $post_id = $existing[0]->ID;
            update_post_meta($post_id,'team_first',  $home_team_id);
            update_post_meta($post_id,'team_second', $away_team_id);
            if ($match_date) update_post_meta($post_id,'event_date', date('Ymd',strtotime($match_date)));
            update_post_meta($post_id,'event_start', $match_date.' '.$match_time.alba_mg_tz_string());
            if ($match_time) update_post_meta($post_id,'event_time', $match_time);
            $ch  = $extra_tpl['channel'];
            $com = $extra_tpl['commentator'];
            $sta = $extra_tpl['stadium'];
            if ($com) update_post_meta($post_id,'commentator',  $com);
            if ($ch)  update_post_meta($post_id,'channel_name', $ch);
            if ($sta) update_post_meta($post_id,'stadium',      $sta);
            if ($champ_term_id) wp_set_post_terms($post_id,[$champ_term_id],'championship');
            $results[] = ['match_id'=>$match_id,'post_id'=>$post_id,'title'=>$title,'status'=>'updated','message'=>'تم التحديث','edit_url'=>get_edit_post_link($post_id,'raw'),'view_url'=>get_permalink($post_id)];
            continue;
        }

        // Create new post
        $post_args = [
            'post_title'   => $title,
            'post_content' => $content,
            'post_status'  => $post_status,
            'post_type'    => 'alba-matches',
            'post_date'    => current_time('mysql'),
        ];
        if (!empty($post_name)) $post_args['post_name'] = $post_name;
        if ($champ_term_id) $post_args['tax_input'] = ['championship'=>[$champ_term_id]];

        $post_id = wp_insert_post($post_args);
        if (is_wp_error($post_id)) {
            $results[] = ['match_id'=>$match_id,'title'=>"$home vs $away",'status'=>'error','message'=>$post_id->get_error_message()];
            continue;
        }

        if ($champ_term_id) wp_set_post_terms($post_id,[$champ_term_id],'championship');

        // Save meta fields
        update_post_meta($post_id,'AlbaCardIdField', $match_id);
        update_post_meta($post_id,'matchId',         $match_id);
        update_post_meta($post_id,'team_first',      $home_team_id);
        update_post_meta($post_id,'team_second',     $away_team_id);
        if ($match_date) update_post_meta($post_id,'event_date', date('Ymd',strtotime($match_date)));
        update_post_meta($post_id,'event_start', $match_date.' '.$match_time.alba_mg_tz_string());
        if ($match_time) update_post_meta($post_id,'event_time', $match_time);

        $real_status         = alba_mg_normalize_status($details_early['event_status'] ?? 'not_ended');
        $real_home_score     = $details_early['home_score']     ?? 0;
        $real_away_score     = $details_early['away_score']     ?? 0;
        $real_home_score_pen = $details_early['home_score_pen'] ?? '';
        $real_away_score_pen = $details_early['away_score_pen'] ?? '';

        update_post_meta($post_id,'event_status',      $real_status);
        update_post_meta($post_id,'team_first_score',  $real_home_score);
        update_post_meta($post_id,'team_second_score', $real_away_score);
        if ($real_home_score_pen !== '') update_post_meta($post_id,'team_first_score_pen',  $real_home_score_pen);
        if ($real_away_score_pen !== '') update_post_meta($post_id,'team_second_score_pen', $real_away_score_pen);

        $sta = $extra_tpl['stadium'];
        $ch  = $extra_tpl['channel'];
        $com = $extra_tpl['commentator'];
        if ($com) update_post_meta($post_id,'commentator',  $com);
        if ($ch)  update_post_meta($post_id,'channel_name', $ch);
        if ($sta) update_post_meta($post_id,'stadium',      $sta);
        if (!empty($alt_url_default)) update_post_meta($post_id,'alt_url', $alt_url_default);

        // ACF field key references
        if ($home_team_id) update_post_meta($post_id,'_team_first',   'field_582be0ffe7364');
        if ($away_team_id) update_post_meta($post_id,'_team_second',  'field_582be13fe7365');
        if ($match_date)   update_post_meta($post_id,'_event_date',   'field_582faf63ad4ee');
        if ($match_time)   update_post_meta($post_id,'_event_time',   'field_582be2d78a4b9');
        update_post_meta($post_id,'_event_status',  'field_582fbb22fbd44');
        if ($com) update_post_meta($post_id,'_commentator',  'field_582be25bb10fb');
        if ($ch)  update_post_meta($post_id,'_channel_name', 'field_583568d7f89ec');

        // Prime cache with events + lineup
        alba_mg_prime_match_cache($post_id, $match_id);

        $results[] = ['match_id'=>$match_id,'post_id'=>$post_id,'title'=>$title,'status'=>'success','message'=>'تم النشر بنجاح','edit_url'=>get_edit_post_link($post_id,'raw'),'view_url'=>get_permalink($post_id)];
    }
    wp_send_json_success($results);
});

// ─────────────────────────────────────────────
//  Helper: normalize status values
// ─────────────────────────────────────────────
function alba_mg_normalize_status($raw) {
    $map = [
        'auto'=>'not_ended','not_started'=>'not_ended','notstarted'=>'not_ended','upcoming'=>'not_ended',
        'not_ended'=>'not_ended','comming-soon'=>'comming-soon','comming_soon'=>'comming-soon','soon'=>'comming-soon',
        'live'=>'live','inprogress'=>'live',
        'ended'=>'ended','ended_pens'=>'ended_pens',
        'postponed'=>'postponed','canceled'=>'canceled','cancelled'=>'canceled',
    ];
    return $map[$raw] ?? 'not_ended';
}

// ─────────────────────────────────────────────
//  Helper: parse match detail HTML
// ─────────────────────────────────────────────
function alba_mg_parse_detail_html($html) {
    $details = [];

    if (preg_match('/<div class="main-result">\s*<b[^>]*>(\d+)<\/b>.*?<b[^>]*>(\d+)<\/b>/su', $html, $sm)) {
        $details['home_score'] = intval($sm[1]);
        $details['away_score'] = intval($sm[2]);
    }
    if (preg_match('/<div class="other-result">\s*<b[^>]*>(\d+)<\/b>.*?<b[^>]*>(\d+)<\/b>/su', $html, $pm)) {
        $details['home_score_pen'] = intval($pm[1]);
        $details['away_score_pen'] = intval($pm[2]);
    }

    if (preg_match('/class="match-details[^"]*live-match[^"]*"/', $html)) {
        $details['event_status'] = 'live';
    } elseif (preg_match('/class="match-details[^"]*full-match[^"]*"/', $html)) {
        $details['event_status'] = preg_match('/<span[^>]*>([^<]*تأجل[^<]*)<\/span>/u', $html) ? 'postponed' : 'ended';
    } elseif (preg_match('/class="match-details[^"]*upcoming[^"]*"/', $html)) {
        $details['event_status'] = 'not_ended';
    }

    $info_html = $html;
    $marker    = 'tab-content-item inner-match-tab-content details active';
    $start     = strpos($html, $marker);
    if ($start !== false) {
        $info_html = substr($html, $start);
        $next = strpos($info_html,'tab-content-item inner-match-tab-content',strlen($marker));
        if ($next !== false) $info_html = substr($info_html, 0, $next);
    }

    // Stadium
    $stadium_pos = strpos($info_html,'<div class="title">ملعب المباراة</div>');
    if ($stadium_pos !== false) {
        $after = substr($info_html, $stadium_pos+strlen('<div class="title">ملعب المباراة</div>'));
        if (preg_match('/<div class="content">\s*(?:<a[^>]*>\s*)?([^<]+?)\s*(?:<\/a>)?\s*<\/div>/su', $after, $sm)) {
            $details['stadium'] = trim(preg_replace('/\s+/',' ',$sm[1]));
        }
    }

    $placeholders = ['القناة','المعلق','غير معروف','غير مدرج','-','—',''];
    $collapse_pos = strpos($info_html,'collapse-content');
    if ($collapse_pos !== false) {
        $collapse_html = substr($info_html,$collapse_pos);
        preg_match_all('/<div class="match-info-item sub">\s*(.*?)\s*<\/div>\s*<\/div>\s*<\/div>/su',$collapse_html,$subs);
        foreach ($subs[1] as $sub_html) {
            if (empty($details['channel']) && preg_match('/<div class="title">\s*<a[^>]+class="channel_info"[^>]*>\s*([^<]+?)\s*<\/a>/su',$sub_html,$cm)) {
                $val = trim(preg_replace('/\s+/',' ',$cm[1]));
                if (!in_array($val,$placeholders)) $details['channel'] = alba_mg_fix_channel_name($val);
            }
            if (empty($details['commentator']) && preg_match('/<div class="content">\s*<a[^>]+href="[^"]*\/commentator\/[^"]*"[^>]*>\s*([^<]+?)\s*<\/a>/su',$sub_html,$rm)) {
                $val = trim(preg_replace('/\s+/',' ',$rm[1]));
                if (!in_array($val,$placeholders)) $details['commentator'] = $val;
            }
            if (!empty($details['channel']) && !empty($details['commentator'])) break;
        }
    }

    // Fallback
    foreach (['القناة'=>'channel','المعلق'=>'commentator'] as $arabic => $key) {
        if (!empty($details[$key])) continue;
        $search = '<div class="title">'.$arabic.'</div>';
        $pos = strpos($info_html,$search);
        if ($pos === false) continue;
        $after = substr($info_html,$pos+strlen($search));
        if (preg_match('/<div class="content">\s*(?:<a[^>]*>\s*)?([^<]+?)\s*(?:<\/a>)?\s*<\/div>/su',$after,$fm)) {
            $val = trim(preg_replace('/\s+/',' ',$fm[1]));
            if (!in_array($val,$placeholders)) {
                $details[$key] = ($key==='channel') ? alba_mg_fix_channel_name($val) : $val;
            }
        }
    }
    return $details;
}

// ─────────────────────────────────────────────
//  Helper: fetch match details from ysscores
// ─────────────────────────────────────────────
function alba_mg_fetch_match_details($match_id) {
    if (strpos((string)$match_id, '365_') === 0) return [];
    $url      = 'https://www.ysscores.com/ar/get_match_detail?home=&away=&home_img=&away_img=&match_id='.intval($match_id).'&home_link=&away_link=&_='.time();
    $response = wp_remote_get($url, ['timeout'=>10,'user-agent'=>'Mozilla/5.0']);
    if (is_wp_error($response)) return [];
    return alba_mg_parse_detail_html(wp_remote_retrieve_body($response));
}

// ─────────────────────────────────────────────
//  Helper: prime match cache (events + lineup)
//  يُستدعى عند إنشاء المقالة وعند التحديث اليدوي
// ─────────────────────────────────────────────
function alba_mg_prime_match_cache($post_id, $match_id) {
    if (!$post_id || !$match_id) return;
    if (strpos((string)$match_id, '365_') === 0) return;

    // ── Events ──────────────────────────────
    $existing_events = get_post_meta($post_id, 'aspi_cached_events', true);
    $events_url = 'https://www.ysscores.com/ar/get_match_detail?home=&away=&home_img=&away_img=&match_id='.intval($match_id).'&home_link=&away_link=&_='.time();
    $events_res = wp_remote_get($events_url, ['timeout'=>15,'user-agent'=>'Mozilla/5.0']);
    if (!is_wp_error($events_res)) {
        $events_data = alba_mg_parse_events_html(wp_remote_retrieve_body($events_res));
        if (!empty($events_data['has_data']) && !empty($events_data['events'])) {
            $events_html = alba_mg_render_events_php($events_data['events']);
            if ($events_html) {
                update_post_meta($post_id, 'aspi_cached_events', $events_html);
            }
        }
        // لو الـ API ما رجعش أحداث، نسيب الكاش القديم زي ما هو
    }

    // ── Lineup ──────────────────────────────
    $existing_lineup = get_post_meta($post_id, 'aspi_cached_lineup', true);
    $lineup_url = 'https://www.ysscores.com/ar/match_lineup?match_code='.intval($match_id);
    $lineup_res = wp_remote_get($lineup_url, ['timeout'=>15,'user-agent'=>'Mozilla/5.0','headers'=>['Referer'=>'https://www.ysscores.com/','Accept'=>'text/html,application/xhtml+xml']]);
    if (!is_wp_error($lineup_res)) {
        $lineup_data = alba_mg_parse_lineup_players(wp_remote_retrieve_body($lineup_res));
        if (!empty($lineup_data['has_data'])) {
            $lineup_html = alba_mg_render_lineup_php($lineup_data);
            if ($lineup_html) {
                update_post_meta($post_id, 'aspi_cached_lineup', $lineup_html);
            }
        }
        // لو الـ API ما رجعش تشكيلة، نسيب الكاش القديم زي ما هو
    }
}

// ── PHP renderer: Events ────────────────────
function alba_mg_render_events_php($events) {
    if (empty($events)) return '';
    $status_icons = [
        'goal'         => ['icon'=>'⚽',    'label'=>'هدف'],
        'goal_own'     => ['icon'=>'⚽🔴',  'label'=>'هدف عكسي'],
        'yellow'       => ['icon'=>'🟨',    'label'=>'بطاقة صفراء'],
        'yellow_red'   => ['icon'=>'🟥',    'label'=>'بطاقة حمراء'],
        'red'          => ['icon'=>'🟥',    'label'=>'بطاقة حمراء'],
        'substitution' => ['icon'=>'🔄',    'label'=>'تبديل'],
        'miss'         => ['icon'=>'🎯',    'label'=>'فرصة ضائعة'],
        'post'         => ['icon'=>'🏃',    'label'=>'في العارضة'],
        'other'        => ['icon'=>'•',     'label'=>''],
    ];
    $html = '<ul class="alba-events-list">';
    foreach ($events as $ev) {
        $type  = $ev['type'] ?? 'other';
        $meta  = $status_icons[$type] ?? $status_icons['other'];
        $side  = ($ev['team'] ?? '') === 'away' ? ' alba-ev-away' : ' alba-ev-home';
        $min   = !empty($ev['minute'])   ? '<span class="alba-ev-min">'    . esc_html($ev['minute'])   . '\'</span>' : '';
        $player = !empty($ev['player'])  ? '<span class="alba-ev-player">' . esc_html($ev['player'])   . '</span>'
                : (!empty($ev['event_name']) ? '<span class="alba-ev-player">' . esc_html($ev['event_name']) . '</span>' : '');
        $secondary = '';
        if (!empty($ev['player_secondary'])) {
            $secondary = $type === 'substitution'
                ? '<span class="alba-ev-secondary">← ' . esc_html($ev['player_secondary']) . '</span>'
                : '<span class="alba-ev-secondary">🅰 ' . esc_html($ev['player_secondary']) . '</span>';
        }
        $html .= '<li class="alba-event-item' . $side . '">'
               . '<span class="alba-ev-icon" title="' . esc_attr($meta['label']) . '">' . $meta['icon'] . '</span>'
               . '<span class="alba-ev-body">' . $min . '<span class="alba-ev-names">' . $player . $secondary . '</span></span>'
               . '</li>';
    }
    return $html . '</ul>';
}

// ── PHP renderer: Lineup (tactical pitch SVG) ─
function alba_mg_render_lineup_php($d) {
    $home_players = $d['home_players'] ?? [];
    $away_players = $d['away_players'] ?? [];
    if (empty($home_players) && empty($away_players)) return '';

    $hn = esc_html($d['home_team_name'] ?? 'الفريق الأول');
    $an = esc_html($d['away_team_name'] ?? 'الفريق الثاني');
    $hf = $d['home_formation'] ?? '';
    $af = $d['away_formation'] ?? '';
    $hc = $d['home_coach'] ?? '';
    $ac = $d['away_coach'] ?? '';

    $home_starters = array_values(array_filter($home_players, fn($p) => empty($p['is_sub'])));
    $away_starters = array_values(array_filter($away_players, fn($p) => empty($p['is_sub'])));
    $home_subs     = array_values(array_filter($home_players, fn($p) => !empty($p['is_sub'])));
    $away_subs     = array_values(array_filter($away_players, fn($p) => !empty($p['is_sub'])));

    $short_name = function($name) {
        $parts = preg_split('/\s+/', trim($name ?? ''));
        $s = count($parts) >= 2 ? $parts[0] . ' ' . $parts[count($parts)-1] : ($name ?? '');
        return mb_strlen($s) > 14 ? mb_substr($s, 0, 13) . '.' : $s;
    };

    /* ── Landscape dot ── */
    $dot_land = function($x, $y, $player, $col, $glow) use ($short_name) {
        $num  = esc_html($player['number'] ?? '');
        $name = esc_html($short_name($player['name'] ?? ''));
        $cap  = !empty($player['captain']) ? ' ©' : '';
        $nw   = min(mb_strlen($name) * 6.2 + 10, 78);
        $nx   = $x - $nw / 2; $ny = $y + 21;
        return '<circle cx="'.$x.'" cy="'.$y.'" r="20" fill="'.$glow.'" opacity="0.25"/>'
             . '<circle cx="'.$x.'" cy="'.$y.'" r="16" fill="'.$col.'" stroke="#fff" stroke-width="2"/>'
             . '<text x="'.$x.'" y="'.($y+5).'" text-anchor="middle" fill="#fff" font-size="12" font-weight="700" font-family="Arial,sans-serif">'.$num.'</text>'
             . '<rect x="'.$nx.'" y="'.$ny.'" width="'.$nw.'" height="14" rx="3" fill="rgba(0,0,0,0.6)"/>'
             . '<text x="'.$x.'" y="'.($ny+10).'" text-anchor="middle" fill="#fff" font-size="10" font-family="Arial,sans-serif">'.$name.$cap.'</text>';
    };

    /* ── Portrait dot ── */
    $dot_port = function($x, $y, $player, $col, $glow) use ($short_name) {
        $num  = esc_html($player['number'] ?? '');
        $name = esc_html($short_name($player['name'] ?? ''));
        $cap  = !empty($player['captain']) ? ' ©' : '';
        $nw   = min(mb_strlen($name) * 6.0 + 10, 72);
        $nx   = $x - $nw / 2; $ny = $y + 19;
        return '<circle cx="'.$x.'" cy="'.$y.'" r="18" fill="'.$glow.'" opacity="0.25"/>'
             . '<circle cx="'.$x.'" cy="'.$y.'" r="14" fill="'.$col.'" stroke="#fff" stroke-width="1.8"/>'
             . '<text x="'.$x.'" y="'.($y+5).'" text-anchor="middle" fill="#fff" font-size="11" font-weight="700" font-family="Arial,sans-serif">'.$num.'</text>'
             . '<rect x="'.$nx.'" y="'.$ny.'" width="'.$nw.'" height="14" rx="3" fill="rgba(0,0,0,0.6)"/>'
             . '<text x="'.$x.'" y="'.($ny+10).'" text-anchor="middle" fill="#fff" font-size="9.5" font-family="Arial,sans-serif">'.$name.$cap.'</text>';
    };

    /* ── Calc landscape positions ── */
    $calc_land = function($players, $formation, $side) {
        $px1=16;$px2=744;$py1=18;$py2=442;
        $rows=[1];
        if ($formation) foreach (explode('-',$formation) as $n) { $n=intval($n); if($n>0)$rows[]=$n; }
        if (count($rows)===1) {
            $rows = [
                count(array_filter($players,fn($p)=>($p['position']??'')==='GK'))  ?: 1,
                count(array_filter($players,fn($p)=>($p['position']??'')==='DEF')) ?: 4,
                count(array_filter($players,fn($p)=>($p['position']??'')==='MID')) ?: 3,
                count(array_filter($players,fn($p)=>($p['position']??'')==='FWD')) ?: 3,
            ];
        }
        $halfW=($px2-$px1)/2; $rowStep=$halfW/count($rows); $positions=[]; $idx=0;
        foreach ($rows as $ri=>$count) {
            $dist=($ri+0.5)*$rowStep;
            $x=$side==='home'?$px2-$dist:$px1+$dist;
            for($i=0;$i<$count;$i++){
                if($idx>=count($players))break;
                $y=$py1+(($py2-$py1)/($count+1))*($i+1);
                $positions[]=['x'=>round($x),'y'=>round($y),'player'=>$players[$idx]]; $idx++;
            }
        }
        return $positions;
    };

    /* ── Calc portrait positions ── */
    $calc_port = function($players, $formation, $side) {
        $px1=12;$px2=328;$py1=12;$py2=568;
        $midY=($py1+$py2)/2;
        $rows=[1];
        if ($formation) foreach (explode('-',$formation) as $n) { $n=intval($n); if($n>0)$rows[]=$n; }
        if (count($rows)===1) {
            $rows = [
                count(array_filter($players,fn($p)=>($p['position']??'')==='GK'))  ?: 1,
                count(array_filter($players,fn($p)=>($p['position']??'')==='DEF')) ?: 4,
                count(array_filter($players,fn($p)=>($p['position']??'')==='MID')) ?: 3,
                count(array_filter($players,fn($p)=>($p['position']??'')==='FWD')) ?: 3,
            ];
        }
        $halfH=$midY-$py1; $rowStep=$halfH/count($rows); $positions=[]; $idx=0;
        foreach ($rows as $ri=>$count) {
            $dist=($ri+0.5)*$rowStep;
            $y=$side==='home'?$py1+$dist:$py2-$dist;
            for($i=0;$i<$count;$i++){
                if($idx>=count($players))break;
                $x=$px1+(($px2-$px1)/($count+1))*($i+1);
                $positions[]=['x'=>round($x),'y'=>round($y),'player'=>$players[$idx]]; $idx++;
            }
        }
        return $positions;
    };

    /* ── Build landscape SVG ── */
    $build_land = function($hPos,$aPos) use ($dot_land) {
        $px1=16;$px2=744;$py1=18;$py2=442;
        $midX=($px1+$px2)/2;$midY=($py1+$py2)/2;
        $boxH=140;$boxW=58;$penH=65;$penW=24;
        $boxY=$midY-$boxH/2;$penY=$midY-$penH/2;
        $s='<defs><linearGradient id="albaG" x1="0" y1="0" x2="1" y2="0"><stop offset="0%" stop-color="#1f5c29"/><stop offset="50%" stop-color="#287833"/><stop offset="100%" stop-color="#1f5c29"/></linearGradient>'
          .'<linearGradient id="albaGH" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="rgba(255,255,255,0.04)"/><stop offset="100%" stop-color="rgba(0,0,0,0.1)"/></linearGradient></defs>';
        $s.='<rect x="'.$px1.'" y="'.$py1.'" width="'.($px2-$px1).'" height="'.($py2-$py1).'" rx="8" fill="url(#albaG)"/>';
        for($sx=$px1;$sx<$px2;$sx+=30) $s.='<rect x="'.$sx.'" y="'.$py1.'" width="15" height="'.($py2-$py1).'" fill="rgba(255,255,255,0.022)"/>';
        $s.='<rect x="'.$px1.'" y="'.$py1.'" width="'.($px2-$px1).'" height="'.($py2-$py1).'" rx="8" fill="url(#albaGH)"/>';
        $s.='<rect x="'.$px1.'" y="'.$py1.'" width="'.($px2-$px1).'" height="'.($py2-$py1).'" rx="8" fill="none" stroke="rgba(255,255,255,0.5)" stroke-width="1.5"/>';
        $s.='<line x1="'.$midX.'" y1="'.$py1.'" x2="'.$midX.'" y2="'.$py2.'" stroke="rgba(255,255,255,0.45)" stroke-width="1.2"/>';
        $s.='<circle cx="'.$midX.'" cy="'.$midY.'" r="46" fill="none" stroke="rgba(255,255,255,0.38)" stroke-width="1.2"/>';
        $s.='<circle cx="'.$midX.'" cy="'.$midY.'" r="4" fill="rgba(255,255,255,0.55)"/>';
        $s.='<rect x="'.($px2-$boxW).'" y="'.$boxY.'" width="'.$boxW.'" height="'.$boxH.'" fill="rgba(255,255,255,0.04)" stroke="rgba(255,255,255,0.4)" stroke-width="1.2"/>';
        $s.='<rect x="'.($px2-$penW).'" y="'.$penY.'" width="'.$penW.'" height="'.$penH.'" fill="none" stroke="rgba(255,255,255,0.3)" stroke-width="1"/>';
        $s.='<path d="M '.($px2-$boxW).' '.($midY-30).' Q '.($px2-$boxW-32).' '.$midY.' '.($px2-$boxW).' '.($midY+30).'" fill="none" stroke="rgba(255,255,255,0.28)" stroke-width="1"/>';
        $s.='<rect x="'.$px1.'" y="'.$boxY.'" width="'.$boxW.'" height="'.$boxH.'" fill="rgba(255,255,255,0.04)" stroke="rgba(255,255,255,0.4)" stroke-width="1.2"/>';
        $s.='<rect x="'.$px1.'" y="'.$penY.'" width="'.$penW.'" height="'.$penH.'" fill="none" stroke="rgba(255,255,255,0.3)" stroke-width="1"/>';
        $s.='<path d="M '.($px1+$boxW).' '.($midY-30).' Q '.($px1+$boxW+32).' '.$midY.' '.($px1+$boxW).' '.($midY+30).'" fill="none" stroke="rgba(255,255,255,0.28)" stroke-width="1"/>';
        foreach($hPos as $p) $s.=$dot_land($p['x'],$p['y'],$p['player'],'#1d4ed8','#3b82f6');
        foreach($aPos as $p) $s.=$dot_land($p['x'],$p['y'],$p['player'],'#b91c1c','#ef4444');
        return '<svg viewBox="0 0 760 460" xmlns="http://www.w3.org/2000/svg" class="alba-pitch-svg">'.$s.'</svg>';
    };

    /* ── Build portrait SVG ── */
    $build_port = function($hPos,$aPos) use ($dot_port) {
        $px1=12;$px2=328;$py1=12;$py2=568;
        $midX=($px1+$px2)/2;$midY=($py1+$py2)/2;
        $boxW=100;$boxH=44;$penW=50;$penH=20;
        $boxX=$midX-$boxW/2;$penX=$midX-$penW/2;
        $s='<defs><linearGradient id="albaGV" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#1f5c29"/><stop offset="50%" stop-color="#287833"/><stop offset="100%" stop-color="#1f5c29"/></linearGradient></defs>';
        $s.='<rect x="'.$px1.'" y="'.$py1.'" width="'.($px2-$px1).'" height="'.($py2-$py1).'" rx="8" fill="url(#albaGV)"/>';
        for($sy=$py1;$sy<$py2;$sy+=28) $s.='<rect x="'.$px1.'" y="'.$sy.'" width="'.($px2-$px1).'" height="14" fill="rgba(255,255,255,0.022)"/>';
        $s.='<rect x="'.$px1.'" y="'.$py1.'" width="'.($px2-$px1).'" height="'.($py2-$py1).'" rx="8" fill="none" stroke="rgba(255,255,255,0.5)" stroke-width="1.5"/>';
        $s.='<line x1="'.$px1.'" y1="'.$midY.'" x2="'.$px2.'" y2="'.$midY.'" stroke="rgba(255,255,255,0.45)" stroke-width="1.2"/>';
        $s.='<circle cx="'.$midX.'" cy="'.$midY.'" r="38" fill="none" stroke="rgba(255,255,255,0.38)" stroke-width="1.2"/>';
        $s.='<circle cx="'.$midX.'" cy="'.$midY.'" r="3.5" fill="rgba(255,255,255,0.55)"/>';
        $s.='<rect x="'.$boxX.'" y="'.$py1.'" width="'.$boxW.'" height="'.$boxH.'" fill="rgba(255,255,255,0.04)" stroke="rgba(255,255,255,0.4)" stroke-width="1.2"/>';
        $s.='<rect x="'.$penX.'" y="'.$py1.'" width="'.$penW.'" height="'.$penH.'" fill="none" stroke="rgba(255,255,255,0.3)" stroke-width="1"/>';
        $s.='<rect x="'.$boxX.'" y="'.($py2-$boxH).'" width="'.$boxW.'" height="'.$boxH.'" fill="rgba(255,255,255,0.04)" stroke="rgba(255,255,255,0.4)" stroke-width="1.2"/>';
        $s.='<rect x="'.$penX.'" y="'.($py2-$penH).'" width="'.$penW.'" height="'.$penH.'" fill="none" stroke="rgba(255,255,255,0.3)" stroke-width="1"/>';
        foreach($hPos as $p) $s.=$dot_port($p['x'],$p['y'],$p['player'],'#1d4ed8','#3b82f6');
        foreach($aPos as $p) $s.=$dot_port($p['x'],$p['y'],$p['player'],'#b91c1c','#ef4444');
        return '<svg viewBox="0 0 340 580" xmlns="http://www.w3.org/2000/svg" class="alba-pitch-svg">'.$s.'</svg>';
    };

    /* ── Bench block under each team ── */
    $render_bench = function($team_name, $formation, $coach, $subs, $accent_class) use ($short_name) {
        $f_badge = $formation
            ? '<span class="alba-bench-form '.$accent_class.'-form">'.esc_html($formation).'</span>'
            : '';
        $items = '';
        foreach ($subs as $p) {
            $num_span = !empty($p['number'])
                ? '<span class="alba-sub-num">'.esc_html($p['number']).'</span>'
                : '';
            $items .= '<span class="alba-sub-pill">'.$num_span.'<span class="alba-sub-name">'.esc_html($short_name($p['name'] ?? '')).'</span></span>';
        }
        $coach_line = $coach
            ? '<div class="alba-bench-coach">👔 <span>'.esc_html($coach).'</span></div>'
            : '';
        $subs_list = $items
            ? '<div class="alba-sub-pill-label">🔄 البدلاء</div><div class="alba-subs-list">'.$items.'</div>'
            : '';
        return '<div class="alba-bench-block '.$accent_class.'">'
             . '<div class="alba-bench-header">'
             .   '<span class="alba-bench-team-name">'.$team_name.'</span>'
             .   $f_badge
             . '</div>'
             . $subs_list
             . $coach_line
             . '</div>';
    };

    /* ── Build ── */
    $hL = $calc_land($home_starters, $hf, 'home');
    $aL = $calc_land($away_starters, $af, 'away');
    $hP = $calc_port($home_starters, $hf, 'home');
    $aP = $calc_port($away_starters, $af, 'away');

    $land_svg = $build_land($hL, $aL);
    $port_svg = $build_port($hP, $aP);

    $h_bench = $render_bench($hn, $hf, $hc, $home_subs, 'alba-bench-home');
    $a_bench = $render_bench($an, $af, $ac, $away_subs, 'alba-bench-away');

    $coach_bar = ($hc || $ac)
        ? '<div class="alba-coach-bar">'
        . ($hc ? '<span class="alba-cbar-item">👔 '.esc_html($hc).'</span>' : '<span></span>')
        . '<span class="alba-cbar-sep">•</span>'
        . ($ac ? '<span class="alba-cbar-item">'.esc_html($ac).' 👔</span>' : '<span></span>')
        . '</div>'
        : '';

    $hf_badge = $hf ? '<span class="alba-form-badge alba-form-home">'.esc_html($hf).'</span>' : '';
    $af_badge = $af ? '<span class="alba-form-badge alba-form-away">'.esc_html($af).'</span>' : '';

    $out  = '<div class="alba-lineup-root">';
    $out .= '<div class="alba-lineup-header-bar">'
          . '<div class="alba-lh-team alba-lh-home">'.$hf_badge.'<span class="alba-lh-name">'.$hn.'</span></div>'
          . '<div class="alba-lh-vs">⚔️</div>'
          . '<div class="alba-lh-team alba-lh-away"><span class="alba-lh-name">'.$an.'</span>'.$af_badge.'</div>'
          . '</div>';
    $out .= '<div class="alba-pitch-shell alba-land">'.$land_svg.'</div>';
    $out .= '<div class="alba-pitch-shell alba-port">'.$port_svg.'</div>';
    $out .= '<div class="alba-coach-bar-wrap alba-land">'.$coach_bar.'</div>';
    $out .= '<div class="alba-benches-row">'.$h_bench.$a_bench.'</div>';
    $out .= '</div>';
    return $out;
}


// ─────────────────────────────────────────────
function alba_mg_build_content($home, $away, $league, $date, $time) {
    $date_ar      = $date ? date('j/n/Y',strtotime($date)) : '';
    $time_display = $time ? substr($time,0,5) : '';
    $content  = "<!-- wp:paragraph -->\n";
    $content .= "<p>تابع مباراة <strong>{$home}</strong> أمام <strong>{$away}</strong> ضمن منافسات <strong>{$league}</strong>";
    if ($date_ar)      $content .= " يوم {$date_ar}";
    if ($time_display) $content .= " على الساعة {$time_display}";
    $content .= ".</p>\n<!-- /wp:paragraph -->";
    return $content;
}

// ─────────────────────────────────────────────
//  AJAX: Update all match results for a date
// ─────────────────────────────────────────────
add_action('wp_ajax_alba_mg_update_results', function() {
    check_ajax_referer('alba_mg_nonce','nonce');
    $date     = sanitize_text_field($_POST['date'] ?? date('Y-m-d'));
    $leagues  = ALBA_MG_LEAGUES;
    $url      = ALBA_MG_API_BASE.$date.'/'.$leagues.'/%5B%5D/%5B%5D/L/120';
    $response = wp_remote_get($url,['timeout'=>20,'headers'=>['User-Agent'=>'Mozilla/5.0','Accept'=>'application/json'],'sslverify'=>false]);
    if (is_wp_error($response)) wp_send_json_error('فشل الاتصال بالـ API');

    $data    = json_decode(wp_remote_retrieve_body($response),true);
    $matches = $data['data'] ?? [];
    $updated = 0; $skipped = 0; $log = [];

    foreach ($matches as $match) {
        $match_id   = (string)($match['match_id'] ?? '');
        $home_score = isset($match['home_scores']) ? intval($match['home_scores']) : null;
        $away_score = isset($match['away_scores']) ? intval($match['away_scores']) : null;
        $is_live    = intval($match['live'] ?? 0);
        $status_num = intval($match['status'] ?? 0);

        $existing = get_posts(['post_type'=>'alba-matches','meta_query'=>['relation'=>'OR',['key'=>'AlbaCardIdField','value'=>$match_id],['key'=>'matchId','value'=>$match_id]],'post_status'=>'any','numberposts'=>1]);
        if (empty($existing)) { $skipped++; continue; }
        $post_id = $existing[0]->ID;

        if (!is_null($home_score)) update_post_meta($post_id,'team_first_score',  $home_score);
        if (!is_null($away_score)) update_post_meta($post_id,'team_second_score', $away_score);

        $wp_status = $is_live ? 'live' : (in_array($status_num,[3,4,5,14]) ? 'ended' : 'not_ended');
        update_post_meta($post_id,'event_status',$wp_status);

        $log[] = ['match_id'=>$match_id,'post_id'=>$post_id,'score'=>$home_score.'-'.$away_score,'status'=>$wp_status];
        $updated++;
    }
    wp_send_json_success(['updated'=>$updated,'skipped'=>$skipped,'log'=>$log]);
});

// ─────────────────────────────────────────────
//  AJAX: Update single match from detail API
// ─────────────────────────────────────────────
add_action('wp_ajax_alba_mg_update_single', function() {
    check_ajax_referer('alba_mg_nonce','nonce');
    $match_id = sanitize_text_field($_POST['match_id'] ?? '');
    if (empty($match_id)) wp_send_json_error('match_id مطلوب');

    $existing = get_posts(['post_type'=>'alba-matches','meta_query'=>['relation'=>'OR',['key'=>'AlbaCardIdField','value'=>$match_id],['key'=>'matchId','value'=>$match_id]],'post_status'=>'any','numberposts'=>1]);
    if (empty($existing)) wp_send_json_error('المباراة غير موجودة في الموقع');
    $post_id = $existing[0]->ID;

    $details         = alba_mg_fetch_match_details($match_id);
    $home_score      = $details['home_score']    ?? null;
    $away_score      = $details['away_score']    ?? null;
    $wp_status       = isset($details['event_status']) ? alba_mg_normalize_status($details['event_status']) : null;
    $channel         = $details['channel']       ?? '';
    $commentator     = $details['commentator']   ?? '';
    $home_score_pen  = $details['home_score_pen'] ?? null;
    $away_score_pen  = $details['away_score_pen'] ?? null;

    if (!is_null($home_score))    update_post_meta($post_id,'team_first_score',      $home_score);
    if (!is_null($away_score))    update_post_meta($post_id,'team_second_score',     $away_score);
    if (isset($home_score_pen))   update_post_meta($post_id,'team_first_score_pen',  $home_score_pen);
    if (isset($away_score_pen))   update_post_meta($post_id,'team_second_score_pen', $away_score_pen);
    if ($wp_status)               update_post_meta($post_id,'event_status',          $wp_status);
    if (!empty($channel))         update_post_meta($post_id,'channel_name',          $channel);
    if (!empty($commentator))     update_post_meta($post_id,'commentator',           $commentator);

    alba_mg_fix_event_start($post_id);

    if ($wp_status === 'ended') {
        delete_post_meta($post_id,'alt_url');
        update_post_meta($post_id,'_alt_url','field_584894153eb6b');
    }

    // تحديث الكاش فقط لو مفيش كاش موجود مسبقاً
    $has_cached_events = get_post_meta($post_id, 'aspi_cached_events', true);
    $has_cached_lineup = get_post_meta($post_id, 'aspi_cached_lineup', true);
    if (!$has_cached_events || !$has_cached_lineup) {
        alba_mg_prime_match_cache($post_id, $match_id);
    }

    wp_send_json_success(['post_id'=>$post_id,'home_score'=>$home_score,'away_score'=>$away_score,'status'=>$wp_status,'channel'=>$channel,'commentator'=>$commentator]);
});

// ─────────────────────────────────────────────
//  AJAX: Update alt_url for a published match
// ─────────────────────────────────────────────
add_action('wp_ajax_alba_mg_update_meta', function() {
    check_ajax_referer('alba_mg_nonce','nonce');
    $post_id  = intval($_POST['post_id'] ?? 0);
    $alt_url  = esc_url_raw($_POST['alt_url'] ?? '');
    $match_id = sanitize_text_field($_POST['match_id'] ?? '');
    if (!$post_id) wp_send_json_error('post_id مطلوب');

    if ($alt_url) {
        update_post_meta($post_id,'alt_url',$alt_url);
        update_post_meta($post_id,'_alt_url','field_584894153eb6b');
    } else {
        delete_post_meta($post_id,'alt_url');
    }

    $update_result = [];
    if ($match_id) {
        $details     = alba_mg_fetch_match_details($match_id);
        $home_score  = $details['home_score']   ?? null;
        $away_score  = $details['away_score']   ?? null;
        $wp_status   = isset($details['event_status']) ? alba_mg_normalize_status($details['event_status']) : null;
        $channel     = $details['channel']      ?? '';
        $commentator = $details['commentator']  ?? '';
        if (!is_null($home_score)) update_post_meta($post_id,'team_first_score',  $home_score);
        if (!is_null($away_score)) update_post_meta($post_id,'team_second_score', $away_score);
        if ($wp_status)            update_post_meta($post_id,'event_status',      $wp_status);
        if (!empty($channel))      update_post_meta($post_id,'channel_name',      $channel);
        if (!empty($commentator))  update_post_meta($post_id,'commentator',       $commentator);
        $update_result = ['score'=>$home_score.'-'.$away_score,'status'=>$wp_status,'channel'=>$channel,'commentator'=>$commentator];
    }
    wp_send_json_success(array_merge(['message'=>'تم حفظ الرابط البديل'],$update_result));
});

// ─────────────────────────────────────────────
//  AJAX: Match Events (public)
// ─────────────────────────────────────────────
add_action('wp_ajax_alba_mg_match_events',        'alba_mg_handle_match_events');
add_action('wp_ajax_nopriv_alba_mg_match_events', 'alba_mg_handle_match_events');
function alba_mg_handle_match_events() {
    if (!check_ajax_referer('alba_match_events_nonce','nonce',false)) wp_send_json_error(['message'=>'طلب غير صالح'],403);
    $post_id  = intval($_POST['post_id']  ?? 0);
    $match_id = sanitize_text_field($_POST['match_id'] ?? '');
    if (!$match_id && $post_id) $match_id = intval(get_post_meta($post_id,'AlbaCardIdField',true));
    if (empty($match_id)) wp_send_json_error(['message'=>'لم يتم العثور على معرّف المباراة']);

    $cache_key = 'alba_events_'.$match_id;
    $cached    = get_transient($cache_key);
    if ($cached !== false) { wp_send_json_success($cached); return; }

    $url      = 'https://www.ysscores.com/ar/get_match_detail?home=&away=&home_img=&away_img=&match_id='.$match_id.'&home_link=&away_link=&_='.time();
    $response = wp_remote_get($url,['timeout'=>15,'user-agent'=>'Mozilla/5.0']);
    if (is_wp_error($response)) {
        if ($post_id) { $stored = get_post_meta($post_id,'alba_match_events',true); if (!empty($stored)) { wp_send_json_success(json_decode($stored,true)); return; } }
        wp_send_json_error(['message'=>'فشل الاتصال بالخادم']);
    }

    $html    = wp_remote_retrieve_body($response);
    $events  = alba_mg_parse_events_html($html);
    $is_live = strpos($html,'live-match') !== false;
    if ($post_id && !empty($events['events'])) update_post_meta($post_id,'alba_match_events',wp_json_encode($events));
    set_transient($cache_key,$events,$is_live ? 60 : 600);
    wp_send_json_success($events);
}

// ─────────────────────────────────────────────
//  Helper: parse events HTML
// ─────────────────────────────────────────────
function alba_mg_parse_events_html($html) {
    $result = ['events'=>[],'has_data'=>false];
    $marker = 'tab-content-item inner-match-tab-content events';
    $start  = strpos($html,$marker);
    if ($start === false) return $result;
    $section = substr($html,$start);
    $next    = strpos($section,'tab-content-item inner-match-tab-content',strlen($marker));
    if ($next !== false) $section = substr($section,0,$next);

    preg_match_all('/<div[^>]+class="[^"]*match-event-item[^"]*"[^>]*>.*?(?=<div[^>]+class="[^"]*match-event-item|$)/su',$section,$matches);
    $items   = $matches[0] ?? [];
    if (empty($items)) return $result;

    $events   = [];
    $seen_ids = [];
    $status_map = ['1'=>'goal','2'=>'yellow','3'=>'red','4'=>'yellow_red','5'=>'goal_own','8'=>'substitution','21'=>'miss','22'=>'post'];

    foreach ($items as $item_html) {
        if (strpos($item_html,'start-end-match') !== false) continue;
        $event = [];
        if (preg_match('/<a[^>]+class="[^"]*comm_pop[^"]*"([^>]+)>/su',$item_html,$anchor)) {
            $attrs = $anchor[1];
            if (preg_match('/\bevent_id="(\d+)"/',$attrs,$m)) { if (in_array($m[1],$seen_ids)) continue; $seen_ids[] = $m[1]; $event['id'] = $m[1]; }
            if (preg_match('/\bstatus="(\d+)"/',$attrs,$m))   { $event['type'] = $status_map[$m[1]] ?? 'other'; $event['status'] = $m[1]; }
            if (preg_match('/\bevent_name="([^"]+)"/',$attrs,$m)) $event['event_name'] = $m[1];
            if (preg_match('/\bmin="(\d+)"/',$attrs,$m))          $event['minute']     = $m[1];
            if (preg_match('/\bplayer_a="([^"]+)"/',$attrs,$m))   $event['player']     = $m[1];
            if (preg_match('/\bplayer_s="([^"]+)"/',$attrs,$m))   $event['player_secondary'] = $m[1];
            if (preg_match('/class="[^"]*t-side\s+team-(a|b)[^"]*"/',$item_html,$m)) $event['team'] = $m[1]==='a'?'home':'away';
        }
        if (empty($event['team']) && preg_match('/class="[^"]*for-team-(a|b)[^"]*"/',$item_html,$m)) $event['team'] = $m[1]==='a'?'home':'away';
        if (empty($event['minute']) && preg_match('/<div class="time[^"]*">\s*(\d+)\'/',$item_html,$m)) $event['minute'] = $m[1];
        if (!empty($event['minute']) || !empty($event['player'])) $events[] = $event;
    }
    $result['events']   = $events;
    $result['has_data'] = !empty($events);
    return $result;
}

// ─────────────────────────────────────────────
//  AJAX: Match Lineup (public)
// ─────────────────────────────────────────────
add_action('wp_ajax_alba_mg_match_lineup',        'alba_mg_handle_match_lineup');
add_action('wp_ajax_nopriv_alba_mg_match_lineup', 'alba_mg_handle_match_lineup');
function alba_mg_handle_match_lineup() {
    if (!check_ajax_referer('alba_match_events_nonce','nonce',false)) wp_send_json_error(['message'=>'طلب غير صالح'],403);
    $post_id  = intval($_POST['post_id']  ?? 0);
    $match_id = sanitize_text_field($_POST['match_id'] ?? '');
    if (!$match_id && $post_id) $match_id = intval(get_post_meta($post_id,'AlbaCardIdField',true));
    if (empty($match_id)) wp_send_json_error(['message'=>'لم يتم العثور على معرّف المباراة']);

    $cache_key = 'alba_lineup_'.$match_id;
    $cached    = get_transient($cache_key);
    if ($cached !== false) { wp_send_json_success($cached); return; }

    $lineup_url = 'https://www.ysscores.com/ar/match_lineup?match_code='.$match_id;
    $response   = wp_remote_get($lineup_url,['timeout'=>15,'user-agent'=>'Mozilla/5.0','headers'=>['Referer'=>'https://www.ysscores.com/','Accept'=>'text/html,application/xhtml+xml']]);
    if (is_wp_error($response)) {
        if ($post_id) { $stored = get_post_meta($post_id,'alba_match_lineup',true); if (!empty($stored)) { wp_send_json_success(json_decode($stored,true)); return; } }
        wp_send_json_error(['message'=>'فشل الاتصال بالخادم']);
    }
    $html   = wp_remote_retrieve_body($response);
    $lineup = alba_mg_parse_lineup_players($html);
    if ($post_id && !empty($lineup['has_data'])) update_post_meta($post_id,'alba_match_lineup',wp_json_encode($lineup));
    set_transient($cache_key,$lineup,60);
    wp_send_json_success($lineup);
}

// ─────────────────────────────────────────────
//  AJAX: Match Stats (public)
// ─────────────────────────────────────────────
add_action('wp_ajax_alba_mg_match_stats',        'alba_mg_handle_match_stats');
add_action('wp_ajax_nopriv_alba_mg_match_stats', 'alba_mg_handle_match_stats');
function alba_mg_handle_match_stats() {
    if (!check_ajax_referer('alba_match_events_nonce','nonce',false)) wp_send_json_error(['message'=>'طلب غير صالح'],403);
    $post_id  = intval($_POST['post_id']  ?? 0);
    $match_id = sanitize_text_field($_POST['match_id'] ?? '');
    if (!$match_id && $post_id) $match_id = intval(get_post_meta($post_id,'AlbaCardIdField',true));
    if (empty($match_id)) wp_send_json_error(['message'=>'لم يتم العثور على معرّف المباراة']);

    $cache_key = 'alba_stats_'.$match_id;
    $cached    = get_transient($cache_key);
    if ($cached !== false) { wp_send_json_success($cached); return; }

    $url      = 'https://www.ysscores.com/ar/get_match_detail?home=&away=&home_img=&away_img=&match_id='.$match_id.'&home_link=&away_link=&_='.time();
    $response = wp_remote_get($url,['timeout'=>15,'user-agent'=>'Mozilla/5.0']);
    if (is_wp_error($response)) {
        if ($post_id) { $stored = get_post_meta($post_id,'alba_match_stats',true); if (!empty($stored)) { wp_send_json_success(json_decode($stored,true)); return; } }
        wp_send_json_error(['message'=>'فشل الاتصال بالخادم']);
    }
    $html    = wp_remote_retrieve_body($response);
    $stats   = alba_mg_parse_stats_html($html);
    $is_live = strpos($html,'live-match') !== false;
    if ($post_id && !empty($stats['has_data'])) update_post_meta($post_id,'alba_match_stats',wp_json_encode($stats));
    set_transient($cache_key,$stats,$is_live ? 60 : 600);
    wp_send_json_success($stats);
}

function alba_mg_parse_stats_html($html) {
    $result = ['has_data'=>false,'sections'=>[]];
    $marker = 'tab-content-item inner-match-tab-content stats';
    $start  = strpos($html,$marker);
    if ($start === false) return $result;
    $section = substr($html,$start);
    $next    = strpos($section,'tab-content-item inner-match-tab-content',strlen($marker));
    if ($next !== false) $section = substr($section,0,$next);

    preg_match_all('/<div class="match-block-item">(.*?)<\/div>\s*<\/div>\s*<\/div>/su',$section,$blocks);
    if (empty($blocks[0])) return $result;

    foreach ($blocks[0] as $block_html) {
        $section_title = '';
        if (preg_match('/<div class="section-title">\s*([^<]+)\s*<\/div>/su',$block_html,$m)) $section_title = trim($m[1]);
        $items = [];

        if (preg_match('/<div class="team-item team-a">\s*([\d.]+\s*%?)\s*<\/div>.*?<div class="progress-value">([^<]+)<\/div>.*?<div class="team-item team-b">\s*([\d.]+\s*%?)\s*<\/div>/su',$block_html,$pm)) {
            $items[] = ['title'=>trim($pm[2]),'home_value'=>trim($pm[1]),'away_value'=>trim($pm[3]),'home_pct'=>intval($pm[1]),'away_pct'=>100-intval($pm[1])];
        }
        preg_match_all('/<div class="progress-state-item">(.*?)<\/div>\s*<\/div>\s*<\/div>/su',$block_html,$state_items);
        foreach ($state_items[0] as $item_html) {
            if (!preg_match('/<span>([^<]+)<\/span>\s*<span class="title">([^<]+)<\/span>\s*<span>([^<]+)<\/span>/su',$item_html,$im)) continue;
            $home_pct=50; $away_pct=50;
            if (preg_match('/class="line-progress"[^>]*>.*?data-value="(\d+)"/su',$item_html,$pp)) { $home_pct=intval($pp[1]); $away_pct=100-$home_pct; }
            $items[] = ['title'=>trim($im[2]),'home_value'=>trim($im[1]),'away_value'=>trim($im[3]),'home_pct'=>$home_pct,'away_pct'=>$away_pct];
        }
        if (!empty($items)) $result['sections'][] = ['title'=>$section_title,'items'=>$items];
    }
    $result['has_data'] = !empty($result['sections']);
    return $result;
}

// ─────────────────────────────────────────────
//  Helper: parse lineup JSON from ysscores
// ─────────────────────────────────────────────
function alba_mg_parse_lineup_players($html) {
    $result = ['has_data'=>false,'home_formation'=>'','away_formation'=>'','home_players'=>[],'away_players'=>[]];
    $data   = json_decode($html,true);
    if (empty($data) || empty($data['lineup'])) { $result['raw']=substr($html,0,1000); return $result; }

    $info        = $data['info']   ?? [];
    $lineup_data = $data['lineup'] ?? [];
    $bench_data  = $data['substitutions'] ?? $data['bench'] ?? $data['sub'] ?? [];

    $home_team_id = (string)($info['home_team'] ?? '');
    $away_team_id = (string)($info['away_team'] ?? '');
    $result['home_formation'] = $info['home_formation'] ?? '';
    $result['away_formation'] = $info['away_formation'] ?? '';

    $position_order = ['G'=>'GK','D'=>'DEF','M'=>'MID','F'=>'FWD','S'=>'FWD'];
    $home_lineup = $lineup_data[$home_team_id] ?? [];
    $away_lineup = $lineup_data[$away_team_id] ?? [];
    $home_bench  = $bench_data[$home_team_id]  ?? [];
    $away_bench  = $bench_data[$away_team_id]  ?? [];

    $home_extracted     = alba_extract_team_players($home_lineup,$position_order);
    $away_extracted     = alba_extract_team_players($away_lineup,$position_order);
    $home_bench_players = alba_extract_sub_players($home_bench);
    $away_bench_players = alba_extract_sub_players($away_bench);
    if (empty($home_bench_players)) $home_bench_players = alba_extract_subs_from_lineup($home_lineup,$position_order);
    if (empty($away_bench_players)) $away_bench_players = alba_extract_subs_from_lineup($away_lineup,$position_order);

    $home_players = array_merge($home_extracted['starters'],$home_bench_players);
    $away_players = array_merge($away_extracted['starters'],$away_bench_players);
    if (empty($home_players) && empty($away_players)) { $result['raw']=substr($html,0,1000); return $result; }

    $result['has_data']       = true;
    $result['home_players']   = $home_players;
    $result['away_players']   = $away_players;
    $result['home_coach']     = $info['home_coach']['title'] ?? '';
    $result['away_coach']     = $info['away_coach']['title'] ?? '';
    $result['home_team_name'] = $info['home_team_title'] ?? $info['home_name'] ?? '';
    $result['away_team_name'] = $info['away_team_title'] ?? $info['away_name'] ?? '';
    return $result;
}

function alba_extract_team_players($team_data, $position_order) {
    $starters=[]; $subs=[];
    foreach ($position_order as $pos_key=>$pos_label) {
        if (empty($team_data[$pos_key])) continue;
        $row = $team_data[$pos_key]; ksort($row);
        foreach ($row as $entry) {
            $p    = $entry['player'] ?? [];
            $type = $entry['type']   ?? 'lineup';
            if (empty($p['title'])) continue;
            $player = ['name'=>$p['title'],'number'=>(string)($p['player_number']??''),'position'=>$pos_label,'is_sub'=>($type==='sub'),'rating'=>$entry['rating']??'','captain'=>!empty($entry['captain'])];
            ($type==='sub') ? ($subs[]=$player) : ($starters[]=$player);
        }
    }
    return ['starters'=>$starters,'subs'=>$subs];
}

function alba_extract_sub_players($sub_team_data) {
    $players=[];
    if (empty($sub_team_data)) return $players;
    foreach ($sub_team_data as $entry) {
        $p     = isset($entry['player']) ? $entry['player'] : $entry;
        $title = $p['title'] ?? $p['name'] ?? '';
        if (empty($title)) continue;
        $players[] = ['name'=>$title,'number'=>(string)($p['player_number']??$p['number']??''),'position'=>'','is_sub'=>true];
    }
    return $players;
}

function alba_extract_subs_from_lineup($lineup_data, $position_order) {
    $subs=[];
    foreach ($position_order as $pos_key=>$pos_label) {
        if (empty($lineup_data[$pos_key])) continue;
        foreach ($lineup_data[$pos_key] as $entry) {
            if (($entry['type']??'') === 'sub' || ($entry['substitute_time']??null) !== null) {
                $p = $entry['player'] ?? [];
                if (empty($p['title'])) continue;
                $subs[] = ['name'=>$p['title'],'number'=>(string)($p['player_number']??''),'position'=>$pos_label,'is_sub'=>true];
            }
        }
    }
    return $subs;
}

// ─────────────────────────────────────────────
//  AJAX: Save HTML Snapshot to post_meta
// ─────────────────────────────────────────────
add_action('wp_ajax_alba_mg_save_html_snapshot',        'alba_mg_save_html_snapshot');
add_action('wp_ajax_nopriv_alba_mg_save_html_snapshot', 'alba_mg_save_html_snapshot');
function alba_mg_save_html_snapshot() {
    if (!check_ajax_referer('alba_match_events_nonce','nonce',false)) wp_send_json_error('nonce غير صالح',403);
    $post_id = intval($_POST['post_id'] ?? 0);
    $section = sanitize_key($_POST['section'] ?? '');
    $html    = $_POST['html'] ?? '';
    if (!$post_id || !in_array($section,['events','lineup'],true) || empty($html)) wp_send_json_error('بيانات ناقصة');

    $allowed_tags = wp_kses_allowed_html('post');
    $allowed_tags['span']['class']=['aria-selected'=>true];
    $allowed_tags['li']['class']=true;
    $allowed_tags['ul']['class']=true;
    $allowed_tags['div']['class']=true;
    $allowed_tags['div']['dir']=true;
    $allowed_tags['button']['class']=true;
    $allowed_tags['button']['data-tab']=true;
    $allowed_tags['button']['type']=true;
    $allowed_tags['button']['aria-selected']=true;
    $allowed_tags['button']['onclick']=true;
    $clean_html = wp_kses($html,$allowed_tags);
    $meta_key   = 'aspi_cached_'.$section;
    update_post_meta($post_id,$meta_key,$clean_html);
    wp_send_json_success(['saved'=>$meta_key,'length'=>strlen($clean_html)]);
}

// ─────────────────────────────────────────────
//  Debug AJAX endpoints (admin only)
// ─────────────────────────────────────────────
add_action('wp_ajax_alba_mg_debug_events_raw', function() {
    check_ajax_referer('alba_mg_nonce','nonce');
    $match_id = sanitize_text_field($_POST['match_id'] ?? '');
    $url      = 'https://www.ysscores.com/ar/get_match_detail?home=&away=&home_img=&away_img=&match_id='.$match_id.'&home_link=&away_link=&_='.time();
    $response = wp_remote_get($url,['timeout'=>15,'user-agent'=>'Mozilla/5.0']);
    $html     = wp_remote_retrieve_body($response);
    $marker   = 'tab-content-item inner-match-tab-content events';
    $start    = strpos($html,$marker);
    $section  = '';
    if ($start !== false) { $section=substr($html,$start); $next=strpos($section,'tab-content-item inner-match-tab-content',strlen($marker)); if($next!==false)$section=substr($section,0,$next); }
    wp_send_json_success(['section_found'=>$start!==false,'section_length'=>strlen($section),'section_raw'=>substr($section,0,3000),'parsed'=>alba_mg_parse_events_html($html)]);
});

add_action('wp_ajax_alba_mg_debug_details', function() {
    check_ajax_referer('alba_mg_nonce','nonce');
    $match_id = sanitize_text_field($_POST['match_id'] ?? '');
    wp_send_json_success(['details'=>alba_mg_fetch_match_details($match_id)]);
});

// ─────────────────────────────────────────────
//  AJAX: Get known channels & commentators list
// ─────────────────────────────────────────────
add_action('wp_ajax_alba_mg_get_channel_list', function() {
    check_ajax_referer('alba_mg_nonce','nonce');

    global $wpdb;

    // Get distinct channel names from post meta
    $channels = $wpdb->get_col(
        "SELECT DISTINCT meta_value FROM {$wpdb->postmeta}
         WHERE meta_key = 'channel_name'
           AND meta_value != ''
         ORDER BY meta_value ASC
         LIMIT 200"
    );

    // Get distinct commentators from post meta
    $commentators = $wpdb->get_col(
        "SELECT DISTINCT meta_value FROM {$wpdb->postmeta}
         WHERE meta_key = 'commentator'
           AND meta_value != ''
         ORDER BY meta_value ASC
         LIMIT 200"
    );

    wp_send_json_success([
        'channels'     => array_values(array_filter($channels)),
        'commentators' => array_values(array_filter($commentators)),
    ]);
});

add_action('wp_ajax_alba_mg_debug_meta', function() {
    check_ajax_referer('alba_mg_nonce','nonce');
    $post_id = intval($_POST['post_id'] ?? 0);
    if (!$post_id) wp_send_json_error('post_id مطلوب');
    $meta = get_post_meta($post_id);
    $keys = ['event_start','event_date','event_time','AlbaCardIdField','matchId','event_status'];
    $out  = [];
    foreach ($keys as $k) $out[$k] = $meta[$k][0] ?? 'غير موجود';
    wp_send_json_success($out);
});

// ─────────────────────────────────────────────
//  Shortcode: [alba_match_sections]
// ─────────────────────────────────────────────
add_shortcode('alba_match_sections','alba_mg_shortcode_sections');
function alba_mg_shortcode_sections($atts) {
    $post_id     = get_the_ID();
    if (!$post_id) return '';
    $events_html = get_post_meta($post_id,'aspi_cached_events',true);
    $lineup_html = get_post_meta($post_id,'aspi_cached_lineup',true);
    if (!$events_html && !$lineup_html) return '';

    $tabs=[]; $panels=[];
    if ($events_html) { $tabs[]=['key'=>'events','icon'=>'⚡','label'=>'أحداث المباراة']; $panels[]=['key'=>'events','body'=>$events_html]; }
    if ($lineup_html) { $tabs[]=['key'=>'lineup','icon'=>'🧩','label'=>'التشكيلة'];        $panels[]=['key'=>'lineup','body'=>$lineup_html]; }
    $first = $tabs[0]['key'];

    $nav = '<div class="aspi-tabs-nav" role="tablist" dir="rtl">';
    foreach ($tabs as $t) {
        $active = $t['key']===$first ? ' aspi-tab-active' : '';
        $nav .= sprintf('<button class="aspi-tab-btn%s" data-tab="%s" type="button" onclick="return false;" aria-selected="%s"><span class="aspi-tab-icon">%s</span><span class="aspi-tab-label">%s</span></button>',$active,esc_attr($t['key']),$t['key']===$first?'true':'false',$t['icon'],esc_html($t['label']));
    }
    $nav .= '</div>';

    $panels_html = '';
    foreach ($panels as $p) {
        $active = $p['key']===$first;
        $panels_html .= sprintf('<div class="aspi-tab-panel%s" data-panel="%s"%s><div class="aspi-panel-body">%s</div></div>',$active?' aspi-panel-active':'',esc_attr($p['key']),$active?'':' style="display:none"',$p['body']);
    }

    static $assets_printed = false;
    $assets = '';
    if (!$assets_printed) { $assets_printed=true; $assets=_aspi_shortcode_assets(); }
    return $assets.'<div class="aspi-match-sections" dir="rtl">'.$nav.'<div class="aspi-panels-wrap">'.$panels_html.'</div></div>';
}

function _aspi_shortcode_assets(): string {
    return '<style>
.aspi-match-sections{direction:rtl;font-family:inherit;margin:20px 0}
.aspi-tabs-nav{display:flex;background:rgba(0,0,0,0.08);border-radius:12px 12px 0 0;overflow:hidden;border:1px solid rgba(0,0,0,0.12);border-bottom:none}
.aspi-tab-btn{flex:1;display:flex;align-items:center;justify-content:center;gap:7px;padding:14px 10px;background:transparent;border:none;border-bottom:3px solid transparent;color:rgba(128,128,128,0.9);font-size:.85em;font-weight:700;font-family:inherit;cursor:pointer;white-space:nowrap;outline:none;user-select:none;transition:color .2s,background .2s}
.aspi-tab-btn:hover{background:rgba(0,0,0,0.05)}
.aspi-tab-btn.aspi-tab-active{color:#3b82f6;background:rgba(59,130,246,0.1);border-bottom-color:#3b82f6}
.aspi-tab-icon{font-size:1em;line-height:1;flex-shrink:0}
.aspi-panels-wrap{background:rgba(0,0,0,0.04);border:1px solid rgba(0,0,0,0.12);border-top:none;border-radius:0 0 12px 12px}
.aspi-tab-panel{animation:aspiFade .22s ease}
@keyframes aspiFade{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:translateY(0)}}
.aspi-panel-body{padding:20px 22px}
.aspi-events-list{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:4px}
.aspi-event-item{display:flex;align-items:center;gap:10px;padding:10px 13px;border-radius:8px;background:rgba(0,0,0,0.05);font-size:.85em;border:1px solid transparent;transition:border-color .15s}
.aspi-ev-away{flex-direction:row-reverse}
.aspi-ev-icon{font-size:1.1em;flex-shrink:0}
.aspi-ev-body{display:flex;align-items:center;gap:8px;flex:1}
.aspi-ev-away .aspi-ev-body{flex-direction:row-reverse}
.aspi-ev-min{background:#1e3a5f;color:#93c5fd;font-size:.78em;font-weight:700;padding:2px 8px;border-radius:20px;white-space:nowrap;flex-shrink:0}
.aspi-ev-names{display:flex;flex-direction:column;gap:2px;flex:1}
.aspi-ev-player{font-weight:600}
.aspi-ev-secondary{font-size:.78em;opacity:.65}
.aspi-lineup-wrap{display:grid;grid-template-columns:1fr 1fr;gap:16px}
@media(max-width:560px){.aspi-lineup-wrap{grid-template-columns:1fr}}
.aspi-lineup-header{display:flex;align-items:center;justify-content:space-between;font-size:.78em;font-weight:700;color:#f59e0b;padding-bottom:8px;margin-bottom:10px;border-bottom:1px solid rgba(0,0,0,0.12)}
.aspi-formation{background:#1e3a5f;color:#93c5fd;padding:2px 8px;border-radius:20px;font-size:.9em;font-weight:700;letter-spacing:1px}
.aspi-player-list{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:3px}
.aspi-player-row{display:flex;align-items:center;gap:8px;padding:7px 10px;border-radius:7px;font-size:.82em;background:rgba(0,0,0,0.04);transition:background .15s}
.aspi-player-sub{opacity:.6}
.aspi-player-num{background:#1e3a5f;color:#93c5fd;font-size:.75em;font-weight:700;width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;flex-shrink:0}
.aspi-player-name{flex:1;font-weight:600}
.aspi-player-pos{font-size:.72em;font-weight:700;opacity:.6;padding:2px 5px;border-radius:4px;background:rgba(0,0,0,0.06)}
.aspi-player-cap{color:#f59e0b;font-weight:700;font-size:.75em;margin-right:3px}
.aspi-player-divider{font-size:.78em;opacity:.6;text-align:center;padding:7px 0;border-top:1px solid rgba(0,0,0,0.1);margin-top:4px;font-weight:600}
.aspi-coach{margin-top:10px;padding:8px 10px;border-radius:7px;font-size:.8em;opacity:.65;font-weight:600;text-align:center;border:1px solid rgba(0,0,0,0.1)}
@media(max-width:480px){.aspi-panel-body{padding:14px 15px}.aspi-tab-btn{padding:12px 8px;font-size:.78em}}
</style>
<script>
(function(){
document.addEventListener("click",function(e){
    var btn=e.target.closest(".aspi-tab-btn");
    if(!btn)return;
    e.preventDefault();e.stopPropagation();
    var key=btn.getAttribute("data-tab");
    var wrap=btn.closest(".aspi-match-sections");
    if(!wrap)return;
    wrap.querySelectorAll(".aspi-tab-btn").forEach(function(b){b.classList.remove("aspi-tab-active");b.setAttribute("aria-selected","false");});
    btn.classList.add("aspi-tab-active");btn.setAttribute("aria-selected","true");
    wrap.querySelectorAll(".aspi-tab-panel").forEach(function(p){
        if(p.getAttribute("data-panel")===key){p.classList.add("aspi-panel-active");p.style.display="";}
        else{p.classList.remove("aspi-panel-active");p.style.display="none";}
    });
},true);
})();
</script>';
}
