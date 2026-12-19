<?php
defined('ABSPATH') || exit;

final class Zoho_EDD_OAuth {
    public const TOKEN_OPTION  = 'zoho_edd_oauth_tokens';
    public const REFRESH_LOCK  = 'zoho_edd_tlock';
    public const EXPIRY_BUFFER = 300;

    private Zoho_EDD_Settings $settings;
    private ?array $token_cache = null;

    public function __construct(Zoho_EDD_Settings $settings) {
        $this->settings = $settings;
        add_action('admin_post_zoho_payments_edd_oauth_start', [$this, 'handle_oauth_start']);
        add_action('admin_post_zoho_payments_edd_oauth_callback', [$this, 'handle_oauth_callback']);
        add_action('admin_post_zoho_payments_edd_oauth_disconnect', [$this, 'handle_oauth_disconnect']);
    }

    public static function get_redirect_uri(): string {
        return admin_url('admin-post.php?action=zoho_payments_edd_oauth_callback');
    }

    public static function get_scopes(string $env): string {
        $p = ($env === 'sandbox') ? 'ZohoPaySandbox' : 'ZohoPay';
        return "$p.payments.CREATE,$p.payments.READ,$p.payments.UPDATE,$p.refunds.CREATE,$p.refunds.READ";
    }

    private function get_accounts_base(string $edition): string {
        return 'https://accounts.zoho.' . $this->settings->get_tld($edition);
    }

    private function sanitize_token($value): string {
        if (!is_string($value)) {
            return '';
        }
        $clean = preg_replace('/[\x00-\x20\x7F]+/', '', $value);
        return is_string($clean) ? $clean : '';
    }

    private function extract_oauth_error(array $body, string $fallback): string {
        foreach (['error_description', 'error', 'message'] as $key) {
            if (isset($body[$key]) && is_scalar($body[$key])) {
                $msg = sanitize_text_field(wp_strip_all_tags((string) $body[$key]));
                if ($msg !== '') {
                    return $msg;
                }
            }
        }
        return $fallback;
    }

    public function get_stored_tokens(bool $fresh = false): array {
        if (!$fresh && $this->token_cache !== null) {
            return $this->token_cache;
        }
        $raw = get_option(self::TOKEN_OPTION, []);
        if (!is_array($raw)) {
            $raw = [];
        }
        return $this->token_cache = [
            'edition'       => (($raw['edition'] ?? '') === 'us') ? 'us' : 'in',
            'env'           => (($raw['env'] ?? '') === 'sandbox') ? 'sandbox' : (!empty($raw['env']) ? 'live' : ''),
            'refresh_token' => !empty($raw['refresh_token']) && is_string($raw['refresh_token']) ? Zoho_EDD_Crypto::decrypt($raw['refresh_token']) : '',
            'access_token'  => !empty($raw['access_token']) && is_string($raw['access_token']) ? Zoho_EDD_Crypto::decrypt($raw['access_token']) : '',
            'expires_at'    => absint($raw['expires_at'] ?? 0),
        ];
    }

    private function save_tokens(array $tokens): bool {
        $refresh_plain = isset($tokens['refresh_token']) ? $this->sanitize_token($tokens['refresh_token']) : '';
        $access_plain  = isset($tokens['access_token']) ? $this->sanitize_token($tokens['access_token']) : '';

        $refresh_enc = $refresh_plain !== '' ? Zoho_EDD_Crypto::encrypt($refresh_plain) : '';
        $access_enc  = $access_plain !== '' ? Zoho_EDD_Crypto::encrypt($access_plain) : '';

        if (($refresh_plain !== '' && $refresh_enc === '') || ($access_plain !== '' && $access_enc === '')) {
            return false;
        }

        update_option(self::TOKEN_OPTION, [
            'edition'       => (($tokens['edition'] ?? '') === 'us') ? 'us' : 'in',
            'env'           => (($tokens['env'] ?? '') === 'sandbox') ? 'sandbox' : 'live',
            'refresh_token' => $refresh_enc,
            'access_token'  => $access_enc,
            'expires_at'    => absint($tokens['expires_at'] ?? 0),
        ], false);
        $this->token_cache = null;
        return true;
    }

