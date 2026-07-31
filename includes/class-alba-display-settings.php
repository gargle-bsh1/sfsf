<?php
/**
 * Alba Display Settings
 * Handles: section order (drag & drop), layout selection, feature toggles
 */

defined('ABSPATH') || exit;

class Alba_Display_Settings {

    const OPTION_SECTION_ORDER = 'alba_mg_section_order';
    const OPTION_LAYOUT        = 'alba_mg_layout';
    const OPTION_FEATURES      = 'alba_mg_features';

    /** Default section order */
    public static function default_sections() {
        return [
            'content' => [ 'label' => 'التفاصيل',              'icon' => '📺' ],
            'lineup'  => [ 'label' => 'التشكيلة وخطة اللعب',   'icon' => '🧩' ],
            'events'  => [ 'label' => 'أحداث المباراة',         'icon' => '⚡' ],
        ];
    }

    /** Get saved section order (returns ordered array of keys) */
    public static function get_section_order() {
        $saved = get_option(self::OPTION_SECTION_ORDER, '');
        $order = $saved ? array_filter(explode(',', $saved)) : array_keys(self::default_sections());
        // Ensure all default keys are included (forward-compat for new sections)
        $all_keys = array_keys(self::default_sections());
        foreach ($all_keys as $key) {
            if (!in_array($key, $order)) $order[] = $key;
        }
        return array_values($order);
    }

    /** Get active layout: 'classic' | 'tabs' */
    public static function get_layout() {
        return get_option(self::OPTION_LAYOUT, 'classic');
    }

    /** Get feature flags array */
    public static function get_features() {
        $defaults = [
            'fetch_events' => '1',
            'fetch_lineup' => '1',
        ];
        $saved = get_option(self::OPTION_FEATURES, '');
        if (!$saved) return $defaults;
        $parsed = json_decode($saved, true);
        return is_array($parsed) ? array_merge($defaults, $parsed) : $defaults;
    }

    /** Is a feature enabled? */
    public static function is_enabled($feature) {
        $features = self::get_features();
        return ($features[$feature] ?? '1') === '1';
    }

    /** Save all display settings from POST */
    public static function save_from_post() {
        // Section order
        $raw_order = sanitize_text_field($_POST['alba_section_order'] ?? '');
        $order     = array_filter(array_map('sanitize_key', explode(',', $raw_order)));
        $valid_keys = array_keys(self::default_sections());
        $order = array_values(array_intersect($order, $valid_keys));
        if (!empty($order)) {
            update_option(self::OPTION_SECTION_ORDER, implode(',', $order));
        }

        // Layout
        $layout = sanitize_text_field($_POST['alba_mg_layout'] ?? 'classic');
        if (in_array($layout, ['classic', 'tabs'])) {
            update_option(self::OPTION_LAYOUT, $layout);
        }

        // Features
        $feature_keys = ['fetch_events', 'fetch_lineup'];
        $features = [];
        foreach ($feature_keys as $fk) {
            $features[$fk] = isset($_POST['alba_feature_' . $fk]) ? '1' : '0';
        }
        update_option(self::OPTION_FEATURES, wp_json_encode($features));
    }

