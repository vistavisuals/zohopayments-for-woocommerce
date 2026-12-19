<?php
namespace ZohoPaymentsWC;

if (!defined('ABSPATH')) exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

class Blocks extends AbstractPaymentMethodType {
    protected $name = 'zoho_payments';
    private ?Gateway $gateway = null;

    public function initialize(): void {
        $this->settings = get_option('woocommerce_zoho_payments_settings', []);
        $gateways       = (function_exists('WC') && WC()->payment_gateways()) ? WC()->payment_gateways()->payment_gateways() : [];
        $this->gateway  = (isset($gateways['zoho_payments']) && $gateways['zoho_payments'] instanceof Gateway)
            ? $gateways['zoho_payments']
            : new Gateway();
    }

    public function is_active(): bool {
        if (!$this->gateway) return false;
        // In the Block Editor (wp-admin), report active whenever enabled so the Checkout block recognizes compatibility
        if (is_admin()) {
            return $this->gateway->enabled === 'yes';
        }
        return $this->gateway->is_available();
    }

    public function get_payment_method_script_handles(): array {
        wp_register_script(
            'zpwc-blocks',
            ZPWC_URL . 'assets/blocks.min.js',
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'],
            ZPWC_VER,
            true
        );
        return ['zpwc-blocks'];
    }

    public function get_payment_method_data(): array {
        return [
            'title'       => $this->gateway ? $this->gateway->title : __('Zoho Payments', 'zoho-payments-for-woocommerce'),
            'description' => $this->gateway ? $this->gateway->description : '',
            'icon'        => $this->gateway ? $this->gateway->icon : '',
            'supports'    => $this->gateway ? array_values(array_filter($this->gateway->supports, [$this->gateway, 'supports'])) : ['products', 'refunds'],
        ];
    }
}
