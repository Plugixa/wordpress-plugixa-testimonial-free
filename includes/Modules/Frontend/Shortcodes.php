<?php
/**
 * @package   PlugixaTestimonial
 * @copyright Copyright (C) 2026 Plugixa (https://plugixa.com)
 * @license   GNU General Public License v2 or later
 * @link      https://www.gnu.org/licenses/gpl-2.0.html
 */

namespace PlugixaTestimonial\Modules\Frontend;

if (!defined('ABSPATH')) { exit; }

use PlugixaTestimonial\Core\Cache;
use PlugixaTestimonial\Core\Kses;

/**
 * Frontend Shortcodes - [plugixa_testimonial] and [plugixa_testimonial_form]
 */
class Shortcodes {

    /** Handle for the main frontend script. */
    const FRONTEND_HANDLE = 'plugixa-testimonial-frontend';

    public function register(): void {
        add_shortcode('plugixa_testimonial', [$this, 'render_testimonials']);
        add_shortcode('plugixa_testimonial_form', [$this, 'render_form']);

        // Deprecated plural alias. The tag shipped as [plugixa_testimonials] during
        // pre-release; every other plugin in the family addresses its primary display
        // shortcode in the singular ([plugixa_faq], [plugixa_team], [plugixa_recipe]),
        // and the plural also read oddly beside [plugixa_testimonial_form]. Kept
        // registered so content written against the old tag keeps rendering.
        add_shortcode('plugixa_testimonials', [$this, 'render_testimonials']);
    }

