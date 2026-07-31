<?php
/**
 * Alba – 365Scores External Source Adapter
 * Compatible with PHP 7.4+
 *
 * يسحب مباريات من 365scores API ويحولها لنفس تنسيق بيانات ysscores
 * حتى يقدر البلجن ينشرها بنفس الطريقة العادية.
 */

defined('ABSPATH') || exit;

class Alba_365Scores_Source {

    const API_BASE             = 'https://webws.365scores.com/web/games/';
    const LANG_AR              = 27;
    const LANG_EN              = 1;
    const APP_TYPE             = 5;
    const OPTION_EXTERNAL_COMPS = 'alba_mg_365scores_competitions';

    public static function init() {
        add_action('admin_init', array(__CLASS__, 'register_settings'));
        add_action('wp_ajax_alba_mg_fetch_365',        array(__CLASS__, 'ajax_fetch'));
        add_action('wp_ajax_alba_mg_365_competitions',        array(__CLASS__, 'ajax_get_competitions'));
        add_action('wp_ajax_alba_mg_clear_365_cache',          array(__CLASS__, 'ajax_clear_cache'));
        add_action('wp_ajax_alba_mg_debug_365',                array(__CLASS__, 'ajax_debug'));
        add_action('wp_ajax_nopriv_alba_mg_365_competitions', array(__CLASS__, 'ajax_get_competitions'));
    }

    public static function register_settings() {
        // Already registered in main file via Alba_365Scores_Source::OPTION_EXTERNAL_COMPS
    }

    public static function sanitize_competitions($raw) {
        if (!is_string($raw)) return '[]';
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return '[]';
        $clean = array();
        foreach ($decoded as $item) {
            $id    = intval($item['id']    ?? 0);
            $label = sanitize_text_field($item['label'] ?? '');
            if ($id > 0) {
                $clean[] = array('id' => $id, 'label' => $label ?: 'بطولة ' . $id);
            }
        }
        return wp_json_encode($clean);
    }

    public static function get_competitions() {
        $raw = get_option(self::OPTION_EXTERNAL_COMPS, '[]');
        $arr = json_decode($raw, true);
        return is_array($arr) ? $arr : array();
    }

    public static function ajax_get_competitions() {
        wp_send_json_success(self::get_competitions());
    }

    public static function ajax_debug() {
        check_ajax_referer('alba_mg_nonce', 'nonce');
        $date    = sanitize_text_field($_POST['date'] ?? date('Y-m-d'));
        $comp_id = intval($_POST['comp_id'] ?? 0);
        if (!$comp_id) { wp_send_json_error('comp_id مطلوب'); return; }

        $raw = self::fetch_from_365($date, $comp_id, self::LANG_AR);
        if (is_wp_error($raw)) { wp_send_json_error($raw->get_error_message()); return; }

        $games = isset($raw['games']) ? $raw['games'] : [];
        $debug = [];
        foreach ($games as $g) {
            $debug[] = [
                'id'           => $g['id'] ?? '?',
                'statusGroup'  => $g['statusGroup'] ?? 'N/A',
                'statusType'   => $g['statusType']  ?? 'N/A',
                'gameTime'     => $g['gameTime']     ?? 'N/A',
                'gameTimeDisplay' => $g['gameTimeDisplay'] ?? 'N/A',
                'startTime'    => $g['startTime']    ?? 'N/A',
                'home'         => $g['homeCompetitor']['name'] ?? '?',
                'away'         => $g['awayCompetitor']['name'] ?? '?',
                'homeScore'    => $g['homeCompetitor']['score'] ?? '?',
                'awayScore'    => $g['awayCompetitor']['score'] ?? '?',
            ];
        }
        wp_send_json_success($debug);
    }

    public static function ajax_clear_cache() {
        check_ajax_referer('alba_mg_nonce', 'nonce');
        global $wpdb;
        $deleted = $wpdb->query(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_alba_365_%' OR option_name LIKE '_transient_timeout_alba_365_%'"
        );
        wp_send_json_success('تم مسح ' . intval($deleted / 2) . ' كاش بنجاح ✅');
    }

