define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    return function (config, element) {
        var root = $(element), panel = root.find('#kk-panel'), launch = root.find('.kk-launch'),
            body = root.find('.kk-body'), status = root.find('.kk-status'), thread = root.find('.kk-thread'),
            plans = root.find('[data-pane="plans"]'), health = root.find('[data-pane="report"]'),
            question = root.find('.kk-question'), ticket = '', opened = false, busy = false, questionRevision = 0;

        function line(container, value, style) {
            return $('<p>').addClass(style || '').text(String(value)).appendTo(container);
        }

        function button(container, label, handler, primary) {
            return $('<button type="button">').text(label).toggleClass('kk-primary', !!primary)
                .on('click', handler).appendTo(container);
        }

        function card(container, label) {
            var box = $('<div class="kk-card">').appendTo(container);

            $('<strong>').text(label).appendTo(box);
            return box;
        }

        function link(container, url, title) {
            if (url && /^https:\/\/(?:docs\.)?kramkit\.com\//.test(url)) {
                $('<a target="_blank" rel="noopener noreferrer">').attr('href', url).text(title).appendTo(container);
            }
        }

        function request(action, values, success, silent) {
            if (busy && !silent) {
                return;
            }
            if (!silent) {
                busy = true;
                root.find('.kk-product').prop('disabled', true);
                status.text($t('Working…'));
                panel.attr('aria-busy', 'true');
            }
            $.ajax({
                url: config.url,
                type: 'POST',
                dataType: 'json',
                timeout: 40000,
                data: {
                    form_key: window.FORM_KEY,
                    payload: JSON.stringify($.extend({}, values, {action: action, token: config.token}))
                }
            }).always(function () {
                if (!silent) {
                    busy = false;
                    root.find('.kk-product').prop('disabled', false);
                    panel.removeAttr('aria-busy');
                    status.empty();
                }
            }).done(function (response) {
                if (response && response.data) {
                    success(response.data);
                } else if (!silent) {
                    status.text((response && response.error) || $t('Reload this Admin page and try again.'));
                }
            }).fail(function () {
                if (!silent) {
                    status.text($t('No confirmed response. Check the current state before retrying.'));
                }
            });
        }

        function sources(container, items) {
            $.each(items || [], function (index, entry) {
                var box = card(container, entry.title);

                line(box, entry.text);
                link(box, entry.url, entry.kind === 'product' ? $t('View product and installation') : $t('Read more'));
            });
        }

        function value(state, inherited) {
            var label = typeof state === 'boolean' ? (state ? $t('On') : $t('Off')) : String(state);

            return inherited ? label + ' ' + $t('(inherited)') : label;
        }

        function plan(container, record) {
            var labels = {pending: $t('Review changes'), applied: $t('Applied'), rolled_back: $t('Restored')},
                box = card(container, labels[record.status] + ' · ' + record.module + ' · ' + config.scope);

            $.each(record.changes, function (index, change) {
                line(box, change.label + ' · ' + $t('Before') + ' ' + value(change.before, change.before_inherited) +
                    ' · ' + $t('After') + ' ' + value(change.after, change.after_inherited));
            });
            if (record.refresh_pending) {
                line(box, $t('Saved. Cache refresh is incomplete. Retry the refresh before continuing.'), 'kk-error');
            }
            if (record.status === 'pending' || record.status === 'applied' || record.refresh_pending) {
                var undo = record.status === 'applied' && !record.refresh_pending ||
                        record.status === 'rolled_back',
                    label = undo ? $t('Undo this plan') : $t('Apply all changes');

                if (record.status === 'pending') {
                    line(box, $t('Valid until') + ' ' + new Date(record.expires_at * 1000).toLocaleTimeString(), 'kk-note');
                }
                button(box, record.refresh_pending ? $t('Retry refresh') : label, function () {
                    request(undo ? 'rollback' : 'apply', {id: record.id}, function (result) {
                        var message = $t('Reload the Admin form before editing it to see the saved values.');

                        box.remove();
                        plan(container, result.plan);
                        line(container, message, 'kk-note');
                        body.scrollTop(body[0].scrollHeight);
                        if (container.closest('[data-pane="plans"]').length) {
                            request('open', {}, function (data) {
                                var refreshed = settings(data);

                                plan(refreshed, result.plan);
                                line(refreshed, message, 'kk-note');
                                body.scrollTop(body[0].scrollHeight);
                            });
                        }
                    });
                }, true).toggleClass('kk-pending-apply', record.status === 'pending');
            }
        }

        function showResult(container, result, isAsk) {
            if (isAsk && result.decision === 'clarify') {
                var prompt = card(container, $t('Clarification needed'));

                line(prompt, result.answer || $t('Add more details and send your reply to the AI.'));
                if (!panel.prop('hidden')) {
                    question.trigger('focus');
                }
            } else if (result.answer) {
                line(container, result.answer);
            }
            if (result.plan && (!isAsk || result.decision === 'propose')) {
                plan(container, result.plan);
            }
            sources(container, result.items);
        }

        function chooseProduct(data) {
            var label = $('<label>').text($t('Configure a product')).appendTo(plans),
                select = $('<select class="kk-product">').appendTo(label),
                selected = data.products[data.module] ? data.module : '';

            if (!selected) {
                $('<option disabled>').val('').text($t('Choose an installed product')).appendTo(select);
            }
            $.each(data.products, function (id, name) {
                $('<option>').val(id).text(name).appendTo(select);
            });
            select.val(selected).on('change', function () {
                var target = select.val();

                // Keep the old product visible unless the server accepts the switch.
                select.val(selected);
                request('select', {module: target}, function (next) {
                    config.token = next.token;
                    config.module = next.module;
                    thread.empty();
                    question.val('');
                    root.find('.kk-draft').empty();
                    settings(next);
                    body.scrollTop(0);
                    root.find('.kk-product').trigger('focus');
                });
            });
        }

        function settings(data) {
            var fields = $('<div>'), output = $('<div>'), count = 0,
                name = data.products[data.module] || data.module || 'Magento',
                version = data.version ? ' · ' + data.version : '';

            root.find('header small').text(name + version + ' · ' + config.scope);
            root.find('[data-tab="plans"]').prop('hidden', !Object.keys(data.products).length);
            plans.empty();
            if (Object.keys(data.products).length) {
                chooseProduct(data);
            }
            if (!Object.keys(data.fields).length) {
                line(plans, $t('Only products with permitted settings at the current scope are listed.'), 'kk-note');
                return output.appendTo(plans);
            }
            if (data.suggest) {
                button(plans, $t('Suggest settings locally'), function () {
                    request('suggest', {}, function (result) {
                        showResult(output.empty(), result);
                    });
                }, true);
            }
            button(plans, $t('Recent plans'), function () {
                request('history', {}, function (result) {
                    output.empty();
                    if (!result.plans.length) {
                        line(output, $t('No recent plans for this scope.'));
                    }
                    $.each(result.plans, function (index, record) {
                        plan(output, record);
                    });
                });
            });
            fields.appendTo(plans);
            $.each(data.fields, function (key, info) {
                var schema = data.schema[key], row = $('<label>').appendTo(fields);

                if (typeof info.value === 'boolean' && info.writable && schema) {
                    $('<input type="checkbox">').attr('data-field', key).prop('checked', info.value).appendTo(row);
                    count++;
                }
                $('<span>').text(((schema && schema.title) || key) + ' · ' + value(info.value, info.inherited)).appendTo(row);
            });
            if (count) {
                button(plans, $t('Review selection'), function () {
                    var changes = {};

                    fields.find('input').each(function () {
                        var field = $(this).attr('data-field');

                        if (data.fields[field].value !== this.checked) {
                            changes[field] = this.checked;
                        }
                    });
                    if (!Object.keys(changes).length) {
                        status.text($t('Select a setting to change.'));
                        return;
                    }
                    request('preview', {changes: changes}, function (result) {
                        showResult(output.empty(), result);
                    });
                });
            }
            return output.appendTo(plans);
        }

        function diagnostics(data) {
            health.empty();
            line(health, $t('Last successful cron job (UTC)') + ' · ' + (data.last_success_utc || $t('Unknown')));
            $.each(data.guidance || [], function (i, item) {
                var box = card(health, item.priority);

                line(box, item.evidence);
                line(box, item.next);
            });
            $.each([['indexes', 'index', $t('Indexes')], ['caches', 'cache', $t('Caches')]], function (i, group) {
                var box = card(health, group[2]);

                $.each(data[group[0]], function (id, state) {
                    var target = group[1] + '/' + id;

                    line(box, id + ' · ' + (group[0] === 'caches'
                        ? ({disabled: $t('Disabled'), invalidated: $t('Invalidated'), enabled: $t('Enabled')}[state] || state)
                        : state));
                    if (data.actions.indexOf(target) !== -1) {
                        button(box, group[1] === 'index' ? $t('Review reindex') : $t('Review cache clean'), function () {
                            request('maintenance', {id: target}, function (review) {
                                var confirmation = card(health, $t('Confirm maintenance'));

                                line(confirmation, review.description);
                                button(confirmation, $t('Confirm'), function () {
                                    request('execute', {id: review.review}, function (result) {
                                        line(health.empty(), result.answer);
                                    });
                                }, true);
                                body.scrollTop(body[0].scrollHeight);
                            });
                        });
                    }
                });
            });
        }

        function newTicket(id) {
            ticket = id || '';
            root.find('.kk-share-need').prop('checked', false);
            root.find('.kk-new').prop('hidden', !!ticket);
            root.find('.kk-case,.kk-draft').empty();
            root.find('.kk-subject,.kk-body-text').val('');
        }

        function tickets(data) {
            var list = root.find('.kk-tickets').empty();

            button(list, $t('New ticket'), function () {
                newTicket();
            });
            $.each(data.tickets, function (index, row) {
                button(list, (row.unread ? '● ' : '') + row.subject, function () {
                    request('read', {id: row.id}, function (result) {
                        newTicket(result.id);
                        var box = card(root.find('.kk-case'), result.subject);

                        $.each(result.messages, function (i, message) {
                            line(box, message.author + ' · ' + message.body);
                        });
                        link(box, result.url, $t('View ticket on KramKit'));
                    });
                });
            });
        }

        function draft() {
            request('draft', {
                type: root.find('.kk-type').val(), subject: root.find('.kk-subject').val(),
                share_need: !ticket && root.find('.kk-type').val() === 'feature_request' &&
                    root.find('.kk-share-need').prop('checked') === true,
                body: root.find('.kk-body-text').val(), id: ticket
            }, function (data) {
                var output = root.find('.kk-draft').empty(), box = card(output, $t('Share with KramKit support')),
                    preview = data.preview;

                line(box, preview.id || root.find('.kk-type option:selected').text() + ' · ' + preview.subject);
                line(box, preview.body);
                if (preview.share_need) {
                    line(box, $t('Also count this feature request for the selected product.'));
                }
                if (preview.context) {
                    line(box, [preview.context.module, preview.context.version, 'Magento ' + preview.context.magento].join(' '));
                }
                sources(box, data.items);
                button(box, $t('Send this message'), function () {
                    request('send', {id: data.review}, function (result) {
                        newTicket();
                        line(output, $t('Message accepted for ticket') + ' ' + result.id);
                    });
                }, true);
                body.scrollTop(body[0].scrollHeight);
            });
        }

        function tab(name) {
            if (busy) {
                return;
            }
            root.find('[data-tab]').attr('aria-pressed', 'false').filter('[data-tab="' + name + '"]').attr('aria-pressed', 'true');
            root.find('[data-pane]').prop('hidden', true).filter('[data-pane="' + name + '"]').prop('hidden', false);
            root.find('footer').prop('hidden', name !== 'chat');
            status.empty();
            body.scrollTop(0);
            if (name === 'plans') {
                request('open', {}, settings);
            } else if (name === 'report') {
                request('report', {}, diagnostics);
            } else if (name === 'support') {
                request('list', {}, tickets);
            }
        }

        function close() {
            panel.prop('hidden', true);
            launch.prop('hidden', false).attr('aria-expanded', 'false').trigger('focus');
        }

        launch.prop('disabled', false).on('click', function () {
            launch.prop('hidden', true).attr('aria-expanded', 'true');
            panel.prop('hidden', false);
            root.find('.kk-close').trigger('focus');
            if (!opened) {
                tab('chat');
                request('open', {}, function (data) {
                    settings(data);
                    opened = true;
                    if (data.recommendations) {
                        button(thread, $t('See a local product suggestion'), function () {
                            request('recommend', {}, function (result) {
                                if (result.offer) {
                                    var box = card(thread, result.offer.title);

                                    line(box, result.offer.text);
                                    line(box, result.offer.reason);
                                    line(box, $t('Suggested for your selected product') + ' · ' + result.offer.context, 'kk-note');
                                } else {
                                    line(thread, $t('No local suggestion is available right now.'));
                                }
                            });
                        });
                    }
                    if (Object.keys(data.products).length) {
                        button(thread, $t('Review local suggestions'), function () {
                            tab('plans');
                        });
                    }
                });
            }
        });
        root.find('.kk-close').on('click', close);
        panel.on('keydown', function (event) {
            if (event.key === 'Escape') {
                close();
            }
        });
        root.find('[data-tab]').on('click', function () {
            tab($(this).attr('data-tab'));
        });
        root.find('.kk-type').on('change', function () {
            root.find('.kk-count-feature').prop('hidden', this.value !== 'feature_request');
            root.find('.kk-share-need').prop('checked', false);
        });
        root.find('.kk-type,.kk-subject,.kk-body-text,.kk-share-need').on('input change', function () {
            root.find('.kk-draft').empty();
        });
        question.on('input', function () {
            questionRevision++;
        });
        root.find('[data-do]').on('click', function () {
            var op = $(this).attr('data-do'), text = question.val().trim(), revision = questionRevision;

            if (busy) {
                return;
            }

            if (op === 'draft') {
                draft();
            } else if (op === 'sync') {
                request(op, {}, function (data) {
                    status.text(data.status === 'updated' || data.status === 'unchanged' ?
                        $t('Catalog version') + ' ' + data.version : $t('Catalog refresh unavailable. Local content was kept.'));
                });
            } else if (text) {
                if (op === 'ask') {
                    thread.find('.kk-pending-apply').remove();
                }
                request(op, {question: text}, function (result) {
                    line(thread, text, 'kk-bubble');
                    if (op === 'search' && !result.items.length) {
                        line(thread, $t('No matching local information. Try a product name or open a support ticket.'));
                    }
                    if (questionRevision === revision) {
                        question.val('');
                    }
                    showResult(thread, result, op === 'ask');
                    body.scrollTop(body[0].scrollHeight);
                });
            } else {
                question.trigger('focus');
            }
        });
        if (config.notify) {
            request('unread', {}, function (result) {
                root.find('.kk-unread').text(result.unread).prop('hidden', !result.unread);
            }, true);
        }
    };
});
