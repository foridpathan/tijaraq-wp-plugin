/* global TijaraqAddProducts, jQuery */
(function ($) {
    'use strict';
    var cfg = window.TijaraqAddProducts;
    var $root = $('#tijaraq-add-products');
    if (!cfg || !$root.length) {
        return;
    }

    var t = cfg.i18n;
    var $rows = $root.find('tbody');
    var $run = $root.find('.tijaraq-run');
    var $selected = $root.find('.tijaraq-add-selected');
    var $all = $root.find('.tijaraq-add-all');
    var $pageAll = $('#tijaraq-page-all');
    var state = { q: '', category: '', page: 1, pages: 1, total: 0, chosen: {}, running: false, asked: 0 };

    function text(message) {
        var values = Array.prototype.slice.call(arguments, 1);
        var next = 0;
        return message.replace(/%(?:(\d)\$)?s/g, function (match, position) {
            return String(values[position ? position - 1 : next++]);
        });
    }

    function call(method, action, data) {
        return $.ajax({ url: cfg.ajaxUrl, method: method, dataType: 'json', data: $.extend({ action: 'ecomm_connector_' + action, nonce: cfg.nonce }, data) }).then(function (response) {
            return response && response.success ? response.data : $.Deferred().reject(response);
        }, function (xhr) {
            return $.Deferred().reject(xhr.responseJSON);
        });
    }

    function why(response) {
        return (response && response.data && response.data.message) || t.error;
    }

    function chosen() {
        return Object.keys(state.chosen);
    }

    function buttons() {
        var count = chosen().length;
        $selected.text(text(t.addSelected, count)).prop('disabled', state.running || count === 0);
        $all.text(text(t.addAll, state.total)).prop('disabled', state.running || state.total === 0);
        var $boxes = $rows.find('input');
        $pageAll.prop('checked', $boxes.length > 0 && $boxes.filter(':checked').length === $boxes.length);
    }

    function message(content, isError) {
        $rows.empty().append($('<tr>').append($('<td colspan="6">').toggleClass('ecomm-connector-error', !!isError).text(content)));
    }

    function row(product, currency) {
        var price = product.price_from === null ? '–' : product.price_from + (product.price_to !== product.price_from ? ' – ' + product.price_to : '') + ' ' + currency;
        var $name = $('<td>').append($('<strong>').text(product.name));
        var about = [product.sku, product.variants > 1 ? text(t.variants, product.variants) : null].filter(Boolean).join(' · ');
        if (about) {
            $name.append($('<div class="description">').text(about));
        }
        if (product.similar) {
            $name.append($('<div class="tijaraq-similar">').text(text(t.similar, product.similar)));
        }
        return $('<tr>').append(
            $('<th scope="row" class="check-column">').append($('<input type="checkbox">').val(product.product_id).prop('checked', !!state.chosen[product.product_id]).attr('aria-label', text(t.select, product.name))),
            $('<td class="tijaraq-photo">').append(product.image_url && /^https?:/i.test(product.image_url) ? $('<img alt="" loading="lazy">').attr('src', product.image_url) : ''),
            $name,
            $('<td>').text(product.category || '–'),
            $('<td class="tijaraq-number">').text(price),
            $('<td class="tijaraq-number">').text(product.stock === null ? '–' : product.stock)
        );
    }

    function load() {
        var asked = ++state.asked;
        message(t.loading);
        call('GET', 'offers', { q: state.q, category: state.category, paged: state.page }).then(function (answer) {
            // A slow answer to an earlier question.
            if (asked !== state.asked) {
                return;
            }
            state.total = answer.total;
            state.pages = Math.max(1, Math.ceil(answer.total / answer.per_page));
            if (state.page > state.pages) {
                state.page = state.pages;
                load();
                return;
            }
            if (answer.data.length) {
                $rows.empty().append(answer.data.map(function (product) {
                    return row(product, answer.currency);
                }));
            } else {
                message(t.empty);
            }
            var $category = $('#tijaraq-category').empty().append($('<option value="">').text(t.allCategories));
            answer.categories.forEach(function (category) {
                $category.append($('<option>').val(category.uuid).text(category.name));
            });
            $category.val(state.category);
            $root.find('.tijaraq-pages').toggle(state.pages > 1).find('span').text(text(t.page, state.page, state.pages));
            $root.find('.tijaraq-previous').prop('disabled', state.page <= 1);
            $root.find('.tijaraq-next').prop('disabled', state.page >= state.pages);
            buttons();
        }, function (response) {
            if (asked === state.asked) {
                state.total = 0;
                $root.find('.tijaraq-pages').hide();
                message(why(response), true);
                buttons();
            }
        });
    }

    function button(label, action) {
        return $('<button type="button" class="button">').text(label).on('click', function () {
            $(this).prop('disabled', true);
            call('POST', action, {}).then(show, function (response) {
                window.alert(why(response));
                poll();
            });
        });
    }

    function show(run) {
        var was = state.running;
        state.running = !!run && run.state === 'running';
        $run.empty().prop('hidden', !run);
        if (run) {
            var finished = run.done + run.failed;
            var line = run.state === 'running' ? text(t.running, finished, run.total) : run.state === 'finished' ? text(t.finished, run.done, run.failed) : text(t.stopped, run.left);
            $run.append($('<p>').append($('<strong>').text(line)));
            if (run.state === 'running') {
                $run.append($('<progress>').attr({ max: run.total, value: finished, 'aria-label': line }));
            }
            if (run.error) {
                $run.append($('<p class="ecomm-connector-error">').text(run.error));
            }
            if (run.problems.length) {
                $run.append($('<ul>').append(run.problems.map(function (problem) {
                    var $item = $('<li>').append($('<strong>').text(problem.name || '#' + problem.id), document.createTextNode(': ' + problem.message + ' '));
                    return problem.url ? $item.append($('<a>').attr('href', problem.url).text(t.open)) : $item;
                })));
            }
            if (run.state === 'running') {
                $run.append(button(t.stop, 'add_stop'));
            } else if (run.state === 'stopped') {
                $run.append(button(t['continue'], 'add_again'));
            } else if (run.problems.length) {
                $run.append(button(t.again, 'add_again'));
            }
        }
        buttons();
        if (state.running) {
            window.clearTimeout(state.timer);
            state.timer = window.setTimeout(poll, 3000);
        } else if (was) {
            load();
        }
    }

    function poll() {
        call('GET', 'add_status', {}).then(show, function () {
            window.clearTimeout(state.timer);
            state.timer = window.setTimeout(poll, 10000);
        });
    }

    function start(data) {
        state.running = true;
        buttons();
        data.publish = $root.find('[name="tijaraq-publish"]:checked').val() === '1' ? 1 : '';
        call('POST', 'add_start', data).then(function (run) {
            state.chosen = {};
            $rows.find('input').prop('checked', false);
            show(run);
            $run[0].scrollIntoView({ block: 'nearest' });
        }, function (response) {
            state.running = false;
            buttons();
            window.alert(why(response));
        });
    }

    $root.on('submit', '.tijaraq-filter', function (event) {
        event.preventDefault();
        state.q = $('#tijaraq-q').val().trim();
        state.category = $('#tijaraq-category').val();
        state.page = 1;
        load();
    });
    $root.on('change', '#tijaraq-category', function () {
        $root.find('.tijaraq-filter').trigger('submit');
    });
    $root.on('click', '.tijaraq-previous, .tijaraq-next', function () {
        state.page += $(this).hasClass('tijaraq-next') ? 1 : -1;
        load();
    });
    $rows.on('change', 'input', function () {
        if (this.checked) {
            state.chosen[this.value] = true;
        } else {
            delete state.chosen[this.value];
        }
        buttons();
    });
    // WordPress has its own script for this box, which does not tell us about each row.
    $pageAll.on('click', function (event) {
        event.stopPropagation();
        var checked = this.checked;
        $rows.find('input').each(function () {
            $(this).prop('checked', checked).trigger('change');
        });
    });
    $selected.on('click', function () {
        start({ ids: chosen().join(',') });
    });
    $all.on('click', function () {
        if (window.confirm(text(t.confirmAll, state.total))) {
            start({ all: 1, q: state.q, category: state.category });
        }
    });

    // Tijaraq links here with the name of a product.
    state.q = new URLSearchParams(window.location.search).get('q') || '';
    $('#tijaraq-q').val(state.q);
    buttons();
    load();
    poll();
}(jQuery));
