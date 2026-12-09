<?php

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('woocommerce_sigixo_settings');
delete_transient('sigixo_on_demand_rules');
delete_transient('sigixo_api_down');