    public static function ajax_fetch() {
        check_ajax_referer('alba_mg_nonce', 'nonce');

        $date     = sanitize_text_field($_POST['date'] ?? date('Y-m-d'));
        $raw_ids  = isset($_POST['comp_ids']) ? (array) $_POST['comp_ids'] : array();
        $comp_ids = array_map('intval', $raw_ids);
        $force    = !empty($_POST['force']);

        if (empty($comp_ids)) {
            $saved    = self::get_competitions();
            $comp_ids = array_column($saved, 'id');
        }

        if (empty($comp_ids)) {
            wp_send_json_error('لا توجد بطولات خارجية مضافة. أضف Competition IDs من الإعدادات.');
            return;
        }

        $cache_key = 'alba_365_' . $date . '_' . md5(implode(',', $comp_ids));

        if (!$force) {
            $cached = get_transient($cache_key);
            if ($cached !== false) {
                $cached = self::enrich_with_publish_status($cached);
                wp_send_json_success($cached);
                return;
            }
        }

        $all_matches = array();
        foreach ($comp_ids as $comp_id) {
            $raw = self::fetch_from_365($date, $comp_id, self::LANG_AR);
            if (is_wp_error($raw)) continue;
            $normalized  = self::normalize_games($raw, $comp_id, $date);
            $all_matches = array_merge($all_matches, $normalized);
        }

        if (empty($all_matches)) {
            wp_send_json_error('لم يتم العثور على مباريات في 365scores لهذا التاريخ.');
            return;
        }

        set_transient($cache_key, $all_matches, 300);
        $all_matches = self::enrich_with_publish_status($all_matches);
        wp_send_json_success($all_matches);
    }

