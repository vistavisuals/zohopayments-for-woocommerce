<?php
namespace ZohoPaymentsWC;

if (!defined('ABSPATH')) exit;

class Gateway extends \WC_Payment_Gateway {
    public string $edition = 'in';
    public bool $sandbox = false;
    public string $account_id = '';
    public string $api_key = '';
    public string $client_id = '';
    public string $client_secret = '';
    public string $signing_key = '';
    public bool $debug = false;

    private ?API $api = null;
    private static bool $hooksRegistered = false;

    public function __construct() {
        $this->id                 = 'zoho_payments';
        $this->has_fields         = false;
        $this->method_title       = __('Zoho Payments', 'zoho-payments-for-woocommerce');
        $this->method_description = __('Accept Cards, UPI, Net Banking, Wallets (India) and Cards & ACH (US) via Zoho Payments.', 'zoho-payments-for-woocommerce');
        $this->supports           = ['products', 'refunds'];

        $iconFile   = ZPWC_DIR . 'assets/icon.svg';
        $this->icon = ZPWC_URL . 'assets/icon.svg' . (file_exists($iconFile) ? '?v=' . filemtime($iconFile) : '');

        $this->init_settings();
        $this->hydrate_settings();
        $this->init_form_fields();

        // Guard against duplicate hook registration if Gateway is instantiated multiple times.
        if (!self::$hooksRegistered) {
            self::$hooksRegistered = true;
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
            add_action('woocommerce_receipt_' . $this->id, [$this, 'receipt_page']);
            add_action('woocommerce_api_' . $this->id, [$this, 'handle_webhook']);
            add_action('wp_enqueue_scripts', [$this, 'enqueue_checkout_assets']);
        }
    }

    private function hydrate_settings(): void {
        $this->enabled       = $this->get_option('enabled', 'no');
        $this->title         = $this->get_option('title', __('Zoho Payments', 'zoho-payments-for-woocommerce'));
        $this->description   = $this->get_option('description', '');
        $ed                  = strtolower(trim((string)$this->get_option('edition', 'in')));
        $this->edition       = ($ed === 'com' || $ed === 'us') ? 'com' : 'in';
        $this->sandbox       = $this->get_option('sandbox', 'no') === 'yes';
        $this->account_id    = trim((string)$this->get_option('account_id', ''));
        $this->api_key       = trim((string)$this->get_option('api_key', ''));
        $this->client_id     = trim((string)$this->get_option('client_id', ''));
        $this->client_secret = trim((string)$this->get_option('client_secret', ''));
        $this->signing_key   = trim((string)$this->get_option('signing_key', ''));
        $this->debug         = $this->get_option('debug', 'no') === 'yes';
    }

