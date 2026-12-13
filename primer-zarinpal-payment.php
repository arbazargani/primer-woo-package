<?php
/**
 * Standalone Zarinpal WooCommerce payment gateway and REST callback module.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('PWC_Zarinpal_Module')) {
    final class PWC_Zarinpal_Module
    {
        private const NAMESPACE = 'primer-zarinpal/v1';
        private const GATEWAY_ID = 'pwc_zarinpal';
        private const SETTINGS_OPTION = 'woocommerce_pwc_zarinpal_settings';
        private const META_AUTHORITY = '_pwc_zarinpal_authority';
        private const META_AMOUNT = '_pwc_zarinpal_amount';
        private const META_REF_ID = '_pwc_zarinpal_ref_id';
        private const META_CARD_PAN = '_pwc_zarinpal_card_pan';
        private const META_CARD_HASH = '_pwc_zarinpal_card_hash';
        private const META_FEE_TYPE = '_pwc_zarinpal_fee_type';
        private const META_FEE = '_pwc_zarinpal_fee';
        private const META_VERIFY_CODE = '_pwc_zarinpal_verify_code';
        private const TEXT_DOMAIN = 'primer-better-woocommerce-endpoints';

        public static function boot(): void
        {
            add_filter('woocommerce_payment_gateways', [self::class, 'register_gateway']);
            add_action('plugins_loaded', [self::class, 'define_gateway_class'], 20);
            add_action('woocommerce_loaded', [self::class, 'define_gateway_class'], 20);
            add_action('rest_api_init', [self::class, 'register_routes']);
        }

        public static function register_gateway(array $gateways): array
        {
            self::define_gateway_class();
            if (class_exists('PWC_Zarinpal_Gateway') && !in_array('PWC_Zarinpal_Gateway', $gateways, true)) {
                $gateways[] = 'PWC_Zarinpal_Gateway';
            }
            return $gateways;
        }

        public static function define_gateway_class(): void
        {
            pwc_zarinpal_define_gateway_class();
        }

        public static function register_routes(): void
        {
            register_rest_route(self::NAMESPACE, '/payment-method', [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [self::class, 'get_payment_method'],
                'permission_callback' => '__return_true',
            ]);
            register_rest_route(self::NAMESPACE, '/callback', [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [self::class, 'handle_callback'],
                'permission_callback' => '__return_true',
            ]);
        }

        public static function get_payment_method(): WP_REST_Response
        {
            $settings = get_option(self::SETTINGS_OPTION, []);
            $settings = is_array($settings) ? $settings : [];
            return new WP_REST_Response([
                'success' => true,
                'enabled' => ($settings['enabled'] ?? 'no') === 'yes',
                'title' => (string) ($settings['title'] ?? 'زرین پال'),
                'description' => (string) ($settings['description'] ?? ''),
                'callback_url' => (string) ($settings['callback_url'] ?? ''),
            ]);
        }

        public static function handle_callback(WP_REST_Request $request): WP_REST_Response
        {
            $authority = sanitize_text_field((string) $request->get_param('Authority'));
            $gateway_status = sanitize_text_field((string) $request->get_param('Status'));
            $order_id = absint($request->get_param('order_id'));
            $order = null;

            if ($order_id > 0) {
                $candidate = wc_get_order($order_id);
                if ($candidate instanceof WC_Order) {
                    $saved_authority = (string) $candidate->get_meta(self::META_AUTHORITY, true);
                    if ($authority === '' || $saved_authority === '' || hash_equals($saved_authority, $authority)) {
                        $order = $candidate;
                    }
                }
            }

            if (!$order && $authority !== '') {
                $matches = wc_get_orders([
                    'limit' => 1,
                    'type' => 'shop_order',
                    'meta_key' => self::META_AUTHORITY,
                    'meta_value' => $authority,
                    'return' => 'objects',
                ]);
                if (is_array($matches) && isset($matches[0]) && $matches[0] instanceof WC_Order) {
                    $order = $matches[0];
                }
            }

            if (!$order) {
                return self::respond([
                    'success' => false,
                    'status' => 'order_not_found',
                    'message' => 'Matching order for this payment authority was not found.',
                    'authority' => $authority,
                    'order_id' => null,
                ], 404);
            }

            if ($gateway_status !== 'OK' || $authority === '') {
                if ($order->needs_payment()) {
                    $cancelled = $gateway_status === 'NOK';
                    $note = sprintf('Zarinpal payment %s by user. Status: %s', $cancelled ? 'cancelled' : 'failed', $gateway_status !== '' ? $gateway_status : 'empty');
                    $order->update_status($cancelled ? 'cancelled' : 'failed', $note);
                }
                return self::respond([
                    'success' => false,
                    'status' => 'failed',
                    'message' => 'Payment was cancelled or failed at the gateway.',
                    'order_id' => $order->get_id(),
                    'order_key' => $order->get_order_key(),
                    'authority' => $authority,
                    'gateway_status' => $gateway_status,
                ]);
            }

            $saved_ref_id = (string) $order->get_meta(self::META_REF_ID, true);
            if (!$order->needs_payment() && $saved_ref_id !== '') {
                return self::verified_response($order, $authority, (int) $order->get_meta(self::META_VERIFY_CODE, true), true);
            }

            $amount = (int) $order->get_meta(self::META_AMOUNT, true);
            if ($amount <= 0) {
                $amount = (int) round((float) $order->get_total());
            }
            $settings = get_option(self::SETTINGS_OPTION, []);
            $settings = is_array($settings) ? $settings : [];
            $api_base_url = self::api_base_url((string) ($settings['api_base_url'] ?? 'https://payment.zarinpal.com'));
            $response = wp_remote_post($api_base_url . '/pg/v4/payment/verify.json', [
                'timeout' => 30,
                'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                'body' => wp_json_encode([
                    'merchant_id' => sanitize_text_field((string) ($settings['merchant_id'] ?? '')),
                    'amount' => $amount,
                    'authority' => $authority,
                ]),
            ]);

            if (is_wp_error($response)) {
                $error_message = $response->get_error_message();
                return self::verification_failed($order, $authority, 0, $error_message, ['message' => $error_message]);
            }

            $body = json_decode((string) wp_remote_retrieve_body($response), true);
            $body = is_array($body) ? $body : [];
            $http_code = (int) wp_remote_retrieve_response_code($response);
            $data = is_array($body['data'] ?? null) ? $body['data'] : [];
            $verify_code = (int) ($data['code'] ?? 0);
            if ($http_code < 200 || $http_code >= 300 || !in_array($verify_code, [100, 101], true)) {
                $message = self::format_api_error($body, $verify_code);
                return self::verification_failed($order, $authority, $verify_code, $message, $body['errors'] ?? []);
            }

            $raw_ref_id = $data['ref_id'] ?? '';
            $ref_id = is_numeric($raw_ref_id) ? (int) $raw_ref_id : sanitize_text_field((string) $raw_ref_id);
            $card_pan = sanitize_text_field((string) ($data['card_pan'] ?? ''));
            $card_hash = sanitize_text_field((string) ($data['card_hash'] ?? ''));
            $fee_type = sanitize_text_field((string) ($data['fee_type'] ?? ''));
            $fee = isset($data['fee']) && is_numeric($data['fee']) ? (float) $data['fee'] : 0;
            $order->update_meta_data(self::META_AUTHORITY, $authority);
            $order->update_meta_data(self::META_AMOUNT, $amount);
            $order->update_meta_data(self::META_REF_ID, $ref_id);
            $order->update_meta_data(self::META_CARD_PAN, $card_pan);
            $order->update_meta_data(self::META_CARD_HASH, $card_hash);
            $order->update_meta_data(self::META_FEE_TYPE, $fee_type);
            $order->update_meta_data(self::META_FEE, $fee);
            $order->update_meta_data(self::META_VERIFY_CODE, $verify_code);

            if ($order->needs_payment()) {
                $order->payment_complete($ref_id);
                $order->add_order_note(sprintf('Zarinpal payment verified. Ref ID: %s; Card: %s', $ref_id, $card_pan !== '' ? $card_pan : 'unavailable'));
            }
            $order->save();

            return self::verified_response($order, $authority, $verify_code, $verify_code === 101, $card_pan, $fee_type, $fee);
        }

        private static function verified_response(
            WC_Order $order,
            string $authority,
            int $verify_code,
            bool $already_verified,
            ?string $card_pan = null,
            ?string $fee_type = null,
            int|float|null $fee = null
        ): WP_REST_Response {
            if ($card_pan === null) {
                $card_pan = (string) $order->get_meta(self::META_CARD_PAN, true);
            }
            if ($fee_type === null) {
                $fee_type = (string) $order->get_meta(self::META_FEE_TYPE, true);
            }
            if ($fee === null) {
                $stored_fee = $order->get_meta(self::META_FEE, true);
                $fee = is_numeric($stored_fee) ? (float) $stored_fee : 0;
            }
            return self::respond([
                'success' => true,
                'status' => 'verified',
                'already_verified' => $already_verified,
                'message' => 'Payment verified successfully.',
                'order_id' => $order->get_id(),
                'order_key' => $order->get_order_key(),
                'order_status' => $order->get_status(),
                'authority' => $authority,
                'code' => $verify_code,
                'ref_id' => $order->get_meta(self::META_REF_ID, true),
                'card_pan' => $card_pan,
                'fee_type' => $fee_type,
                'fee' => $fee,
            ]);
        }

        private static function verification_failed(WC_Order $order, string $authority, int $code, string $message, mixed $errors): WP_REST_Response
        {
            if ($order->needs_payment()) {
                $order->update_status('failed', sprintf('Zarinpal verification failed (code %d): %s', $code, $message));
            }
            return self::respond([
                'success' => false,
                'status' => 'verification_failed',
                'order_id' => $order->get_id(),
                'authority' => $authority,
                'code' => $code,
                'message' => $message,
                'errors' => $errors,
            ], 400);
        }

        private static function respond(array $payload, int $status_code = 200): WP_REST_Response
        {
            $settings = get_option(self::SETTINGS_OPTION, []);
            $settings = is_array($settings) ? $settings : [];
            $redirect_url = esc_url_raw(trim((string) ($settings['frontend_redirect_url'] ?? '')));
            $url_parts = wp_parse_url($redirect_url);
            if (
                $redirect_url !== ''
                && is_array($url_parts)
                && in_array(strtolower((string) ($url_parts['scheme'] ?? '')), ['http', 'https'], true)
                && !empty($url_parts['host'])
            ) {
                unset($payload['order_key']);
                $json_payload = wp_json_encode($payload);
                if (is_string($json_payload)) {
                    self::render_frontend_post($redirect_url, $json_payload);
                }
            }

            return new WP_REST_Response($payload, $status_code);
        }

        private static function render_frontend_post(string $url, string $json_payload): never
        {
            if (!headers_sent()) {
                header('Content-Type: text/html; charset=UTF-8');
            }
            status_header(200);
            nocache_headers();
            $escaped_url = esc_url($url);
            $escaped_payload = esc_attr($json_payload);
            $title = esc_html__('Returning to the store…', self::TEXT_DOMAIN);
            $button_label = esc_html__('Continue', self::TEXT_DOMAIN);
            echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $title . '</title></head><body>';
            echo '<form id="pwc-zarinpal-result" method="post" action="' . $escaped_url . '">';
            echo '<input type="hidden" name="zarinpal_result" value="' . $escaped_payload . '">';
            echo '<noscript><button type="submit">' . $button_label . '</button></noscript>';
            echo '</form><script>document.getElementById("pwc-zarinpal-result").submit();</script></body></html>';
            exit;
        }

        public static function format_api_error(array $body, int $code): string
        {
            $errors = $body['errors'] ?? null;
            if (is_array($errors)) {
                $messages = [];
                foreach ($errors as $error) {
                    if (is_array($error)) {
                        $messages[] = sanitize_text_field((string) ($error['message'] ?? $error['code'] ?? ''));
                    } elseif (is_scalar($error)) {
                        $messages[] = sanitize_text_field((string) $error);
                    }
                }
                $messages = array_filter($messages);
                if ($messages !== []) {
                    return implode('; ', $messages);
                }
            }
            return sprintf('Zarinpal returned code %d.', $code);
        }

        public static function api_base_url(string $url): string
        {
            $url = esc_url_raw(trim($url));
            if ($url === '') {
                $url = 'https://payment.zarinpal.com';
            }
            return untrailingslashit($url);
        }
    }
}

if (!function_exists('pwc_zarinpal_define_gateway_class')) {
    function pwc_zarinpal_define_gateway_class(): void
    {
        if (!class_exists('WC_Payment_Gateway') || class_exists('PWC_Zarinpal_Gateway')) {
            return;
        }

        class PWC_Zarinpal_Gateway extends WC_Payment_Gateway
        {
            public function __construct()
            {
                $this->id = 'pwc_zarinpal';
                $this->method_title = 'زرین پال پرایمر';
                $this->method_description = __('Zarinpal payment gateway for WooCommerce.', 'primer-better-woocommerce-endpoints');
                $this->has_fields = false;
                $this->supports = ['products'];
                $this->init_form_fields();
                $this->init_settings();
                $this->title = $this->get_option('title', 'زرین پال');
                $this->description = $this->get_option('description', '');
                $this->enabled = $this->get_option('enabled', 'no');
                add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
            }

            public function init_form_fields(): void
            {
                $this->form_fields = [
                    'enabled' => [
                        'title' => __('Enable/Disable', 'woocommerce'),
                        'type' => 'checkbox',
                        'label' => __('Enable Zarinpal payment', 'primer-better-woocommerce-endpoints'),
                        'default' => 'no',
                    ],
                    'title' => [
                        'title' => __('Title', 'woocommerce'),
                        'type' => 'text',
                        'description' => __('The payment method title shown to customers.', 'primer-better-woocommerce-endpoints'),
                        'default' => 'زرین پال',
                        'desc_tip' => true,
                    ],
                    'description' => [
                        'title' => __('Description', 'woocommerce'),
                        'type' => 'textarea',
                        'default' => '',
                    ],
                    'api_base_url' => [
                        'title' => __('API Base URL', 'primer-better-woocommerce-endpoints'),
                        'type' => 'text',
                        'description' => __('Zarinpal API root URL.', 'primer-better-woocommerce-endpoints'),
                        'default' => 'https://payment.zarinpal.com',
                        'desc_tip' => true,
                    ],
                    'merchant_id' => [
                        'title' => __('Merchant ID / API Key', 'primer-better-woocommerce-endpoints'),
                        'type' => 'text',
                        'description' => __('Enter the 36-character Zarinpal merchant ID.', 'primer-better-woocommerce-endpoints'),
                        'default' => '',
                        'desc_tip' => true,
                    ],
                    'callback_url' => [
                        'title' => __('Callback URL', 'woocommerce'),
                        'type' => 'text',
                        'description' => __('Leave empty to use the plugin REST callback URL.', 'primer-better-woocommerce-endpoints'),
                        'default' => '',
                        'desc_tip' => true,
                    ],
                    'frontend_redirect_url' => [
                        'title' => __('Frontend Result URL', 'primer-better-woocommerce-endpoints'),
                        'type' => 'text',
                        'description' => __('After the callback is processed, redirect the customer here with the result in the zarinpal_result query parameter. Leave empty to return JSON.', 'primer-better-woocommerce-endpoints'),
                        'default' => '',
                        'desc_tip' => true,
                    ],
                ];
            }

            public function process_admin_options(): bool
            {
                $saved = parent::process_admin_options();
                if ($saved) {
                    $settings = get_option('woocommerce_pwc_zarinpal_settings', []);
                    if (is_array($settings)) {
                        $settings['api_base_url'] = untrailingslashit(esc_url_raw((string) ($settings['api_base_url'] ?? 'https://payment.zarinpal.com')));
                        $settings['merchant_id'] = sanitize_text_field((string) ($settings['merchant_id'] ?? ''));
                        $settings['callback_url'] = esc_url_raw((string) ($settings['callback_url'] ?? ''));
                        $settings['frontend_redirect_url'] = esc_url_raw((string) ($settings['frontend_redirect_url'] ?? ''));
                        update_option('woocommerce_pwc_zarinpal_settings', $settings);
                    }
                }
                return $saved;
            }

            public function is_available(): bool
            {
                return parent::is_available() && trim((string) $this->get_option('merchant_id', '')) !== '';
            }

            public function process_payment($order_id): array
            {
                $order = wc_get_order(absint($order_id));
                if (!$order instanceof WC_Order) {
                    wc_add_notice(__('Unable to find the order for this payment.', 'primer-better-woocommerce-endpoints'), 'error');
                    return ['result' => 'failure'];
                }

                $currency = strtoupper((string) get_woocommerce_currency());
                if (!in_array($currency, ['IRR', 'IRT'], true)) {
                    $message = sprintf(
                        __('Zarinpal does not support the store currency %s. Use IRR or IRT.', 'primer-better-woocommerce-endpoints'),
                        $currency
                    );
                    $order->add_order_note($message);
                    wc_add_notice($message, 'error');
                    return ['result' => 'failure'];
                }

                $amount = (int) round((float) $order->get_total());
                if ($amount <= 0) {
                    $message = __('The order amount must be greater than zero for Zarinpal.', 'primer-better-woocommerce-endpoints');
                    $order->add_order_note($message);
                    wc_add_notice($message, 'error');
                    return ['result' => 'failure'];
                }

                $api_base_url = PWC_Zarinpal_Module::api_base_url((string) $this->get_option('api_base_url', 'https://payment.zarinpal.com'));
                $callback_url = trim((string) $this->get_option('callback_url', ''));
                if ($callback_url === '') {
                    $callback_url = rest_url('primer-zarinpal/v1/callback');
                }
                $callback_url = add_query_arg(['order_id' => $order->get_id()], $callback_url);
                $metadata = ['order_id' => (string) $order->get_id()];
                $billing_email = sanitize_email((string) $order->get_billing_email());
                $billing_phone = sanitize_text_field((string) $order->get_billing_phone());
                if ($billing_email !== '') {
                    $metadata['email'] = $billing_email;
                }
                if ($billing_phone !== '') {
                    $metadata['mobile'] = $billing_phone;
                }

                $response = wp_remote_post($api_base_url . '/pg/v4/payment/request.json', [
                    'timeout' => 30,
                    'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                    'body' => wp_json_encode([
                        'merchant_id' => sanitize_text_field((string) $this->get_option('merchant_id', '')),
                        'amount' => $amount,
                        'currency' => $currency,
                        'callback_url' => esc_url_raw($callback_url),
                        'description' => sprintf('Order #%d', $order->get_id()),
                        'metadata' => $metadata,
                    ]),
                ]);
                if (is_wp_error($response)) {
                    $message = $response->get_error_message();
                    $order->add_order_note(sprintf('Zarinpal payment request failed: %s', $message));
                    wc_add_notice(__('Payment could not be started. Please try again.', 'primer-better-woocommerce-endpoints'), 'error');
                    return ['result' => 'failure'];
                }

                $body = json_decode((string) wp_remote_retrieve_body($response), true);
                $body = is_array($body) ? $body : [];
                $http_code = (int) wp_remote_retrieve_response_code($response);
                $request_code = (int) ($body['data']['code'] ?? 0);
                $authority = sanitize_text_field((string) ($body['data']['authority'] ?? ''));
                if ($http_code < 200 || $http_code >= 300 || $request_code !== 100 || $authority === '') {
                    $error = PWC_Zarinpal_Module::format_api_error($body, $request_code);
                    $order->add_order_note(sprintf('Zarinpal payment request failed: %s', $error));
                    wc_add_notice(__('Payment could not be started. Please try again.', 'primer-better-woocommerce-endpoints'), 'error');
                    return ['result' => 'failure'];
                }

                $order->update_meta_data('_pwc_zarinpal_authority', $authority);
                $order->update_meta_data('_pwc_zarinpal_amount', $amount);
                $order->add_order_note(sprintf('Zarinpal payment initiated. Authority: %s', $authority));
                $order->save();
                return ['result' => 'success', 'redirect' => $api_base_url . '/pg/StartPay/' . rawurlencode($authority)];
            }
        }
    }
}

PWC_Zarinpal_Module::boot();
