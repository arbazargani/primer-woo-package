<?php
/**
 * Custom menu item options and REST API data.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('Primer_Nav_Items_Options')) {
    final class Primer_Nav_Items_Options
    {
        private const META_KEY = '_menu_item_image_id';
        private const FIELD_NAME = 'menu-item-image-id';
        private const MEGA_MENU_META_KEY = '_menu_item_is_mega_menu';
        private const MEGA_MENU_FIELD_NAME = 'menu-item-is-mega-menu';
        private const REST_FIELD = 'menu_image';
        private const MEGA_MENU_REST_FIELD = 'is_mega_menu';

        public static function boot(): void
        {
            add_action('admin_enqueue_scripts', [self::class, 'enqueue_admin_assets']);
            add_action('wp_nav_menu_item_custom_fields', [self::class, 'render_custom_fields'], 10, 2);
            add_action('wp_update_nav_menu_item', [self::class, 'save_menu_item'], 10, 2);
            add_action('rest_api_init', [self::class, 'register_rest_field']);
        }

        public static function enqueue_admin_assets(string $hook): void
        {
            if ($hook !== 'nav-menus.php') {
                return;
            }

            wp_enqueue_media();
            wp_enqueue_script('jquery');
            wp_add_inline_script('jquery', self::admin_script());
        }

        public static function render_custom_fields(int $item_id, $menu_item): void
        {
            $is_mega_menu = (bool) get_post_meta($item_id, self::MEGA_MENU_META_KEY, true);
            ?>
            <p class="description description-wide menu-item-mega-menu-field">
                <label>
                    <input
                        type="checkbox"
                        name="<?php echo esc_attr(self::MEGA_MENU_FIELD_NAME); ?>[<?php echo esc_attr((string) $item_id); ?>]"
                        value="1"
                        <?php checked($is_mega_menu); ?>
                    >
                    <?php echo esc_html__('Mega menu', 'primer-better-woocommerce-endpoints'); ?>
                </label>
            </p>
            <?php

            if (!isset($menu_item->type) || $menu_item->type !== 'custom') {
                return;
            }

            $image_id = (int) get_post_meta($item_id, self::META_KEY, true);
            $image_url = $image_id ? wp_get_attachment_image_url($image_id, 'thumbnail') : false;
            ?>
            <p class="description description-wide menu-item-image-field">
                <label>
                    <?php echo esc_html__('Menu item icon', 'primer-better-woocommerce-endpoints'); ?><br>
                    <input
                        type="hidden"
                        class="menu-item-image-id"
                        name="<?php echo esc_attr(self::FIELD_NAME); ?>[<?php echo esc_attr((string) $item_id); ?>]"
                        value="<?php echo esc_attr((string) $image_id); ?>"
                    >
                    <span class="menu-item-image-preview">
                        <?php if ($image_url): ?>
                            <img
                                src="<?php echo esc_url($image_url); ?>"
                                alt=""
                                style="max-width:100px;max-height:100px;display:block;margin-bottom:8px;"
                            >
                        <?php endif; ?>
                    </span>
                    <button type="button" class="button menu-item-image-select">
                        <?php echo esc_html__('Select Image', 'primer-better-woocommerce-endpoints'); ?>
                    </button>
                    <button
                        type="button"
                        class="button menu-item-image-remove"
                        <?php echo $image_url ? '' : 'style="display:none;"'; ?>
                    >
                        <?php echo esc_html__('Remove', 'primer-better-woocommerce-endpoints'); ?>
                    </button>
                </label>
            </p>
            <?php
        }

        public static function save_menu_item(int $menu_id, int $menu_item_id): void
        {
            if (!current_user_can('edit_theme_options')) {
                return;
            }

            $item_type = get_post_meta($menu_item_id, '_menu_item_type', true);
            $mega_menu_values = isset($_POST[self::MEGA_MENU_FIELD_NAME])
                ? wp_unslash($_POST[self::MEGA_MENU_FIELD_NAME])
                : [];
            $is_mega_menu = is_array($mega_menu_values)
                && isset($mega_menu_values[$menu_item_id])
                && (string) $mega_menu_values[$menu_item_id] === '1';

            if ($is_mega_menu) {
                update_post_meta($menu_item_id, self::MEGA_MENU_META_KEY, '1');
            } else {
                delete_post_meta($menu_item_id, self::MEGA_MENU_META_KEY);
            }

            $image_ids = isset($_POST[self::FIELD_NAME]) ? wp_unslash($_POST[self::FIELD_NAME]) : [];
            $image_id = is_array($image_ids) && isset($image_ids[$menu_item_id])
                ? absint($image_ids[$menu_item_id])
                : 0;

            if ($item_type === 'custom' && $image_id && wp_attachment_is_image($image_id)) {
                update_post_meta($menu_item_id, self::META_KEY, $image_id);
                return;
            }

            delete_post_meta($menu_item_id, self::META_KEY);
        }

        public static function register_rest_field(): void
        {
            register_rest_field('nav_menu_item', self::REST_FIELD, [
                'get_callback' => [self::class, 'get_menu_item_image'],
                'schema' => [
                    'description' => __('Custom menu item image icon', 'primer-better-woocommerce-endpoints'),
                    'type' => ['object', 'null'],
                    'context' => ['view', 'edit'],
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'url' => ['type' => 'string'],
                        'alt' => ['type' => 'string'],
                        'width' => ['type' => 'integer'],
                        'height' => ['type' => 'integer'],
                        'sizes' => ['type' => 'object'],
                    ],
                ],
            ]);

            register_rest_field('nav_menu_item', self::MEGA_MENU_REST_FIELD, [
                'get_callback' => [self::class, 'get_menu_item_is_mega_menu'],
                'schema' => [
                    'description' => __('Whether the menu item is a mega menu item', 'primer-better-woocommerce-endpoints'),
                    'type' => 'boolean',
                    'context' => ['view', 'edit'],
                ],
            ]);
        }

        public static function get_menu_item_is_mega_menu(array $object): bool
        {
            $menu_item_id = absint($object['id'] ?? 0);
            return $menu_item_id > 0
                && get_post_meta($menu_item_id, self::MEGA_MENU_META_KEY, true) === '1';
        }

        public static function get_menu_item_image(array $object): ?array
        {
            $menu_item_id = absint($object['id'] ?? 0);
            if (!$menu_item_id || get_post_meta($menu_item_id, '_menu_item_type', true) !== 'custom') {
                return null;
            }

            $image_id = (int) get_post_meta($menu_item_id, self::META_KEY, true);
            if (!$image_id || !wp_attachment_is_image($image_id)) {
                return null;
            }

            $full = wp_get_attachment_image_src($image_id, 'full');
            if (!$full) {
                return null;
            }

            $metadata = wp_get_attachment_metadata($image_id);
            $available_sizes = array_keys(is_array($metadata['sizes'] ?? null) ? $metadata['sizes'] : []);
            $available_sizes[] = 'full';
            $sizes = [];

            foreach (array_unique($available_sizes) as $size) {
                $image = wp_get_attachment_image_src($image_id, $size);
                if (!$image) {
                    continue;
                }

                $sizes[$size] = [
                    'url' => $image[0],
                    'width' => (int) $image[1],
                    'height' => (int) $image[2],
                ];
            }

            return [
                'id' => $image_id,
                'url' => $full[0],
                'alt' => (string) get_post_meta($image_id, '_wp_attachment_image_alt', true),
                'width' => (int) $full[1],
                'height' => (int) $full[2],
                'sizes' => $sizes,
            ];
        }

        private static function admin_script(): string
        {
            return <<<'JS'
                jQuery(function ($) {
                    $(document).on('click', '.menu-item-image-select', function (event) {
                        event.preventDefault();

                        const button = $(this);
                        const wrapper = button.closest('.menu-item-image-field');
                        const input = wrapper.find('.menu-item-image-id');
                        const preview = wrapper.find('.menu-item-image-preview');
                        const frame = wp.media({
                            title: 'Select Menu Image',
                            button: { text: 'Use this image' },
                            library: { type: 'image' },
                            multiple: false
                        });

                        frame.on('select', function () {
                            const attachment = frame.state().get('selection').first().toJSON();
                            input.val(attachment.id);
                            preview.empty().append($('<img>', {
                                src: attachment.url,
                                alt: '',
                                css: {
                                    maxWidth: '100px',
                                    maxHeight: '100px',
                                    display: 'block',
                                    marginBottom: '8px'
                                }
                            }));
                            wrapper.find('.menu-item-image-remove').show();
                        });

                        frame.open();
                    });

                    $(document).on('click', '.menu-item-image-remove', function (event) {
                        event.preventDefault();
                        const wrapper = $(this).closest('.menu-item-image-field');
                        wrapper.find('.menu-item-image-id').val('');
                        wrapper.find('.menu-item-image-preview').empty();
                        $(this).hide();
                    });
                });
                JS;
        }
    }

    Primer_Nav_Items_Options::boot();
}
