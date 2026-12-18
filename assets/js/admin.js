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
                    
                    // Format date on client-side based on local timezone
                    var dateStr = LHR.formatTimeSince(row.date_timestamp);
                    var dateTitle = new Date(row.date_timestamp * 1000).toLocaleString();
                    
                    var tr = $('<tr>');
                    var urlTd = $('<td class="field-url">').append(
                        $('<div>').append(
                            $('<a href="javascript:;">').attr('data-id', idx).text(row.url)
                        )
                    );
                    tr.append(urlTd);
                    tr.append($('<td class="field-status-code">').text(row.status_code));
                    tr.append($('<td class="field-runtime">').addClass(css_class).text(row.runtime));
                    tr.append($('<td class="field-date">').attr('title', dateTitle).text(dateStr));
                    
                    html += tr.prop('outerHTML');
                });
                if ('' === html && LHR.query_args.search) {
                    html = $('<tr class="lhr-no-results">').append(
                        $('<td colspan="4">').text('No requests match "' + LHR.query_args.search + '"')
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
            
            for (var unit in tokens) {
                if (diff < unit) continue;
                var numberOfUnits = Math.floor(diff / unit);
                return numberOfUnits + ' ' + tokens[unit] + (numberOfUnits > 1 ? 's' : '');
            }
            
            return '1 second';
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
            $('.http-url').text(data.url);
            $('.http-request-id').text(id);
            $('.http-request-args').text(JSON.stringify(JSON.parse(data.request_args), null, 2));
            $('.http-response').text(JSON.stringify(JSON.parse(data.response), null, 2));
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
