(function($) {
    $(function() {

        // Refresh
        LHR.refresh = function() {
            $('.lhr-refresh').text('Refreshing...').attr('disabled', 'disabled');

            // Ignore responses that arrive after a newer request was sent
            var requestId = LHR.requestId = (LHR.requestId || 0) + 1;

            $.post(ajaxurl, {
                'action': 'lhr_query',
                '_wpnonce': LHR.nonce,
                'data': LHR.query_args
            }, function(data) {
                if (requestId !== LHR.requestId) {
                    return;
                }

                LHR.response = data;
                LHR.query_args.page = 1;

                var html = '';
                $.each(data.rows, function(idx, row) {
                    var runtime = parseFloat(row.runtime);
                    var css_class = (runtime > 1) ? ' warn' : '';
                    css_class = (runtime > 2) ? ' error' : css_class;
                    
                    
                    var tr = $('<tr>');
                    var label = row.url ? row.url : (row.message || '-');
                    var urlTd = $('<td class="field-url">').append(
                        $('<div>').append(
                            $('<a href="javascript:;">').attr('data-id', idx).text(label)
                        )
                    );
                    if (row.level && 'info' !== row.level) {
                        tr.addClass('lhr-level-' + row.level);
                    }
                    tr.append(urlTd);
                    tr.append($('<td class="field-status-code">').text(row.status_code));
                    tr.append($('<td class="field-source">').text(row.source || 'http'));
                    tr.append($('<td class="field-caller">').attr('title', row.page || '').text($.grep([row.caller, row.context], Boolean).join(' · ')));
                    var actionTd = $('<td class="field-rule">');
                    if (row.rule_action) {
                        $.each(row.rule_action.split(','), function(i, action) {
                            actionTd.append($('<span class="lhr-badge">').addClass('lhr-badge-' + action.replace(/[^a-z-]/g, '-')).text(action));
                        });
                        if (row.rule_id) {
                            actionTd.append($('<div class="lhr-rule-id">').text(row.rule_id));
                        }
                    }
                    tr.append(actionTd);
                    tr.append($('<td class="field-runtime">').addClass(css_class).text(row.runtime));
                    tr.append(LHR.formatDateCell($('<td class="field-date">'), row.date_timestamp));
                    
                    html += tr.prop('outerHTML');
                });
                if ('' === html && LHR.query_args.search) {
                    html = $('<tr class="lhr-no-results">').append(
                        $('<td colspan="8">').text('No requests match "' + LHR.query_args.search + '"')
                    ).prop('outerHTML');
                }
                $('.lhr-listing tbody').html(html);
                $('.lhr-pager').html(data.pager);
                $('.lhr-count').text(LHR.countText(data));
                $('.lhr-refresh').text('Refresh').removeAttr('disabled');
            }, 'json');
        }

        // Format timestamp to "X time ago" format
        LHR.formatTimeSince = function(timestamp) {
            var now = Math.floor(Date.now() / 1000);
            var diff = now - timestamp;
            diff = (diff < 1) ? 1 : diff;
            
            var tokens = {
                31536000: 'year',
                2592000: 'month',
                604800: 'week',
                86400: 'day',
                3600: 'hour',
                60: 'minute',
                1: 'second'
            };

            var matchedUnit = 1;
            for (var unit in tokens) {
              var unitSeconds = parseInt(unit);
              if (diff < unitSeconds) continue;
              if (unitSeconds > matchedUnit) matchedUnit = unitSeconds;
            }

            var numberOfUnits = Math.floor(diff / matchedUnit);
            return numberOfUnits + ' ' + tokens[matchedUnit] + (numberOfUnits > 1 ? 's' : '');
        }

        // Clear
        LHR.clear = function() {
            $('.lhr-clear').text('Clearing...').attr('disabled', 'disabled');

            $.post(ajaxurl, {
                'action': 'lhr_clear',
                '_wpnonce': LHR.nonce
            }, function(data) {
                $('.lhr-listing tbody').html('');
                $('.lhr-count').text('');
                $('.lhr-clear').text('Clear log').removeAttr('disabled');
            }, 'json');
        }

        // Screen Options preferences, kept in this browser (localStorage).
        // Falls back to memory for the page view if storage is unavailable.
        LHR.prefs = {
            key: 'lhr_screen_prefs',
            values: null,
            load: function() {
                if (null === this.values) {
                    try {
                        this.values = JSON.parse(window.localStorage.getItem(this.key)) || {};
                    } catch (e) {
                        this.values = {};
                    }
                }
                return this.values;
            },
            get: function(name, fallback) {
                var value = this.load()[name];
                return (undefined === value) ? fallback : value;
            },
            set: function(name, value) {
                this.load()[name] = value;
                try {
                    window.localStorage.setItem(this.key, JSON.stringify(this.values));
                } catch (e) {}
            }
        };

        // Date cell in the local timezone: relative time with the exact date
        // on hover, or the reverse when the "exact dates" option is on
        LHR.formatDateCell = function($td, timestamp) {
            var relative = LHR.formatTimeSince(timestamp);
            var exact = new Date(timestamp * 1000).toLocaleString();
            var showExact = !!LHR.prefs.get('exactDates', false);

            return $td.attr('data-timestamp', timestamp)
                .attr('title', showExact ? relative : exact)
                .text(showExact ? exact : relative);
        }

        // Apply a changed preference: dates re-render in place, page size reloads
        LHR.applyPrefs = function(name) {
            if ('perPage' === name) {
                var perPage = LHR.prefs.get('perPage', 50);
                if (perPage !== LHR.query_args.per_page) {
                    LHR.query_args.per_page = perPage;
                    LHR.query_args.page = 1;
                    LHR.refresh();
                }
                return;
            }
            $('.lhr-listing .field-date').each(function() {
                LHR.formatDateCell($(this), parseInt($(this).attr('data-timestamp'), 10));
            });
        }

        // A Screen Options control's value: checkboxes are booleans, number
        // fields are whole numbers kept within their min/max
        LHR.prefValue = function($input) {
            if ($input.is(':checkbox')) {
                return $input.is(':checked');
            }
            var value = parseInt($input.val(), 10);
            if (isNaN(value)) {
                value = parseInt($input.attr('data-default'), 10);
            }
            return Math.min(parseInt($input.attr('max'), 10), Math.max(parseInt($input.attr('min'), 10), value));
        }

        // Any Screen Options input with data-lhr-pref is a browser preference
        $('[data-lhr-pref]').each(function() {
            var $input = $(this);
            var value = LHR.prefs.get($input.attr('data-lhr-pref'));
            if ($input.is(':checkbox')) {
                $input.prop('checked', !!value);
            }
            else if (undefined !== value) {
                $input.val(value);
            }
        });
        LHR.query_args.per_page = LHR.prefs.get('perPage', 50);

        $(document).on('change', '[data-lhr-pref]', function() {
            var $input = $(this);
            var value = LHR.prefValue($input);
            if (!$input.is(':checkbox')) {
                $input.val(value); // show the value actually used
            }
            LHR.prefs.set($input.attr('data-lhr-pref'), value);
            LHR.applyPrefs($input.attr('data-lhr-pref'));
        });

        // Enter applies the field here instead of submitting WordPress's
        // Screen Options form (which would reload the page)
        $(document).on('keydown', 'input[data-lhr-pref]:not(:checkbox)', function(e) {
            if (13 === e.keyCode) {
                e.preventDefault();
                $(this).trigger('change');
            }
        });

        LHR.show_details = function(action) {
            var id = LHR.active_id;

            if ('next' == action && id < LHR.response.rows.length - 1) {
                id = id + 1;
            }
            else if ('prev' == action && id > 0) {
                id = id - 1;
            }

            LHR.active_id = id;

            var data = LHR.response.rows[id];
            $('.http-url').text(data.url || data.message || '');
            var $ctx = $('.http-context').empty();
            $.each(['source', 'level', 'method', 'caller', 'context', 'page', 'rule_id', 'rule_action', 'message'], function(i, key) {
                if (data[key]) {
                    $ctx.append($('<dt>').text(key.replace('_', ' '))).append($('<dd>').text(data[key]));
                }
            });
            if (data.meta) {
                $ctx.append($('<dt>').text('meta')).append($('<dd>').append($('<code>').text(data.meta)));
            }
            $('.http-request-id').text(id);
            $('.http-request-args').text(data.request_args ? JSON.stringify(JSON.parse(data.request_args), null, 2) : '-');
            $('.http-response').text(data.response ? JSON.stringify(JSON.parse(data.response), null, 2) : '-');
            $('.http-response-headers').text(data.response_headers ? JSON.stringify(JSON.parse(data.response_headers), null, 2) : '-');
            $('.media-modal').addClass('open');
            $('.media-modal-backdrop').addClass('open');  
        }

        // Result count: "12 matches" or "51–100 of 123 requests"
        LHR.countText = function(data) {
            var total = parseInt(data.total, 10) || 0;
            if (!total) {
                return '';
            }
            var noun = LHR.query_args.search
                ? (1 === total ? 'match' : 'matches')
                : (1 === total ? 'request' : 'requests');
            var first = (data.page - 1) * data.per_page + 1;
            var last = Math.min(total, data.page * data.per_page);

            if (1 === first && last === total) {
                return total + ' ' + noun;
            }
            return first + '–' + last + ' of ' + total + ' ' + noun;
        }

        // Search
        var searchTimer;
        LHR.search = function(query) {
            clearTimeout(searchTimer);
            query = $.trim(query);
            if (query === LHR.query_args.search) {
                return;
            }
            LHR.query_args.search = query;
            LHR.query_args.page = 1;
            LHR.syncUrl();
            LHR.refresh();
        }

        // Keep the search in the page address (?s=...) so it can be shared
        LHR.syncUrl = function() {
            if (!window.URL || !window.history || !window.history.replaceState) {
                return;
            }
            var url = new URL(window.location.href);
            if (LHR.query_args.search) {
                url.searchParams.set('s', LHR.query_args.search);
            }
            else {
                url.searchParams.delete('s');
            }
            window.history.replaceState(null, '', url.toString());
        }

        $(document).on('input', '.lhr-search', function() {
            var query = $(this).val();
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function() {
                LHR.search(query);
            }, 400);
        });

        $(document).on('keydown', '.lhr-search', function(e) {
            if (13 === e.keyCode) { // enter: search now
                e.preventDefault();
                LHR.search($(this).val());
            }
        });

        // Page change
        $(document).on('click', '.lhr-page:not(.active)', function() {
            LHR.query_args.page = parseInt($(this).attr('data-page'));
            LHR.refresh();
        });

        // Open detail modal
        $(document).on('click', '.field-url a', function() {
            LHR.active_id = parseInt($(this).attr('data-id'));
            LHR.show_details('curr');
        });

        // Close modal window
        $(document).on('click', '.media-modal-close', function() {
            var $this = $(this);

            if ($this.hasClass('prev') || $this.hasClass('next')) {
                var action = $this.hasClass('prev') ? 'prev' : 'next';
                LHR.show_details(action);
                return;
            }

            $('.media-modal').removeClass('open');
            $('.media-modal-backdrop').removeClass('open');
            $(document).off('keydown.lhr-modal-close');
        });

        $(document).keydown(function(e) {

            if (! $('.media-modal').hasClass('open')) {
                return;
            }

            if (-1 < $.inArray(e.keyCode, [27, 38, 40])) {
                e.preventDefault();

                if (27 == e.keyCode) { // esc
                    $('.media-modal-close').click();
                }
                else if (38 == e.keyCode) { // up
                    $('.media-modal-close.prev').click();
                }
                else if (40 == e.keyCode) { // down
                    $('.media-modal-close.next').click();
                }
            }
        });

        // Start with the search from the page address, if any
        if (window.URL) {
            var initialSearch = $.trim(new URL(window.location.href).searchParams.get('s') || '');
            if (initialSearch) {
                LHR.query_args.search = initialSearch;
                $('.lhr-search').val(initialSearch);
            }
        }

        // Ajax
        LHR.refresh();
    });
})(jQuery);