    /**
     * Render testimonials display shortcode
     * Usage: [plugixa_testimonial id="1"] or with direct attributes
     */
    public function render_testimonials($atts): string {
        $atts = shortcode_atts([
            'id'               => 0,
            'view_id'          => 0,
            'view'             => '',
            'category'         => '',
            'limit'            => 0,
            'orderby'          => '',
            'order'            => '',
            'featured_only'    => '',
            'min_rating'       => 0,
            'show_photo'       => '',
            'show_rating'      => '',
            'show_role'        => '',
            'show_company'     => '',
            'show_date'        => '',
            'show_website'     => '',
            'show_quote_icon'  => '',
            'dark_mode'        => '',
            'pagination'       => '',
            'pagination_style' => '',
            'per_page'         => 0,
            'schema'           => '',
        ], $atts, 'plugixa_testimonial');

        $shortcode_id = (int) $atts['id'];

        // Load shortcode config
        $config = [];
        $view_config = [];

        if ($shortcode_id > 0) {
            global $wpdb;
            $sc_table = $wpdb->prefix . 'plugixatestimonial_shortcodes';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; WordPress core has no API for it. Table names are bound as identifiers with %i and every value through prepare(). Object-cache invalidation for these tables is centralised on the REST lifecycle (see PlugixaTestimonial\Core\Cache::register()); admin CRUD reads are intentionally uncached so an editor always sees the row they just wrote.
            $sc_row = $wpdb->get_row(
                $wpdb->prepare("SELECT config FROM %i WHERE id = %d", $sc_table, $shortcode_id),
                ARRAY_A
            );
            if ($sc_row) {
                $config = json_decode($sc_row['config'], true) ?: [];
            }
        }

        // Merge directly-passed attributes as overrides
        if (!empty($atts['category'])) {
            $cat_parts = array_map('trim', explode(',', $atts['category']));
            $all_numeric = array_reduce($cat_parts, fn($carry, $v) => $carry && is_numeric($v), true);
            if ($all_numeric) {
                $config['categories'] = array_map('intval', $cat_parts);
            } else {
                // Lookup category IDs by name or slug
                global $wpdb;
                $cat_table = $wpdb->prefix . 'plugixatestimonial_categories';
                $cat_list  = implode(',', $cat_parts);
                // FIND_IN_SET keeps the placeholder count fixed, so the query text is a
                // constant literal for any number of names/slugs.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; WordPress core has no API for it. The table name is bound as an identifier with %i and every value through prepare(). Object-cache invalidation for these tables is centralised on the REST lifecycle (see PlugixaTestimonial\Core\Cache::register()); admin CRUD reads are intentionally uncached so an editor always sees the row they just wrote.
                $cat_ids = $wpdb->get_col(
                    $wpdb->prepare("SELECT id FROM %i WHERE FIND_IN_SET(name, %s) OR FIND_IN_SET(slug, %s)", $cat_table, $cat_list, $cat_list)
                );
                $config['categories'] = array_map('intval', $cat_ids);
            }
        }
        if ((int) $atts['limit'] > 0) {
            $config['limit'] = (int) $atts['limit'];
        }
        if (!empty($atts['orderby'])) {
            $config['orderby'] = sanitize_key($atts['orderby']);
        }
        if (!empty($atts['order'])) {
            $config['order'] = strtoupper($atts['order']);
        }
        if ($atts['featured_only'] !== '' && $atts['featured_only'] !== false) {
            $config['featured_only'] = filter_var($atts['featured_only'], FILTER_VALIDATE_BOOLEAN);
        }
        if ((int) $atts['min_rating'] > 0) {
            $config['min_rating'] = (int) $atts['min_rating'];
        }
        if ($atts['dark_mode'] !== '') {
            $config['darkMode'] = sanitize_text_field($atts['dark_mode']);
        }
        if ($atts['pagination'] !== '') {
            $config['paginationEnabled'] = filter_var($atts['pagination'], FILTER_VALIDATE_BOOLEAN);
        }
        if ($atts['pagination_style'] !== '') {
            $config['paginationStyle'] = self::normalize_pagination_style((string) $atts['pagination_style']);
        }
        if ((int) $atts['per_page'] > 0) {
            $config['perPage'] = (int) $atts['per_page'];
        }
        if ($atts['schema'] !== '') {
            $config['schema'] = filter_var($atts['schema'], FILTER_VALIDATE_BOOLEAN);
        }

        // Determine view_id: direct attribute overrides saved config
        $view_id = (int) $atts['view_id'] > 0 ? (int) $atts['view_id'] : ((int) ($config['view_id'] ?? 0));

        // Slug-based view lookup (e.g. view="grid")
        if ($view_id === 0 && !empty($atts['view'])) {
            global $wpdb;
            $views_table = $wpdb->prefix . 'plugixatestimonial_views';
            $view_slug = sanitize_title($atts['view']);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; WordPress core has no API for it. Table names are bound as identifiers with %i and every value through prepare(). Object-cache invalidation for these tables is centralised on the REST lifecycle (see PlugixaTestimonial\Core\Cache::register()); admin CRUD reads are intentionally uncached so an editor always sees the row they just wrote.
            $view_id = (int) $wpdb->get_var(
                $wpdb->prepare("SELECT id FROM %i WHERE slug = %s", $views_table, $view_slug)
            );
        }

        if ($view_id > 0) {
            global $wpdb;
            $views_table = $wpdb->prefix . 'plugixatestimonial_views';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; WordPress core has no API for it. Table names are bound as identifiers with %i and every value through prepare(). Object-cache invalidation for these tables is centralised on the REST lifecycle (see PlugixaTestimonial\Core\Cache::register()); admin CRUD reads are intentionally uncached so an editor always sees the row they just wrote.
            $view_row = $wpdb->get_row(
                $wpdb->prepare("SELECT config FROM %i WHERE id = %d", $views_table, $view_id),
                ARRAY_A
            );
            if ($view_row) {
                $view_config = json_decode($view_row['config'], true) ?: [];
            }
        }

        // If no view config specified, load default view
        if (empty($view_config)) {
            global $wpdb;
            $views_table = $wpdb->prefix . 'plugixatestimonial_views';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; WordPress core has no API for it. The table name is bound as an identifier with %i and every value through prepare(). Object-cache invalidation for these tables is centralised on the REST lifecycle (see PlugixaTestimonial\Core\Cache::register()); this single indexed lookup runs once per shortcode render and is not separately cached.
            $default_view = $wpdb->get_row(
                $wpdb->prepare("SELECT config FROM %i WHERE is_default = 1 LIMIT 1", $views_table),
                ARRAY_A
            );
            if ($default_view) {
                $view_config = json_decode($default_view['config'], true) ?: [];
            }
        }

        // Every colour, size, shadow and font below is printed into CSS. Validate them here
        // as well as on save, so a row stored before that check existed is covered too.
        $view_config = \PlugixaTestimonial\Core\ViewStyle::normalize($view_config);

        // Resolve display settings: shortcode config overrides view config
        $display_defaults = [
            'showPhoto'        => true,
            'showRating'       => true,
            'showRole'         => true,
            'showCompany'      => true,
            'showDate'         => true,
            'showWebsite'      => false,
            'showQuoteIcon'    => true,
            'showCustomFields' => true,
            'showVideo'        => true,
        ];
        $view_display = is_array($view_config['display'] ?? null) ? $view_config['display'] : [];
        $shortcode_display = is_array($config['display'] ?? null) ? $config['display'] : [];
        $view_config['display'] = array_merge($display_defaults, $view_display, $shortcode_display);

        // Allow direct shortcode attribute overrides (show_* attributes)
        $display_attr_map = [
            'show_photo'      => 'showPhoto',
            'show_rating'     => 'showRating',
            'show_role'       => 'showRole',
            'show_company'    => 'showCompany',
            'show_date'       => 'showDate',
            'show_website'    => 'showWebsite',
            'show_quote_icon' => 'showQuoteIcon',
        ];
        foreach ($display_attr_map as $attr_key => $config_key) {
            if ($atts[$attr_key] !== '') {
                $view_config['display'][$config_key] = filter_var($atts[$attr_key], FILTER_VALIDATE_BOOLEAN);
            }
        }

        // Resolve dark mode: shortcode/attribute overrides view; default 'from_view' inherits
        // view darkMode.enabled or falls back to 'auto' (host theme + prefers-color-scheme).
        $raw_dark_mode = sanitize_key((string) ($config['darkMode'] ?? 'from_view'));
        if ($raw_dark_mode === '' || $raw_dark_mode === 'from_view') {
            $dark_mode_setting = !empty($view_config['darkMode']['enabled']) ? 'enabled' : 'auto';
        } elseif (in_array($raw_dark_mode, ['enabled', 'disabled', 'auto'], true)) {
            $dark_mode_setting = $raw_dark_mode;
        } else {
            $dark_mode_setting = 'auto';
        }

        $dark_mode_attr_val = match ($dark_mode_setting) {
            'enabled'  => 'true',
            'disabled' => 'false',
            default    => 'auto',
        };
        $dark_mode_attrs = ' data-dark-mode="' . esc_attr($dark_mode_attr_val) . '"'
            . ' data-dark-mode-mode="' . esc_attr($dark_mode_setting) . '"'
            . ($dark_mode_setting === 'enabled' ? ' data-dark-mode-forced="true"' : '');

        // A layout this build does not have (one an extension provided) falls
        // back to grid rather than to an empty page.
        $layout_style = $view_config['layout']['style'] ?? 'grid';
        if (!in_array($layout_style, self::layouts(), true)) {
            $layout_style = 'grid';
        }

        self::enqueue_base_assets();
        /**
         * The layout's own assets. A layout an extension adds enqueues its scripts here.
         *
         * @param string $layout_style The layout being rendered.
         */
        do_action('plugixatestimonial_enqueue_layout_assets', $layout_style);

        // Resolve pagination config
        $pagination_view = $view_config['pagination'] ?? [];
        $pagination_enabled = false;
        $pagination_style = self::normalize_pagination_style((string) ($pagination_view['style'] ?? 'numbers'));
        $per_page = (int) ($pagination_view['perPage'] ?? 8);
        $pagination_alignment = $pagination_view['alignment'] ?? 'center';
        $load_more_label = __('Load More', 'plugixa-testimonial');

        // Shortcode config can override pagination
        if (isset($config['paginationEnabled'])) {
            $pagination_enabled = (bool) $config['paginationEnabled'];
        } else {
            $pagination_enabled = !empty($pagination_view['enabled']);
        }

        if (!empty($config['paginationStyle'])) {
            $pagination_style = self::normalize_pagination_style((string) $config['paginationStyle']);
        }
        if (!empty($config['perPage'])) {
            $per_page = (int) $config['perPage'];
        }
        if (!empty($config['loadMoreLabel'])) {
            $load_more_label = $config['loadMoreLabel'];
        }

        // Standalone layouts manage their own presentation without pagination, category nav, or rating filter
        $standalone_layouts = (array) apply_filters('plugixatestimonial_standalone_layouts', ['slider']);
        $is_standalone_layout = in_array($layout_style, $standalone_layouts, true);
        if ($is_standalone_layout) {
            $pagination_enabled = false;
        }

        $per_page = max(1, min(100, $per_page));

        // Get testimonials
        $testimonials = $this->get_testimonials($config);
        $all_testimonials = $testimonials;

        $css_vars = $this->build_css_vars($view_config);

        if (empty($testimonials)) {
            $empty_html = '<div class="pxt-custom-testimonial-root"' . $dark_mode_attrs . ' style="' . esc_attr($css_vars) . '"><div class="pxt-custom-empty"><p>' . esc_html__('No testimonials found.', 'plugixa-testimonial') . '</p></div></div>';
            return wp_kses($empty_html, \PlugixaTestimonial\Core\Kses::allowed_html());
        }

        // Calculate pagination
        $total_items = count($testimonials);
        $total_pages = $pagination_enabled && $per_page > 0 ? (int) ceil($total_items / $per_page) : 1;
        $current_page = 1;

        if ($pagination_enabled) {
            // Slice for first page only (JS handles subsequent pages via AJAX)
            $testimonials = array_slice($testimonials, 0, $per_page);
        }

        static $instance_counter = 0;
        $instance_counter++;
        $instance_id = 'pxt-' . uniqid();
        $this->enqueue_google_fonts($view_config);

        // Build output
        // Build slim carousel / layout config for JS
        $carousel_attr = '';
        if ($layout_style === 'slider') {
            $carousel_config = $view_config['layout'] ?? [];
            if (empty($carousel_config['spaceBetween']) && !empty($view_config['spacing']['gap'])) {
                $carousel_config['spaceBetween'] = $view_config['spacing']['gap'];
            }
            $carousel_attr = ' data-pxt-carousel-config="' . esc_attr(wp_json_encode($carousel_config)) . '"';
        }
        $layout_config_attr = '';
        $js_config_layouts = (array) apply_filters('plugixatestimonial_layout_js_config', []);
        if (in_array($layout_style, $js_config_layouts, true)) {
            $layout_config_attr = ' data-pxt-layout-config="' . esc_attr(wp_json_encode($view_config['layout'] ?? [])) . '"';
        }

        // Build pagination data attribute
        $pagination_attr = '';
        if ($pagination_enabled) {
            $pagination_data = [
                'enabled'        => true,
                'style'          => $pagination_style,
                'perPage'        => $per_page,
                'currentPage'    => $current_page,
                'totalPages'     => $total_pages,
                'totalItems'     => $total_items,
                'alignment'      => $pagination_alignment,
                'loadMoreLabel'  => $load_more_label,
                'shortcodeId'    => $shortcode_id,
                'viewId'         => $view_id,
                'categories'     => $config['categories'] ?? [],
                'limit'          => (int) ($config['limit'] ?? -1),
                'orderby'        => (string) ($config['orderby'] ?? 'display_order'),
                'order'          => (string) ($config['order'] ?? 'ASC'),
                'featuredOnly'   => !empty($config['featured_only']),
                'minRating'      => (int) ($config['min_rating'] ?? 0),
                'restUrl'        => esc_url_raw(rest_url('plugixatestimonial/v1/frontend/testimonials/page')),
                'nonce'          => self::public_rest_nonce(),
            ];
            $pagination_attr = ' data-pxt-pagination="' . esc_attr(wp_json_encode($pagination_data)) . '"';
        }

        $output = '<div id="' . esc_attr($instance_id) . '" class="pxt-custom-testimonial-root"'
            . $dark_mode_attrs
            . ' style="' . esc_attr($css_vars) . '"'
            . $carousel_attr
            . $layout_config_attr
            . $pagination_attr
            . '>';

        $template = $layout_style;

        // Build category navigation HTML
        $cat_config = $view_config['categories'] ?? [];
        $cat_display_style = $cat_config['displayStyle'] ?? 'none';
        $cat_show_desc = !empty($cat_config['showCategoryDescription']);
        $category_filter_html = '';

        // Standalone layouts do not use category nav
        if ($cat_display_style !== 'none' && !$is_standalone_layout) {
            $nav_categories = $this->get_categories_for_testimonials($all_testimonials);
            if (!empty($nav_categories)) {
                $category_filter_html = $this->build_category_nav_html($cat_display_style, $nav_categories, $cat_show_desc, $instance_id);
            }
        }

        // Build rating filter navigation HTML
        $rating_filter_config = $view_config['ratingFilter'] ?? [];
        $rating_filter_style = $rating_filter_config['displayStyle'] ?? 'none';
        $rating_filter_behavior = $rating_filter_config['behavior'] ?? 'min';
        $rating_filter_html = '';

        if ($rating_filter_style !== 'none' && !$is_standalone_layout) {
            $unique_ratings = $this->get_ratings_for_testimonials($all_testimonials);
            if (!empty($unique_ratings)) {
                $rating_filter_html = $this->build_rating_filter_nav_html($rating_filter_style, $unique_ratings, $rating_filter_behavior, $instance_id);
            }
        }

        // Build items + pagination content
        $items_html = '<div class="pxt-items-container">';
        $template_file = \PlugixaTestimonial\Core\TemplateLoader::locate($template);
        if ($template_file) {
            ob_start();
            include $template_file;
            $items_html .= ob_get_clean();
        } else {
            foreach ($testimonials as $testimonial) {
                $items_html .= $this->render_testimonial_card($testimonial, $view_config);
            }
        }
        $items_html .= '</div>';

        $pagination_html = '';
        if ($pagination_enabled && $total_pages > 1) {
            $pagination_html = $this->render_pagination_html($pagination_style, $current_page, $total_pages, $pagination_alignment, $load_more_label, $view_config);
        }

        // Assemble output based on category display style
        if ($cat_display_style === 'sidebar' && !empty($category_filter_html)) {
            $output .= '<div class="pxt-category-layout-sidebar">';
            $output .= $category_filter_html;
            $output .= '<div class="pxt-category-main">';
            $output .= $rating_filter_html;
            $output .= $items_html;
            $output .= $pagination_html;
            $output .= '</div>'; // .pxt-category-main
            $output .= '</div>'; // .pxt-category-layout-sidebar
        } else {
            $output .= $category_filter_html;
            $output .= $rating_filter_html;
            $output .= $items_html;
            $output .= $pagination_html;
        }

        $output .= '</div>';

        $settings = get_option('plugixatestimonial_settings', []);

        // Schema (JSON-LD). The payload is queued and printed on wp_footer through
        // wp_print_inline_script_tag() - never hand-concatenated into the markup, which
        // is what the "use wp_enqueue commands" review flag is about.
        $schema_enabled_global = !empty($settings['enable_schema']);
        $schema_enabled_shortcode = $config['schema'] ?? true;
        if ($schema_enabled_global && $schema_enabled_shortcode) {
            $schema = new Schema();
            self::queue_schema_json($schema->get_testimonial_schema_json($all_testimonials));
        }

        // Late escape: the assembled fragment is passed through wp_kses() with the
        // plugin's allowlist at the single point where it leaves this method.
        return wp_kses($output, \PlugixaTestimonial\Core\Kses::allowed_html());
    }

