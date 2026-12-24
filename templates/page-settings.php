<script>
var LHR = {
    response: [],
    query_args: {
        'orderby': 'id',
        'order': 'DESC',
        'page': 1,
        'search': ''
    },
    nonce: '<?php echo esc_js( wp_create_nonce( 'lhr_nonce' ) ); ?>'
};
</script>

<div class="wrap">
    <h3><?php echo esc_html__( 'Log HTTP Requests', 'log-http-requests' ); ?></h3>

    <div class="lhr-toolbar">
        <div class="lhr-toolbar-left">
            <button class="button lhr-clear" onclick="LHR.clear()"><?php echo esc_html__( 'Clear log', 'log-http-requests' ); ?></button>
            <button class="button lhr-refresh" onclick="LHR.refresh()"><?php echo esc_html__( 'Refresh', 'log-http-requests' ); ?></button>
            <span class="lhr-count" aria-live="polite"></span>
        </div>
        <div class="lhr-toolbar-right">
            <label for="lhr-search" class="screen-reader-text"><?php echo esc_html__( 'Search requests', 'log-http-requests' ); ?></label>
            <input type="search" id="lhr-search" class="lhr-search" aria-describedby="lhr-search-help" placeholder="<?php echo esc_attr__( 'Search… e.g. url:ontraport.com status:4', 'log-http-requests' ); ?>">
        </div>
    </div>
    <details class="lhr-search-help">
        <summary><?php echo esc_html__( 'Search tips', 'log-http-requests' ); ?></summary>
        <div id="lhr-search-help">
            <p><?php echo esc_html__( 'All words must match, anywhere in the URL, request, response or response headers. Narrow a word with a prefix:', 'log-http-requests' ); ?></p>
            <table class="lhr-search-syntax">
                <tr><td><code>url:ontraport.com</code></td><td><?php echo esc_html__( 'URL only', 'log-http-requests' ); ?></td></tr>
                <tr><td><code>req:contact_id</code> <code>res:error</code></td><td><?php echo esc_html__( 'Request only, response only', 'log-http-requests' ); ?></td></tr>
                <tr><td><code>header:retry-after</code> <code>header:x-rate-limit-remaining:0</code></td><td><?php echo esc_html__( 'Response headers, by name or value, or a header with a value', 'log-http-requests' ); ?></td></tr>
                <tr><td><code>status:404</code> <code>status:5</code></td><td><?php echo esc_html__( 'Status code, or any 5xx', 'log-http-requests' ); ?></td></tr>
                <tr><td><code>method:post</code></td><td><?php echo esc_html__( 'HTTP method', 'log-http-requests' ); ?></td></tr>
                <tr><td><code>-word</code> <code>-url:cron</code></td><td><?php echo esc_html__( 'Exclude matches', 'log-http-requests' ); ?></td></tr>
                <tr><td><code>"two words"</code></td><td><?php echo esc_html__( 'Exact phrase', 'log-http-requests' ); ?></td></tr>
            </table>
            <p><?php echo esc_html__( 'The search is kept in the page address, so you can bookmark or share it.', 'log-http-requests' ); ?></p>
        </div>
    </details>
    <div class="lhr-pager"></div>
    <table class="widefat lhr-listing">
        <thead>
            <tr>
                <td><?php echo esc_html__( 'URL', 'log-http-requests' ); ?></td>
                <td title="<?php echo esc_attr__( 'HTTP response code', 'log-http-requests' ); ?>"><?php echo esc_html__( 'Status', 'log-http-requests' ); ?></td>
                <td title="<?php echo esc_attr__( 'seconds', 'log-http-requests' ); ?>"><?php echo esc_html__( 'Runtime', 'log-http-requests' ); ?></td>
                <td><?php echo esc_html__( 'Date Added', 'log-http-requests' ); ?></td>
            </tr>
        </thead>
        <tbody></tbody>
    </table>
    <div class="lhr-pager"></div>
</div>

<!-- Modal window -->

<div class="media-modal">
    <button class="button-link media-modal-close prev"><span class="media-modal-icon"></span></button>
    <button class="button-link media-modal-close next"><span class="media-modal-icon"></span></button>
    <button class="button-link media-modal-close"><span class="media-modal-icon"></span></button>
    <div class="media-modal-content">
        <div class="media-frame">
            <div class="media-frame-title">
                <h1><?php echo esc_html__( 'HTTP Request', 'log-http-requests' ); ?></h1>
            </div>
            <div class="media-frame-content">
                <div class="modal-content-wrap">
                    <h3><?php echo esc_html__( 'URL', 'log-http-requests' ); ?></h3>
                    <div>
                        [<span class="http-request-id"></span>]
                        <span class="http-url"></span>
                    </div>
                    <div class="wrapper">
                        <div class="box">
                            <h3><?php echo esc_html__( 'Request', 'log-http-requests' ); ?></h3>
                            <div class="http-request-args"></div>
                        </div>
                        <div class="box">
                            <h3><?php echo esc_html__( 'Response', 'log-http-requests' ); ?></h3>
                            <div class="http-response"></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="media-modal-backdrop"></div>
