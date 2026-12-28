/* global EcommConnectorAdmin, jQuery */
(function ($) {
    'use strict';
    var cfg = window.EcommConnectorAdmin || {};

    $(document).on('click', '.ecomm-connector-retry-event', function () {
        var $button = $(this).prop('disabled', true);
        $.post(cfg.ajaxUrl, { action: 'ecomm_connector_retry_event', nonce: cfg.nonce, event_id: $button.data('event-id') })
            .done(function (response) {
                $button.replaceWith($('<span class="description">').text(response && response.success ? cfg.i18n.queued : cfg.i18n.failed));
            })
            .fail(function () {
                $button.prop('disabled', false).after($('<span class="description">').text(' ' + cfg.i18n.failed));
            });
    });
}(jQuery));