    /**
     * The REST nonce for the public front-end calls (submit, paging, social proof).
     *
     * Empty for a signed-out visitor. Those endpoints are public and need no nonce,
     * and a page cache keeps a signed-out copy far longer than a nonce lives: core
     * answers an expired X-WP-Nonce with 403 even when nobody is signed in, so a
     * cached page would break every form and "load more" a day after it was cached.
     * A signed-in user still gets one, so a submission is attributed to them.
     */
    public static function public_rest_nonce(): string {
        return is_user_logged_in() ? wp_create_nonce('wp_rest') : '';
    }

    /**
     * Collect a JSON-LD payload and print it on wp_footer.
     *
     * Each shortcode instance queues its own graph; they are emitted as separate
     * application/ld+json blocks by wp_print_inline_script_tag(), which is the core
     * API for inline script output (it applies the script filters and honours CSP
     * nonce handling that a hand-written <script> tag bypasses).
     *
     * @param string $json Encoded JSON-LD, or '' to skip.
     */
    private static function queue_schema_json(string $json): void {
        if ($json === '') {
            return;
        }

        static $queued = [];
        static $hooked = false;

        $queued[] = $json;

        if (!$hooked) {
            $hooked = true;
            add_action('wp_footer', static function () use (&$queued) {
                foreach ($queued as $payload) {
                    wp_print_inline_script_tag($payload, ['type' => 'application/ld+json']);
                }
                $queued = [];
            }, 20);
        }
    }

