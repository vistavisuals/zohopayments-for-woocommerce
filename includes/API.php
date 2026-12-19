<?php
namespace ZohoPaymentsWC;

if (!defined('ABSPATH')) exit;

class API {
    private Gateway $gw;
    private static array $memoryTokens = [];

    public function __construct(Gateway $gw) {
        $this->gw = $gw;
    }

    /**
     * Recursively sanitize decoded JSON values without altering numeric/boolean types.
     *
     * @param mixed $value Decoded value from json_decode().
     * @return mixed
     */
    public static function sanitize_recursive($value) {
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $k => $v) {
                $cleanKey = is_int($k) ? $k : sanitize_text_field((string)$k);
                $clean[$cleanKey] = self::sanitize_recursive($v);
            }
            return $clean;
        }
        if (is_string($value)) {
            return sanitize_text_field($value);
        }
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }
        return sanitize_text_field((string)$value);
    }

    /**
     * Safely extract and sanitize an error message from a decoded API response array.
     */
    private static function extract_error_message(array $data, string $fallback): string {
        $candidates = [
            $data['message'] ?? null,
            $data['error_description'] ?? null,
            $data['error'] ?? null,
            $data['errors'][0]['message'] ?? null,
        ];
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return sanitize_text_field($candidate);
            }
            if (is_array($candidate) && !empty($candidate['message']) && is_string($candidate['message'])) {
                return sanitize_text_field($candidate['message']);
            }
        }
        return $fallback;
    }

    public function base(): string {
        return ($this->gw->is_sandbox() ? 'https://paymentssandbox.zoho.' : 'https://payments.zoho.') . $this->gw->tld();
    }

    public function token(bool $forceRefresh = false) {
        $ctxKey       = $this->gw->context_key();
        $transientKey = 'zpwc_token_' . $ctxKey;
        $lockKey      = 'zpwc_tlock_' . $ctxKey;
        $buffer       = 300;

        if (!$forceRefresh) {
            $mem = self::$memoryTokens[$ctxKey] ?? null;
            if (!empty($mem['access_token']) && ($mem['expires_at'] ?? 0) > (time() + $buffer)) {
                return $mem['access_token'];
            }
            $cached = get_transient($transientKey);
            if (is_array($cached) && !empty($cached['access_token']) && ($cached['expires_at'] ?? 0) > (time() + $buffer)) {
                return (self::$memoryTokens[$ctxKey] = $cached)['access_token'];
            }
        } else {
            $cached = false;
        }

        $acquiredLock = add_option($lockKey, time(), '', false);
        if (!$acquiredLock) {
            if (!$forceRefresh && is_array($cached) && !empty($cached['access_token']) && ($cached['expires_at'] ?? 0) > (time() + 30)) {
                return $cached['access_token'];
            }
            for ($i = 0; $i < 6; $i++) {
                usleep(400000);
                $fresh = get_transient($transientKey);
                if (is_array($fresh) && !empty($fresh['access_token']) && ($fresh['expires_at'] ?? 0) > (time() + $buffer)) {
                    return (self::$memoryTokens[$ctxKey] = $fresh)['access_token'];
                }
            }
            $lockTime = (int)get_option($lockKey, 0);
            if ($lockTime === 0 || (time() - $lockTime) > 30) {
                delete_option($lockKey);
                $acquiredLock = add_option($lockKey, time(), '', false);
            }
        }

        try {
            if (!$forceRefresh) {
                $rechecked = get_transient($transientKey);
                if (is_array($rechecked) && !empty($rechecked['access_token']) && ($rechecked['expires_at'] ?? 0) > (time() + $buffer)) {
                    return (self::$memoryTokens[$ctxKey] = $rechecked)['access_token'];
                }
            }

            $refreshToken = $this->gw->get_refresh_token();
            $clientId     = $this->gw->client_id;
            $clientSecret = $this->gw->client_secret;

            if (!$refreshToken || !$clientId || !$clientSecret) {
                return new \WP_Error('zpwc_credentials_missing', __('Zoho Payments OAuth credentials are incomplete. Please connect OAuth in settings.', 'zoho-payments-for-woocommerce'));
            }

            $res = wp_remote_post($this->gw->accounts_url() . '/oauth/v2/token', [
                'timeout'    => 25,
                'user-agent' => $this->get_user_agent(),
                'headers'    => ['Accept' => 'application/json'],
                'body'    => [
                    'refresh_token' => $refreshToken,
                    'client_id'     => $clientId,
                    'client_secret' => $clientSecret,
                    'grant_type'    => 'refresh_token',
                ],
            ]);

            if (is_wp_error($res)) return $res;

            $code = (int)wp_remote_retrieve_response_code($res);
            $body = json_decode(wp_remote_retrieve_body($res), true);
            $body = is_array($body) ? self::sanitize_recursive($body) : [];
            if (empty($body['access_token']) || !is_string($body['access_token'])) {
                $err = self::extract_error_message($body, __('Failed to refresh Zoho Payments access token.', 'zoho-payments-for-woocommerce'));
                return new \WP_Error('zpwc_token_error', $err, ['status' => $code, 'body' => $body]);
            }

            $expiresIn = max(60, (int)($body['expires_in'] ?? 3600));
            $tokenData = ['access_token' => $body['access_token'], 'expires_at' => time() + $expiresIn];
            set_transient($transientKey, $tokenData, max(60, $expiresIn - 180));
            self::$memoryTokens[$ctxKey] = $tokenData;

            return $tokenData['access_token'];
        } finally {
            if ($acquiredLock) delete_option($lockKey);
        }
    }

    public function prime_token(string $accessToken, int $expiresIn = 3600): void {
        $expiresIn = $expiresIn > 0 ? $expiresIn : 3600;
        $ctxKey    = $this->gw->context_key();
        $tokenData = ['access_token' => $accessToken, 'expires_at' => time() + $expiresIn];
        set_transient('zpwc_token_' . $ctxKey, $tokenData, max(60, $expiresIn - 180));
        self::$memoryTokens[$ctxKey] = $tokenData;
    }

    public function clear_token_cache(?string $ctxKey = null): void {
        $ctx = $ctxKey ?: $this->gw->context_key();
        unset(self::$memoryTokens[$ctx]);
        delete_transient('zpwc_token_' . $ctx);
        delete_option('zpwc_tlock_' . $ctx);
    }

    public function get_user_agent(): string {
        return 'ZohoPaymentsWooCommerce/' . ZPWC_VER . '; ' . home_url('/');
    }

    public function request(string $method, string $path, array $body = [], bool $isRetry = false) {
        $token = $this->token($isRetry);
        if (is_wp_error($token)) return $token;

        $accountId = $this->gw->account_id;
        if (!$accountId) {
            return new \WP_Error('zpwc_no_account_id', __('Zoho Payments Account ID is not configured.', 'zoho-payments-for-woocommerce'));
        }

        $url  = $this->base() . '/api/v1' . $path . (strpos($path, '?') === false ? '?' : '&') . 'account_id=' . rawurlencode($accountId);
        $args = [
            'method'     => strtoupper($method),
            'timeout'    => 30,
            'user-agent' => $this->get_user_agent(),
            'headers'    => [
                'Authorization' => 'Zoho-oauthtoken ' . $token,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ],
        ];
        if (!empty($body) && in_array($args['method'], ['POST', 'PUT', 'PATCH'], true)) {
            $args['body'] = wp_json_encode($body);
        }

        $res = wp_remote_request($url, $args);
        if (is_wp_error($res)) return $res;

        $code = (int)wp_remote_retrieve_response_code($res);
        $raw  = wp_remote_retrieve_body($res);
        $data = json_decode($raw, true);
        $data = is_array($data) ? self::sanitize_recursive($data) : [];

        if ($code === 401 && !$isRetry) {
            $this->clear_token_cache();
            return $this->request($method, $path, $body, true);
        }

        if ($code >= 400) {
            $err = self::extract_error_message($data, __('Zoho Payments API error.', 'zoho-payments-for-woocommerce'));
            return new \WP_Error('zpwc_api_error', $err, ['status' => $code, 'response' => $data]);
        }

        return $data;
    }

    public function create_session(array $data) { return $this->request('POST', '/paymentsessions', $data); }
    public function get_session(string $id) { return $this->request('GET', '/paymentsessions/' . rawurlencode($id)); }
    public function get_payment(string $id) { return $this->request('GET', '/payments/' . rawurlencode($id)); }

    public function refund(string $paymentId, float $amount, string $reason = 'requested_by_customer', string $description = 'Refund from WooCommerce', array $metadata = []) {
        $cleanDesc = sanitize_text_field($description);
        $cleanDesc = function_exists('mb_substr') ? mb_substr($cleanDesc, 0, 500, 'UTF-8') : substr($cleanDesc, 0, 500);
        $body = [
            'amount'      => (float)number_format($amount, 2, '.', ''),
            'reason'      => sanitize_key($reason),
            'type'        => 'initiated_by_merchant',
            'description' => $cleanDesc,
        ];
        if ($metadata) $body['meta_data'] = array_slice($metadata, 0, 5);
        return $this->request('POST', '/payments/' . rawurlencode($paymentId) . '/refunds', $body);
    }

    public static function oauth_exchange(string $code, string $clientId, string $clientSecret, string $redirectUri, string $accountsUrl = 'https://accounts.zoho.in') {
        $res = wp_remote_post(rtrim($accountsUrl, '/') . '/oauth/v2/token', [
            'timeout'    => 30,
            'user-agent' => 'ZohoPaymentsWooCommerce/' . ZPWC_VER . '; ' . home_url('/'),
            'headers'    => ['Accept' => 'application/json'],
            'body'    => [
                'code'          => $code,
                'client_id'     => $clientId,
                'client_secret' => $clientSecret,
                'redirect_uri'  => $redirectUri,
                'grant_type'    => 'authorization_code',
            ],
        ]);
        if (is_wp_error($res)) return $res;

        $body = json_decode(wp_remote_retrieve_body($res), true);
        $body = is_array($body) ? self::sanitize_recursive($body) : [];
        if (empty($body['refresh_token']) || !is_string($body['refresh_token'])) {
            $msg = self::extract_error_message($body, __('Unable to exchange Zoho authorization code.', 'zoho-payments-for-woocommerce'));
            return new \WP_Error('zpwc_oauth_error', $msg, $body);
        }
        return $body;
    }
}