    /** Render the Display Settings panel (called from settings page) */
    public static function render_panel() {
        $sections  = self::default_sections();
        $order     = self::get_section_order();
        $layout    = self::get_layout();
        $features  = self::get_features();
        ?>
        <div class="alba-display-settings-wrap">

            <!-- ─── Section 1: Drag & Drop Order ─────────────────────── -->
            <div class="alba-settings-card alba-sortable-card">
                <div class="alba-settings-card-header">
                    <span>🔀 ترتيب أقسام صفحة المباراة</span>
                    <span class="alba-card-hint-inline">اسحب الصفوف لإعادة الترتيب</span>
                </div>
                <div class="alba-settings-card-body">
                    <p class="alba-settings-card-hint">يتحكم هذا الترتيب في تسلسل الأقسام على صفحة المباراة في الموقع.</p>

                    <input type="hidden" name="alba_section_order" id="alba-section-order-input"
                           value="<?php echo esc_attr(implode(',', $order)); ?>">

                    <ul id="alba-sortable-sections" class="alba-sortable-list">
                        <?php foreach ($order as $key):
                            $s = $sections[$key] ?? null;
                            if (!$s) continue; ?>
                        <li class="alba-sortable-item" data-key="<?php echo esc_attr($key); ?>">
                            <span class="alba-sort-handle">⠿</span>
                            <span class="alba-sort-icon"><?php echo $s['icon']; ?></span>
                            <span class="alba-sort-label"><?php echo esc_html($s['label']); ?></span>
                            <span class="alba-sort-badge"><?php echo esc_html(array_search($key, $order) + 1); ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>

            <!-- ─── Section 2: Layout Selection ──────────────────────── -->
            <div class="alba-settings-card">
                <div class="alba-settings-card-header">🖼️ تخطيط صفحة المباراة</div>
                <div class="alba-settings-card-body">
                    <div class="alba-layout-picker">

                        <label class="alba-layout-option <?php echo $layout === 'classic' ? 'active' : ''; ?>">
                            <input type="radio" name="alba_mg_layout" value="classic"
                                   <?php checked($layout, 'classic'); ?>>
                            <div class="alba-layout-preview alba-layout-classic">
                                <div class="lp-block"></div>
                                <div class="lp-block"></div>
                                <div class="lp-block"></div>
                            </div>
                            <span class="alba-layout-label">Classic</span>
                            <span class="alba-layout-desc">أقسام مرتبة عمودياً</span>
                        </label>

                        <label class="alba-layout-option <?php echo $layout === 'tabs' ? 'active' : ''; ?>">
                            <input type="radio" name="alba_mg_layout" value="tabs"
                                   <?php checked($layout, 'tabs'); ?>>
                            <div class="alba-layout-preview alba-layout-tabs">
                                <div class="lp-tabs">
                                    <div class="lp-tab active"></div>
                                    <div class="lp-tab"></div>
                                    <div class="lp-tab"></div>
                                </div>
                                <div class="lp-content"></div>
                            </div>
                            <span class="alba-layout-label">Tabs</span>
                            <span class="alba-layout-desc">تبويبات أفقية للتنقل</span>
                        </label>

                    </div>
                </div>
            </div>

            <!-- ─── Section 3: Feature Toggles ────────────────────────── -->
            <div class="alba-settings-card">
                <div class="alba-settings-card-header">🔧 تفعيل / تعطيل الميزات</div>
                <div class="alba-settings-card-body">
                    <p class="alba-settings-card-hint">عند تعطيل ميزة لن يتم جلبها أو عرضها على صفحة المباراة.</p>

                    <div class="alba-feature-toggles">

                        <div class="alba-feature-row">
                            <div class="alba-feature-info">
                                <span class="alba-feature-icon">⚡</span>
                                <div>
                                    <div class="alba-feature-name">سحب أحداث المباراة</div>
                                    <div class="alba-feature-desc">الأهداف والبطاقات والتبديلات</div>
                                </div>
                            </div>
                            <label class="alba-toggle">
                                <input type="checkbox" name="alba_feature_fetch_events"
                                       id="feature-fetch-events" value="1"
                                       <?php checked($features['fetch_events'], '1'); ?>>
                                <span class="alba-toggle-slider"></span>
                            </label>
                        </div>

                        <div class="alba-feature-row">
                            <div class="alba-feature-info">
                                <span class="alba-feature-icon">🧩</span>
                                <div>
                                    <div class="alba-feature-name">سحب التشكيلة وخطة اللعب</div>
                                    <div class="alba-feature-desc">التشكيلة الأساسية والبدلاء والمدرب</div>
                                </div>
                            </div>
                            <label class="alba-toggle">
                                <input type="checkbox" name="alba_feature_fetch_lineup"
                                       id="feature-fetch-lineup" value="1"
                                       <?php checked($features['fetch_lineup'], '1'); ?>>
                                <span class="alba-toggle-slider"></span>
                            </label>
                        </div>

                    </div>
                </div>
            </div>

        </div><!-- .alba-display-settings-wrap -->
        <?php
    }
}