    /**
     * Build CSS custom properties string from view config for inline style
     */
    private function build_css_vars(array $view_config): string {
        $colors = $view_config['colors'] ?? [];
        $typography = $view_config['typography'] ?? [];
        $spacing = $view_config['spacing'] ?? [];
        $borders = $view_config['borders'] ?? [];
        $shadows = $view_config['shadows'] ?? [];
        $photo = $view_config['photo'] ?? [];
        $layout = $view_config['layout'] ?? [];

        $shadow_value = !empty($shadows['enabled']) ? ($shadows['value'] ?? '0 1px 3px rgba(0,0,0,0.1)') : 'none';

        $photo_border_width = (int) ($photo['borderWidth'] ?? 0);
        $photo_border_color = $photo['borderColor'] ?? '#e5e7eb';
        $photo_border_style = $photo['borderStyle'] ?? 'none';
        $photo_border = $photo_border_style !== 'none' ? "{$photo_border_width}px {$photo_border_style} {$photo_border_color}" : 'none';
        $photo_filter = !empty($photo['grayscale']) ? 'grayscale(100%)' : 'none';
        $photo_shadow = !empty($photo['shadowEnabled']) ? ($photo['shadowValue'] ?? '0 2px 8px rgba(0,0,0,0.15)') : 'none';

        $photo_size_unit = $photo['sizeUnit'] ?? 'px';
        $photo_size = ($photo['size'] ?? 60) . $photo_size_unit;

        // Columns for grid/masonry
        $columns = $layout['columns'] ?? ['desktop' => 3, 'tablet' => 2, 'mobile' => 1];
        // Slides for slider
        $slides = $layout['slidesPerView'] ?? ['desktop' => 3, 'tablet' => 2, 'mobile' => 1];

        $vars = [
            '--pxt-light-card-bg'           => $colors['cardBg'] ?? '#ffffff',
            '--pxt-light-text-color'        => $colors['textColor'] ?? '#1d2327',
            '--pxt-light-name-color'        => $colors['nameColor'] ?? '#1d2327',
            '--pxt-light-role-color'        => $colors['roleColor'] ?? '#646970',
            '--pxt-light-star-color'        => $colors['starColor'] ?? '#f59e0b',
            '--pxt-light-star-empty-color'  => $colors['starEmptyColor'] ?? '#d1d5db',
            '--pxt-light-border-color'      => $colors['borderColor'] ?? '#e5e7eb',
            '--pxt-light-quote-color'       => $colors['quoteColor'] ?? '#e5e7eb',
            '--pxt-text-font-size'    => ($typography['textFontSize'] ?? 14) . 'px',
            '--pxt-name-font-size'    => ($typography['nameFontSize'] ?? 16) . 'px',
            '--pxt-name-font-weight'  => (string) ($typography['nameFontWeight'] ?? 600),
            '--pxt-role-font-size'    => ($typography['roleFontSize'] ?? 13) . 'px',
            '--pxt-text-font-family'  => $this->sanitize_font_family($typography['textFontFamily'] ?? 'inherit'),
            '--pxt-name-font-family'  => $this->sanitize_font_family($typography['nameFontFamily'] ?? 'inherit'),
            '--pxt-role-font-family'  => $this->sanitize_font_family($typography['roleFontFamily'] ?? 'inherit'),
            '--pxt-gap'               => ($spacing['gap'] ?? 24) . 'px',
            '--pxt-card-padding'      => ($spacing['cardPadding'] ?? 24) . 'px',
            '--pxt-border-radius'     => ($borders['radius'] ?? 8) . 'px',
            '--pxt-border-width'      => ($borders['width'] ?? 1) . 'px',
            '--pxt-shadow'            => $shadow_value,
            '--pxt-columns-desktop'   => (string) (int) ($columns['desktop'] ?? 3),
            '--pxt-columns-tablet'    => (string) (int) ($columns['tablet'] ?? 2),
            '--pxt-columns-mobile'    => (string) (int) ($columns['mobile'] ?? 1),
            '--pxt-slides-desktop'    => (string) (int) ($slides['desktop'] ?? 3),
            '--pxt-slides-tablet'     => (string) (int) ($slides['tablet'] ?? 2),
            '--pxt-slides-mobile'     => (string) (int) ($slides['mobile'] ?? 1),
            '--pxt-photo-size'        => $photo_size,
            '--pxt-photo-radius'      => ($photo['borderRadius'] ?? 50) . '%',
            '--pxt-photo-border'      => $photo_border,
            '--pxt-photo-opacity'     => (string) ((float) ($photo['opacity'] ?? 1.0)),
            '--pxt-photo-filter'      => $photo_filter,
            '--pxt-photo-shadow'      => $photo_shadow,
            '--pxt-photo-hover-scale' => (string) ((float) ($photo['hoverScale'] ?? 1.0)),
            '--pxt-photo-fallback-bg'   => $photo['fallbackBgColor'] ?? '#e5e7eb',
            '--pxt-photo-fallback-text' => $photo['fallbackTextColor'] ?? '#6b7280',
        ];

        // Dark mode colour tokens (--pxt-dark-*), remapped via CSS under [data-dark-mode="true"] / host dark
        $view_dark_mode = is_array($view_config['darkMode'] ?? null) ? $view_config['darkMode'] : [];
        $dark_color_defaults = [
            'containerBg'    => '#1a1a2e',
            'cardBg'         => '#1d2327',
            'textColor'      => '#e0e0e0',
            'nameColor'      => '#ffffff',
            'roleColor'      => '#9ca3af',
            'starColor'      => '#f59e0b',
            'starEmptyColor' => '#4b5563',
            'borderColor'    => '#404040',
            'quoteColor'     => '#4b5563',
        ];
        $dm = array_merge($dark_color_defaults, $view_dark_mode);
        $vars['--pxt-dark-container-bg']     = $dm['containerBg'];
        $vars['--pxt-dark-card-bg']          = $dm['cardBg'];
        $vars['--pxt-dark-text-color']       = $dm['textColor'];
        $vars['--pxt-dark-name-color']       = $dm['nameColor'];
        $vars['--pxt-dark-role-color']       = $dm['roleColor'];
        $vars['--pxt-dark-star-color']       = $dm['starColor'];
        $vars['--pxt-dark-star-empty-color'] = $dm['starEmptyColor'];
        $vars['--pxt-dark-border-color']     = $dm['borderColor'];
        $vars['--pxt-dark-quote-color']      = $dm['quoteColor'];

        // Category navigation CSS vars
        $categories = $view_config['categories'] ?? [];
        $cat_colors = $categories['colors'] ?? [];
        $cat_typo = $categories['typography'] ?? [];
        $cat_spacing = $categories['spacing'] ?? [];
        $cat_border = $categories['border'] ?? [];

        $vars['--pxt-light-cat-bg']              = $cat_colors['backgroundColor'] ?? '#ffffff';
        $vars['--pxt-light-cat-text']            = $cat_colors['textColor'] ?? '#1d2327';
        $vars['--pxt-light-cat-active-bg']       = $cat_colors['activeBackgroundColor'] ?? '#2271b1';
        $vars['--pxt-light-cat-active-text']     = $cat_colors['activeTextColor'] ?? '#ffffff';
        $vars['--pxt-light-cat-border']          = $cat_colors['borderColor'] ?? '#c3c4c7';
        $vars['--pxt-light-cat-desc-color']      = $cat_colors['descriptionColor'] ?? '#6b7280';
        $vars['--pxt-light-cat-desc-bg']         = $cat_colors['descriptionBackgroundColor'] ?? '#f8fafc';
        $vars['--pxt-light-cat-desc-border']     = $cat_colors['descriptionBorderColor'] ?? '#2271b1';

        $dark_cat_defaults = [
            'backgroundColor'            => '#374151',
            'textColor'                  => '#e5e7eb',
            'activeBackgroundColor'      => '#3b82f6',
            'activeTextColor'            => '#ffffff',
            'borderColor'                => '#4b5563',
            'descriptionColor'           => '#9ca3af',
            'descriptionBackgroundColor' => '#1f2937',
            'descriptionBorderColor'     => '#3b82f6',
        ];
        $dm_cats = array_merge($dark_cat_defaults, is_array($view_dark_mode['categories'] ?? null) ? $view_dark_mode['categories'] : []);
        $vars['--pxt-dark-cat-bg']               = $dm_cats['backgroundColor'];
        $vars['--pxt-dark-cat-text']             = $dm_cats['textColor'];
        $vars['--pxt-dark-cat-active-bg']        = $dm_cats['activeBackgroundColor'];
        $vars['--pxt-dark-cat-active-text']      = $dm_cats['activeTextColor'];
        $vars['--pxt-dark-cat-border']           = $dm_cats['borderColor'];
        $vars['--pxt-dark-cat-desc-color']       = $dm_cats['descriptionColor'];
        $vars['--pxt-dark-cat-desc-bg']          = $dm_cats['descriptionBackgroundColor'];
        $vars['--pxt-dark-cat-desc-border']      = $dm_cats['descriptionBorderColor'];

        $vars['--pxt-cat-font-size']       = ($cat_typo['fontSize'] ?? 14) . 'px';
        $vars['--pxt-cat-font-weight']     = (string) ($cat_typo['fontWeight'] ?? 500);
        $vars['--pxt-cat-font-family']     = $cat_typo['fontFamily'] ?? 'inherit';
        $vars['--pxt-cat-padding']         = ($cat_spacing['padding'] ?? 12) . 'px';
        $vars['--pxt-cat-gap']             = ($cat_spacing['gap'] ?? 8) . 'px';
        $vars['--pxt-cat-border-width']    = ($cat_border['width'] ?? 1) . 'px';
        $vars['--pxt-cat-border-radius']   = ($cat_border['radius'] ?? 4) . 'px';

        // Pagination CSS vars (Light + Dark)
        $pagination = $view_config['pagination'] ?? [];
        $numbers = is_array($pagination['numbers'] ?? null) ? $pagination['numbers'] : [];
        $load_more = is_array($pagination['loadMore'] ?? null) ? $pagination['loadMore'] : [];
        $infinite = is_array($pagination['infiniteScroll'] ?? null) ? $pagination['infiniteScroll'] : [];

        $vars['--pxt-light-pagination-bg']                  = $numbers['bg'] ?? '#ffffff';
        $vars['--pxt-light-pagination-text']                = $numbers['text'] ?? '#1d2327';
        $vars['--pxt-light-pagination-border']              = $numbers['border'] ?? '#c3c4c7';
        $vars['--pxt-light-pagination-active-bg']           = $numbers['activeBg'] ?? '#2271b1';
        $vars['--pxt-light-pagination-active-text']         = $numbers['activeText'] ?? '#ffffff';
        $vars['--pxt-light-pagination-active-border']       = $numbers['activeBorder'] ?? '#2271b1';
        $vars['--pxt-light-pagination-loadmore-bg']         = $load_more['bg'] ?? '#2271b1';
        $vars['--pxt-light-pagination-loadmore-text']       = $load_more['text'] ?? '#ffffff';
        $vars['--pxt-light-pagination-loadmore-border']     = $load_more['border'] ?? '#2271b1';
        $vars['--pxt-light-pagination-loadmore-hover-bg']   = $load_more['hoverBg'] ?? '#135e96';
        $vars['--pxt-light-pagination-loadmore-hover-text'] = $load_more['hoverText'] ?? '#ffffff';
        $vars['--pxt-light-pagination-loadmore-hover-border'] = $load_more['hoverBorder'] ?? '#135e96';
        $vars['--pxt-light-pagination-spinner-color']       = $infinite['spinnerColor'] ?? '#2271b1';
        $vars['--pxt-light-pagination-scroll-text']         = $infinite['textColor'] ?? '#646970';

        $vars['--pxt-dark-pagination-bg']                   = '#1f2937';
        $vars['--pxt-dark-pagination-text']                 = '#e5e7eb';
        $vars['--pxt-dark-pagination-border']               = '#374151';
        $vars['--pxt-dark-pagination-active-bg']            = '#3b82f6';
        $vars['--pxt-dark-pagination-active-text']          = '#ffffff';
        $vars['--pxt-dark-pagination-active-border']        = '#3b82f6';
        $vars['--pxt-dark-pagination-loadmore-bg']          = '#3b82f6';
        $vars['--pxt-dark-pagination-loadmore-text']        = '#ffffff';
        $vars['--pxt-dark-pagination-loadmore-border']      = '#3b82f6';
        $vars['--pxt-dark-pagination-loadmore-hover-bg']    = '#2563eb';
        $vars['--pxt-dark-pagination-loadmore-hover-text']  = '#ffffff';
        $vars['--pxt-dark-pagination-loadmore-hover-border']= '#2563eb';
        $vars['--pxt-dark-pagination-spinner-color']        = '#60a5fa';
        $vars['--pxt-dark-pagination-scroll-text']          = '#9ca3af';

        $parts = [];
        foreach ($vars as $prop => $value) {
            $parts[] = $prop . ':' . $value;
        }

        return implode(';', $parts);
    }

