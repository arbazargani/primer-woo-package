<?php

if (!defined('ABSPATH')) exit;

final class Primer_WC_Login
{
    private const NAMESPACE = 'primer-better-woocommerce/v1';
    private const TOKEN_META_PREFIX = '_primer_wc_auth_token_';
    private const TOKEN_LIFETIME = DAY_IN_SECONDS;
    private const REMEMBER_LIFETIME = 30 * DAY_IN_SECONDS;

    public static function boot(): void
    {
        add_action('rest_api_init', [self::class, 'register_routes']);
        add_filter('determine_current_user', [self::class, 'authenticate_bearer_token'], 20);
    }

    public static function register_routes(): void
    {
        register_rest_route(self::NAMESPACE, '/register', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'register'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(self::NAMESPACE, '/login', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'login'],
            'permission_callback' => '__return_true',
        ]);
    }

    public static function register(WP_REST_Request $request): WP_REST_Response
    {
        $name = self::string_param($request, 'name');
        $family = self::string_param($request, 'family');
        $mobile = self::mobile_param($request);
        $password = self::string_param($request, 'password', false);
        $confirmation = self::string_param($request, 'password_confirmation', false);
        $errors = [];

        if ($name === '') {
            $errors[] = 'وارد کردن نام الزامی است.';
        } elseif (self::length($name) < 3) {
            $errors[] = 'نام باید حداقل ۳ کاراکتر باشد.';
        }

        if ($family === '') {
            $errors[] = 'وارد کردن نام خانوادگی الزامی است.';
        } elseif (self::length($family) < 3) {
            $errors[] = 'نام خانوادگی باید حداقل ۳ کاراکتر باشد.';
        }

        if ($mobile === '') {
            $errors[] = 'وارد کردن شماره موبایل الزامی است.';
        } elseif (!preg_match('/^09\d{9}$/', $mobile)) {
            $errors[] = 'شماره موبایل باید با فرمت ۰۹xxxxxxxxx وارد شود.';
        }

        if (trim($password) === '') {
            $errors[] = 'وارد کردن رمز عبور الزامی است.';
        } elseif (!preg_match('/^(?=.*[A-Za-z])(?=.*[0-9])[A-Za-z0-9]{8,}$/', $password)) {
            $errors[] = 'رمز عبور باید حداقل ۸ کاراکتر و شامل حروف انگلیسی و عدد باشد و فقط از حروف و اعداد تشکیل شود.';
        }

        if (trim($confirmation) === '') {
            $errors[] = 'تأیید رمز عبور الزامی است.';
        } elseif ($password !== $confirmation) {
            $errors[] = 'رمز عبور و تأیید آن یکسان نیستند.';
        }

        if ($mobile !== '' && preg_match('/^09\\d{9}$/', $mobile)) {
            $existing_phone_users = get_users([
                'meta_key' => 'billing_phone',
                'meta_value' => $mobile,
                'number' => 1,
                'fields' => 'ids',
            ]);
            if (username_exists($mobile) || $existing_phone_users) {
                $errors[] = 'این شماره موبایل قبلاً ثبت شده است.';
            }
        }

        if ($errors) {
            return self::response(false, 'اطلاعات واردشده معتبر نیست.', $errors, null, 422);
        }

        if (!get_role('customer')) {
            return self::response(false, 'امکان ثبت‌نام در حال حاضر وجود ندارد.', ['نقش مشتری در فروشگاه فعال نیست.'], null, 503);
        }

        $user_id = wp_insert_user([
            'user_login' => $mobile,
            'user_pass' => $password,
            'user_email' => '',
            'first_name' => $name,
            'last_name' => $family,
            'display_name' => trim($name . ' ' . $family),
            'role' => 'customer',
        ]);

        if (is_wp_error($user_id)) {
            return self::response(false, 'ثبت‌نام انجام نشد.', ['در ساخت حساب کاربری مشکلی رخ داد.'], null, 500);
        }

        update_user_meta($user_id, 'billing_phone', $mobile);
        update_user_meta($user_id, 'first_name', $name);
        update_user_meta($user_id, 'last_name', $family);

        $user = get_user_by('id', $user_id);
        return self::issue_credentials($user, false, 'ثبت‌نام با موفقیت انجام شد.');
    }

    public static function login(WP_REST_Request $request): WP_REST_Response
    {
        $mobile = self::mobile_param($request);
        $password = self::string_param($request, 'password', false);
        $remember_result = self::remember_param($request);
        $errors = [];

        if ($mobile === '') {
            $errors[] = 'وارد کردن شماره موبایل الزامی است.';
        } elseif (!preg_match('/^09\d{9}$/', $mobile)) {
            $errors[] = 'شماره موبایل باید با فرمت ۰۹xxxxxxxxx وارد شود.';
        }

        if (trim($password) === '') {
            $errors[] = 'وارد کردن رمز عبور الزامی است.';
        }

        if ($remember_result['error'] !== null) {
            $errors[] = $remember_result['error'];
        }

        if ($errors) {
            return self::response(false, 'اطلاعات واردشده معتبر نیست.', $errors, null, 422);
        }

        $user = wp_authenticate($mobile, $password);
        if (is_wp_error($user)) {
            $phone_users = get_users([
                'meta_key' => 'billing_phone',
                'meta_value' => $mobile,
                'number' => 1,
                'fields' => 'all',
            ]);
            if ($phone_users) {
                $user = wp_authenticate($phone_users[0]->user_login, $password);
            }
        }
        if (is_wp_error($user) || !($user instanceof WP_User) || !in_array('customer', (array) $user->roles, true)) {
            return self::response(false, 'شماره موبایل یا رمز عبور صحیح نیست.', ['شماره موبایل یا رمز عبور صحیح نیست.'], null, 422);
        }

        return self::issue_credentials($user, $remember_result['value'], 'ورود با موفقیت انجام شد.');
    }

    public static function authenticate_bearer_token($user_id): int
    {
        if ($user_id) {
            return (int) $user_id;
        }

        $authorization = '';
        if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $authorization = (string) wp_unslash($_SERVER['HTTP_AUTHORIZATION']);
        } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $authorization = (string) wp_unslash($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        }

        if (!preg_match('/^Bearer\s+([a-f0-9]{32})\.([a-f0-9]{64})$/i', trim($authorization), $matches)) {
            return 0;
        }

        $token_id = strtolower($matches[1]);
        $secret = strtolower($matches[2]);
        $token_hash = hash_hmac('sha256', $secret, wp_salt('auth'));

        $token_meta_key = self::TOKEN_META_PREFIX . $token_id;
        $users = get_users([
            'meta_key' => $token_meta_key,
            'number' => 1,
            'fields' => 'ID',
        ]);
        if (!$users) {
            return 0;
        }

        $matched_user_id = (int) $users[0];
        $record = get_user_meta($matched_user_id, $token_meta_key, true);
        if (!is_array($record) || (int) ($record['expires'] ?? 0) < time()) {
            delete_user_meta($matched_user_id, $token_meta_key);
            return 0;
        }

        return hash_equals((string) ($record['hash'] ?? ''), $token_hash) ? $matched_user_id : 0;
    }

    private static function issue_credentials(WP_User $user, bool $remember, string $message): WP_REST_Response
    {
        $token_id = bin2hex(random_bytes(16));
        $secret = bin2hex(random_bytes(32));
        $expires = time() + ($remember ? self::REMEMBER_LIFETIME : self::TOKEN_LIFETIME);
        update_user_meta($user->ID, self::TOKEN_META_PREFIX . $token_id, [
            'hash' => hash_hmac('sha256', $secret, wp_salt('auth')),
            'expires' => $expires,
        ]);

        return self::response(true, $message, null, [
            'auth_token' => $token_id . '.' . $secret,
            'token_type' => 'Bearer',
            'expires_at' => gmdate('c', $expires),
            'user' => [
                'id' => (int) $user->ID,
                'mobile' => (string) get_user_meta($user->ID, 'billing_phone', true) ?: $user->user_login,
                'name' => (string) $user->first_name,
                'family' => (string) $user->last_name,
                'role' => $user->roles[0] ?? '',
            ],
        ]);
    }

    private static function response(bool $success, string $message, ?array $errors, ?array $credentials, int $status = 200): WP_REST_Response
    {
        return new WP_REST_Response([
            'success' => $success,
            'message' => $message,
            'errors' => $errors,
            'credentials' => $credentials,
        ], $status);
    }

    private static function string_param(WP_REST_Request $request, string $key, bool $sanitize = true): string
    {
        $value = $request->get_param($key);
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }

        $value = (string) $value;
        return $sanitize ? trim(sanitize_text_field($value)) : $value;
    }

    private static function mobile_param(WP_REST_Request $request): string
    {
        $value = $request->get_param('mobile');
        if ($value === null) {
            $value = $request->get_param('mobile_number');
        }
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }

        return trim(sanitize_text_field((string) $value));
    }

    private static function remember_param(WP_REST_Request $request): array
    {
        $value = $request->get_param('remember_me');
        if ($value === null) {
            return ['value' => false, 'error' => null];
        }
        if (is_bool($value)) {
            return ['value' => $value, 'error' => null];
        }
        if ($value === 1 || $value === '1' || $value === 'true') {
            return ['value' => true, 'error' => null];
        }
        if ($value === 0 || $value === '0' || $value === 'false') {
            return ['value' => false, 'error' => null];
        }

        return ['value' => false, 'error' => 'وضعیت مرا به خاطر بسپار باید درست یا نادرست باشد.'];
    }

    private static function length(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        $matched = preg_match_all('/./us', $value, $characters);
        return $matched === false ? strlen($value) : $matched;
    }
}

Primer_WC_Login::boot();
