<?php

declare(strict_types=1);

namespace Sigixo\WooCommerce;

/**
 * Document box on the order screen: the job status, the button to download the file while the service keeps it
 * (24 hours) and, if the order has not been sent yet or its job no longer has a document, the button to generate it
 * now. Below, a "Generate" button for each on-demand rule of the token, which generates that document for the order
 * and hands it to the browser without storing it. It queries the API with calls of up to 5 seconds and does not call
 * it while it is marked as down ({@see OrderSync::API_DOWN}). Every action requires a nonce and the permission to edit
 * orders.
 */
final class OrderDocumentBox
{
    /**
     * Statuses with a file to download. The plugin sends through `POST /api/v1/documents`, which does not keep the
     * outputs: when the deliveries finish the service deletes them, so only a generated job (with no destinations or
     * with deliveries in progress) has a file, and in the second case it may lose it at any moment.
     */
    public const READY = ['rendered'];

    /** Statuses in which the document was already delivered to the rule's destinations and its file no longer exists. */
    public const DELIVERED = ['delivered', 'partially_delivered'];

    /** Transient with the token's on-demand rules ({@see self::onDemandRules()}); saving the settings deletes it. */
    public const ON_DEMAND_RULES = 'sigixo_on_demand_rules';

    /** Seconds the on-demand rules stay cached. */
    public const ON_DEMAND_RULES_SECONDS = 600;

    private const TIMEOUT_SECONDS = 5;

    /** An on-demand document is generated while the user waits on the order screen, never during the checkout. */
    private const RENDER_TIMEOUT_SECONDS = 30;

    /**
     * @param OrderSync $sync The order sender, for "Generate now".
     */
    public function __construct(private readonly OrderSync $sync)
    {
    }

    /**
     * Registers the box and its `admin-post.php` actions.
     */
    public function register(): void
    {
        add_action('add_meta_boxes', [$this, 'add']);
        add_action('admin_post_sigixo_download', [$this, 'download']);
        add_action('admin_post_sigixo_send', [$this, 'send']);
        add_action('admin_post_sigixo_generate', [$this, 'generate']);
    }

    /**
     * Adds the box to the order screen, with or without high-performance order tables.
     */
    public function add(): void
    {
        add_meta_box('sigixo-document', SIGIXO_WC_BRAND, [$this, 'render'], wc_get_page_screen_id('shop-order'), 'side');
    }

    /**
     * Renders the box.
     *
     * @param \WP_Post|\WC_Order $postOrOrder The order, or its post if the store does not use the new order tables.
     */
    public function render(mixed $postOrOrder): void
    {
        $order = $postOrOrder instanceof \WC_Order ? $postOrOrder : wc_get_order($postOrOrder->ID ?? 0);
        if (!$order instanceof \WC_Order) {
            return;
        }

        $client = Settings::client(self::TIMEOUT_SECONDS);
        $this->renderStatus($order, $client);
        $this->renderOnDemand($order, $client);
    }

