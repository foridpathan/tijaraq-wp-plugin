/* global EcommConnectorOrders, jQuery */
(function ($) {
    'use strict';
    var cfg = window.EcommConnectorOrders || {};

    $(document).on('click', '.ecomm-connector-retry-order', function () {
        var $button = $(this).prop('disabled', true);
        $.post(cfg.ajaxUrl, { action: 'ecomm_connector_retry_order', nonce: cfg.nonce, order_id: $button.data('order-id') })
            .done(function (response) {
                $button.after($('<p class="description">').text(response && response.success ? cfg.i18n.queued : cfg.i18n.failed));
            })
            .fail(function () {
                $button.prop('disabled', false).after($('<p class="description">').text(cfg.i18n.failed));
            });
    });
}(jQuery));