    /**
     * Native WooCommerce logger wrapper. Never pass secrets, tokens, or PII.
     */
    private function log(string $message, string $level = 'info'): void {
        if (!$this->debug && !in_array($level, ['error', 'critical'], true)) {
            return;
        }
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, sanitize_text_field($message), ['source' => 'zoho-payments-for-woocommerce']);
        }
    }

    /**
     * Used by modern WooCommerce Payments settings UI (9.6+ / 10.x) to indicate setup status.
     */
    public function needs_setup(): bool {
        return $this->account_id === '' || $this->api_key === '' || !$this->is_oauth_connected();
    }

    public function admin_options(): void {
        if (!function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')) {
            echo '<div class="notice notice-error"><p>'
                . esc_html__('Zoho Payments requires the PHP OpenSSL extension to securely encrypt OAuth tokens. Please enable OpenSSL in your hosting environment.', 'zoho-payments-for-woocommerce')
                . '</p></div>';
        }
        parent::admin_options();
    }

    /**
     * Save settings and immediately re-hydrate + rebuild form fields so the active
     * Edition / Sandbox status badge & OAuth links update instantly without a page refresh.
     */
    public function process_admin_options() {
        $saved = parent::process_admin_options();
        $this->init_settings();
        $this->hydrate_settings();
        $this->api = null;

        // Clear cached tokens across all contexts so changes take effect immediately
        foreach (['in_live', 'in_test', 'com_live', 'com_test'] as $ctx) {
            delete_transient('zpwc_token_' . $ctx);
            delete_option('zpwc_tlock_' . $ctx);
        }

        $this->init_form_fields();
        return $saved;
    }

    public function api(): API { return $this->api ??= new API($this); }
    public function is_us(): bool { return $this->edition === 'com'; }
    public function is_sandbox(): bool { return $this->sandbox; }
    public function tld(): string { return $this->is_us() ? 'com' : 'in'; }
    public function mode(): string { return $this->sandbox ? 'test' : 'live'; }
    public function widget_domain(): string { return $this->is_us() ? 'US' : 'IN'; }
    public function context_key(): string { return $this->edition . '_' . $this->mode(); }
    public function accounts_url(): string { return 'https://accounts.zoho.' . $this->tld(); }
    public function api_console_url(): string { return 'https://api-console.zoho.com/add?client_type=ORG'; }
    public function oauth_callback_url(): string { return admin_url('admin-post.php?action=zpwc_zoho_oauth_callback'); }
    public function webhook_url(): string { return WC()->api_request_url($this->id); }

    public function is_oauth_connected(): bool {
        $stored = get_option('zpwc_oauth_' . $this->context_key(), []);
        return is_array($stored) && !empty($stored['refresh_token']);
    }

    public function get_refresh_token(): string {
        $stored = get_option('zpwc_oauth_' . $this->context_key(), []);
        if (!is_array($stored) || empty($stored['refresh_token'])) return '';
        return $this->decrypt_secret((string)$stored['refresh_token']);
    }

    private function store_refresh_token(string $token): bool {
        $token = trim($token);
        if ($token === '') return false;
        update_option('zpwc_oauth_' . $this->context_key(), [
            'refresh_token' => $this->encrypt_secret($token),
            'connected_at'  => time(),
            'user_id'       => get_current_user_id(),
        ], false);
        return true;
    }

    private function encrypt_secret(string $value): string {
        if ($value === '' || !function_exists('openssl_encrypt')) {
            return '';
        }
        $master = wp_salt('auth');
        $encKey = hash_hmac('sha256', 'zpwc_enc_key', $master, true);
        $macKey = hash_hmac('sha256', 'zpwc_mac_key', $master, true);
        $iv     = random_bytes(16);
        $cipher = openssl_encrypt($value, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            return '';
        }
        $mac = hash_hmac('sha256', $iv . $cipher, $macKey, true);
        return 'zpwc2:' . base64_encode($iv . $mac . $cipher);
    }

    private function decrypt_secret(string $value): string {
        if (strpos($value, 'zpwc2:') === 0) {
            if (!function_exists('openssl_decrypt')) {
                return '';
            }
            $raw = base64_decode(substr($value, 6), true);
            if ($raw === false || strlen($raw) < 49) {
                return '';
            }
            $iv     = substr($raw, 0, 16);
            $mac    = substr($raw, 16, 32);
            $cipher = substr($raw, 48);
            $master = wp_salt('auth');
            $encKey = hash_hmac('sha256', 'zpwc_enc_key', $master, true);
            $macKey = hash_hmac('sha256', 'zpwc_mac_key', $master, true);
            $calc   = hash_hmac('sha256', $iv . $cipher, $macKey, true);
            if (!hash_equals($calc, $mac)) {
                return '';
            }
            $plain = openssl_decrypt($cipher, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA, $iv);
            return $plain === false ? '' : trim((string)$plain);
        }
        if (strpos($value, 'zpwc1:') === 0) {
            if (!function_exists('openssl_decrypt')) {
                return '';
            }
            $raw = base64_decode(substr($value, 6), true);
            if ($raw === false || strlen($raw) < 17) {
                return '';
            }
            $plain = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', hash('sha256', wp_salt('auth'), true), OPENSSL_RAW_DATA, substr($raw, 0, 16));
            return $plain === false ? '' : trim((string)$plain);
        }
        return trim($value);
    }

    private function session_transient_key(string $sessionId): string {
        return 'zpwc_order_' . md5($sessionId);
    }

    /**
     * Atomically mark an order paid under a short mutex lock to prevent duplicate
     * completion/notes when AJAX confirm, polling, and webhooks race.
     */
    private function complete_order_safely(int $orderId, string $paymentId, string $notePrefix): bool {
        $paymentId = sanitize_text_field($paymentId);
        $lockKey   = 'zpwc_olock_' . $orderId;
        $hasLock   = add_option($lockKey, time(), '', false);
        if (!$hasLock) {
            $lockTime = (int)get_option($lockKey, 0);
            if ($lockTime === 0 || (time() - $lockTime) > 15) {
                delete_option($lockKey);
                $hasLock = add_option($lockKey, time(), '', false);
            } else {
                // Another request is finalizing this order; check current state.
                $existing = wc_get_order($orderId);
                return ($existing instanceof \WC_Order) && $existing->is_paid();
            }
        }

        try {
            $fresh = wc_get_order($orderId);
            if (!($fresh instanceof \WC_Order)) {
                return false;
            }
            if ($fresh->is_paid()) {
                return true;
            }
            if ($paymentId !== '') {
                $fresh->update_meta_data('_zpwc_payment_id', $paymentId);
            }
            $fresh->payment_complete($paymentId);
            /* translators: 1: completion source label, 2: Zoho payment ID */
            $fresh->add_order_note(sprintf(__('%1$s Payment ID: %2$s', 'zoho-payments-for-woocommerce'), $notePrefix, $paymentId));
            return true;
        } finally {
            if ($hasLock) {
                delete_option($lockKey);
            }
        }
    }

    public function init_form_fields(): void {
        $this->form_fields = [
            'enabled' => [
                'title'   => __('Enable/Disable', 'zoho-payments-for-woocommerce'),
                'type'    => 'checkbox',
                'label'   => __('Enable Zoho Payments', 'zoho-payments-for-woocommerce'),
                'default' => 'no',
            ],
            'title' => [
                'title'       => __('Title', 'zoho-payments-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Payment method title shown during checkout.', 'zoho-payments-for-woocommerce'),
                'default'     => __('Zoho Payments', 'zoho-payments-for-woocommerce'),
                'desc_tip'    => true,
            ],
            'description' => [
                'title'       => __('Description', 'zoho-payments-for-woocommerce'),
                'type'        => 'textarea',
                'description' => __('Optional checkout description.', 'zoho-payments-for-woocommerce'),
                'default'     => __('Pay securely via Zoho Payments.', 'zoho-payments-for-woocommerce'),
                'desc_tip'    => true,
            ],
            'edition' => [
                'title'   => __('Edition', 'zoho-payments-for-woocommerce'),
                'type'    => 'zpwc_edition',
                'default' => 'in',
            ],
            'sandbox' => [
                'title'       => __('Enable Sandbox', 'zoho-payments-for-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Enable Zoho Payments Sandbox / Test mode', 'zoho-payments-for-woocommerce'),
                'default'     => 'no',
            ],
            'account_id' => [
                'title'       => __('Account ID', 'zoho-payments-for-woocommerce'),
                'type'        => 'text',
                'description' => __('Located in Zoho Payments → Settings → Account Details.', 'zoho-payments-for-woocommerce'),
            ],
            'api_key' => [
                'title'       => __('API Key', 'zoho-payments-for-woocommerce'),
                'type'        => 'password',
                'description' => __('Located in Zoho Payments → Developer Space → API Keys.', 'zoho-payments-for-woocommerce'),
            ],
            'client_id' => [
                'title'       => __('OAuth Client ID', 'zoho-payments-for-woocommerce'),
                'type'        => 'text',
                'description' => sprintf(
                    /* translators: %1$s: Zoho API Console URL */
                    __('Create an ORG Client at <a href="%1$s" target="_blank" rel="noopener noreferrer">%1$s</a>.', 'zoho-payments-for-woocommerce'),
                    esc_url($this->api_console_url())
                ),
            ],
            'client_secret' => [
                'title' => __('OAuth Client Secret', 'zoho-payments-for-woocommerce'),
                'type'  => 'password',
            ],
            'oauth_status' => [
                'title' => __('OAuth Connection', 'zoho-payments-for-woocommerce'),
                'type'  => 'zpwc_oauth_box',
            ],
            'signing_key' => [
                'title'       => __('Webhook Signing Key', 'zoho-payments-for-woocommerce'),
                'type'        => 'password',
                'description' => __('Used to verify checkout widget signatures and incoming webhooks.', 'zoho-payments-for-woocommerce'),
            ],
            'webhook_info' => [
                'title' => __('Webhook URL', 'zoho-payments-for-woocommerce'),
                'type'  => 'zpwc_webhook_box',
            ],
            'debug' => [
                'title'       => __('Debug Log', 'zoho-payments-for-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Enable logging', 'zoho-payments-for-woocommerce'),
                'description' => __('Log API and webhook diagnostics under WooCommerce → Status → Logs (no credentials or card data are ever logged).', 'zoho-payments-for-woocommerce'),
                'default'     => 'no',
            ],
        ];
    }

    /**
     * Custom Edition selector UI (styled and powered via assets/admin.min.css & assets/admin.min.js).
     */
    public function generate_zpwc_edition_html($key, $data): string {
        $fieldKey = $this->get_field_key($key);
        $current  = $this->edition;
        ob_start(); ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
                <label><?php echo esc_html($data['title']); ?> <span class="zpwc-required">*</span></label>
            </th>
            <td class="forminp">
                <div class="zpwc-ed-wrap" id="zpwc-ed-wrap">
                    <label class="zpwc-ed-card <?php echo $current === 'in' ? 'is-selected' : ''; ?>">
                        <input type="radio" name="<?php echo esc_attr($fieldKey); ?>" value="in" <?php checked($current, 'in'); ?> />
                        <span class="zpwc-ed-flag" aria-hidden="true">🇮🇳</span>
                        <span><?php esc_html_e('India', 'zoho-payments-for-woocommerce'); ?></span>
                    </label>
                    <label class="zpwc-ed-card <?php echo $current === 'com' ? 'is-selected' : ''; ?>">
                        <input type="radio" name="<?php echo esc_attr($fieldKey); ?>" value="com" <?php checked($current, 'com'); ?> />
                        <span class="zpwc-ed-flag" aria-hidden="true">🇺🇸</span>
                        <span><?php esc_html_e('United States', 'zoho-payments-for-woocommerce'); ?></span>
                    </label>
                </div>
                <p class="description"><?php esc_html_e('Choose India if your Zoho account is on zoho.in, or United States if it is on zoho.com.', 'zoho-payments-for-woocommerce'); ?></p>
            </td>
        </tr>
        <?php return ob_get_clean();
    }

    public function validate_zpwc_edition_field($key, $value): string {
        $v = strtolower(trim((string)$value));
        return ($v === 'com' || $v === 'us') ? 'com' : 'in';
    }

    public function generate_zpwc_oauth_box_html($key, $data): string {
        $connected     = $this->is_oauth_connected();
        $editionLabel  = $this->is_us() ? 'US (zoho.com)' : 'India (zoho.in)';
        $modeLabel     = $this->is_sandbox() ? 'SANDBOX' : 'LIVE';
        $startUrl      = wp_nonce_url(admin_url('admin-post.php?action=zpwc_zoho_start_oauth'), 'zpwc_oauth_connect');
        $disconnectUrl = wp_nonce_url(admin_url('admin-post.php?action=zpwc_zoho_disconnect_oauth'), 'zpwc_oauth_disconnect');

        ob_start(); ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><?php echo esc_html($data['title']); ?></th>
            <td class="forminp">
                <div class="zpwc-oauth-status-row">
                    <span class="zpwc-status-badge <?php echo $connected ? 'is-connected' : 'is-disconnected'; ?>">
                        <?php echo $connected ? esc_html__('Connected', 'zoho-payments-for-woocommerce') : esc_html__('Not Connected', 'zoho-payments-for-woocommerce'); ?>
                    </span>
                    <span class="zpwc-context-label">
                        <?php /* translators: 1: Zoho edition label, 2: mode label (LIVE or SANDBOX) */ echo esc_html(sprintf(__('Active context: %1$s • %2$s', 'zoho-payments-for-woocommerce'), $editionLabel, $modeLabel)); ?>
                    </span>
                </div>
                <p class="zpwc-oauth-actions">
                    <a class="button button-primary" href="<?php echo esc_url($startUrl); ?>">
                        <?php echo $connected ? esc_html__('Reconnect Zoho OAuth', 'zoho-payments-for-woocommerce') : esc_html__('Connect Zoho OAuth', 'zoho-payments-for-woocommerce'); ?>
                    </a>
                    <?php if ($connected): ?>
                        <a class="button zpwc-disconnect-btn" href="<?php echo esc_url($disconnectUrl); ?>" data-confirm="<?php esc_attr_e('Disconnect Zoho OAuth for this context?', 'zoho-payments-for-woocommerce'); ?>">
                            <?php esc_html_e('Disconnect', 'zoho-payments-for-woocommerce'); ?>
                        </a>
                    <?php endif; ?>
                </p>
                <p class="description zpwc-copy-row">
                    <strong><?php esc_html_e('Authorized Redirect URI:', 'zoho-payments-for-woocommerce'); ?></strong>
                    <code><?php echo esc_html($this->oauth_callback_url()); ?></code>
                    <button type="button" class="zpwc-copy-btn" data-copy="<?php echo esc_attr($this->oauth_callback_url()); ?>" title="<?php esc_attr_e('Copy Redirect URI', 'zoho-payments-for-woocommerce'); ?>" aria-label="<?php esc_attr_e('Copy Redirect URI', 'zoho-payments-for-woocommerce'); ?>">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                    </button>
                </p>
            </td>
        </tr>
        <?php return ob_get_clean();
    }

    public function generate_zpwc_webhook_box_html($key, $data): string {
        ob_start(); ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><?php echo esc_html($data['title']); ?></th>
            <td class="forminp">
                <div class="zpwc-copy-row">
                    <code><?php echo esc_html($this->webhook_url()); ?></code>
                    <button type="button" class="zpwc-copy-btn" data-copy="<?php echo esc_attr($this->webhook_url()); ?>" title="<?php esc_attr_e('Copy Webhook URL', 'zoho-payments-for-woocommerce'); ?>" aria-label="<?php esc_attr_e('Copy Webhook URL', 'zoho-payments-for-woocommerce'); ?>">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                    </button>
                </div>
                <p class="description">
                    <?php esc_html_e('Register in Zoho Payments → Developer Space → Webhooks. Required events:', 'zoho-payments-for-woocommerce'); ?>
                    <code>payment.succeeded</code>, <code>payment.failed</code>, <code>refund.succeeded</code>, <code>refund.failed</code>
                </p>
            </td>
        </tr>
        <?php return ob_get_clean();
    }

    public function is_available(): bool {
        if ($this->enabled !== 'yes' || !$this->account_id || !$this->api_key || !$this->is_oauth_connected()) {
            return false;
        }
        $currency = strtoupper(get_woocommerce_currency());
        if (!$this->is_us() && $currency !== 'INR') return false;
        return parent::is_available();
    }

    public function enqueue_checkout_assets(): void {
        if (!is_wc_endpoint_url('order-pay')) return;
        wp_enqueue_script('zoho-payments-sdk', 'https://static.zohocdn.com/zpay/zpay-js/v1/zpayments.js', [], ZPWC_VER, true);
        wp_enqueue_script('zpwc-checkout', ZPWC_URL . 'assets/checkout.min.js', ['zoho-payments-sdk'], ZPWC_VER, true);
    }

    /**
     * Create and persist a fresh Zoho payment session for an order.
     *
     * @return string|\WP_Error Session ID on success or WP_Error on failure.
     */
    private function create_order_session(\WC_Order $order) {
        $currency = strtoupper($order->get_currency());
        if (!$this->is_us() && $currency !== 'INR') {
            return new \WP_Error('zpwc_currency_unsupported', __('Zoho Payments (India edition) supports INR currency only.', 'zoho-payments-for-woocommerce'));
        }

        $amount = (float)number_format((float)$order->get_total(), 2, '.', '');
        if ($amount <= 0) {
            return new \WP_Error('zpwc_zero_order', __('Zoho Payments cannot process a zero-value order.', 'zoho-payments-for-woocommerce'));
        }

        $result = $this->api()->create_session([
            'amount'           => $amount,
            'currency'         => $currency,
            'description'      => 'Order #' . $order->get_id(),
            'reference_number' => (string)$order->get_id(),
            'meta_data'        => [['key' => 'Method', 'value' => 'WooCommerce']],
        ]);

        if (is_wp_error($result)) {
            $this->log('Create session failed for order #' . $order->get_id() . ': ' . $result->get_error_message(), 'error');
            return $result;
        }

        $session   = is_array($result['payments_session'] ?? null)
            ? $result['payments_session']
            : (is_array($result['payment_session'] ?? null) ? $result['payment_session'] : $result);
        $sessionId = sanitize_text_field((string)($session['payments_session_id'] ?? ($session['payment_session_id'] ?? '')));
        if ($sessionId === '') {
            $this->log('Invalid payment session returned for order #' . $order->get_id(), 'error');
            return new \WP_Error('zpwc_invalid_session', __('Zoho Payments returned an invalid payment session.', 'zoho-payments-for-woocommerce'));
        }

        $order->update_meta_data('_zpwc_session_id', $sessionId);
        $order->update_meta_data('_zpwc_edition', $this->edition);
        $order->update_meta_data('_zpwc_session_created_at', time());
        $order->update_meta_data('_zpwc_session_amount', number_format($amount, 2, '.', ''));
        $order->update_meta_data('_zpwc_session_currency', $currency);
        $order->save();

        set_transient($this->session_transient_key($sessionId), (int)$order->get_id(), 7 * DAY_IN_SECONDS);
        $this->log('Created payment session for order #' . $order->get_id() . ' (' . $this->context_key() . ').');

        return $sessionId;
    }

    public function process_payment($order_id): array {
        $order = wc_get_order($order_id);
        if (!($order instanceof \WC_Order)) {
            return ['result' => 'failure'];
        }

        $sessionId = $this->create_order_session($order);
        if (is_wp_error($sessionId)) {
            wc_add_notice($sessionId->get_error_message(), 'error');
            return ['result' => 'failure'];
        }

        return [
            'result'   => 'success',
            'redirect' => $order->get_checkout_payment_url(true),
        ];
    }

    public function receipt_page($order_id): void {
        $order = wc_get_order($order_id);
        if (!($order instanceof \WC_Order) || $order->get_payment_method() !== $this->id) {
            return;
        }
        if ($order->is_paid()) {
            wp_safe_redirect($this->get_return_url($order));
            exit;
        }
        if (!$order->needs_payment()) {
            echo '<p>' . esc_html__('This order does not require payment.', 'zoho-payments-for-woocommerce') . '</p>';
            return;
        }

        // Refresh Zoho online sessions if missing, expired (>13 min of 15 min TTL), or order total/currency/edition changed.
        $sessionId       = sanitize_text_field((string)$order->get_meta('_zpwc_session_id'));
        $sessionCreated  = (int)$order->get_meta('_zpwc_session_created_at');
        $sessionAmount   = (string)$order->get_meta('_zpwc_session_amount');
        $sessionCurrency = (string)$order->get_meta('_zpwc_session_currency');
        $sessionEdition  = (string)$order->get_meta('_zpwc_edition');
        $orderAmount     = number_format((float)$order->get_total(), 2, '.', '');
        $orderCurrency   = strtoupper($order->get_currency());

        $sessionStale = $sessionId === ''
            || ($sessionCreated > 0 && (time() - $sessionCreated) > 780)
            || ($sessionAmount !== '' && $sessionAmount !== $orderAmount)
            || ($sessionCurrency !== '' && $sessionCurrency !== $orderCurrency)
            || ($sessionEdition !== '' && $sessionEdition !== $this->edition);

        if ($sessionStale) {
            $newSession = $this->create_order_session($order);
            if (is_wp_error($newSession)) {
                echo '<p>' . esc_html($newSession->get_error_message()) . '</p>';
                return;
            }
            $sessionId = $newSession;
        }

        $phone = preg_replace('/[^0-9]/', '', (string)$order->get_billing_phone());
        if ($this->is_us()) {
            if (strlen($phone) === 11 && $phone[0] === '1') $phone = substr($phone, 1);
        } elseif (strlen($phone) === 12 && substr($phone, 0, 2) === '91') {
            $phone = substr($phone, 2);
        } elseif (strlen($phone) === 11 && $phone[0] === '0') {
            $phone = substr($phone, 1);
        }

        $cfg = [
            'account_id'       => $this->account_id,
            'api_key'          => $this->api_key,
            'domain'           => $this->widget_domain(),
            'test_mode'        => $this->is_sandbox(),
            'session_id'       => $sessionId,
            'order_id'         => (int)$order->get_id(),
            'order_key'        => (string)$order->get_order_key(),
            'amount'           => $orderAmount,
            'currency'         => $orderCurrency,
            'symbol'           => html_entity_decode(get_woocommerce_currency_symbol($order->get_currency()), ENT_QUOTES, 'UTF-8'),
            'description'      => 'Order #' . $order->get_id(),
            'reference_number' => (string)$order->get_id(),
            'address'          => [
                'name'  => trim(html_entity_decode(wp_strip_all_tags($order->get_formatted_billing_full_name()), ENT_QUOTES, 'UTF-8')),
                'email' => (string)$order->get_billing_email(),
                'phone' => strlen($phone) === 10 ? $phone : '',
            ],
            'ajax_url'         => admin_url('admin-ajax.php'),
            'nonce'            => wp_create_nonce('zpwc_confirm_' . $order->get_id()),
            'cancel_url'       => esc_url_raw($order->get_cancel_order_url_raw()),
        ];

        $this->enqueue_checkout_assets();
        $json = wp_json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        wp_add_inline_script('zpwc-checkout', 'window.zpwcPayConfig = ' . $json . ';', 'before');

        echo '<div id="zpwc-pay-box" style="text-align:center;padding:24px 0;">'
            . '<p id="zpwc-status" style="margin-bottom:16px;">' . esc_html__('Opening Zoho Payments secure checkout…', 'zoho-payments-for-woocommerce') . '</p>'
            . '<button type="button" id="zpwc-pay-btn" class="button alt">' . esc_html__('Pay with Zoho Payments', 'zoho-payments-for-woocommerce') . '</button>'
            . '</div>';
    }

    private function verify_payment(\WC_Order $order, string $paymentId = '', string $signature = '') {
        $expectedSid   = sanitize_text_field((string)$order->get_meta('_zpwc_session_id'));
        $orderCurrency = strtoupper($order->get_currency());
        $orderTotal    = (float)$order->get_total();

        if ($paymentId !== '') {
            $res = $this->api()->get_payment($paymentId);
            if (!is_wp_error($res)) {
                $p = is_array($res['payment'] ?? null) ? $res['payment'] : $res;

                if ($expectedSid !== '' && !empty($p['payments_session_id']) && !hash_equals($expectedSid, (string)$p['payments_session_id'])) {
                    return new \WP_Error('zpwc_mismatch', __('Payment session mismatch.', 'zoho-payments-for-woocommerce'));
                }

                $status = strtolower(sanitize_key((string)($p['status'] ?? '')));
                if (!in_array($status, ['succeeded', 'captured', 'completed', 'paid'], true)) {
                    return new \WP_Error('zpwc_status', __('Payment has not succeeded yet.', 'zoho-payments-for-woocommerce'));
                }

                $paidCurrency = strtoupper(sanitize_text_field((string)($p['currency'] ?? '')));
                if ($paidCurrency !== '' && $paidCurrency !== $orderCurrency) {
                    return new \WP_Error('zpwc_currency', __('Payment currency mismatch.', 'zoho-payments-for-woocommerce'));
                }

                $captured = isset($p['amount_captured']) ? (float)$p['amount_captured'] : 0.0;
                $paid     = $captured > 0 ? $captured : (float)($p['amount'] ?? 0);
                if (abs($paid - $orderTotal) > 0.05) {
                    return new \WP_Error('zpwc_amount', __('Payment amount mismatch.', 'zoho-payments-for-woocommerce'));
                }

                if ($this->signing_key !== '' && $signature !== '') {
                    $expSig = hash_hmac('sha256', $paymentId . '|' . $expectedSid, $this->signing_key);
                    if (!hash_equals(strtolower($expSig), strtolower(trim($signature)))) {
                        return new \WP_Error('zpwc_sig', __('Invalid payment signature.', 'zoho-payments-for-woocommerce'));
                    }
                }
                return $p;
            }
        }

        if ($expectedSid !== '') {
            $sRes = $this->api()->get_session($expectedSid);
            if (!is_wp_error($sRes)) {
                $s  = is_array($sRes['payments_session'] ?? null)
                    ? $sRes['payments_session']
                    : (is_array($sRes['payment_session'] ?? null) ? $sRes['payment_session'] : $sRes);
                $st = strtolower(sanitize_key((string)($s['payment_session_status'] ?? ($s['session_status'] ?? ($s['status'] ?? '')))));
                if (in_array($st, ['succeeded', 'completed', 'paid'], true)) {
                    $sessCurrency = strtoupper(sanitize_text_field((string)($s['currency'] ?? '')));
                    if ($sessCurrency !== '' && $sessCurrency !== $orderCurrency) {
                        return new \WP_Error('zpwc_currency', __('Payment currency mismatch.', 'zoho-payments-for-woocommerce'));
                    }
                    if (isset($s['amount']) && abs((float)$s['amount'] - $orderTotal) > 0.05) {
                        return new \WP_Error('zpwc_amount', __('Payment amount mismatch.', 'zoho-payments-for-woocommerce'));
                    }
                    return $s;
                }
            }
        }

        return new \WP_Error('zpwc_verify', __('Unable to verify Zoho payment.', 'zoho-payments-for-woocommerce'));
    }

    public function ajax_confirm_payment(): void {
        $orderId  = absint($_POST['order_id'] ?? 0);
        $orderKey = sanitize_text_field(wp_unslash($_POST['order_key'] ?? ''));
        if (!$orderId || !check_ajax_referer('zpwc_confirm_' . $orderId, '_ajax_nonce', false)) {
            wp_send_json_error(['message' => __('Security verification failed.', 'zoho-payments-for-woocommerce')], 403);
        }

        $order = wc_get_order($orderId);
        if (!($order instanceof \WC_Order) || $order->get_payment_method() !== $this->id || !hash_equals($order->get_order_key(), $orderKey)) {
            wp_send_json_error(['message' => __('Order not found.', 'zoho-payments-for-woocommerce')], 404);
        }
        if ($order->is_paid()) {
            wp_send_json_success(['redirect_url' => $this->get_return_url($order)]);
        }

        $pid = sanitize_text_field(wp_unslash($_POST['payment_id'] ?? ''));
        $sig = sanitize_text_field(wp_unslash($_POST['signature'] ?? ''));
        $p   = $this->verify_payment($order, $pid, $sig);
        if (is_wp_error($p)) {
            wp_send_json_error(['message' => $p->get_error_message()], 400);
        }

        $pid = $pid !== '' ? $pid : sanitize_text_field((string)($p['payment_id'] ?? ($p['payments'][0]['payment_id'] ?? '')));
        if ($pid === '') {
            wp_send_json_error(['message' => __('Payment ID missing from verification response.', 'zoho-payments-for-woocommerce')], 400);
        }

        $this->complete_order_safely((int)$order->get_id(), $pid, __('Zoho Payments succeeded.', 'zoho-payments-for-woocommerce'));
        if (function_exists('WC') && WC()->cart) {
            WC()->cart->empty_cart();
        }

        wp_send_json_success(['redirect_url' => $this->get_return_url($order)]);
    }

    public function ajax_payment_status(): void {
        $orderId  = absint($_POST['order_id'] ?? 0);
        $orderKey = sanitize_text_field(wp_unslash($_POST['order_key'] ?? ''));
        if (!$orderId || !check_ajax_referer('zpwc_confirm_' . $orderId, '_ajax_nonce', false)) {
            wp_send_json_error(['message' => __('Security verification failed.', 'zoho-payments-for-woocommerce')], 403);
        }

        $order = wc_get_order($orderId);
        if (!($order instanceof \WC_Order) || $order->get_payment_method() !== $this->id || !hash_equals($order->get_order_key(), $orderKey)) {
            wp_send_json_error(['message' => __('Order not found.', 'zoho-payments-for-woocommerce')], 404);
        }
        if ($order->is_paid()) {
            wp_send_json_success(['status' => 'paid', 'redirect_url' => $this->get_return_url($order)]);
        }

        $p = $this->verify_payment($order);
        if (!is_wp_error($p)) {
            $pid = sanitize_text_field((string)($p['payment_id'] ?? ($p['payments'][0]['payment_id'] ?? '')));
            if ($pid !== '') {
                $this->complete_order_safely((int)$order->get_id(), $pid, __('Zoho Payments succeeded.', 'zoho-payments-for-woocommerce'));
                if (function_exists('WC') && WC()->cart) {
                    WC()->cart->empty_cart();
                }
                wp_send_json_success(['status' => 'paid', 'redirect_url' => $this->get_return_url($order)]);
            }
        }
        wp_send_json_success(['status' => $order->get_status()]);
    }

    public function process_refund($order_id, $amount = null, $reason = '') {
        $order = wc_get_order($order_id);
        if (!($order instanceof \WC_Order)) {
            return new \WP_Error('zpwc_refund', __('Order not found.', 'zoho-payments-for-woocommerce'));
        }

        $paymentId = sanitize_text_field((string)($order->get_transaction_id() ?: $order->get_meta('_zpwc_payment_id')));
        if ($paymentId === '') {
            return new \WP_Error('zpwc_refund', __('Zoho payment ID is missing on this order.', 'zoho-payments-for-woocommerce'));
        }

        $refundAmount = (float)$amount;
        if (!is_finite($refundAmount) || $refundAmount <= 0) {
            return new \WP_Error('zpwc_refund', __('Refund amount must be greater than zero.', 'zoho-payments-for-woocommerce'));
        }
        if ($refundAmount > ((float)$order->get_total() + 0.01)) {
            return new \WP_Error('zpwc_refund', __('Refund amount exceeds the order total.', 'zoho-payments-for-woocommerce'));
        }

        $lockKey = 'zpwc_rlock_' . md5($paymentId . '|' . number_format($refundAmount, 2, '.', ''));
        $hasLock = add_option($lockKey, time(), '', false);
        if (!$hasLock) {
            if ((time() - (int)get_option($lockKey, 0)) > 90) {
                delete_option($lockKey);
                $hasLock = add_option($lockKey, time(), '', false);
            } else {
                return new \WP_Error('zpwc_refund_busy', __('A refund for this order is already in progress.', 'zoho-payments-for-woocommerce'));
            }
        }

        try {
            $res = $this->api()->refund(
                $paymentId,
                $refundAmount,
                'requested_by_customer',
                $reason ? sanitize_text_field((string)$reason) : ('Refund for Order #' . $order->get_id()),
                [['key' => 'Method', 'value' => 'WooCommerce'], ['key' => 'order_id', 'value' => (string)$order->get_id()]]
            );
            if (is_wp_error($res)) return $res;

            $refund   = is_array($res['refund'] ?? null) ? $res['refund'] : $res;
            $refundId = sanitize_text_field((string)($refund['refund_id'] ?? ''));
            if ($refundId === '') {
                return new \WP_Error('zpwc_refund', __('Zoho Payments did not return a refund ID.', 'zoho-payments-for-woocommerce'));
            }

            /* translators: %s: Zoho refund ID */
            $order->add_order_note(sprintf(__('Zoho Payments refund initiated. Refund ID: %s', 'zoho-payments-for-woocommerce'), $refundId));
            return true;
        } finally {
            if ($hasLock) delete_option($lockKey);
        }
    }

    private function ack_webhook(string $eventKey = '', int $status = 200, string $msg = 'Webhook processed.'): void {
        if ($eventKey !== '') set_transient($eventKey, 1, 7 * DAY_IN_SECONDS);
        if (function_exists('nocache_headers')) nocache_headers();
        wp_send_json(['status' => ($status >= 200 && $status < 300) ? 'ok' : 'error', 'message' => $msg], $status);
    }

    private function verify_webhook_signature(string $raw, string $header): bool {
        if ($raw === '' || $header === '' || $this->signing_key === '') return false;
        $ts = $val = '';
        foreach (preg_split('/[,;]\s*/', $header) as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) !== 2) continue;
            $k = strtolower(trim($pair[0]));
            if ($k === 't') $ts = trim($pair[1]);
            elseif ($k === 'v' || $k === 'v1') $val = trim($pair[1]);
        }
        if ($ts === '' || $val === '' || !ctype_digit($ts)) return false;
        $tsSec = strlen($ts) > 11 ? (int)floor((float)$ts / 1000) : (int)$ts;
        if (abs(time() - $tsSec) > 900) return false;
        return hash_equals(strtolower(hash_hmac('sha256', $ts . '.' . $raw, $this->signing_key)), strtolower($val));
    }

    private function parse_meta($meta): array {
        $out = [];
        if (!is_array($meta)) return $out;
        foreach ($meta as $m) {
            if (is_array($m) && isset($m['key'])) {
                $key = sanitize_key((string)$m['key']);
                if ($key !== '') {
                    $out[$key] = sanitize_text_field((string)($m['value'] ?? ''));
                }
            }
        }
        return $out;
    }

    public function handle_webhook(): void {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : '';
        if ($method !== '' && $method !== 'POST') {
            $this->ack_webhook('', 405, 'Method not allowed.');
        }

        // Raw body must remain unmodified for HMAC-SHA256 signature verification; decoded payload is sanitized immediately below.
        $raw = (string)file_get_contents('php://input');
        if (strlen($raw) > 1048576) {
            $this->ack_webhook('', 413, 'Payload too large.');
        }

        $sig = '';
        if (!empty($_SERVER['HTTP_X_ZOHO_WEBHOOK_SIGNATURE'])) {
            $sig = sanitize_text_field(wp_unslash((string)$_SERVER['HTTP_X_ZOHO_WEBHOOK_SIGNATURE']));
        } elseif (!empty($_SERVER['REDIRECT_HTTP_X_ZOHO_WEBHOOK_SIGNATURE'])) {
            $sig = sanitize_text_field(wp_unslash((string)$_SERVER['REDIRECT_HTTP_X_ZOHO_WEBHOOK_SIGNATURE']));
        }
        if ($sig === '' && function_exists('getallheaders')) {
            $headers = array_change_key_case((array)getallheaders(), CASE_LOWER);
            $sig     = sanitize_text_field(wp_unslash((string)($headers['x-zoho-webhook-signature'] ?? '')));
        }
        if (!$this->verify_webhook_signature($raw, $sig)) {
            $this->log('Webhook signature verification failed.', 'warning');
            $this->ack_webhook('', 401, 'Invalid webhook signature.');
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $this->ack_webhook('', 400, 'Invalid JSON payload.');
        }
        $data = API::sanitize_recursive($decoded);

        $event    = strtolower(sanitize_text_field((string)($data['event_type'] ?? ($data['event'] ?? ''))));
        $eventId  = sanitize_text_field((string)($data['event_id_str'] ?? ($data['event_id'] ?? '')));
        $eventKey = $eventId !== '' ? 'zpwc_evt_' . md5($this->context_key() . '|' . $eventId) : '';
        if ($eventKey !== '' && get_transient($eventKey)) {
            $this->ack_webhook('', 200, 'Duplicate webhook event already processed.');
        }

        $obj = is_array($data['event_object'] ?? null) ? $data['event_object'] : [];

        // Refund Webhooks (refund.succeeded / refund.failed)
        if (strpos($event, 'refund.') === 0) {
            if (!in_array($event, ['refund.succeeded', 'refund.succeed', 'refund.failed'], true)) {
                $this->ack_webhook($eventKey, 200, 'Ignored: unsupported refund event.');
            }
            $refund = is_array($obj['refund'] ?? null) ? $obj['refund'] : [];
            $meta   = $this->parse_meta($refund['meta_data'] ?? []);
            if (!isset($meta['method']) || strtolower($meta['method']) !== 'woocommerce') {
                $this->ack_webhook($eventKey, 200, 'Ignored: event belongs to another method.');
            }
            $orderId = absint($meta['order_id'] ?? 0);
            $order   = $orderId ? wc_get_order($orderId) : null;
            if (!($order instanceof \WC_Order) || $order->get_payment_method() !== $this->id) {
                $this->ack_webhook($eventKey, 200, 'Ignored: matching WooCommerce order not found.');
            }

            $rid    = sanitize_text_field((string)($refund['refund_id'] ?? ''));
            $reason = sanitize_text_field((string)($refund['failure_reason'] ?? ''));
            if ($reason !== '') {
                /* translators: 1: webhook event name, 2: Zoho refund ID, 3: failure reason */
                $order->add_order_note(sprintf(__('Zoho Payments webhook: %1$s (Refund ID: %2$s, Reason: %3$s)', 'zoho-payments-for-woocommerce'), $event, $rid, $reason));
            } else {
                /* translators: 1: webhook event name, 2: Zoho refund ID */
                $order->add_order_note(sprintf(__('Zoho Payments webhook: %1$s (Refund ID: %2$s)', 'zoho-payments-for-woocommerce'), $event, $rid));
            }
            $this->ack_webhook($eventKey, 200, 'Refund webhook recorded.');
        }

        // Payment Webhooks
        $payment = is_array($obj['payment'] ?? null) ? $obj['payment'] : [];
        if (!$payment) {
            $this->ack_webhook($eventKey, 200, 'Ignored: missing payment object.');
        }

        $meta = $this->parse_meta($payment['meta_data'] ?? []);
        if (!isset($meta['method']) || strtolower($meta['method']) !== 'woocommerce') {
            $this->ack_webhook($eventKey, 200, 'Ignored: event belongs to another method.');
        }

        $pid     = sanitize_text_field((string)($payment['payment_id'] ?? ''));
        $sid     = sanitize_text_field((string)($payment['payments_session_id'] ?? ''));
        $orderId = absint($payment['reference_number'] ?? ($sid !== '' ? get_transient($this->session_transient_key($sid)) : 0));
        $order   = $orderId ? wc_get_order($orderId) : null;
        if (!($order instanceof \WC_Order) || $order->get_payment_method() !== $this->id) {
            $this->ack_webhook($eventKey, 200, 'Ignored: matching WooCommerce order not found.');
        }

        if ($event === 'payment.succeeded' && $pid !== '') {
            if ($order->is_paid()) {
                $this->ack_webhook($eventKey, 200, 'Order already paid.');
            }
            $verified = $this->verify_payment($order, $pid);
            if (is_wp_error($verified) || strtolower(sanitize_key((string)($verified['status'] ?? ''))) !== 'succeeded') {
                $this->log('Webhook payment verification failed for order #' . $order->get_id() . '.', 'error');
                $this->ack_webhook('', 500, 'Webhook payment verification failed.');
            }
            $this->complete_order_safely((int)$order->get_id(), $pid, __('Zoho Payments webhook confirmed payment.', 'zoho-payments-for-woocommerce'));
            $this->log('Webhook completed order #' . $order->get_id() . ' (payment ' . $pid . ').');
            $this->ack_webhook($eventKey, 200, 'Payment succeeded and WooCommerce order updated.');
        }

        if ($event === 'payment.failed' && $order->has_status(['pending', 'failed'])) {
            $failCode   = sanitize_text_field((string)($payment['failure_code'] ?? ''));
            $failReason = sanitize_text_field((string)($payment['failure_category'] ?? ($payment['tip'] ?? '')));
            $note       = __('Zoho Payments webhook reported payment failure.', 'zoho-payments-for-woocommerce');
            if ($failCode !== '' || $failReason !== '') {
                $details = trim($failCode . ($failCode !== '' && $failReason !== '' ? ' - ' : '') . $failReason);
                /* translators: 1: failure note, 2: failure details */
                $note = sprintf(__('%1$s (%2$s)', 'zoho-payments-for-woocommerce'), $note, $details);
            }
            $order->update_status('failed', $note);
            $this->ack_webhook($eventKey, 200, 'Order marked as failed.');
        }

        $this->ack_webhook($eventKey, 200, 'Webhook acknowledged.');
    }

    public function start_oauth(): void {
        if (!current_user_can('manage_woocommerce') || !check_admin_referer('zpwc_oauth_connect', '_wpnonce', false)) {
            wp_die(esc_html__('Unauthorized request.', 'zoho-payments-for-woocommerce'), '', ['response' => 403]);
        }
        if (!$this->account_id || !$this->client_id || !$this->client_secret) {
            wp_die(esc_html__('Please save Account ID, OAuth Client ID, and OAuth Client Secret first.', 'zoho-payments-for-woocommerce'));
        }

        $state = wp_generate_password(32, false, false);
        set_transient('zpwc_oauth_state_' . hash('sha256', $state), [
            'user'    => get_current_user_id(),
            'mode'    => $this->mode(),
            'edition' => $this->edition,
        ], 15 * MINUTE_IN_SECONDS);

        $prefix = $this->is_sandbox() ? 'ZohoPaySandbox' : 'ZohoPay';
        $scopes = [$prefix . '.payments.CREATE', $prefix . '.payments.READ', $prefix . '.payments.UPDATE', $prefix . '.refunds.CREATE', $prefix . '.refunds.READ'];

        add_filter('allowed_redirect_hosts', static function (array $hosts): array {
            $hosts[] = 'accounts.zoho.in';
            $hosts[] = 'accounts.zoho.com';
            return $hosts;
        });

        wp_safe_redirect(add_query_arg([
            'scope'         => implode(',', $scopes),
            'client_id'     => $this->client_id,
            'soid'          => $prefix . '.' . $this->account_id,
            'response_type' => 'code',
            'redirect_uri'  => $this->oauth_callback_url(),
            'state'         => $state,
            'access_type'   => 'offline',
            'prompt'        => 'consent',
        ], $this->accounts_url() . '/oauth/v2/org/auth'));
        exit;
    }

    public function disconnect_oauth(): void {
        if (!current_user_can('manage_woocommerce') || !check_admin_referer('zpwc_oauth_disconnect', '_wpnonce', false)) {
            wp_die(esc_html__('Unauthorized request.', 'zoho-payments-for-woocommerce'), '', ['response' => 403]);
        }
        delete_option('zpwc_oauth_' . $this->context_key());
        $this->api()->clear_token_cache();
        wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=checkout&section=zoho_payments'));
        exit;
    }

    public function oauth_callback(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth 2.0 callback from Zoho verified via one-time cryptographic state transient.
        $state = sanitize_text_field(wp_unslash($_GET['state'] ?? ''));
        $code  = sanitize_text_field(wp_unslash($_GET['code'] ?? ''));
        $error = sanitize_text_field(wp_unslash($_GET['error'] ?? ''));
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($error !== '' || $state === '' || $code === '' || !preg_match('/^[a-zA-Z0-9]{16,64}$/', $state)) {
            $this->render_oauth_result(false, __('Zoho OAuth authorization was canceled or incomplete.', 'zoho-payments-for-woocommerce'));
        }

        $stateKey = 'zpwc_oauth_state_' . hash('sha256', $state);
        $ctx      = get_transient($stateKey);
        delete_transient($stateKey);
        if (!is_array($ctx) || !is_user_logged_in() || !current_user_can('manage_woocommerce') || get_current_user_id() !== (int)($ctx['user'] ?? 0)) {
            $this->render_oauth_result(false, __('OAuth state expired or user mismatch. Please reconnect.', 'zoho-payments-for-woocommerce'));
        }
        if ($this->mode() !== ($ctx['mode'] ?? '') || $this->edition !== ($ctx['edition'] ?? '')) {
            $this->render_oauth_result(false, __('Edition or Sandbox mode changed during OAuth. Please reconnect.', 'zoho-payments-for-woocommerce'));
        }

        $res = API::oauth_exchange($code, $this->client_id, $this->client_secret, $this->oauth_callback_url(), $this->accounts_url());
        if (is_wp_error($res)) $this->render_oauth_result(false, $res->get_error_message());
        if (!$this->store_refresh_token((string)$res['refresh_token'])) $this->render_oauth_result(false, __('Failed to store refresh token.', 'zoho-payments-for-woocommerce'));

        $this->api()->clear_token_cache();
        if (!empty($res['access_token'])) $this->api()->prime_token((string)$res['access_token'], (int)($res['expires_in'] ?? 3600));

        $this->render_oauth_result(true, __('Your Zoho Payments account is now connected!', 'zoho-payments-for-woocommerce'));
    }

    private function render_oauth_result(bool $ok, string $msg): void {
        $url     = admin_url('admin.php?page=wc-settings&tab=checkout&section=zoho_payments');
        $title   = $ok ? __('Zoho Payments Connected', 'zoho-payments-for-woocommerce') : __('Connection Failed', 'zoho-payments-for-woocommerce');
        $cssUrl  = ZPWC_URL . 'assets/admin.min.css?ver=' . rawurlencode(ZPWC_VER);
        $iconCls = $ok ? 'zpwc-oauth-icon is-ok' : 'zpwc-oauth-icon is-fail';
        status_header($ok ? 200 : 400);
        nocache_headers();
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
        }
        // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Standalone OAuth callback page outside wp_head()/admin_head().
        echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html($title) . '</title>'
            . '<link rel="stylesheet" href="' . esc_url($cssUrl) . '"></head>'
            . '<body class="zpwc-oauth-page"><div class="zpwc-oauth-card"><div class="' . esc_attr($iconCls) . '">' . ($ok ? '✓' : '×') . '</div><h2>' . esc_html($title) . '</h2><p class="zpwc-oauth-msg">' . esc_html($msg) . '</p><a class="zpwc-oauth-back" href="' . esc_url($url) . '">' . esc_html__('Back to WooCommerce Settings', 'zoho-payments-for-woocommerce') . '</a></div></body></html>';
        exit;
    }
}
