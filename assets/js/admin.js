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
                    var urlTd = $('<td class="field-url">').append(
                        $('<div>').append(
                            $('<a href="javascript:;">').attr('data-id', idx).text(row.url)
                        )
                    );
                    tr.append(urlTd);
                    tr.append($('<td class="field-status-code">').text(row.status_code));
                    tr.append($('<td class="field-runtime">').addClass(css_class).text(row.runtime));
                    tr.append(LHR.formatDateCell($('<td class="field-date">'), row.date_timestamp));
                    
                    html += tr.prop('outerHTML');
                });
                if ('' === html && LHR.query_args.search) {
                    html = $('<tr class="lhr-no-results">').append(
                        $('<td colspan="4">').text('No requests match "' + LHR.query_args.search + '"')
                    ).prop('outerHTML');
                }
                $('.lhr-listing tbody').html(html);
                $('.lhr-pager').html(data.pager);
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
            get: function(name) {
                return !!this.load()[name];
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
            var showExact = LHR.prefs.get('exactDates');

            return $td.attr('data-timestamp', timestamp)
                .attr('title', showExact ? relative : exact)
                .text(showExact ? exact : relative);
        }

        // Re-render whatever depends on preferences, without reloading data
        LHR.applyPrefs = function() {
            $('.lhr-listing .field-date').each(function() {
                LHR.formatDateCell($(this), parseInt($(this).attr('data-timestamp'), 10));
            });
        }

        // Any Screen Options checkbox with data-lhr-pref is a browser preference
        $('[data-lhr-pref]').each(function() {
            $(this).prop('checked', LHR.prefs.get($(this).attr('data-lhr-pref')));
        });

        $(document).on('change', '[data-lhr-pref]', function() {
            LHR.prefs.set($(this).attr('data-lhr-pref'), $(this).is(':checked'));
            LHR.applyPrefs();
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
            $('.http-url').text(data.url);
            $('.http-request-id').text(id);
            $('.http-request-args').text(JSON.stringify(JSON.parse(data.request_args), null, 2));
            $('.http-response').text(JSON.stringify(JSON.parse(data.response), null, 2));
            $('.media-modal').addClass('open');
            $('.media-modal-backdrop').addClass('open');  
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
