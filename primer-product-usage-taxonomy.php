<?php
/**
 * Product Usage taxonomy for WooCommerce products.
 *
 * This file contains the complete feature and has no dependencies on the
 * plugin's other features.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('PWC_Product_Usage_Taxonomy')) {
    final class PWC_Product_Usage_Taxonomy
    {
        private const TAXONOMY = 'product_usage';
        private const GENDER_TAXONOMY = 'product_gender';
        private const POST_TYPE = 'product';
        private const MENU_SLUG = 'pwc-product-usage';
        private const GENDER_MENU_SLUG = 'pwc-product-gender';
        private const META_KEY = 'thumbnail_id';

        public static function boot(): void
        {
            add_action('init', [self::class, 'register_taxonomy'], 5);
            add_action('init', [self::class, 'register_gender_taxonomy'], 5);
            add_action('init', [self::class, 'register_term_meta'], 6);
            add_action('admin_menu', [self::class, 'register_admin_menu'], 30);
            add_action('admin_menu', [self::class, 'register_gender_admin_menu'], 31);
            add_action('product_usage_add_form_fields', [self::class, 'render_add_thumbnail_field']);
            add_action('product_usage_edit_form_fields', [self::class, 'render_edit_thumbnail_field']);
            add_action('created_product_usage', [self::class, 'save_thumbnail']);
            add_action('edited_product_usage', [self::class, 'save_thumbnail']);
            add_action('product_gender_add_form_fields', [self::class, 'render_add_thumbnail_field']);
            add_action('product_gender_edit_form_fields', [self::class, 'render_edit_thumbnail_field']);
            add_action('created_product_gender', [self::class, 'save_thumbnail']);
            add_action('edited_product_gender', [self::class, 'save_thumbnail']);
            add_filter('manage_edit-product_usage_columns', [self::class, 'add_thumbnail_column']);
            add_filter('manage_product_usage_custom_column', [self::class, 'render_thumbnail_column'], 10, 3);
            add_filter('manage_edit-product_gender_columns', [self::class, 'add_thumbnail_column']);
            add_filter('manage_product_gender_custom_column', [self::class, 'render_thumbnail_column'], 10, 3);
            add_action('admin_enqueue_scripts', [self::class, 'enqueue_admin_assets']);
            add_filter('woocommerce_rest_product_collection_params', [self::class, 'add_rest_collection_param']);
            add_filter('woocommerce_rest_product_object_query', [self::class, 'filter_rest_product_query'], 10, 2);
            add_filter('woocommerce_product_query_tax_query', [self::class, 'filter_product_gender_query'], 10, 2);
            add_action('widgets_init', [self::class, 'register_gender_filter_widget']);
            add_filter('manage_product_posts_columns', [self::class, 'remove_product_list_column'], PHP_INT_MAX);
            add_filter('manage_edit-product_columns', [self::class, 'remove_product_list_column'], PHP_INT_MAX);
        }

        public static function remove_product_list_column(array $columns): array
        {
            unset(
                $columns[self::TAXONOMY],
                $columns['taxonomy-' . self::TAXONOMY],
                $columns[self::GENDER_TAXONOMY],
                $columns['taxonomy-' . self::GENDER_TAXONOMY]
            );

            foreach ($columns as $key => $label) {
                if (is_string($label) && in_array(trim(wp_strip_all_tags($label)), ['استفاده‌های محصول', 'جنسیت‌ها'], true)) {
                    unset($columns[$key]);
                }
            }

            return $columns;
        }

        public static function add_rest_collection_param(array $query_params): array
        {
            $query_params['product_usage'] = [
                'description'       => __('فیلتر محصولات بر اساس استفاده محصول. می‌توانید slug یا شناسه term را وارد کنید و چند مقدار را با کاما جدا کنید.', 'primer-better-woocommerce-endpoints'),
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'validate_callback' => static function ($value): bool {
                    return is_scalar($value) && trim((string) $value) !== '';
                },
            ];
            $query_params['product_gender'] = [
                'description'       => __('فیلتر محصولات بر اساس جنسیت. می‌توانید slug یا شناسه term را وارد کنید و چند مقدار را با کاما جدا کنید.', 'primer-better-woocommerce-endpoints'),
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'validate_callback' => static function ($value): bool {
                    return is_scalar($value) && trim((string) $value) !== '';
                },
            ];

            return $query_params;
        }

        public static function filter_rest_product_query(array $args, WP_REST_Request $request): array
        {
            foreach ([
                'product_usage' => self::TAXONOMY,
                'product_gender' => self::GENDER_TAXONOMY,
            ] as $query_param => $taxonomy) {
                $raw_value = $request->get_param($query_param);
                if (!is_scalar($raw_value) || trim((string) $raw_value) === '') {
                    continue;
                }

                $terms = array_values(array_filter(array_map(
                    static function ($term): string {
                        return sanitize_title(trim((string) $term));
                    },
                    explode(',', (string) $raw_value)
                )));

                if (!$terms) {
                    continue;
                }

                $term_ids = [];
                $term_slugs = [];
                foreach ($terms as $term) {
                    if (ctype_digit($term)) {
                        $term_ids[] = absint($term);
                    } else {
                        $term_slugs[] = $term;
                    }
                }

                $taxonomy_query = ['relation' => 'OR'];
                if ($term_ids) {
                    $taxonomy_query[] = [
                        'taxonomy' => $taxonomy,
                        'field'    => 'term_id',
                        'terms'    => $term_ids,
                    ];
                }
                if ($term_slugs) {
                    $taxonomy_query[] = [
                        'taxonomy' => $taxonomy,
                        'field'    => 'slug',
                        'terms'    => $term_slugs,
                    ];
                }

                if (count($taxonomy_query) > 1) {
                    if (!isset($args['tax_query']) || !is_array($args['tax_query'])) {
                        $args['tax_query'] = [];
                    }
                    $args['tax_query'][] = $taxonomy_query;
                }
            }

            return $args;
        }

        public static function filter_product_gender_query(array $tax_query, $query): array
        {
            $raw_value = isset($_GET['filter_product_gender'])
                ? wp_unslash($_GET['filter_product_gender'])
                : '';
            if (!is_scalar($raw_value) || trim((string) $raw_value) === '') {
                return $tax_query;
            }

            $terms = array_values(array_filter(array_map(
                'sanitize_title',
                explode(',', (string) $raw_value)
            )));
            if (!$terms) {
                return $tax_query;
            }

            $tax_query[] = [
                'taxonomy' => self::GENDER_TAXONOMY,
                'field'    => 'slug',
                'terms'    => $terms,
                'operator' => 'IN',
            ];

            return $tax_query;
        }

        public static function register_gender_filter_widget(): void
        {
            if (class_exists('PWC_Product_Gender_Filter_Widget')) {
                register_widget('PWC_Product_Gender_Filter_Widget');
            }
        }

        public static function register_gender_taxonomy(): void
        {
            register_taxonomy(
                self::GENDER_TAXONOMY,
                [self::POST_TYPE],
                [
                    'labels'            => [
                        'name'              => _x('جنسیت‌ها', 'taxonomy general name', 'primer-better-woocommerce-endpoints'),
                        'singular_name'     => _x('جنسیت', 'taxonomy singular name', 'primer-better-woocommerce-endpoints'),
                        'search_items'     => __('جستجوی جنسیت‌ها', 'primer-better-woocommerce-endpoints'),
                        'all_items'        => __('همه جنسیت‌ها', 'primer-better-woocommerce-endpoints'),
                        'parent_item'      => __('جنسیت والد', 'primer-better-woocommerce-endpoints'),
                        'parent_item_colon'=> __('جنسیت والد:', 'primer-better-woocommerce-endpoints'),
                        'edit_item'        => __('ویرایش جنسیت', 'primer-better-woocommerce-endpoints'),
                        'view_item'        => __('مشاهده جنسیت', 'primer-better-woocommerce-endpoints'),
                        'update_item'      => __('به‌روزرسانی جنسیت', 'primer-better-woocommerce-endpoints'),
                        'add_new_item'     => __('افزودن جنسیت جدید', 'primer-better-woocommerce-endpoints'),
                        'new_item_name'    => __('نام جنسیت جدید', 'primer-better-woocommerce-endpoints'),
                        'menu_name'        => __('جنسیت', 'primer-better-woocommerce-endpoints'),
                        'not_found'        => __('هیچ جنسیتی پیدا نشد.', 'primer-better-woocommerce-endpoints'),
                        'back_to_items'    => __('← بازگشت به جنسیت‌ها', 'primer-better-woocommerce-endpoints'),
                    ],
                    'public'            => true,
                    'publicly_queryable'=> true,
                    'hierarchical'      => true,
                    'show_ui'           => true,
                    'show_admin_column' => true,
                    'show_in_nav_menus' => false,
                    'show_in_rest'      => true,
                    'rest_base'         => 'product-gender',
                    'query_var'         => self::GENDER_TAXONOMY,
                    'rewrite'           => ['slug' => 'product-gender', 'hierarchical' => true],
                    'capabilities'      => [
                        'manage_terms' => 'manage_product_terms',
                        'edit_terms'   => 'edit_product_terms',
                        'delete_terms' => 'delete_product_terms',
                        'assign_terms' => 'assign_product_terms',
                    ],
                ]
            );
        }

        public static function register_taxonomy(): void
        {
            $labels = [
                'name'                       => _x('استفاده‌های محصول', 'taxonomy general name', 'primer-better-woocommerce-endpoints'),
                'singular_name'              => _x('استفاده محصول', 'taxonomy singular name', 'primer-better-woocommerce-endpoints'),
                'search_items'               => __('جستجوی استفاده‌های محصول', 'primer-better-woocommerce-endpoints'),
                'all_items'                  => __('همه استفاده‌های محصول', 'primer-better-woocommerce-endpoints'),
                'parent_item'                => __('استفاده محصول والد', 'primer-better-woocommerce-endpoints'),
                'parent_item_colon'          => __('استفاده محصول والد:', 'primer-better-woocommerce-endpoints'),
                'edit_item'                  => __('ویرایش استفاده محصول', 'primer-better-woocommerce-endpoints'),
                'view_item'                  => __('مشاهده استفاده محصول', 'primer-better-woocommerce-endpoints'),
                'update_item'                => __('به‌روزرسانی استفاده محصول', 'primer-better-woocommerce-endpoints'),
                'add_new_item'               => __('افزودن استفاده محصول جدید', 'primer-better-woocommerce-endpoints'),
                'new_item_name'              => __('نام استفاده محصول جدید', 'primer-better-woocommerce-endpoints'),
                'menu_name'                  => __('استفاده محصول', 'primer-better-woocommerce-endpoints'),
                'not_found'                  => __('هیچ استفاده‌ای برای محصول پیدا نشد.', 'primer-better-woocommerce-endpoints'),
                'back_to_items'              => __('← بازگشت به استفاده‌های محصول', 'primer-better-woocommerce-endpoints'),
            ];

            register_taxonomy(
                self::TAXONOMY,
                [self::POST_TYPE],
                [
                    'labels'             => $labels,
                    'public'             => true,
                    'hierarchical'       => true,
                    'show_ui'            => true,
                    'show_admin_column'  => true,
                    'show_in_nav_menus'  => false,
                    'show_in_rest'       => true,
                    'rest_base'          => 'product-usage',
                    'query_var'          => self::TAXONOMY,
                    'rewrite'            => ['slug' => 'product-usage'],
                    'capabilities'       => [
                        'manage_terms' => 'manage_product_terms',
                        'edit_terms'   => 'edit_product_terms',
                        'delete_terms' => 'delete_product_terms',
                        'assign_terms' => 'assign_product_terms',
                    ],
                ]
            );
        }

        public static function register_term_meta(): void
        {
            register_term_meta(
                self::TAXONOMY,
                self::META_KEY,
                [
                    'type'              => 'integer',
                    'single'            => true,
                    'default'           => 0,
                    'sanitize_callback' => 'absint',
                    'show_in_rest'      => [
                        'schema' => [
                            'type'    => 'integer',
                            'context' => ['view', 'edit'],
                        ],
                    ],
                    'auth_callback'     => static function ($allowed, $meta_key, $term_id) {
                        return current_user_can('edit_term', (int) $term_id, self::TAXONOMY);
                    },
                ]
            );
        }

        public static function render_add_thumbnail_field(): void
        {
            ?>
            <div class="form-field term-thumbnail-wrap">
                <label for="product-usage-thumbnail-id"><?php esc_html_e('تصویر شاخص', 'primer-better-woocommerce-endpoints'); ?></label>
                <input type="hidden" id="product-usage-thumbnail-id" name="product_usage_thumbnail_id" value="">
                <div id="product-usage-thumbnail-preview"></div>
                <button type="button" class="button product-usage-upload-thumbnail">
                    <?php esc_html_e('انتخاب تصویر', 'primer-better-woocommerce-endpoints'); ?>
                </button>
                <button type="button" class="button product-usage-remove-thumbnail" style="display:none;">
                    <?php esc_html_e('حذف تصویر', 'primer-better-woocommerce-endpoints'); ?>
                </button>
                <p class="description"><?php esc_html_e('یک تصویر برای این استفاده محصول انتخاب کنید.', 'primer-better-woocommerce-endpoints'); ?></p>
            </div>
            <?php
        }

        public static function render_edit_thumbnail_field(WP_Term $term): void
        {
            $thumbnail_id = (int) get_term_meta($term->term_id, self::META_KEY, true);
            ?>
            <tr class="form-field term-thumbnail-wrap">
                <th scope="row"><label for="product-usage-thumbnail-id"><?php esc_html_e('تصویر شاخص', 'primer-better-woocommerce-endpoints'); ?></label></th>
                <td>
                    <input type="hidden" id="product-usage-thumbnail-id" name="product_usage_thumbnail_id" value="<?php echo esc_attr($thumbnail_id); ?>">
                    <div id="product-usage-thumbnail-preview">
                        <?php
                        if ($thumbnail_id) {
                            echo wp_get_attachment_image($thumbnail_id, [100, 100]);
                        }
                        ?>
                    </div>
                    <button type="button" class="button product-usage-upload-thumbnail">
                        <?php esc_html_e('انتخاب تصویر', 'primer-better-woocommerce-endpoints'); ?>
                    </button>
                    <button type="button" class="button product-usage-remove-thumbnail" <?php echo $thumbnail_id ? '' : 'style="display:none;"'; ?>>
                        <?php esc_html_e('حذف تصویر', 'primer-better-woocommerce-endpoints'); ?>
                    </button>
                    <p class="description"><?php esc_html_e('یک تصویر برای این استفاده محصول انتخاب کنید.', 'primer-better-woocommerce-endpoints'); ?></p>
                </td>
            </tr>
            <?php
        }

        public static function save_thumbnail(int $term_id): void
        {
            if (!current_user_can('edit_term', $term_id, self::TAXONOMY)) {
                return;
            }

            $thumbnail_id = isset($_POST['product_usage_thumbnail_id'])
                ? absint(wp_unslash($_POST['product_usage_thumbnail_id']))
                : 0;

            if ($thumbnail_id) {
                update_term_meta($term_id, self::META_KEY, $thumbnail_id);
            } else {
                delete_term_meta($term_id, self::META_KEY);
            }
        }

        public static function add_thumbnail_column(array $columns): array
        {
            $updated_columns = [];

            foreach ($columns as $key => $label) {
                $updated_columns[$key] = $label;
                if ($key === 'cb') {
                    $updated_columns['product_usage_thumbnail'] = __('تصویر', 'primer-better-woocommerce-endpoints');
                }
            }

            return $updated_columns;
        }

        public static function render_thumbnail_column(string $content, string $column_name, int $term_id): string
        {
            if ($column_name !== 'product_usage_thumbnail') {
                return $content;
            }

            $thumbnail_id = (int) get_term_meta($term_id, self::META_KEY, true);
            return $thumbnail_id ? (string) wp_get_attachment_image($thumbnail_id, [50, 50]) : '—';
        }

        public static function enqueue_admin_assets(string $hook_suffix): void
        {
            if (!in_array($hook_suffix, ['edit-tags.php', 'term.php'], true)) {
                return;
            }

            $screen = get_current_screen();
            if (!$screen || !in_array($screen->taxonomy, [self::TAXONOMY, self::GENDER_TAXONOMY], true)) {
                return;
            }

            wp_enqueue_media();
            wp_register_script('pwc-product-usage-admin', false, ['jquery'], '1.0.0', true);
            wp_enqueue_script('pwc-product-usage-admin');
            wp_add_inline_script('pwc-product-usage-admin', 'jQuery(function($){
                var frame;
                var $id = $("#product-usage-thumbnail-id");
                var $preview = $("#product-usage-thumbnail-preview");
                var $remove = $(".product-usage-remove-thumbnail");
                $(".product-usage-upload-thumbnail").on("click", function(event){
                    event.preventDefault();
                    if (frame) { frame.open(); return; }
                    frame = wp.media({
                        title: ' . wp_json_encode(__('انتخاب تصویر استفاده محصول', 'primer-better-woocommerce-endpoints')) . ',
                        button: { text: ' . wp_json_encode(__('استفاده از این تصویر', 'primer-better-woocommerce-endpoints')) . ' },
                        library: { type: "image" },
                        multiple: false
                    });
                    frame.on("select", function(){
                        var attachment = frame.state().get("selection").first().toJSON();
                        var image = attachment.sizes && attachment.sizes.thumbnail ? attachment.sizes.thumbnail.url : attachment.url;
                        $id.val(attachment.id);
                        $preview.html("<img src=\"" + image.replace(/\"/g, "&quot;") + "\" width=\"100\" height=\"100\" style=\"object-fit:cover;\"> ");
                        $remove.show();
                    });
                    frame.open();
                });
                $remove.on("click", function(event){
                    event.preventDefault();
                    $id.val("");
                    $preview.empty();
                    $remove.hide();
                });
            });');
        }

        public static function register_admin_menu(): void
        {
            if (!post_type_exists(self::POST_TYPE) || !taxonomy_exists(self::TAXONOMY)) {
                return;
            }

            add_submenu_page(
                'woocommerce',
                __('استفاده محصول', 'primer-better-woocommerce-endpoints'),
                __('استفاده محصول', 'primer-better-woocommerce-endpoints'),
                'manage_product_terms',
                self::MENU_SLUG,
                [self::class, 'redirect_to_term_screen']
            );
        }

        public static function register_gender_admin_menu(): void
        {
            if (!post_type_exists(self::POST_TYPE) || !taxonomy_exists(self::GENDER_TAXONOMY)) {
                return;
            }

            add_submenu_page(
                'woocommerce',
                __('جنسیت', 'primer-better-woocommerce-endpoints'),
                __('جنسیت', 'primer-better-woocommerce-endpoints'),
                'manage_product_terms',
                self::GENDER_MENU_SLUG,
                [self::class, 'redirect_to_gender_term_screen']
            );
        }

        public static function redirect_to_gender_term_screen(): void
        {
            if (!current_user_can('manage_product_terms')) {
                wp_die(esc_html__('متأسفانه اجازه مدیریت جنسیت‌های محصول را ندارید.', 'primer-better-woocommerce-endpoints'));
            }

            wp_safe_redirect(
                admin_url(
                    'edit-tags.php?taxonomy=' . rawurlencode(self::GENDER_TAXONOMY) . '&post_type=' . rawurlencode(self::POST_TYPE)
                )
            );
            exit;
        }

        public static function redirect_to_term_screen(): void
        {
            if (!current_user_can('manage_product_terms')) {
                wp_die(esc_html__('متأسفانه اجازه مدیریت استفاده‌های محصول را ندارید.', 'primer-better-woocommerce-endpoints'));
            }

            wp_safe_redirect(
                admin_url(
                    'edit-tags.php?taxonomy=' . rawurlencode(self::TAXONOMY) . '&post_type=' . rawurlencode(self::POST_TYPE)
                )
            );
            exit;
        }
    }

    if (class_exists('WP_Widget') && !class_exists('PWC_Product_Gender_Filter_Widget')) {
        class PWC_Product_Gender_Filter_Widget extends WP_Widget
        {
            public function __construct()
            {
                parent::__construct(
                    'pwc_product_gender_filter',
                    __('Filter Products by Gender', 'primer-better-woocommerce-endpoints'),
                    ['description' => __('Filter products by product gender.', 'primer-better-woocommerce-endpoints')]
                );
            }

            public function form($instance): void
            {
                $title = isset($instance['title']) ? (string) $instance['title'] : __('Filter by gender', 'primer-better-woocommerce-endpoints');
                ?>
                <p>
                    <label for="<?php echo esc_attr($this->get_field_id('title')); ?>"><?php esc_html_e('Title:', 'primer-better-woocommerce-endpoints'); ?></label>
                    <input class="widefat" id="<?php echo esc_attr($this->get_field_id('title')); ?>" name="<?php echo esc_attr($this->get_field_name('title')); ?>" type="text" value="<?php echo esc_attr($title); ?>">
                </p>
                <?php
            }

            public function update($new_instance, $old_instance): array
            {
                return ['title' => sanitize_text_field($new_instance['title'] ?? '')];
            }

            public function widget($args, $instance): void
            {
                if (!function_exists('is_shop') || (!is_shop() && !is_product_taxonomy())) {
                    return;
                }

                $terms = get_terms([
                    'taxonomy'   => 'product_gender',
                    'hide_empty' => true,
                ]);
                if (is_wp_error($terms) || !$terms) {
                    return;
                }

                $selected = isset($_GET['filter_product_gender'])
                    ? wp_unslash($_GET['filter_product_gender'])
                    : '';
                $selected = is_scalar($selected)
                    ? array_values(array_filter(array_map('sanitize_title', explode(',', (string) $selected))))
                    : [];
                $base_url = remove_query_arg(['filter_product_gender', 'paged']);
                $title = isset($instance['title']) ? (string) $instance['title'] : '';

                echo $args['before_widget'];
                if ($title !== '') {
                    echo $args['before_title'] . esc_html($title) . $args['after_title'];
                }
                echo '<ul class="product-gender-filter">';
                foreach ($terms as $term) {
                    $next_selected = $selected;
                    if (in_array($term->slug, $next_selected, true)) {
                        $next_selected = array_values(array_diff($next_selected, [$term->slug]));
                    } else {
                        $next_selected[] = $term->slug;
                    }

                    $url = $next_selected
                        ? add_query_arg('filter_product_gender', implode(',', $next_selected), $base_url)
                        : $base_url;
                    $is_selected = in_array($term->slug, $selected, true);
                    printf(
                        '<li class="%1$s"><a href="%2$s"%3$s>%4$s</a> <span class="count">(%5$s)</span></li>',
                        esc_attr($is_selected ? 'chosen' : ''),
                        esc_url($url),
                        $is_selected ? ' aria-current="true"' : '',
                        esc_html($term->name),
                        esc_html(number_format_i18n($term->count))
                    );
                }
                echo '</ul>';
                echo $args['after_widget'];
            }
        }
    }

    PWC_Product_Usage_Taxonomy::boot();
}