    private function renderStatus(\WC_Order $order, ?ApiClient $client): void
    {
        $jobId = OrderSync::jobId($order);
        $status = null;
        if ($jobId !== null && !OrderSync::isGone($order)) {
            $label = get_transient(OrderSync::API_DOWN);
            if ($label === false) {
                try {
                    $status = ApiClient::statusName($client?->job($jobId)['status'] ?? null);
                    $label = self::label($status);
                } catch (ApiException $error) {
                    if ($error->jobGone()) {
                        OrderSync::markGone($order, $jobId, $error);
                    } elseif ($error->apiDown()) {
                        set_transient(OrderSync::API_DOWN, $error->describe(), OrderSync::API_DOWN_SECONDS);
                    }
                    $label = $error->describe();
                }
            }
        }

        if ($jobId === null || OrderSync::isGone($order)) {
            $error = (string) $order->get_meta(OrderSync::META_ERROR);
            echo '<p>' . esc_html($error !== '' ? $error : __('This order has no document yet.', 'sigixo-for-woocommerce')) . '</p>';
            if ($client !== null) {
                printf('<p><a class="button" href="%s">%s</a></p>', esc_url($this->url('sigixo_send', $order)), esc_html__('Generate now', 'sigixo-for-woocommerce'));
                if ($jobId !== null) {
                    echo '<p class="description">' . esc_html__('Generates a new document; if the rule has destinations, it is delivered through them again.', 'sigixo-for-woocommerce') . '</p>';
                }
            }

            return;
        }

        printf('<p>%s <strong>%s</strong></p>', esc_html__('Status:', 'sigixo-for-woocommerce'), esc_html((string) $label));
        if (in_array($status, self::READY, true)) {
            printf('<p><a class="button button-primary" href="%s">%s</a></p>', esc_url($this->url('sigixo_download', $order)), esc_html__('Download document', 'sigixo-for-woocommerce'));
        } elseif (in_array($status, self::DELIVERED, true)) {
            echo '<p>' . esc_html__('Delivered; the file is no longer available from the store.', 'sigixo-for-woocommerce') . '</p>';
        }
        printf('<p class="description">%s %s</p>', esc_html__('Job', 'sigixo-for-woocommerce'), esc_html($jobId));
    }

    private function renderOnDemand(\WC_Order $order, ?ApiClient $client): void
    {
        $rules = self::onDemandRules($client);
        if ($rules === []) {
            return;
        }

        printf('<p><strong>%s</strong></p><ul>', esc_html__('On-demand documents', 'sigixo-for-woocommerce'));
        foreach ($rules as $rule) {
            printf(
                '<li>%s <a class="button button-small" href="%s">%s</a></li>',
                esc_html($rule['name']),
                esc_url($this->url('sigixo_generate', $order, '&rule_id=' . $rule['ruleId'])),
                esc_html__('Generate', 'sigixo-for-woocommerce'),
            );
        }
        echo '</ul>';
    }

    /**
     * The token's on-demand rules, cached for {@see self::ON_DEMAND_RULES_SECONDS} seconds. Without a cached list, it
     * does not call the API while it is marked as down, and an error that may resolve itself is not cached; any other
     * error (for example a token without access) is cached as an empty list, so the box does not call the API on every
     * load.
     *
     * @param ApiClient|null $client The client, or `null` if the integration is not configured.
     *
     * @return list<array{ruleId: string, name: string}> The rules, or none if they cannot be read now.
     */
    public static function onDemandRules(?ApiClient $client): array
    {
        $cached = get_transient(self::ON_DEMAND_RULES);
        if (is_array($cached)) {
            return $cached;
        }
        if ($client === null || get_transient(OrderSync::API_DOWN) !== false) {
            return [];
        }

        try {
            $rules = $client->onDemandRules();
        } catch (ApiException $error) {
            if ($error->apiDown()) {
                set_transient(OrderSync::API_DOWN, $error->describe(), OrderSync::API_DOWN_SECONDS);
            }
            if ($error->retryable) {
                return [];
            }
            $rules = [];
        }

        set_transient(self::ON_DEMAND_RULES, $rules, self::ON_DEMAND_RULES_SECONDS);

        return $rules;
    }

    /**
     * Downloads the order's document from the API and hands it to the browser. If the job no longer has a document, it
     * marks the order and returns to its screen, where the box offers to generate it again.
     */
    public function download(): void
    {
        $order = $this->authorizedOrder('sigixo_download');
        $jobId = OrderSync::jobId($order);
        $client = Settings::client();
        if ($jobId === null || $client === null) {
            wp_die(esc_html__('This order has no document yet.', 'sigixo-for-woocommerce'), '', ['response' => 404, 'back_link' => true]);
        }

        try {
            $file = $client->download($jobId);
        } catch (ApiException $error) {
            if (!$error->jobGone()) {
                wp_die(esc_html($error->describe()), '', ['response' => 502, 'back_link' => true]);
            }

            OrderSync::markGone($order, $jobId, $error);
            wp_safe_redirect($order->get_edit_order_url());
            exit;
        }

        self::sendFile($file, $order);
    }

