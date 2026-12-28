/* global EcommConnectorMapping, jQuery */
/**
 * TijaraQ mapping boxes (product side box + one per variation row).
 * State comes live from TijaraQ via admin-ajax; every string comes from
 * EcommConnectorMapping.i18n (translatable in PHP).
 */
(function ($) {
    'use strict';

    var cfg = window.EcommConnectorMapping || {};
    var i18n = cfg.i18n || {};
    var rows = null;

    function ajax(action, params, method) {
        return $.ajax({
            url: cfg.ajaxUrl,
            method: method || 'GET',
            data: $.extend({ action: 'ecomm_connector_' + action, nonce: cfg.nonce }, params || {}),
            dataType: 'json'
        }).then(function (response) {
            if (!response || !response.success) {
                return $.Deferred().reject(response && response.data && response.data.message).promise();
            }
            return response.data;
        }, function (xhr) {
            var message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
            return $.Deferred().reject(message).promise();
        });
    }

    function el(tag, attrs, text) {
        var $node = $('<' + tag + '>');
        if (attrs) { $node.attr(attrs); }
        if (text !== undefined) { $node.text(text); }
        return $node;
    }

    function label(item) {
        return item ? item.name + (item.variant_label ? ' - ' + item.variant_label : '') : '';
    }

    function format(template) {
        var args = Array.prototype.slice.call(arguments, 1);
        var index = 0;
        return String(template).replace(/%(\d+\$)?s/g, function (match, position) {
            var value = position ? args[parseInt(position, 10) - 1] : args[index++];
            return value === undefined || value === null ? '' : String(value);
        }).replace('%%', '%');
    }

    function rowFor($box) {
        var variationId = String($box.data('variation-id') || '');
        return (rows || []).filter(function (row) {
            return String(row.external_variant_id || '') === variationId;
        })[0] || null;
    }

    function showError($box, message) {
        $box.find('.ecomm-connector-error').remove();
        $box.append(el('p', { 'class': 'ecomm-connector-error' }, message || i18n.failed));
    }

    function reloadAll() {
        return ajax('mapping_state', { product_id: cfg.productId }).then(function (data) {
            rows = data || [];
            $('.ecomm-connector-mapping-box').each(function () { render($(this)); });
        }, function () {
            $('.ecomm-connector-mapping-box').each(function () {
                $(this).empty().append(el('p', { 'class': 'description' }, i18n.loadError));
            });
        });
    }

    function act($box, promise) {
        $box.find('button').prop('disabled', true);
        promise.then(reloadAll, function (message) {
            $box.find('button').prop('disabled', false);
            showError($box, message);
        });
    }

    function render($box) {
        var row = rowFor($box);
        var status = row ? row.status : 'unmapped';
        if (status === 'pending' || status === 'channel_deleted') { status = 'unmapped'; }

        $box.empty();
        $box.append(el('span', { 'class': 'ecomm-connector-badge is-' + status }, i18n[status] || status));

        if (status === 'mapped' && row.mapped) {
            $box.append(el('p').append(el('strong', null, label(row.mapped))).append(el('br')).append(el('span', { 'class': 'description' }, 'SKU ' + (row.mapped.sku || '-'))));
            $box.append(el('button', { type: 'button', 'class': 'button-link-delete' }, i18n.unmap).on('click', function () {
                act($box, ajax('mapping_action', { mapping_id: row.id, op: 'unmap' }, 'POST'));
            }));
            return;
        }

        if (status === 'suggested' && row.suggested) {
            $box.append(el('p').append(el('strong', null, label(row.suggested))).append(' ').append(el('span', { 'class': 'description' }, format(i18n.matchScore, Math.round((row.match_score || 0) * 100)))));
            $box.append(el('button', { type: 'button', 'class': 'button button-primary' }, i18n.confirm).on('click', function () {
                act($box, ajax('mapping_action', { mapping_id: row.id, op: 'confirm' }, 'POST'));
            }));
            $box.append(' ');
            $box.append(el('button', { type: 'button', 'class': 'button' }, i18n.reject).on('click', function () {
                act($box, ajax('mapping_action', { mapping_id: row.id, op: 'reject' }, 'POST'));
            }));
            return;
        }

        renderSearch($box, row);
    }

    function renderSearch($box, row) {
        var $input = el('input', { type: 'search', 'class': 'widefat', placeholder: i18n.searchPlaceholder });
        var $results = el('div', { 'class': 'ecomm-connector-search-results' });
        var timer = null;

        $box.append($input).append($results);
        if (row && row.status !== 'ignored') {
            $box.append(el('button', { type: 'button', 'class': 'button-link' }, i18n.ignore).on('click', function () {
                act($box, ajax('mapping_action', { mapping_id: row.id, op: 'ignore' }, 'POST'));
            }));
        }

        function search(query) {
            if (query.length < 2) { $results.empty(); return; }
            $results.empty().append(el('p', { 'class': 'description' }, i18n.searching));
            ajax('search_products', { q: query }).then(function (items) {
                $results.empty();
                if (!items || !items.length) {
                    $results.append(el('p', { 'class': 'description' }, i18n.noResults));
                    return;
                }
                items.slice(0, 8).forEach(function (item) {
                    var $item = el('div', { 'class': 'ecomm-connector-result' });
                    $item.append(el('div').append(el('strong', null, label(item))).append(el('br')).append(el('span', { 'class': 'description' }, format(i18n.itemMeta, item.sku || '-', item.available))));
                    $item.append(el('button', { type: 'button', 'class': 'button button-small' }, i18n.map).on('click', function () {
                        act($box, ajax('map_product', {
                            product_id: $box.data('product-id'),
                            variation_id: $box.data('variation-id') || '',
                            tijaraq_product_id: item.product_id,
                            tijaraq_variant_id: item.variant_id || ''
                        }, 'POST'));
                    }));
                    $results.append($item);
                });
            }, function (message) {
                $results.empty();
                showError($box, message);
            });
        }

        $input.on('input', function () {
            var query = $.trim($input.val());
            window.clearTimeout(timer);
            timer = window.setTimeout(function () { search(query); }, 300);
        });

        var initial = String($box.data('sku') || '');
        if (initial) {
            $input.val(initial);
            search(initial);
        }
    }

    $(function () {
        if (!cfg.connected || !cfg.productId) { return; }
        reloadAll();
        // Variation rows are loaded by AJAX after the page.
        $('#woocommerce-product-data').on('woocommerce_variations_loaded', function () {
            if (rows) {
                $('.ecomm-connector-mapping-box').each(function () { render($(this)); });
            } else {
                reloadAll();
            }
        });
    });
}(jQuery));