    public function is_connected(string $env, ?string $edition = null): bool {
        $edition = $edition ?? $this->settings->get_edition();
        $tokens  = $this->get_stored_tokens();
        return $tokens['refresh_token'] !== '' && $tokens['env'] === $env && $tokens['edition'] === $edition;
    }

    public function invalidate_access_token(string $env, string $edition, ?string $expected_token = null): void {
        wp_cache_delete(self::TOKEN_OPTION, 'options');
        $tokens = $this->get_stored_tokens(true);
        if ($tokens['refresh_token'] === '' || $tokens['env'] !== $env || $tokens['edition'] !== $edition) {
            return;
        }
        // Do not wipe a token that another concurrent worker has already refreshed.
        if ($expected_token !== null && $tokens['access_token'] !== '' && !hash_equals($tokens['access_token'], $expected_token)) {
            return;
        }
        $tokens['access_token'] = '';
        $tokens['expires_at']   = 0;
        $this->save_tokens($tokens);
    }

    private function normalize_ttl($expires_in): int {
        $ttl = is_numeric($expires_in) ? (int) $expires_in : 3600;
        if ($ttl > 86400) {
            $ttl = (int) floor($ttl / 1000);
        }
        return max(300, min(3600, $ttl));
    }

    public function handle_oauth_start(): void {
        if (!current_user_can('manage_shop_settings')) {
            wp_die(esc_html__('Permission denied.', 'zoho-payments-for-edd'), 403);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce checked immediately on next line.
        $edition = (isset($_GET['edition']) && is_string($_GET['edition']) && sanitize_key(wp_unslash($_GET['edition'])) === 'us') ? 'us' : 'in';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce checked immediately on next line.
        $env = (isset($_GET['env']) && is_string($_GET['env']) && sanitize_key(wp_unslash($_GET['env'])) === 'sandbox') ? 'sandbox' : 'live';
        check_admin_referer('zoho_edd_oauth_start_' . $edition . '_' . $env);

        $creds = $this->settings->get_credentials();
        if ($creds['account_id'] === '' || $creds['client_id'] === '' || $creds['client_secret'] === '') {
            $this->redirect_with_notice('missing_credentials', $env);
        }

        $state = wp_generate_password(32, false, false);
        set_transient(
            'zoho_edd_oauth_state_' . $state,
            [
                'edition' => $edition,
                'env'     => $env,
                'user_id' => get_current_user_id(),
            ],
            10 * MINUTE_IN_SECONDS
        );

        $allowed_host = 'accounts.zoho.' . $this->settings->get_tld($edition);
        add_filter('allowed_redirect_hosts', static function (array $hosts) use ($allowed_host): array {
            $hosts[] = $allowed_host;
            return $hosts;
        });

        $soid_prefix = ($env === 'sandbox') ? 'zohopaysandbox.' : 'zohopay.';
        $query       = http_build_query([
            'scope'         => self::get_scopes($env),
            'client_id'     => $creds['client_id'],
            'soid'          => $soid_prefix . $creds['account_id'],
            'state'         => $state,
            'response_type' => 'code',
            'redirect_uri'  => self::get_redirect_uri(),
            'access_type'   => 'offline',
            'prompt'        => 'consent',
        ], '', '&', PHP_QUERY_RFC3986);

        $auth_url = $this->get_accounts_base($edition) . '/oauth/v2/org/auth?' . $query;
        wp_safe_redirect($auth_url);
        exit;
    }

    public function handle_oauth_callback(): void {
        if (!current_user_can('manage_shop_settings')) {
            wp_die(esc_html__('Permission denied.', 'zoho-payments-for-edd'), 403);
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth 2.0 callback verified via one-time state transient bound to user ID.
        $state = (isset($_GET['state']) && is_string($_GET['state'])) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        $code  = (isset($_GET['code']) && is_string($_GET['code'])) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        $error = (isset($_GET['error']) && is_string($_GET['error'])) ? sanitize_text_field(wp_unslash($_GET['error'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($state === '' || !preg_match('/^[a-zA-Z0-9]{16,64}$/', $state)) {
            $this->redirect_with_notice('invalid_state', 'live');
        }

        $state_data = get_transient('zoho_edd_oauth_state_' . $state);
        delete_transient('zoho_edd_oauth_state_' . $state);

        if (!is_array($state_data) || empty($state_data['env']) || (int) ($state_data['user_id'] ?? 0) !== get_current_user_id()) {
            $this->redirect_with_notice('invalid_state', 'live');
        }

        $edition = (($state_data['edition'] ?? '') === 'us') ? 'us' : 'in';
        $env     = ($state_data['env'] === 'sandbox') ? 'sandbox' : 'live';

        if ($error !== '' || $code === '') {
            $this->redirect_with_notice('auth_denied', $env);
        }

        $creds = $this->settings->get_credentials();
        if ($creds['client_id'] === '' || $creds['client_secret'] === '') {
            $this->redirect_with_notice('missing_credentials', $env);
        }

        $res = wp_remote_post($this->get_accounts_base($edition) . '/oauth/v2/token', [
            'timeout'   => 20,
            'sslverify' => true,
            'body'      => [
                'code'          => $code,
                'client_id'     => $creds['client_id'],
                'client_secret' => $creds['client_secret'],
                'redirect_uri'  => self::get_redirect_uri(),
                'grant_type'    => 'authorization_code',
            ],
        ]);
        if (is_wp_error($res)) {
            $this->redirect_with_notice('token_exchange_failed', $env, $res->get_error_message());
        }

        $raw_body = wp_remote_retrieve_body($res);
        $body     = is_string($raw_body) && $raw_body !== '' ? json_decode($raw_body, true) : [];
        if (!is_array($body)) {
            $body = [];
        }

        $access_token = $this->sanitize_token($body['access_token'] ?? '');
        if ($access_token === '') {
            $this->redirect_with_notice('token_exchange_failed', $env, $this->extract_oauth_error($body, 'Unknown OAuth error'));
        }

        $existing      = $this->get_stored_tokens();
        $new_refresh   = $this->sanitize_token($body['refresh_token'] ?? '');
        $refresh_token = $new_refresh !== '' ? $new_refresh : (($existing['env'] === $env && $existing['edition'] === $edition) ? $existing['refresh_token'] : '');
        if ($refresh_token === '') {
            $this->redirect_with_notice('missing_refresh_token', $env);
        }

        $saved = $this->save_tokens([
            'edition'       => $edition,
            'env'           => $env,
            'refresh_token' => $refresh_token,
            'access_token'  => $access_token,
            'expires_at'    => time() + $this->normalize_ttl($body['expires_in'] ?? 3600),
        ]);
        if (!$saved) {
            $this->redirect_with_notice('encryption_failed', $env);
        }
        $this->redirect_with_notice('connected', $env);
    }

    public function handle_oauth_disconnect(): void {
        if (!current_user_can('manage_shop_settings')) {
            wp_die(esc_html__('Permission denied.', 'zoho-payments-for-edd'), 403);
        }
        check_admin_referer('zoho_edd_oauth_disconnect');

        $tokens = $this->get_stored_tokens();
        if ($tokens['refresh_token'] !== '') {
            wp_remote_post($this->get_accounts_base($tokens['edition']) . '/oauth/v2/token/revoke', [
                'timeout'   => 15,
                'sslverify' => true,
                'body'      => ['token' => $tokens['refresh_token']],
            ]);
        }
        delete_option(self::TOKEN_OPTION);
        delete_option(self::REFRESH_LOCK);
        $this->token_cache = null;
        $this->redirect_with_notice('disconnected', $this->settings->get_active_environment());
    }

    public function get_access_token(string $env, ?string $edition = null, bool $force_refresh = false) {
        $edition = $edition ?? $this->settings->get_edition();
        $tokens  = $this->get_stored_tokens();

        if ($tokens['refresh_token'] === '' || $tokens['env'] !== $env || $tokens['edition'] !== $edition) {
            return new WP_Error('zoho_edd_not_connected', __('Zoho Payments is not authorized for the active edition/environment.', 'zoho-payments-for-edd'));
        }
        if (!$force_refresh && $tokens['access_token'] !== '' && $tokens['expires_at'] > (time() + self::EXPIRY_BUFFER)) {
            return $tokens['access_token'];
        }

        $hasLock = add_option(self::REFRESH_LOCK, time(), '', false);
        if (!$hasLock) {
            if (!$force_refresh && $tokens['access_token'] !== '' && $tokens['expires_at'] > (time() + 30)) {
                return $tokens['access_token'];
            }
            for ($i = 0; $i < 5; $i++) {
                usleep(400000);
                wp_cache_delete(self::TOKEN_OPTION, 'options');
                $reloaded = $this->get_stored_tokens(true);
                if ($reloaded['env'] === $env && $reloaded['edition'] === $edition && $reloaded['access_token'] !== '' && $reloaded['expires_at'] > (time() + self::EXPIRY_BUFFER)) {
                    return $reloaded['access_token'];
                }
            }
            $lockAt = (int) get_option(self::REFRESH_LOCK, 0);
            if ($lockAt === 0 || (time() - $lockAt) > 30) {
                delete_option(self::REFRESH_LOCK);
                $hasLock = add_option(self::REFRESH_LOCK, time(), '', false);
            }
        }

        try {
            if (!$hasLock) {
                wp_cache_delete(self::TOKEN_OPTION, 'options');
                $latest = $this->get_stored_tokens(true);
                if ($latest['env'] === $env && $latest['edition'] === $edition && $latest['access_token'] !== '' && $latest['expires_at'] > (time() + self::EXPIRY_BUFFER)) {
                    return $latest['access_token'];
                }
            }

            $creds = $this->settings->get_credentials();
            if ($creds['client_id'] === '' || $creds['client_secret'] === '') {
                return new WP_Error('zoho_edd_missing_credentials', __('Zoho Payments Client ID or Client Secret is missing.', 'zoho-payments-for-edd'));
            }

            $res = wp_remote_post($this->get_accounts_base($edition) . '/oauth/v2/token', [
                'timeout'   => 20,
                'sslverify' => true,
                'body'      => [
                    'refresh_token' => $tokens['refresh_token'],
                    'client_id'     => $creds['client_id'],
                    'client_secret' => $creds['client_secret'],
                    'grant_type'    => 'refresh_token',
                ],
            ]);
            if (is_wp_error($res)) {
                return $res;
            }

            $raw_body = wp_remote_retrieve_body($res);
            $body     = is_string($raw_body) && $raw_body !== '' ? json_decode($raw_body, true) : [];
            if (!is_array($body)) {
                $body = [];
            }

            $access_token = $this->sanitize_token($body['access_token'] ?? '');
            if ($access_token === '') {
                return new WP_Error(
                    'zoho_edd_refresh_failed',
                    $this->extract_oauth_error($body, __('Failed to refresh Zoho Payments access token.', 'zoho-payments-for-edd'))
                );
            }

            $rotated_refresh = $this->sanitize_token($body['refresh_token'] ?? '');
            $refresh_to_save = $rotated_refresh !== '' ? $rotated_refresh : $tokens['refresh_token'];

            $saved = $this->save_tokens([
                'edition'       => $edition,
                'env'           => $env,
                'refresh_token' => $refresh_to_save,
                'access_token'  => $access_token,
                'expires_at'    => time() + $this->normalize_ttl($body['expires_in'] ?? 3600),
            ]);
            if (!$saved) {
                return new WP_Error('zoho_edd_encryption_failed', __('Failed to securely store refreshed OAuth token.', 'zoho-payments-for-edd'));
            }
            return $access_token;
        } finally {
            if ($hasLock) {
                delete_option(self::REFRESH_LOCK);
            }
        }
    }

    private function redirect_with_notice(string $status, string $env, string $detail = ''): void {
        $args = [
            'post_type'       => 'download',
            'page'            => 'edd-settings',
            'tab'             => 'gateways',
            'section'         => ZOHO_EDD_GATEWAY_ID,
            'zoho_edd_notice' => sanitize_key($status),
            'zoho_edd_env'    => sanitize_key($env),
        ];
        if ($detail !== '') {
            $clean_detail = sanitize_text_field(wp_strip_all_tags($detail));
            $short_detail = function_exists('mb_substr') ? mb_substr($clean_detail, 0, 160) : substr($clean_detail, 0, 160);
            if ($short_detail !== '') {
                $args['zoho_edd_detail'] = rawurlencode($short_detail);
            }
        }
        wp_safe_redirect(add_query_arg($args, admin_url('edit.php')));
        exit;
    }
}