    /**
     * Generates the document of an on-demand rule for the order and hands it to the browser; nothing is stored on the
     * order or on disk. The rule must be one of the token's on-demand rules.
     */
    public function generate(): void
    {
        $order = $this->authorizedOrder('sigixo_generate');
        self::sendFile($this->onDemandFile($order), $order);
    }

    /** @return array{content: string, contentType: string, fileName: string|null, jobId: string|null} */
    private function onDemandFile(\WC_Order $order): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is checked in authorizedOrder().
        $ruleId = is_string($_GET['rule_id'] ?? null) ? strtolower(sanitize_text_field(wp_unslash($_GET['rule_id']))) : '';
        $client = Settings::client(self::RENDER_TIMEOUT_SECONDS);
        // The format is checked first so that an arbitrary value never reaches the API, not even to list the rules.
        if ($client === null || !ApiClient::isGuid($ruleId)
            || !in_array($ruleId, array_column(self::onDemandRules(Settings::client(self::TIMEOUT_SECONDS)), 'ruleId'), true)) {
            wp_die(esc_html__('This on-demand document is not available.', 'sigixo-for-woocommerce'), '', ['response' => 400, 'back_link' => true]);
        }

        try {
            return $this->sync->render($order, $client, $ruleId);
        } catch (ApiException $error) {
            wp_die(esc_html($error->describe()), '', ['response' => 502, 'back_link' => true]);
        }
    }

    /**
     * @param array{content: string, contentType: string, fileName: string|null} $file
     */
    private static function sendFile(array $file, \WC_Order $order): never
    {
        $name = sanitize_file_name($file['fileName'] ?? __('document', 'sigixo-for-woocommerce') . '-' . $order->get_order_number());
        nocache_headers();
        header('Content-Type: ' . $file['contentType']);
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($file['content']));
        echo $file['content']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- it is the file, not HTML.
        exit;
    }

    /**
     * Sends the order now, or generates it again if its job no longer has a document, and returns to its screen.
     */
    public function send(): void
    {
        $order = $this->authorizedOrder('sigixo_send');
        $this->sync->submit($order);
        wp_safe_redirect($order->get_edit_order_url());
        exit;
    }

    /**
     * The display name of a job status.
     *
     * @param string $status The status as returned by the API.
     */
    public static function label(string $status): string
    {
        return match ($status) {
            'received' => __('Received', 'sigixo-for-woocommerce'),
            'queued' => __('Queued', 'sigixo-for-woocommerce'),
            'rendered' => __('Generated', 'sigixo-for-woocommerce'),
            'delivered' => __('Delivered', 'sigixo-for-woocommerce'),
            'partially_delivered' => __('Partially delivered', 'sigixo-for-woocommerce'),
            'rejected' => __('Rejected', 'sigixo-for-woocommerce'),
            'render_failed' => __('Generation failed', 'sigixo-for-woocommerce'),
            default => __('Unknown', 'sigixo-for-woocommerce'),
        };
    }

    private function url(string $action, \WC_Order $order, string $query = ''): string
    {
        return wp_nonce_url(admin_url('admin-post.php?action=' . $action . '&order_id=' . $order->get_id() . $query), $action . '_' . $order->get_id());
    }

    private function authorizedOrder(string $action): \WC_Order
    {
        $orderId = absint($_GET['order_id'] ?? 0);
        check_admin_referer($action . '_' . $orderId);
        if (!current_user_can('edit_shop_orders')) {
            wp_die(esc_html__('You are not allowed to view this order.', 'sigixo-for-woocommerce'), '', ['response' => 403]);
        }

        $order = wc_get_order($orderId);
        if (!$order instanceof \WC_Order) {
            wp_die(esc_html__('The order does not exist.', 'sigixo-for-woocommerce'), '', ['response' => 404]);
        }

        return $order;
    }
}
