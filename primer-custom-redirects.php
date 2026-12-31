<?php
/**
 * Admin-managed URL redirects exposed through the Primer REST API.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Primer_Custom_Redirects
{
    private const NAMESPACE = 'primer-better-woocommerce/v1';
    private const OPTION_NAME = 'primer_custom_redirects';
    private const SETTINGS_GROUP = 'primer_custom_redirects_group';
    private const PAGE_SLUG = 'primer-custom-redirects';
    private const STATUS_OPTIONS = [
        300 => 'Multiple Choices — several destinations are available.',
        301 => 'Moved Permanently — the resource has a permanent new URL.',
        302 => 'Found — the resource is temporarily at another URL.',
        303 => 'See Other — retrieve the result from another URL.',
        304 => 'Not Modified — the cached response can be reused.',
        305 => 'Use Proxy — deprecated and not recommended.',
        306 => 'Unused — reserved status code.',
        307 => 'Temporary Redirect — keep the request method at the new URL.',
        308 => 'Permanent Redirect — keep the request method at the new URL.',
        404 => 'Not Found — the requested resource could not be found.',
        410 => 'Gone — the resource was permanently removed.',
    ];

    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'register_admin_menu'], 36);
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    public static function register_admin_menu(): void
    {
        add_submenu_page(
            'primer-wc-api',
            __('Custom redirects', 'primer-better-woocommerce-endpoints'),
            __('Custom redirects', 'primer-better-woocommerce-endpoints'),
            'manage_options',
            self::PAGE_SLUG,
            [self::class, 'render_page']
        );
    }

    public static function register_settings(): void
    {
        register_setting(self::SETTINGS_GROUP, self::OPTION_NAME, [
            'type' => 'array',
            'default' => [],
            'sanitize_callback' => [self::class, 'sanitize_settings'],
        ]);
    }

    public static function sanitize_settings($input): array
    {
        if (!is_array($input)) {
            return [];
        }

        $redirects = [];
        foreach ($input as $row) {
            if (!is_array($row)) {
                continue;
            }

            $source = isset($row['source_url']) ? esc_url_raw(trim((string) $row['source_url']), ['http', 'https']) : '';
            $target = isset($row['redirect_url']) ? esc_url_raw(trim((string) $row['redirect_url']), ['http', 'https']) : '';
            $status_value = isset($row['status_code']) ? trim((string) $row['status_code']) : '';
            $status = $status_value === '' ? null : absint($status_value);

            if (
                !self::is_valid_url($source)
                || !self::is_valid_url($target)
                || ($status_value !== '' && (!ctype_digit($status_value) || !array_key_exists($status, self::STATUS_OPTIONS)))
            ) {
                continue;
            }

            $redirects[$source] = [
                'source_url' => $source,
                'redirect_url' => $target,
                'status_code' => $status,
            ];
        }

        return array_values($redirects);
    }

    public static function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $redirects = self::get_redirects();
        ?>
        <div class="wrap">
            <h1><?php echo esc_html__('Custom redirects', 'primer-better-woocommerce-endpoints'); ?></h1>
            <p><?php echo esc_html__('Add source URLs and the destination and HTTP status code to return for each match.', 'primer-better-woocommerce-endpoints'); ?></p>
            <form action="options.php" method="post">
                <?php settings_fields(self::SETTINGS_GROUP); ?>
                <table class="widefat striped" id="primer-custom-redirects-table" style="max-width: 1200px;">
                    <thead>
                        <tr>
                            <th><?php echo esc_html__('URL to match', 'primer-better-woocommerce-endpoints'); ?></th>
                            <th><?php echo esc_html__('Redirect URL', 'primer-better-woocommerce-endpoints'); ?></th>
                            <th><?php echo esc_html__('HTTP status code (optional)', 'primer-better-woocommerce-endpoints'); ?></th>
                            <th><?php echo esc_html__('Action', 'primer-better-woocommerce-endpoints'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($redirects as $index => $redirect) : ?>
                            <?php self::render_row($index, $redirect); ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p><button type="button" class="button" id="primer-add-redirect"><?php echo esc_html__('Add redirect', 'primer-better-woocommerce-endpoints'); ?></button></p>
                <?php submit_button(__('Save redirects', 'primer-better-woocommerce-endpoints')); ?>
            </form>
        </div>
        <script>
            (() => {
                const tableBody = document.querySelector('#primer-custom-redirects-table tbody');
                const optionName = <?php echo wp_json_encode(self::OPTION_NAME); ?>;
                const statusOptions = <?php
                    $status_options = [[
                        'value' => '',
                        'label' => __('No status code', 'primer-better-woocommerce-endpoints'),
                    ]];
                    foreach (self::STATUS_OPTIONS as $status => $description) {
                        $status_options[] = [
                            'value' => (string) $status,
                            'label' => $status . ' — ' . $description,
                        ];
                    }
                    echo wp_json_encode($status_options);
                ?>;
                let nextIndex = tableBody.querySelectorAll('tr').length;
                document.querySelector('#primer-add-redirect').addEventListener('click', () => {
                    const row = document.createElement('tr');
                    row.innerHTML = `<td><input type="url" class="large-text" required name="${optionName}[${nextIndex}][source_url]"></td>
                        <td><input type="url" class="large-text" required name="${optionName}[${nextIndex}][redirect_url]"></td>
                        <td><select name="${optionName}[${nextIndex}][status_code]">${statusOptions.map((option) => `<option value="${option.value}">${option.label}</option>`).join('')}</select></td>
                        <td><button type="button" class="button-link-delete">${<?php echo wp_json_encode(__('Remove', 'primer-better-woocommerce-endpoints')); ?>}</button></td>`;
                    row.querySelector('button').addEventListener('click', () => row.remove());
                    tableBody.appendChild(row);
                    nextIndex++;
                });
                tableBody.addEventListener('click', (event) => {
                    if (event.target.matches('.button-link-delete')) event.target.closest('tr').remove();
                });
            })();
        </script>
        <?php
    }

    private static function render_row(int $index, array $redirect): void
    {
        ?>
        <tr>
            <td><input type="url" class="large-text" required name="<?php echo esc_attr(self::OPTION_NAME . '[' . $index . '][source_url]'); ?>" value="<?php echo esc_attr($redirect['source_url']); ?>"></td>
            <td><input type="url" class="large-text" required name="<?php echo esc_attr(self::OPTION_NAME . '[' . $index . '][redirect_url]'); ?>" value="<?php echo esc_attr($redirect['redirect_url']); ?>"></td>
            <td>
                <select name="<?php echo esc_attr(self::OPTION_NAME . '[' . $index . '][status_code]'); ?>">
                    <option value=""><?php echo esc_html__('No status code', 'primer-better-woocommerce-endpoints'); ?></option>
                    <?php foreach (self::STATUS_OPTIONS as $status => $description) : ?>
                        <option value="<?php echo esc_attr((string) $status); ?>" <?php selected((int) ($redirect['status_code'] ?? 0), $status); ?>><?php echo esc_html($status . ' — ' . $description); ?></option>
                    <?php endforeach; ?>
                </select>
            </td>
            <td><button type="button" class="button-link-delete"><?php echo esc_html__('Remove', 'primer-better-woocommerce-endpoints'); ?></button></td>
        </tr>
        <?php
    }

    public static function register_routes(): void
    {
        register_rest_route(self::NAMESPACE, '/redirect', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [self::class, 'lookup_redirect'],
            'permission_callback' => '__return_true',
            'args' => [
                'url' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'esc_url_raw',
                ],
            ],
        ]);
    }

    public static function lookup_redirect(WP_REST_Request $request): WP_REST_Response
    {
        $url = esc_url_raw(trim((string) $request->get_param('url')), ['http', 'https']);
        if (!self::is_valid_url($url)) {
            return new WP_REST_Response([
                'success' => false,
                'message' => __('A valid HTTP or HTTPS URL is required.', 'primer-better-woocommerce-endpoints'),
            ], 400);
        }

        foreach (self::get_redirects() as $redirect) {
            if ($redirect['source_url'] === $url) {
                return new WP_REST_Response([
                    'success' => true,
                    'registered' => true,
                    'status_code' => $redirect['status_code'] === null ? null : (int) $redirect['status_code'],
                    'redirect_url' => $redirect['redirect_url'],
                ]);
            }
        }

        return new WP_REST_Response([
            'success' => true,
            'registered' => false,
            'status_code' => null,
            'redirect_url' => null,
        ]);
    }

    private static function get_redirects(): array
    {
        $redirects = get_option(self::OPTION_NAME, []);
        return is_array($redirects) ? self::sanitize_settings($redirects) : [];
    }

    private static function is_valid_url(string $url): bool
    {
        if ($url === '') {
            return false;
        }

        $parts = wp_parse_url($url);
        return is_array($parts)
            && isset($parts['scheme'], $parts['host'])
            && in_array(strtolower($parts['scheme']), ['http', 'https'], true);
    }
}

Primer_Custom_Redirects::boot();
