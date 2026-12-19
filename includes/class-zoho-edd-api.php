<?php
defined('ABSPATH') || exit;

final class Zoho_EDD_API {
    private Zoho_EDD_Settings $settings;
    private Zoho_EDD_OAuth $oauth;

    public function __construct(Zoho_EDD_Settings $settings, Zoho_EDD_OAuth $oauth) {
        $this->settings = $settings;
        $this->oauth    = $oauth;
    }

    private function base_url(string $env, string $edition): string {
        $tld = $this->settings->get_tld($edition);
        return ($env === 'sandbox') ? "https://paymentssandbox.zoho.{$tld}/api/v1" : "https://payments.zoho.{$tld}/api/v1";
    }

    private function extract_error_message(array $data, int $status_code = 0): string {
        foreach (['message', 'error', 'error_description'] as $key) {
            if (!isset($data[$key])) {
                continue;
            }
            if (is_scalar($data[$key])) {
                $msg = sanitize_text_field(wp_strip_all_tags((string) $data[$key]));
                if ($msg !== '') {
                    return $msg;
                }
            } elseif (is_array($data[$key]) && isset($data[$key]['message']) && is_scalar($data[$key]['message'])) {
                $msg = sanitize_text_field(wp_strip_all_tags((string) $data[$key]['message']));
                if ($msg !== '') {
                    return $msg;
                }
            }
        }
        if ($status_code > 0) {
            /* translators: %d: HTTP status code */
            return sprintf(__('Zoho Payments API error (HTTP %d).', 'zoho-payments-for-edd'), $status_code);
        }
        return __('Zoho Payments API error.', 'zoho-payments-for-edd');
    }

    private function request(string $method, string $path, array $body = [], ?string $env = null, ?string $edition = null, bool $isRetry = false) {
        $env     = $env ?? $this->settings->get_active_environment();
        $edition = $edition ?? $this->settings->get_edition();
        $creds   = $this->settings->get_credentials();
        if ($creds['account_id'] === '') {
            return new WP_Error('zoho_edd_no_account', __('Zoho Payments Account ID is missing.', 'zoho-payments-for-edd'));
        }

        $token = $this->oauth->get_access_token($env, $edition, $isRetry);
        if (is_wp_error($token)) {
            return $token;
        }

        $url  = add_query_arg('account_id', rawurlencode($creds['account_id']), $this->base_url($env, $edition) . $path);
        $args = [
            'method'    => strtoupper($method),
            'timeout'   => 25,
            'sslverify' => true,
            'headers'   => [
                'Authorization' => 'Zoho-oauthtoken ' . $token,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ],
        ];
        if ($body && in_array($args['method'], ['POST', 'PUT', 'PATCH'], true)) {
            $args['body'] = wp_json_encode($body);
        }

        $res = wp_remote_request($url, $args);
        if (is_wp_error($res)) {
            return $res;
        }

        $code = (int) wp_remote_retrieve_response_code($res);
        $raw  = wp_remote_retrieve_body($res);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($data)) {
            $data = [];
        }

        if ($code === 401 && !$isRetry) {
            $this->oauth->invalidate_access_token($env, $edition, $token);
            return $this->request($method, $path, $body, $env, $edition, true);
        }
        if ($code >= 400) {
            $msg = $this->extract_error_message($data, $code);
            return new WP_Error('zoho_edd_api_error', $msg, ['status' => $code]);
        }
        return $data;
    }

    public function create_payment_session(array $payload, string $env, string $edition) {
        $res = $this->request('POST', '/paymentsessions', $payload, $env, $edition);
        if (is_wp_error($res)) {
            return $res;
        }
        $session = $res['payments_session'] ?? ($res['payment_session'] ?? $res);
        if (!is_array($session) || empty($session['payments_session_id']) || !is_scalar($session['payments_session_id'])) {
            return new WP_Error('zoho_edd_invalid_session', __('Zoho Payments did not return a payment session ID.', 'zoho-payments-for-edd'));
        }
        $session['payments_session_id'] = sanitize_text_field((string) $session['payments_session_id']);
        return $session;
    }

    public function create_refund(string $payment_id, array $payload, string $env, string $edition) {
        $payment_id = sanitize_text_field($payment_id);
        if ($payment_id === '') {
            return new WP_Error('zoho_edd_invalid_payment_id', __('Missing Zoho Payments payment ID.', 'zoho-payments-for-edd'));
        }
        $res = $this->request('POST', '/payments/' . rawurlencode($payment_id) . '/refunds', $payload, $env, $edition);
        if (is_wp_error($res)) {
            return $res;
        }
        $refund = $res['refund'] ?? $res;
        if (!is_array($refund) || empty($refund['refund_id']) || !is_scalar($refund['refund_id'])) {
            return new WP_Error('zoho_edd_invalid_refund', __('Zoho Payments did not return a refund ID.', 'zoho-payments-for-edd'));
        }
        $refund['refund_id'] = sanitize_text_field((string) $refund['refund_id']);
        return $refund;
    }
}