    public static function fetch_from_365($date, $comp_id, $lang_id = self::LANG_AR) {
        $dt       = DateTime::createFromFormat('Y-m-d', $date);
        $fmt_date = $dt ? $dt->format('d/m/Y') : date('d/m/Y');

        // بناء الـ URL يدوياً لتجنب encoding الـ / في التاريخ
        $url = self::API_BASE . '?appTypeId=' . self::APP_TYPE
             . '&langId='        . intval($lang_id)
             . '&timezoneName=Africa/Cairo'
             . '&userCountryId=36'
             . '&startDate='     . $fmt_date
             . '&endDate='       . $fmt_date
             . '&competitions='  . intval($comp_id);

        $response = wp_remote_get($url, array(
            'timeout'   => 20,
            'sslverify' => false,
            'headers'   => array(
                'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                'Accept'          => 'application/json, text/plain, */*',
                'Accept-Language' => 'ar,en;q=0.9',
                'Referer'         => 'https://www.365scores.com/',
                'Origin'          => 'https://www.365scores.com',
            ),
        ));

        if (is_wp_error($response)) {
            return new WP_Error('api_error', '365scores خطأ: ' . $response->get_error_message());
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code !== 200 || !is_array($data)) {
            return new WP_Error('api_error', '365scores أعاد كود ' . $code);
        }

        return $data;
    }

    public static function normalize_games($data, $comp_id, $requested_date = '') {
        $games        = isset($data['games'])        ? $data['games']        : array();
        $competitions = isset($data['competitions']) ? $data['competitions'] : array();
        $competitors  = isset($data['competitors'])  ? $data['competitors']  : array();

        // Build lookup maps
        $comp_map = array();
        foreach ($competitions as $c) {
            $comp_map[$c['id']] = $c;
        }
        $competitor_map = array();
        foreach ($competitors as $t) {
            $competitor_map[$t['id']] = $t;
        }

        $normalized = array();
        foreach ($games as $game) {
            $game_id   = intval($game['id'] ?? 0);
            $comp_data = isset($comp_map[$game['competitionId'] ?? $comp_id])
                         ? $comp_map[$game['competitionId'] ?? $comp_id]
                         : array();
            // اسم البطولة: نفضّل الـ label المحفوظ في الإعدادات
            $saved_comps  = self::get_competitions();
            $saved_label  = '';
            foreach ($saved_comps as $sc) {
                if (intval($sc['id']) === intval($comp_id)) {
                    $saved_label = trim($sc['label'] ?? '');
                    break;
                }
            }
            $comp_name_api = isset($comp_data['name']) ? trim($comp_data['name']) : '';
            $is_hebrew = $comp_name_api !== '' && preg_match('/[\x{0590}-\x{05FF}\x{FB1D}-\x{FB4F}]/u', $comp_name_api);

            if ($saved_label !== '') {
                // المستخدم كتب اسم في الإعدادات — استخدمه
                $comp_title = $saved_label;
            } elseif ($comp_name_api !== '' && !$is_hebrew) {
                // اسم الـ API عربي أو إنجليزي — استخدمه
                $comp_title = $comp_name_api;
            } else {
                // اسم عبري أو فارغ — اجلب الاسم الإنجليزي من الـ API
                $cache_key_en = 'alba_365_compname_ar_' . $comp_id;
                $en_name = get_transient($cache_key_en);
                if ($en_name === false) {
                    $raw_en = self::fetch_from_365(date('Y-m-d'), $comp_id, self::LANG_AR);
                    $en_comps = isset($raw_en['competitions']) ? $raw_en['competitions'] : [];
                    $en_name = '';
                    foreach ($en_comps as $ec) {
                        if (intval($ec['id']) === intval($comp_id)) {
                            $en_name = trim($ec['name'] ?? '');
                            break;
                        }
                    }
                    set_transient($cache_key_en, $en_name ?: 'comp_' . $comp_id, 86400);
                }
                $comp_title = $en_name ?: 'بطولة ' . $comp_id;
            }

            $home_id  = intval(isset($game['homeCompetitor']['id']) ? $game['homeCompetitor']['id'] : 0);
            $away_id  = intval(isset($game['awayCompetitor']['id']) ? $game['awayCompetitor']['id'] : 0);
            $home_obj = isset($competitor_map[$home_id]) ? $competitor_map[$home_id] : (isset($game['homeCompetitor']) ? $game['homeCompetitor'] : array());
            $away_obj = isset($competitor_map[$away_id]) ? $competitor_map[$away_id] : (isset($game['awayCompetitor']) ? $game['awayCompetitor'] : array());

            $home_title = isset($home_obj['name'])  ? $home_obj['name']  : (isset($game['homeCompetitor']['name']) ? $game['homeCompetitor']['name'] : 'فريق 1');
            $away_title = isset($away_obj['name'])  ? $away_obj['name']  : (isset($game['awayCompetitor']['name']) ? $game['awayCompetitor']['name'] : 'فريق 2');
            $home_img   = self::resolve_image($home_obj);
            $away_img   = self::resolve_image($away_obj);

            // Date & Time (UTC → Cairo)
            $start_time = isset($game['startTime']) ? $game['startTime'] : '';
            $match_date = '';
            $match_time = '';
            if ($start_time) {
                try {
                    $dt = new DateTime($start_time, new DateTimeZone('UTC'));
                    $dt->setTimezone(new DateTimeZone('Africa/Cairo'));
                    $match_date = $dt->format('Y-m-d');
                    $match_time = $dt->format('H:i:s');
                } catch (Exception $e) {
                    $match_date = substr($start_time, 0, 10);
                    $match_time = substr($start_time, 11, 8);
                }
            }

            $home_score_raw = isset($game['homeCompetitor']['score']) ? $game['homeCompetitor']['score'] : null;
            $away_score_raw = isset($game['awayCompetitor']['score']) ? $game['awayCompetitor']['score'] : null;

            // 365scores يُرجع -1 للمباريات التي لم تبدأ بعد — نعامله كـ null
            $home_score = (is_null($home_score_raw) || intval($home_score_raw) < 0) ? null : intval($home_score_raw);
            $away_score = (is_null($away_score_raw) || intval($away_score_raw) < 0) ? null : intval($away_score_raw);

            // لو التاريخ المطلوب مختلف عن تاريخ المباراة الفعلي — تجاهل
            if ($requested_date !== '' && $match_date !== '' && $match_date !== $requested_date) {
                continue;
            }

            // statusGroup: 1=upcoming, 2=live, 3=ended
            // ملاحظة: statusType مش موجود دايماً في الـ API
            $status_group = intval(isset($game['statusGroup']) ? $game['statusGroup'] : 1);

            // نحدد الحالة بناءً على statusGroup فقط
            $status_group = intval(isset($game['statusGroup']) ? $game['statusGroup'] : 1);
            $game_time_display = isset($game['gameTimeDisplay']) ? trim($game['gameTimeDisplay']) : '';
            $game_time_raw     = isset($game['gameTime']) ? intval($game['gameTime']) : -1;

            $status_text = trim($game['shortStatusText'] ?? ($game['statusText'] ?? ''));

            if (
                mb_strpos($status_text,'انتهت') !== false ||
                mb_strpos($status_text,'ركلات') !== false
            ) {
                $event_status = 'ended';
            } elseif (
                $game_time_display !== '' ||
                mb_strpos($status_text,'الشوط') !== false ||
                mb_strpos($status_text,'مباشر') !== false ||
                strpos($status_text,"'") !== false
            ) {
                $event_status = 'live';
            } else {
                $event_status = 'not_ended';
                if (is_null($home_score)) $home_score = 0;
                if (is_null($away_score)) $away_score = 0;
            }

            $live_minute  = isset($game['gameTimeDisplay']) ? $game['gameTimeDisplay'] : '';
            $match_id_str = '365_' . $game_id;

            $normalized[] = array(
                'match_id'          => $match_id_str,
                'match_date'        => $match_date,
                'match_time'        => $match_time,
                'home_team'         => array(
                    'title'  => $home_title,
                    'image'  => $home_img,
                    'row_id' => $home_id,
                ),
                'away_team'         => array(
                    'title'  => $away_title,
                    'image'  => $away_img,
                    'row_id' => $away_id,
                ),
                'championship'      => array(
                    'title' => $comp_title,
                    'id'    => $comp_id,
                ),
                'home_scores'       => $home_score,
                'away_scores'       => $away_score,
                'event_status'      => $event_status,
                'live'              => $event_status === 'live' ? 1 : 0,
                'live_minute'       => $live_minute,
                'channel_name'      => '',
                'commentator'       => '',
                '_source'           => '365scores',
                '_365_game_id'      => $game_id,
                '_365_comp_id'      => $comp_id,
                'already_published' => false,
                'post_id'           => null,
                'post_url'          => null,
                'alt_url'           => '',
            );
        }

        return $normalized;
    }

    private static function enrich_with_publish_status($matches) {
        global $wpdb;
        foreach ($matches as &$match) {
            $pid = $wpdb->get_var($wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
                 WHERE (pm.meta_key='AlbaCardIdField' OR pm.meta_key='matchId')
                   AND pm.meta_value = %s
                 AND p.post_status NOT IN ('trash','auto-draft') LIMIT 1",
                $match['match_id']
            ));
            if ($pid) {
                $match['already_published'] = true;
                $match['post_id']           = (int) $pid;
                $match['post_url']          = get_permalink($pid);
                $match['channel_name']      = get_post_meta($pid, 'channel_name', true) ?: '';
                $match['commentator']       = get_post_meta($pid, 'commentator',  true) ?: '';
                $match['alt_url']           = get_post_meta($pid, 'alt_url',      true) ?: '';
            }
        }
        unset($match);
        return $matches;
    }

    private static function resolve_image($team) {
        $id = intval(isset($team['id']) ? $team['id'] : 0);
        if (!$id) return '';
        return 'https://imagecache.365scores.com/image/upload/f_png,w_68,h_68,c_limit,q_auto:eco,dpr_2,d_Competitors:default1.png/v5/Competitors/' . $id;
    }

    public static function render_settings_panel() {
        $comps = self::get_competitions();
        ?>
        <div class="alba-settings-card" id="alba-365scores-panel">
            <div class="alba-settings-card-header">
                🌐 بطولات خارجية من 365Scores
            </div>
            <div class="alba-settings-card-body">
                <p class="alba-settings-card-hint">
                    أضف رقم (Competition ID) لأي بطولة من موقع 365scores.
                    مثلاً: رابط <code>https://www.365scores.com/ar/football/league/euro-u17-<strong>328</strong></code>
                    → الرقم هو <strong>328</strong>
                </p>
                <div id="alba-365-list">
                    <?php foreach ($comps as $c): ?>
                    <div class="alba-365-row" style="display:flex;gap:10px;align-items:center;margin-bottom:8px;">
                        <input type="number" class="alba-settings-input alba-365-id"
                               value="<?php echo esc_attr($c['id']); ?>"
                               placeholder="Competition ID" style="width:160px;" />
                        <input type="text" class="alba-settings-input alba-365-label"
                               value="<?php echo esc_attr($c['label']); ?>"
                               placeholder="اسم البطولة بالعربي (مهم لو الاسم مش عربي)" style="flex:1;" />
                        <button type="button" class="alba-btn alba-btn-ghost alba-365-remove"
                                style="color:#ef4444;padding:6px 12px;">✕</button>
                    </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" id="alba-365-add" class="alba-btn alba-btn-ghost" style="margin-top:6px;">
                    ➕ إضافة بطولة
                </button>
                <input type="hidden" name="<?php echo esc_attr(self::OPTION_EXTERNAL_COMPS); ?>"
                       id="alba-365-json"
                       value="<?php echo esc_attr(wp_json_encode($comps)); ?>" />
            </div>
        </div>
        <script>
        (function(){
            function collectRows(){
                var rows=document.querySelectorAll('#alba-365-list .alba-365-row');
                var result=[];
                rows.forEach(function(r){
                    var id=parseInt(r.querySelector('.alba-365-id').value)||0;
                    var lbl=r.querySelector('.alba-365-label').value.trim();
                    if(id>0) result.push({id:id,label:lbl||'بطولة '+id});
                });
                document.getElementById('alba-365-json').value=JSON.stringify(result);
            }
            function addRow(id,lbl){
                var div=document.createElement('div');
                div.className='alba-365-row';
                div.style='display:flex;gap:10px;align-items:center;margin-bottom:8px;';
                div.innerHTML='<input type="number" class="alba-settings-input alba-365-id" value="'+(id||'')+'" placeholder="Competition ID" style="width:160px;" />'
                    +'<input type="text" class="alba-settings-input alba-365-label" value="'+(lbl||'')+'" placeholder="اسم البطولة بالعربي (مهم لو الاسم مش عربي)" style="flex:1;" />'
                    +'<button type="button" class="alba-btn alba-btn-ghost alba-365-remove" style="color:#ef4444;padding:6px 12px;">✕</button>';
                document.getElementById('alba-365-list').appendChild(div);
                div.querySelector('.alba-365-remove').addEventListener('click',function(){div.remove();collectRows();});
                div.querySelectorAll('input').forEach(function(i){i.addEventListener('input',collectRows);});
            }
            document.querySelectorAll('.alba-365-remove').forEach(function(btn){
                btn.addEventListener('click',function(){btn.closest('.alba-365-row').remove();collectRows();});
            });
            document.querySelectorAll('#alba-365-list input').forEach(function(i){i.addEventListener('input',collectRows);});
            document.getElementById('alba-365-add').addEventListener('click',function(){addRow('','');});
        })();
        </script>
        <?php
    }
}

Alba_365Scores_Source::init();
