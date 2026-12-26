<?php
/**
 * Configurable product positions for WooCommerce.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('Primer_Positions')) {
    final class Primer_Positions
    {
        private const NAMESPACE = 'primer-better-woocommerce/v1';
        private const OPTION_NAME = 'primer_positions_settings';
        private const PRODUCT_META_KEY = '_primer_positions';
        private const POSITION_IDS = ['pos-1', 'pos-2', 'pos-3', 'pos-4', 'pos-5', 'pos-6'];
        private const MENU_SLUG = 'primer-wc-positions';

        public static function boot(): void
        {
            add_action('admin_menu', [self::class, 'register_settings_page'], 35);
            add_action('admin_init', [self::class, 'register_settings']);
            add_action('add_meta_boxes_product', [self::class, 'register_product_metabox']);
            add_action('save_post_product', [self::class, 'save_product_positions']);
            add_action('rest_api_init', [self::class, 'register_routes']);
        }

        public static function defaults(): array
        {
            $defaults = [];
            foreach (self::POSITION_IDS as $index => $position_id) {
                $defaults[$position_id] = [
                    'label' => sprintf(__('Position %d', 'primer-better-woocommerce-endpoints'), $index + 1),
                    'active' => true,
                    'products_count' => 10,
                    'sort_order' => $index + 1,
                ];
            }

            return $defaults;
        }

        public static function get_settings(): array
        {
            $saved = get_option(self::OPTION_NAME, []);
            $settings = self::defaults();

            if (!is_array($saved)) {
                return $settings;
            }

            foreach (self::POSITION_IDS as $position_id) {
                if (!isset($saved[$position_id]) || !is_array($saved[$position_id])) {
                    continue;
                }
                $settings[$position_id] = array_merge($settings[$position_id], $saved[$position_id]);
            }

            return $settings;
        }

        public static function register_settings_page(): void
        {
            add_submenu_page(
                'primer-wc-api',
                __('Positions', 'primer-better-woocommerce-endpoints'),
                __('Positions', 'primer-better-woocommerce-endpoints'),
                'manage_options',
                self::MENU_SLUG,
                [self::class, 'render_settings_page']
            );
        }

        public static function register_settings(): void
        {
            register_setting('primer_positions_settings_group', self::OPTION_NAME, [
                'type' => 'array',
                'sanitize_callback' => [self::class, 'sanitize_settings'],
                'default' => self::defaults(),
            ]);
        }

        public static function sanitize_settings($input): array
        {
            $input = is_array($input) ? $input : [];
            $settings = self::defaults();

            foreach (self::POSITION_IDS as $position_id) {
                $item = isset($input[$position_id]) && is_array($input[$position_id]) ? $input[$position_id] : [];
                $default = $settings[$position_id];
                $label = isset($item['label']) ? sanitize_text_field($item['label']) : $default['label'];
                $settings[$position_id] = [
                    'label' => $label !== '' ? $label : $default['label'],
                    'active' => !empty($item['active']),
                    'products_count' => isset($item['products_count']) ? absint($item['products_count']) : $default['products_count'],
                    'sort_order' => isset($item['sort_order']) ? intval($item['sort_order']) : $default['sort_order'],
                ];
            }

            return $settings;
        }

        public static function render_settings_page(): void
        {
            if (!current_user_can('manage_options')) {
                return;
            }

            $settings = self::get_settings();
            ?>
            <div class="wrap">
                <h1><?php echo esc_html__('Product positions', 'primer-better-woocommerce-endpoints'); ?></h1>
                <p><?php echo esc_html__('Configure the label, visibility, product limit, and display order for each product position.', 'primer-better-woocommerce-endpoints'); ?></p>
                <form method="post" action="options.php">
                    <?php settings_fields('primer_positions_settings_group'); ?>
                    <table class="widefat striped" style="max-width: 1000px;">
                        <thead>
                            <tr>
                                <th><?php echo esc_html__('Position', 'primer-better-woocommerce-endpoints'); ?></th>
                                <th><?php echo esc_html__('Label', 'primer-better-woocommerce-endpoints'); ?></th>
                                <th><?php echo esc_html__('Active', 'primer-better-woocommerce-endpoints'); ?></th>
                                <th><?php echo esc_html__('Products count', 'primer-better-woocommerce-endpoints'); ?></th>
                                <th><?php echo esc_html__('Sort order', 'primer-better-woocommerce-endpoints'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($settings as $position_id => $position): ?>
                                <tr>
                                    <th scope="row"><code><?php echo esc_html($position_id); ?></code></th>
                                    <td>
                                        <input type="text" class="regular-text" name="<?php echo esc_attr(self::OPTION_NAME); ?>[<?php echo esc_attr($position_id); ?>][label]" value="<?php echo esc_attr($position['label']); ?>">
                                    </td>
                                    <td>
                                        <label>
                                            <input type="checkbox" name="<?php echo esc_attr(self::OPTION_NAME); ?>[<?php echo esc_attr($position_id); ?>][active]" value="1" <?php checked(!empty($position['active'])); ?>>
                                            <?php echo esc_html__('Active', 'primer-better-woocommerce-endpoints'); ?>
                                        </label>
                                    </td>
                                    <td>
                                        <input type="number" min="0" step="1" name="<?php echo esc_attr(self::OPTION_NAME); ?>[<?php echo esc_attr($position_id); ?>][products_count]" value="<?php echo esc_attr((string) $position['products_count']); ?>">
                                    </td>
                                    <td>
                                        <input type="number" step="1" name="<?php echo esc_attr(self::OPTION_NAME); ?>[<?php echo esc_attr($position_id); ?>][sort_order]" value="<?php echo esc_attr((string) $position['sort_order']); ?>">
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php submit_button(); ?>
                </form>
            </div>
            <?php
        }

        public static function register_product_metabox(): void
        {
            add_meta_box(
                'primer-product-positions',
                __('جایگاه‌ها', 'primer-better-woocommerce-endpoints'),
                [self::class, 'render_product_metabox'],
                'product',
                'side',
                'default'
            );
        }

        public static function render_product_metabox(WP_Post $post): void
        {
            wp_nonce_field('primer_save_product_positions', 'primer_product_positions_nonce');
            $selected = get_post_meta($post->ID, self::PRODUCT_META_KEY, true);
            $selected = is_array($selected) ? $selected : [];
            $settings = self::get_settings();

            foreach ($settings as $position_id => $position) {
                ?>
                <?php if ($position['active']): ?>
                <p>
                    <label>
                        <input type="checkbox" name="primer_product_positions[]" value="<?php echo esc_attr($position_id); ?>" <?php checked(in_array($position_id, $selected, true)); ?>>
                        <?php echo esc_html($position['label']); ?>
                    </label>
                </p>
                <?php endif; ?>
                <?php
            }
        }

        public static function save_product_positions(int $post_id): void
        {
            if (
                !isset($_POST['primer_product_positions_nonce'])
                || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['primer_product_positions_nonce'])), 'primer_save_product_positions')
                || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
                || wp_is_post_revision($post_id)
                || !current_user_can('edit_post', $post_id)
            ) {
                return;
            }

            $submitted = isset($_POST['primer_product_positions']) ? wp_unslash($_POST['primer_product_positions']) : [];
            $valid_positions = array_intersect(self::POSITION_IDS, array_map('sanitize_key', is_array($submitted) ? $submitted : []));

            if ($valid_positions) {
                update_post_meta($post_id, self::PRODUCT_META_KEY, array_values($valid_positions));
            } else {
                delete_post_meta($post_id, self::PRODUCT_META_KEY);
            }
        }

        public static function register_routes(): void
        {
            register_rest_route(self::NAMESPACE, '/positions', [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [self::class, 'get_active_positions'],
                'permission_callback' => '__return_true',
            ]);

            register_rest_route(self::NAMESPACE, '/positions/(?P<position>pos-[1-6])', [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [self::class, 'get_position_data'],
                'permission_callback' => '__return_true',
            ]);
        }

        public static function get_active_positions(): WP_REST_Response
        {
            $settings = self::get_settings();
            $positions = [];

            foreach ($settings as $position_id => $position) {
                if (empty($position['active'])) {
                    continue;
                }
                $positions[] = self::format_position($position_id, $position);
            }

            usort($positions, static function (array $left, array $right): int {
                return ($left['sort_order'] <=> $right['sort_order']) ?: strcmp($left['id'], $right['id']);
            });

            return new WP_REST_Response(['success' => true, 'positions' => $positions]);
        }

        public static function get_position_data(WP_REST_Request $request)
        {
            $position_id = sanitize_key((string) $request['position']);
            $settings = self::get_settings();
            if (!isset($settings[$position_id]) || empty($settings[$position_id]['active'])) {
                return new WP_Error('primer_position_not_found', __('Position not found or inactive.', 'primer-better-woocommerce-endpoints'), ['status' => 404]);
            }

            $position = self::format_position($position_id, $settings[$position_id]);
            if ((int) $settings[$position_id]['products_count'] === 0) {
                return new WP_REST_Response([
                    'success' => true,
                    'position' => $position,
                    'products' => [],
                ]);
            }

            $query = new WP_Query([
                'post_type' => 'product',
                'post_status' => 'publish',
                'posts_per_page' => (int) $settings[$position_id]['products_count'],
                'orderby' => ['menu_order' => 'ASC', 'title' => 'ASC'],
                'no_found_rows' => true,
                'meta_query' => [[
                    'key' => self::PRODUCT_META_KEY,
                    'value' => '"' . $position_id . '"',
                    'compare' => 'LIKE',
                ]],
            ]);

            $products = [];
            foreach ($query->posts as $post) {
                $product = wc_get_product($post->ID);
                if (!$product) {
                    continue;
                }
                $image_id = $product->get_image_id();
                $products[] = [
                    'id' => $product->get_id(),
                    'name' => $product->get_name(),
                    'slug' => $product->get_slug(),
                    'permalink' => $product->get_permalink(),
                    'price' => $product->get_price(),
                    'image' => $image_id ? wp_get_attachment_image_url($image_id, 'full') : null,
                ];
            }

            return new WP_REST_Response([
                'success' => true,
                'position' => $position,
                'products' => $products,
            ]);
        }

        private static function format_position(string $position_id, array $settings): array
        {
            return [
                'id' => $position_id,
                'label' => (string) $settings['label'],
                'active' => (bool) $settings['active'],
                'products_count' => (int) $settings['products_count'],
                'sort_order' => (int) $settings['sort_order'],
            ];
        }
    }

    Primer_Positions::boot();
}