    /**
     * Sanitize a font family name for use in CSS.
     * Wraps multi-word names in quotes, appends a generic fallback.
     */
    private function sanitize_font_family(string $family): string {
        $family = trim($family);

        if ($family === 'inherit' || $family === '') {
            return 'inherit';
        }

        // If it already contains quotes or commas, return as-is
        if (strpos($family, '"') !== false || strpos($family, ',') !== false) {
            return $family;
        }

        // Multi-word font names need quotes
        if (strpos($family, ' ') !== false) {
            return '"' . $family . '", sans-serif';
        }

        return $family . ', sans-serif';
    }

    /**
     * Enqueue self-hosted font CSS for non-inherit font families.
     *
     * Fonts are downloaded from Google and cached locally when a view is saved
     * (see PlugixaTestimonial\Modules\GoogleFonts\FontManager). The frontend only ever serves
     * the cached local copy — it never contacts Google, so no visitor data is
     * sent to a third party. If a family was not cached (e.g. a view saved
     * before this feature, a system font, or a failed download), nothing is
     * enqueued and the CSS font-family fallback applies.
     */
    private function enqueue_google_fonts(array $view_config): void {
        $families = \PlugixaTestimonial\Modules\GoogleFonts\FontManager::get_font_families_from_config($view_config);

        if (empty($families)) {
            return;
        }

        foreach ($families as $family) {
            $css_url = \PlugixaTestimonial\Modules\GoogleFonts\FontManager::get_local_css_url($family);
            if ($css_url === null) {
                // Not self-hosted — skip; never load fonts from a third-party CDN here.
                continue;
            }

            $handle = 'plugixatestimonial-font-' . \PlugixaTestimonial\Modules\GoogleFonts\FontManager::slug($family);
            if (!wp_style_is($handle, 'enqueued')) {
                wp_enqueue_style(
                    $handle,
                    $css_url,
                    [],
                    defined('PLUGIXA_TESTIMONIAL_VERSION') ? PLUGIXA_TESTIMONIAL_VERSION : null
                );
            }
        }
    }

    /**
     * [plugixa_testimonial_form] prints nothing in this build. The tag stays registered so a
     * page that uses it never shows the raw shortcode; an extension may replace it with
     * the submission form.
     */
    public function render_form($atts): string {
        return '';
    }

    /**
     * Build category navigation HTML based on display style.
     *
     * @param string $display_style tabs|pills|dropdown|sidebar
     * @param array  $categories    Array of category rows with id, name, description
     * @param bool   $show_desc     Whether to show category descriptions
     * @param string $instance_id   Unique container ID for accessible form IDs
     * @return string HTML string
     */
    private function build_category_nav_html(string $display_style, array $categories, bool $show_desc, string $instance_id = 'pxt'): string {
        if (empty($categories) || $display_style === 'none') {
            return '';
        }

        $all_label = esc_html__('All', 'plugixa-testimonial');
        $all_categories_label = esc_html__('All Categories', 'plugixa-testimonial');

        if ($display_style === 'dropdown') {
            $select_id = $instance_id . '-category-filter';
            $html = '<div class="pxt-category-nav pxt-category-nav--dropdown">';
            $html .= '<select id="' . esc_attr($select_id) . '" name="pxt_category" class="pxt-category-select" aria-label="' . esc_attr__('Filter testimonials by category', 'plugixa-testimonial') . '">';
            $html .= '<option value="all">' . $all_categories_label . '</option>';
            foreach ($categories as $cat) {
                $desc_attr = $show_desc && !empty($cat['description'])
                    ? ' data-description="' . esc_attr($cat['description']) . '"'
                    : '';
                $html .= '<option value="' . esc_attr($cat['id']) . '"' . $desc_attr . '>'
                    . esc_html($cat['name']) . '</option>';
            }
            $html .= '</select></div>';
            if ($show_desc) {
                $html .= '<div class="pxt-category-description"></div>';
            }
            return $html;
        }

        // tabs, pills, sidebar — all use buttons
        $modifier = $display_style; // tabs|pills|sidebar
        $html = '<div class="pxt-category-nav pxt-category-nav--' . esc_attr($modifier) . '">';
        $html .= '<button type="button" class="pxt-category-item pxt-category-item--active" data-category="all">'
            . $all_label . '</button>';

        foreach ($categories as $cat) {
            $desc_attr = $show_desc && !empty($cat['description'])
                ? ' data-description="' . esc_attr($cat['description']) . '"'
                : '';
            $html .= '<button type="button" class="pxt-category-item" data-category="'
                . esc_attr($cat['id']) . '"' . $desc_attr . '>'
                . esc_html($cat['name']) . '</button>';
        }
        $html .= '</div>';

        if ($show_desc) {
            $html .= '<div class="pxt-category-description"></div>';
        }

        return $html;
    }

