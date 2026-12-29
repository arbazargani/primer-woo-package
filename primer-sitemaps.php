<?php
/**
 * XML sitemap endpoints for the Primer Woo Package.
 */

if (!defined('ABSPATH')) exit;

if (!class_exists('Primer_Woo_Sitemaps')) {
    final class Primer_Woo_Sitemaps
    {
        private const CONFIG_OPTION = 'primer_better_woocommerce_endpoints_global_config';
        private const ROUTES = [
            'product-categories.xml' => [
                'enabled' => 'sitemap_enable_product_categories',
                'type' => 'terms',
                'taxonomy' => 'product_cat',
                'format' => 'sitemap_product_category_url_format',
            ],
            'products.xml' => [
                'enabled' => 'sitemap_enable_products',
                'type' => 'posts',
                'post_type' => 'product',
                'format' => 'sitemap_product_url_format',
            ],
            'posts.xml' => [
                'enabled' => 'sitemap_enable_posts',
                'type' => 'posts',
                'post_type' => 'post',
                'format' => 'sitemap_post_url_format',
            ],
            'product-brands.xml' => [
                'enabled' => 'sitemap_enable_product_brands',
                'type' => 'terms',
                'taxonomy' => 'product_brand',
                'format' => 'sitemap_product_brand_url_format',
            ],
            'product-usage.xml' => [
                'enabled' => 'sitemap_enable_product_usage',
                'type' => 'terms',
                'taxonomy' => 'product_usage',
                'format' => 'sitemap_product_usage_url_format',
            ],
            'projects.xml' => [
                'enabled' => 'sitemap_enable_projects',
                'type' => 'posts',
                'post_types' => ['project', 'projects'],
                'format' => 'sitemap_project_url_format',
                'default_enabled' => false,
            ],
        ];

        public static function boot(): void
        {
            add_action('template_redirect', [self::class, 'dispatch'], 0);
        }

        public static function dispatch(): void
        {
            $route = self::get_requested_route();
            if ($route === null) return;

            if ($route === 'base.xml') {
                self::render_index();
            }

            if (!isset(self::ROUTES[$route])) {
                self::render_not_found();
            }

            $definition = self::ROUTES[$route];
            $config = self::get_config();
            $enabled = $config[$definition['enabled']] ?? ($definition['default_enabled'] ?? true);
            if (!self::is_enabled($enabled)) {
                self::render_not_found();
            }

            self::send_xml_headers();
            status_header(200);
            echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
            echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

            if ($definition['type'] === 'terms') {
                self::write_term_urls($definition, $config);
            } else {
                self::write_post_urls($definition, $config);
            }

            echo "</urlset>\n";
            exit;
        }

        private static function get_requested_route(): ?string
        {
            $request_path = isset($_SERVER['REQUEST_URI'])
                ? (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH)
                : '';
            if ($request_path === '') return null;

            $home_path = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
            $home_path = '/' . trim($home_path, '/');
            if ($home_path !== '/' && strpos($request_path, $home_path . '/') === 0) {
                $request_path = substr($request_path, strlen($home_path));
            }

            if (!preg_match('~(?:^|/)sitemap/([^/]+\.xml)/?$~', $request_path, $matches)) {
                return null;
            }

            return sanitize_file_name($matches[1]);
        }

        private static function render_index(): void
        {
            $config = self::get_config();
            self::send_xml_headers();
            status_header(200);
            echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
            echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

            foreach (self::ROUTES as $filename => $definition) {
                $enabled = $config[$definition['enabled']] ?? ($definition['default_enabled'] ?? true);
                if (!self::is_enabled($enabled)) continue;

                echo "  <sitemap>\n";
                echo '    <loc>' . self::xml_escape(home_url('/sitemap/' . $filename)) . "</loc>\n";
                echo "  </sitemap>\n";
            }

            echo "</sitemapindex>\n";
            exit;
        }

        private static function write_term_urls(array $definition, array $config): void
        {
            $taxonomy = $definition['taxonomy'];
            if (!taxonomy_exists($taxonomy)) return;

            $terms = get_terms([
                'taxonomy' => $taxonomy,
                'hide_empty' => false,
                'orderby' => 'term_id',
                'order' => 'ASC',
            ]);
            if (is_wp_error($terms)) return;

            foreach ($terms as $term) {
                $format = trim((string) ($config[$definition['format']] ?? ''));
                if ($format !== '') {
                    $parent = $term->parent ? get_term((int) $term->parent, $taxonomy) : null;
                    $url = self::format_url($format, [
                        'slug' => $term->slug,
                        'id' => (string) $term->term_id,
                        'name' => $term->name,
                        'parent' => $parent instanceof WP_Term ? $parent->slug : '',
                    ], $config);
                } else {
                    $term_url = get_term_link($term);
                    if (is_wp_error($term_url)) continue;
                    $url = self::frontend_url($term_url, $config);
                }

                self::write_url($url);
            }
        }

        private static function write_post_urls(array $definition, array $config): void
        {
            $post_type = $definition['post_type'] ?? '';
            if ($post_type === '' && !empty($definition['post_types'])) {
                foreach ($definition['post_types'] as $candidate) {
                    if (post_type_exists($candidate)) {
                        $post_type = $candidate;
                        break;
                    }
                }
            }
            if ($post_type === '' || !post_type_exists($post_type)) return;

            $page = 1;
            do {
                $query = new WP_Query([
                    'post_type' => $post_type,
                    'post_status' => 'publish',
                    'posts_per_page' => 500,
                    'paged' => $page,
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'fields' => 'ids',
                    'no_found_rows' => false,
                    'ignore_sticky_posts' => true,
                    'update_post_meta_cache' => true,
                    'update_post_term_cache' => true,
                ]);

                foreach ($query->posts as $post_id) {
                    $post = get_post($post_id);
                    if (!$post instanceof WP_Post) continue;

                    $format = trim((string) ($config[$definition['format']] ?? ''));
                    if ($post_type === 'product' && function_exists('wc_get_product')) {
                        $product = wc_get_product($post_id);
                        if (!$product) continue;
                        $url = $format !== ''
                            ? self::format_url($format, self::product_placeholders($product), $config, $product->get_id())
                            : self::frontend_url(get_permalink($post), $config);
                    } else {
                        $url = $format !== ''
                            ? self::format_url($format, self::post_placeholders($post), $config, $post->ID)
                            : self::frontend_url(get_permalink($post), $config);
                    }

                    self::write_url($url, get_post_modified_time('c', true, $post));
                }

                $has_more = $page < (int) $query->max_num_pages;
                wp_reset_postdata();
                $page++;
            } while ($has_more);
        }

        private static function product_placeholders(WC_Product $product): array
        {
            $placeholders = [
                'slug' => $product->get_slug(),
                'id' => (string) $product->get_id(),
                'title' => $product->get_name(),
                'sku' => $product->get_sku(),
            ];

            foreach ($product->get_attributes() as $attribute) {
                if (!$attribute instanceof WC_Product_Attribute || !$attribute->is_taxonomy()) continue;
                $taxonomy = $attribute->get_name();
                $placeholders['attribute:' . $taxonomy] = $product->get_attribute($taxonomy);
            }

            return $placeholders;
        }

        private static function post_placeholders(WP_Post $post): array
        {
            $author = get_userdata((int) $post->post_author);

            return [
                'slug' => $post->post_name,
                'id' => (string) $post->ID,
                'title' => get_the_title($post),
                'author_id' => (string) $post->post_author,
                'author' => $author ? $author->display_name : '',
                'date' => get_post_time('Y-m-d', true, $post),
                'post_type' => $post->post_type,
            ];
        }

        private static function format_url(string $format, array $placeholders, array $config, int $post_id = 0): string
        {
            $base_url = trim((string) ($config['sitemap_frontend_base_url'] ?? ''));
            $base_url = $base_url !== '' ? untrailingslashit(esc_url_raw($base_url)) : untrailingslashit(home_url('/'));

            $encoded = [];
            foreach ($placeholders as $key => $value) {
                $encoded['{' . $key . '}'] = self::encode_placeholder((string) $value);
            }

            $format = preg_replace_callback('/\\{meta:([^{}]+)\\}/', static function (array $matches) use ($post_id): string {
                if ($post_id <= 0) return '';
                $value = get_post_meta($post_id, sanitize_key($matches[1]), true);
                return is_scalar($value) ? self::encode_placeholder((string) $value) : '';
            }, $format);

            $path = strtr($format, $encoded);
            if (preg_match('~^https?://~i', $path)) return esc_url_raw($path);

            return esc_url_raw($base_url . '/' . ltrim($path, '/'));
        }

        private static function encode_placeholder(string $value): string
        {
            return rawurlencode(rawurldecode($value));
        }

        private static function frontend_url(string $url, array $config): string
        {
            $frontend_base = trim((string) ($config['sitemap_frontend_base_url'] ?? ''));
            if ($frontend_base === '') return esc_url_raw($url);

            $frontend_base = untrailingslashit(esc_url_raw($frontend_base));
            $home = wp_parse_url(home_url('/'));
            $target = wp_parse_url($url);
            if (!$home || !$target || empty($target['host']) || empty($home['host']) || strcasecmp($target['host'], $home['host']) !== 0) {
                return esc_url_raw($url);
            }

            $path = $target['path'] ?? '/';
            $home_path = '/' . trim((string) ($home['path'] ?? ''), '/');
            if ($home_path !== '/' && ($path === $home_path || strpos($path, $home_path . '/') === 0)) {
                $path = substr($path, strlen($home_path));
                if ($path === '') $path = '/';
            }
            $query = isset($target['query']) ? '?' . $target['query'] : '';
            $fragment = isset($target['fragment']) ? '#' . $target['fragment'] : '';

            return esc_url_raw($frontend_base . '/' . ltrim($path, '/') . $query . $fragment);
        }

        private static function write_url(string $url, ?string $last_modified = null): void
        {
            if ($url === '') return;

            echo "  <url>\n";
            echo '    <loc>' . self::xml_escape($url) . "</loc>\n";
            if ($last_modified !== null && $last_modified !== '') {
                echo '    <lastmod>' . self::xml_escape($last_modified) . "</lastmod>\n";
            }
            echo "  </url>\n";
        }

        private static function get_config(): array
        {
            $config = get_option(self::CONFIG_OPTION, []);
            return is_array($config) ? $config : [];
        }

        private static function is_enabled($value): bool
        {
            return $value === true || $value === 1 || $value === '1' || $value === 'yes';
        }

        private static function send_xml_headers(): void
        {
            if (!headers_sent()) {
                header('Content-Type: application/xml; charset=UTF-8');
            }
        }

        private static function render_not_found(): void
        {
            self::send_xml_headers();
            status_header(404);
            echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
            echo '<error>Sitemap not found.</error>' . "\n";
            exit;
        }

        private static function xml_escape(string $value): string
        {
            return htmlspecialchars($value, ENT_XML1 | ENT_COMPAT, 'UTF-8');
        }
    }

    Primer_Woo_Sitemaps::boot();
}