    /**
     * Query categories that have testimonials in the given set.
     *
     * @param array $testimonials Array of testimonials (must have category_ids)
     * @return array Array of category rows [id, name, slug, description]
     */
    private function get_categories_for_testimonials(array $testimonials): array {
        $all_cat_ids = [];
        foreach ($testimonials as $t) {
            foreach (($t['category_ids'] ?? []) as $cid) {
                $all_cat_ids[$cid] = true;
            }
        }

        if (empty($all_cat_ids)) {
            return [];
        }

        global $wpdb;
        $cat_table = $wpdb->prefix . 'plugixatestimonial_categories';
        $ids = array_keys($all_cat_ids);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; WordPress core has no API for it. The table name is bound as an identifier with %i and every value through prepare(). Object-cache invalidation for these tables is centralised on the REST lifecycle (see PlugixaTestimonial\Core\Cache::register()); admin CRUD reads are intentionally uncached so an editor always sees the row they just wrote.
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, name, slug, description FROM %i WHERE FIND_IN_SET(id, %s) ORDER BY display_order ASC, name ASC",
                $cat_table,
                implode(',', array_map('intval', $ids))
            ),
            ARRAY_A
        ) ?: [];
    }

    /**
     * Extract unique ratings present in the testimonial set, sorted descending.
     */
    private function get_ratings_for_testimonials(array $testimonials): array {
        $ratings = [];
        foreach ($testimonials as $t) {
            $r = (int) ($t['rating'] ?? 0);
            if ($r >= 1 && $r <= 5) {
                $ratings[$r] = true;
            }
        }
        $result = array_keys($ratings);
        rsort($result);
        return $result;
    }

    /**
     * Build rating filter navigation HTML.
     */
    private function build_rating_filter_nav_html(string $display_style, array $ratings, string $behavior, string $instance_id = 'pxt'): string {
        if (empty($ratings) || $display_style === 'none') {
            return '';
        }

        $all_label = esc_html__('All', 'plugixa-testimonial');
        $star = "\xe2\x98\x85"; // ★ UTF-8

        $make_label = function (int $rating) use ($behavior, $star): string {
            $stars = str_repeat($star, $rating);
            if ($behavior === 'min') {
                return $stars . '+';
            }
            return $stars;
        };

        if ($display_style === 'dropdown') {
            $select_id = $instance_id . '-rating-filter';
            $html = '<div class="pxt-rating-filter-nav pxt-rating-filter-nav--dropdown" data-pxt-rating-behavior="' . esc_attr($behavior) . '">';
            $html .= '<select id="' . esc_attr($select_id) . '" name="pxt_rating" class="pxt-rating-filter-select" aria-label="' . esc_attr__('Filter testimonials by rating', 'plugixa-testimonial') . '">';
            $html .= '<option value="all">' . $all_label . '</option>';
            foreach ($ratings as $r) {
                $html .= '<option value="' . esc_attr($r) . '">' . esc_html($make_label($r)) . '</option>';
            }
            $html .= '</select></div>';
            return $html;
        }

        // tabs, pills — use buttons
        $modifier = $display_style; // tabs|pills
        $html = '<div class="pxt-rating-filter-nav pxt-rating-filter-nav--' . esc_attr($modifier) . '" data-pxt-rating-behavior="' . esc_attr($behavior) . '">';
        $html .= '<button type="button" class="pxt-rating-filter-item pxt-rating-filter-item--active" data-rating="all">'
            . $all_label . '</button>';

        foreach ($ratings as $r) {
            $html .= '<button type="button" class="pxt-rating-filter-item" data-rating="'
                . esc_attr($r) . '">'
                . esc_html($make_label($r)) . '</button>';
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * Render a single testimonial card (fallback)
     */
    private function render_testimonial_card(array $testimonial, array $view_config): string {
        $photo_url = '';
        if (!empty($testimonial['client_photo_id'])) {
            $photo_url = wp_get_attachment_image_url((int) $testimonial['client_photo_id'], 'thumbnail') ?: '';
        }

        $output = '<div class="pxt-custom-card" data-pxt-rating="' . esc_attr((int) $testimonial['rating']) . '">';

        if ($photo_url) {
            $photo_config = $view_config['photo'] ?? [];
            $photo_dim = (($photo_config['sizeUnit'] ?? 'px') === 'px' && !empty($photo_config['size']))
                ? max(16, (int) $photo_config['size'])
                : 150;
            $output .= '<div class="pxt-custom-photo"><img src="' . esc_url($photo_url) . '" alt="' . esc_attr($testimonial['client_name']) . '" width="' . esc_attr($photo_dim) . '" height="' . esc_attr($photo_dim) . '" loading="lazy" decoding="async" /></div>';
        }

        // Stars
        $output .= '<div class="pxt-custom-rating">';
        for ($i = 1; $i <= 5; $i++) {
            $output .= '<span class="pxt-custom-star ' . ($i <= $testimonial['rating'] ? 'pxt-custom-star--filled' : 'pxt-custom-star--empty') . '">&#9733;</span>';
        }
        $output .= '</div>';

        $output .= '<div class="pxt-custom-text">' . wp_kses_post($testimonial['testimonial_text']) . '</div>';
        $output .= '<div class="pxt-custom-author">';
        $output .= '<strong class="pxt-custom-name">' . esc_html($testimonial['client_name']) . '</strong>';

        $meta = [];
        if (!empty($testimonial['client_role'])) {
            $meta[] = esc_html($testimonial['client_role']);
        }
        if (!empty($testimonial['client_company'])) {
            $meta[] = esc_html($testimonial['client_company']);
        }
        if (!empty($meta)) {
            $output .= '<span class="pxt-custom-meta">' . implode(', ', $meta) . '</span>';
        }

        $output .= '</div></div>';

        return $output;
    }

    /**
     * Get testimonials based on shortcode config
     */
    private function get_testimonials(array $config): array {
        global $wpdb;

        $table = $wpdb->prefix . 'plugixatestimonial_testimonials';
        $pivot_table = $wpdb->prefix . 'plugixatestimonial_testimonial_categories';

        // Determine ordering strategy FIRST to avoid alias collision
        $cat_ids = !empty($config['categories']) ? array_map('intval', $config['categories']) : [];
        $orderby = sanitize_key($config['orderby'] ?? 'display_order');
        $allowed = ['display_order', 'created_at', 'rating', 'client_name'];
        $orderby = in_array($orderby, $allowed) ? $orderby : 'display_order';
        $order = strtoupper($config['order'] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';
        $use_pivot_order = ($orderby === 'display_order' && count($cat_ids) === 1);

        // Every optional filter is a BOUND GATE inside one constant-literal WHERE
        // rather than an appended fragment -- see Modules\Frontend\Http\FrontendApi::get_testimonials()
        // for the rationale. A gate bound to 0 disables its test.
        $multilingual = \PlugixaTestimonial\Core\Multilingual::instance();
        $lang_active  = $multilingual->is_multilingual_active() ? 1 : 0;
        $lang_values  = $lang_active
            ? $multilingual->language_filter_values(
                $table,
                $multilingual->get_current_language(),
                $multilingual->get_default_language()
            )
            : ['', 0, '', $table, ''];

        $cat_gate      = (!empty($cat_ids) && !$use_pivot_order) ? 1 : 0;
        $cat_csv       = implode(',', $cat_ids);
        $featured_gate = !empty($config['featured_only']) ? 1 : 0;
        $rating_gate   = !empty($config['min_rating']) ? 1 : 0;
        $min_rating    = (int) ($config['min_rating'] ?? 0);

        // LIMIT is always present and always bound. "No limit" binds a sentinel rather
        // than dropping the clause, so the query text never varies.
        $limit       = (int) ($config['limit'] ?? -1);
        $limit_value = $limit > 0 ? $limit : PHP_INT_MAX;

        $where_values = array_merge(
            [$lang_active],
            $lang_values,
            [$cat_gate, $pivot_table, $cat_csv, $featured_gate, $rating_gate, $min_rating]
        );

        // The public frontend list is cached: this is the query behind every rendered
        // shortcode. The key captures every input that changes the result and does NOT
        // embed the SQL text (see includes/class-cache.php).
        $cache_key = 'shortcode_list|' . wp_json_encode([
            $where_values, $orderby, $order, $use_pivot_order, $cat_ids, $limit,
        ]);

        $testimonials = Cache::remember('testimonials', $cache_key, function () use (
            $wpdb, $table, $pivot_table, $order, $orderby,
            $where_values, $cat_ids, $use_pivot_order, $limit_value
        ) {
            if ($use_pivot_order && $order === 'DESC') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom plugin table; core has no API for it. The result IS cached - this closure is the Cache::remember() miss handler.
                return $wpdb->get_results($wpdb->prepare(
                    "SELECT t.* FROM %i t
                     INNER JOIN %i tc ON t.id = tc.testimonial_id AND tc.category_id = %d
                     WHERE t.status = 'approved'
                       AND ( %d = 0 OR ( t.language_code = %s OR ( %d = 1 AND t.language_code = %s AND t.translation_group NOT IN ( SELECT translation_group FROM %i WHERE language_code = %s AND translation_group IS NOT NULL ) ) OR t.language_code IS NULL ) )
                       AND ( %d = 0 OR t.id IN ( SELECT ptc.testimonial_id FROM %i ptc WHERE FIND_IN_SET(ptc.category_id, %s) ) )
                       AND ( %d = 0 OR t.is_featured = 1 )
                       AND ( %d = 0 OR t.rating >= %d )
                     ORDER BY tc.display_order DESC
                     LIMIT %d",
                    $table,
                    $pivot_table,
                    $cat_ids[0],
                    ...array_merge($where_values, [$limit_value])
                ), ARRAY_A) ?: [];
            }

            if ($use_pivot_order) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom plugin table; core has no API for it. The result IS cached - this closure is the Cache::remember() miss handler.
                return $wpdb->get_results($wpdb->prepare(
                    "SELECT t.* FROM %i t
                     INNER JOIN %i tc ON t.id = tc.testimonial_id AND tc.category_id = %d
                     WHERE t.status = 'approved'
                       AND ( %d = 0 OR ( t.language_code = %s OR ( %d = 1 AND t.language_code = %s AND t.translation_group NOT IN ( SELECT translation_group FROM %i WHERE language_code = %s AND translation_group IS NOT NULL ) ) OR t.language_code IS NULL ) )
                       AND ( %d = 0 OR t.id IN ( SELECT ptc.testimonial_id FROM %i ptc WHERE FIND_IN_SET(ptc.category_id, %s) ) )
                       AND ( %d = 0 OR t.is_featured = 1 )
                       AND ( %d = 0 OR t.rating >= %d )
                     ORDER BY tc.display_order ASC
                     LIMIT %d",
                    $table,
                    $pivot_table,
                    $cat_ids[0],
                    ...array_merge($where_values, [$limit_value])
                ), ARRAY_A) ?: [];
            }

            if ($order === 'DESC') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom plugin table; core has no API for it. The result IS cached - this closure is the Cache::remember() miss handler.
                return $wpdb->get_results($wpdb->prepare(
                    "SELECT t.* FROM %i t
                     WHERE t.status = 'approved'
                       AND ( %d = 0 OR ( t.language_code = %s OR ( %d = 1 AND t.language_code = %s AND t.translation_group NOT IN ( SELECT translation_group FROM %i WHERE language_code = %s AND translation_group IS NOT NULL ) ) OR t.language_code IS NULL ) )
                       AND ( %d = 0 OR t.id IN ( SELECT ptc.testimonial_id FROM %i ptc WHERE FIND_IN_SET(ptc.category_id, %s) ) )
                       AND ( %d = 0 OR t.is_featured = 1 )
                       AND ( %d = 0 OR t.rating >= %d )
                     ORDER BY t.%i DESC
                     LIMIT %d",
                    $table,
                    ...array_merge($where_values, [$orderby, $limit_value])
                ), ARRAY_A) ?: [];
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Custom plugin table; core has no API for it. The result IS cached - this closure is the Cache::remember() miss handler.
            return $wpdb->get_results($wpdb->prepare(
                "SELECT t.* FROM %i t
                 WHERE t.status = 'approved'
                   AND ( %d = 0 OR ( t.language_code = %s OR ( %d = 1 AND t.language_code = %s AND t.translation_group NOT IN ( SELECT translation_group FROM %i WHERE language_code = %s AND translation_group IS NOT NULL ) ) OR t.language_code IS NULL ) )
                   AND ( %d = 0 OR t.id IN ( SELECT ptc.testimonial_id FROM %i ptc WHERE FIND_IN_SET(ptc.category_id, %s) ) )
                   AND ( %d = 0 OR t.is_featured = 1 )
                   AND ( %d = 0 OR t.rating >= %d )
                 ORDER BY t.%i ASC
                 LIMIT %d",
                $table,
                ...array_merge($where_values, [$orderby, $limit_value])
            ), ARRAY_A) ?: [];
        });

        // Batch-query category IDs + per-category display_order for all testimonials
        if (!empty($testimonials)) {
            $t_ids = array_column($testimonials, 'id');
            $t_ids_csv = implode(',', array_map('intval', $t_ids));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; WordPress core has no API for it. The table name is bound as an identifier with %i and every value through prepare(). Object-cache invalidation for these tables is centralised on the REST lifecycle (see PlugixaTestimonial\Core\Cache::register()); admin CRUD reads are intentionally uncached so an editor always sees the row they just wrote.
            $cat_rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT testimonial_id, category_id, display_order FROM %i WHERE FIND_IN_SET(testimonial_id, %s)",
                    $pivot_table,
                    $t_ids_csv
                ),
                ARRAY_A
            );

            $cat_map = [];
            $order_map = [];
            foreach ($cat_rows as $row) {
                $tid = (int) $row['testimonial_id'];
                $cid = (int) $row['category_id'];
                $cat_map[$tid][] = $cid;
                $order_map[$tid][$cid] = (int) $row['display_order'];
            }

            foreach ($testimonials as $idx => &$t) {
                $tid = (int) $t['id'];
                $t['category_ids'] = $cat_map[$tid] ?? [];
                $t['category_orders'] = $order_map[$tid] ?? [];
                $t['global_order'] = $idx;
            }
            unset($t);
        }

        /**
         * Rows about to be rendered by a shortcode, block or widget. An extension adds
         * the display fields it owns (custom-field values).
         *
         * @param array[] $testimonials Approved rows.
         */
        return apply_filters('plugixatestimonial_display_testimonials', $testimonials);
    }

    /**
     * Custom-field values of a testimonial as HTML. Theme template overrides call this, so
     * it stays; in this build nothing fills the filter and it returns ''.
     */
    public function render_custom_fields(array $testimonial): string {
        return (string) apply_filters('plugixatestimonial_render_custom_fields', '', $testimonial);
    }

    /**
     * A testimonial's video as HTML. Kept for theme template overrides, as above.
     */
    public function render_video(array $testimonial): string {
        return (string) apply_filters('plugixatestimonial_render_video', '', $testimonial);
    }

    /**
     * Normalize pagination style aliases (e.g. loadmore -> load_more, infinite -> infinite_scroll).
     */
    public static function normalize_pagination_style(string $style): string {
        $style = sanitize_key($style);
        return match ($style) {
            'loadmore', 'load_more'       => 'load_more',
            'infinite', 'infinite_scroll' => 'infinite_scroll',
            'numbers'                     => 'numbers',
            default                       => 'numbers',
        };
    }

    /**
     * Render pagination HTML based on style
     */
    public function render_pagination_html(string $style, int $current_page, int $total_pages, string $alignment, string $load_more_label, array $view_config): string {
        $style = self::normalize_pagination_style($style);
        $align_class = 'pxt-pagination--' . $alignment;

        if ($style === 'numbers') {
            return $this->render_pagination_numbers($current_page, $total_pages, $align_class);
        }

        if ($style === 'load_more') {
            return $this->render_load_more_button($load_more_label, $align_class);
        }

        // infinite_scroll
        return '<div class="pxt-pagination pxt-infinite-scroll-indicator ' . esc_attr($align_class) . '">'
            . '<div class="pxt-infinite-scroll-sentinel"></div>'
            . '<div class="pxt-spinner"></div>'
            . '<span class="pxt-infinite-scroll-text">' . esc_html__('Loading more...', 'plugixa-testimonial') . '</span>'
            . '</div>';
    }

    /**
     * Render numbered pagination buttons
     */
    private function render_pagination_numbers(int $current_page, int $total_pages, string $align_class): string {
        $output = '<nav class="pxt-pagination pxt-pagination-numbers ' . esc_attr($align_class) . '" aria-label="' . esc_attr__('Testimonials pagination', 'plugixa-testimonial') . '">';

        // Previous
        $prev_disabled = $current_page <= 1 ? ' disabled' : '';
        $output .= '<button type="button" class="pxt-page-link pxt-page-prev"' . $prev_disabled . ' data-page="' . ($current_page - 1) . '">&lsaquo; ' . esc_html__('Prev', 'plugixa-testimonial') . '</button>';

        // Page numbers with ellipsis
        for ($i = 1; $i <= $total_pages; $i++) {
            if ($i === 1 || $i === $total_pages || ($i >= $current_page - 1 && $i <= $current_page + 1)) {
                $active_class = $i === $current_page ? ' pxt-page-current' : '';
                $output .= '<button type="button" class="pxt-page-link' . $active_class . '" data-page="' . $i . '">' . $i . '</button>';
            } elseif ($i === $current_page - 2 || $i === $current_page + 2) {
                $output .= '<span class="pxt-page-ellipsis">&hellip;</span>';
            }
        }

        // Next
        $next_disabled = $current_page >= $total_pages ? ' disabled' : '';
        $output .= '<button type="button" class="pxt-page-link pxt-page-next"' . $next_disabled . ' data-page="' . ($current_page + 1) . '">' . esc_html__('Next', 'plugixa-testimonial') . ' &rsaquo;</button>';

        $output .= '</nav>';
        return $output;
    }

    /**
     * Render Load More button
     */
    private function render_load_more_button(string $label, string $align_class): string {
        return '<div class="pxt-pagination pxt-pagination-loadmore ' . esc_attr($align_class) . '">'
            . '<button type="button" class="pxt-load-more-btn">' . esc_html($label) . '</button>'
            . '</div>';
    }

    /**
     * Register base frontend CSS and JS (no Swiper, no enqueue).
     */
    public static function register_base_assets(): void {
        $css_file = PLUGIXA_TESTIMONIAL_PATH . 'assets/frontend/build/css/frontend.css';
        if (file_exists($css_file) && !wp_style_is(self::FRONTEND_HANDLE, 'registered')) {
            wp_register_style(
                self::FRONTEND_HANDLE,
                PLUGIXA_TESTIMONIAL_URL . 'assets/frontend/build/css/frontend.css',
                [],
                PLUGIXA_TESTIMONIAL_VERSION . '.' . filemtime($css_file)
            );
        }

        $js_file = PLUGIXA_TESTIMONIAL_PATH . 'assets/frontend/js/testimonials.js';
        if (file_exists($js_file) && !wp_script_is(self::FRONTEND_HANDLE, 'registered')) {
            wp_register_script(
                self::FRONTEND_HANDLE,
                PLUGIXA_TESTIMONIAL_URL . 'assets/frontend/js/testimonials.js',
                [],
                PLUGIXA_TESTIMONIAL_VERSION . '.' . filemtime($js_file),
                true
            );
            $plugixa_testimonial_vars = [
                'restUrl' => esc_url_raw(rest_url('plugixatestimonial/v1/')),
                'nonce'   => self::public_rest_nonce(),
            ];

            /**
             * Values an extension adds to the frontend script's settings object.
             *
             * @param array $plugixa_testimonial_vars restUrl and nonce.
             */
            $plugixa_testimonial_vars = apply_filters('plugixatestimonial_frontend_vars', $plugixa_testimonial_vars);

            wp_localize_script(self::FRONTEND_HANDLE, 'plugixaTestimonialVars', $plugixa_testimonial_vars);
        }

        /** The base frontend assets are registered; an extension registers its own here. */
        do_action('plugixatestimonial_register_frontend_assets');
    }

    /**
     * Enqueue base frontend CSS and JS (no Swiper)
     */
    public static function enqueue_base_assets(): void {
        self::register_base_assets();

        if (wp_style_is(self::FRONTEND_HANDLE, 'registered')) {
            wp_enqueue_style(self::FRONTEND_HANDLE);
        }
        if (wp_script_is(self::FRONTEND_HANDLE, 'registered')) {
            wp_enqueue_script(self::FRONTEND_HANDLE);
        }

        /** The base frontend assets are queued; an extension adds its own here. */
        do_action('plugixatestimonial_enqueue_frontend_assets');
    }

    /**
     * Register all frontend assets including Swiper (without enqueuing).
     */
    public static function register_frontend_assets(): void {
        self::register_base_assets();
        do_action('plugixatestimonial_register_layout_assets');
    }

    /**
     * Enqueue all frontend assets including Swiper.
     * Used by integrations (Elementor, Gutenberg) that need all assets regardless of layout.
     */
    public static function enqueue_frontend_assets(): void {
        self::enqueue_base_assets();
        do_action('plugixatestimonial_enqueue_layout_assets', '');
    }

    /**
     * Layouts this build can render. An extension may add its own.
     *
     * @return string[]
     */
    public static function layouts(): array {
        /**
         * @param string[] $layouts Layout slugs; each needs a template of the same name.
         */
        return (array) apply_filters('plugixatestimonial_layouts', ['grid', 'list']);
    }
}
