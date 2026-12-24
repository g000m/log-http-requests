<?php

class LHR_Query
{
    public $wpdb;
    public $sql;
    public $pager_args;


    function __construct() {
        $this->wpdb = $GLOBALS['wpdb'];
    }


    function get_results( $args ) {
        $defaults = [
            'page'          => 1,
            'per_page'      => 50,
            'orderby'       => 'date_added',
            'order'         => 'DESC',
            'search'        => '',
        ];

        $args = array_merge( $defaults, $args );

        $output = [];
        $orderby = in_array( $args['orderby'], [ 'url', 'runtime', 'date_added' ] ) ? sanitize_sql_orderby( $args['orderby'] ) : 'date_added';
        $order = in_array( $args['order'], [ 'ASC', 'DESC' ] ) ? sanitize_sql_orderby( $args['order'] ) : 'DESC';
        $page = max( 1, absint( $args['page'] ) );
        $per_page = absint( $args['per_page'] );
        $per_page = $per_page ? min( 500, $per_page ) : 50; // 0 would divide by zero below
        $offset = ( $page - 1 ) * $per_page;

        // The raw value is only unslashed (not sanitize_text_field, which
        // strips %XX octets that are common in URLs); every term is passed
        // through esc_like() and prepare().
        $search = is_scalar( $args['search'] ) ? trim( wp_unslash( (string) $args['search'] ) ) : '';
        $where = '';
        $prepare_args = [];
        $conditions = [];

        foreach ( $this->parse_search( $search ) as $term ) {
            $conditions[] = $this->search_condition( $term, $prepare_args );
        }
        if ( ! empty( $conditions ) ) {
            $where = 'WHERE ' . implode( ' AND ', $conditions );
        }

        $prepare_args[] = $offset;
        $prepare_args[] = $per_page;

        $this->sql = $this->wpdb->prepare(
            "SELECT SQL_CALC_FOUND_ROWS
                id, url, request_args, response, response_headers, runtime, date_added
            FROM {$this->wpdb->prefix}lhr_log
            $where
            ORDER BY $orderby $order, id DESC
            LIMIT %d, %d",
            ...$prepare_args
        );
        $results = $this->wpdb->get_results( $this->sql, ARRAY_A );

        $total_rows = (int) $this->wpdb->get_var( "SELECT FOUND_ROWS()" );
        $total_pages = ceil( $total_rows / $per_page );

        $this->pager_args = [
            'page'          => $page,
            'per_page'      => $per_page,
            'total_rows'    => $total_rows,
            'total_pages'   => $total_pages,
        ];

        foreach ( $results as $row ) {
            $row['status_code'] = '-';
            $response = json_decode( $row['response'], true );
            if ( ! empty( $response['response']['code'] ) ) {
                $row['status_code'] = (int) $response['response']['code'];
            }
            $row['runtime'] = round( floatval( $row['runtime'] ), 4 );
            // Return timestamp for client-side formatting
            $row['date_timestamp'] = strtotime( $row['date_added'] . ' UTC' );
            $row['url'] = esc_url( $row['url'] );
            $output[] = $row;
        }

        return $output;
    }


    /**
     * Parse the search box. Terms are combined with AND; each one can be:
     *
     *   word          URL, request or response contains "word"
     *   url:word      URL only; also req: / request:, res: / response:,
     *                 header: / headers: (response headers, name or value)
     *   header:name:value   that header, with a value starting with "value"
     *   status:404    HTTP status code; status:4 matches any 4xx
     *   method:post   HTTP method
     *   -term         exclude rows matching term (prefixes work too)
     *   "two words"   phrase, also after a prefix: url:"a b"
     *
     * Unknown prefixes (e.g. "https:") are treated as plain text.
     *
     * @return array[] Up to 10 terms: [ 'field', 'value', 'negate' ].
     */
    function parse_search( $search ) {
        $fields = [
            'url'      => 'url',
            'req'      => 'request',
            'request'  => 'request',
            'res'      => 'response',
            'response' => 'response',
            'header'   => 'header',
            'headers'  => 'header',
            'status'   => 'status',
            'method'   => 'method',
        ];
        $terms = [];

        // Tokens are whitespace-separated, except inside "quotes"
        preg_match_all( '/(?:[^\s"]+|"[^"]*"?)+/', $search, $matches );

        foreach ( $matches[0] as $token ) {
            $negate = ( '-' === $token[0] && 1 < strlen( $token ) );
            if ( $negate ) {
                $token = substr( $token, 1 );
            }

            $field = 'any';
            if ( preg_match( '/^([a-z]+):(.*)$/is', $token, $m ) && isset( $fields[ strtolower( $m[1] ) ] ) ) {
                $field = $fields[ strtolower( $m[1] ) ];
                $token = $m[2];
            }

            $value = trim( str_replace( '"', '', $token ) );
            if ( '' !== $value ) {
                $terms[] = [ 'field' => $field, 'value' => $value, 'negate' => $negate ];
            }
        }

        return array_slice( $terms, 0, 10 );
    }


    /**
     * SQL condition for one parsed search term; appends its values to $args.
     */
    function search_condition( $term, &$args ) {
        $value = $term['value'];

        if ( 'status' === $term['field'] ) {
            if ( ctype_digit( $value ) ) {
                $sql = 'response LIKE %s';
                $args[] = '%' . $this->wpdb->esc_like( '"response":{"code":' . $value ) . '%';
            }
            else {
                $sql = '0 = 1'; // not a status code: match nothing
            }
        }
        elseif ( 'method' === $term['field'] ) {
            $sql = 'request_args LIKE %s';
            $args[] = '%' . $this->wpdb->esc_like( '"method":"' . strtoupper( $value ) . '"' ) . '%';
        }
        else {
            $columns = [
                'any'      => [ 'url', 'request_args', 'response' ],
                'url'      => [ 'url' ],
                'request'  => [ 'request_args' ],
                'response' => [ 'response' ],
                'header'   => [ 'response_headers' ],
            ];

            // The response_headers column arrives with schema version 2
            if ( 2 <= (int) get_option( 'lhr_db_version', 1 ) ) {
                $columns['any'][] = 'response_headers';
            }
            else {
                $columns['header'] = [];
            }

            if ( empty( $columns[ $term['field'] ] ) ) {
                $sql = '0 = 1'; // no headers column yet: match nothing
                return $term['negate'] ? "NOT ($sql)" : $sql;
            }

            // header:name:value, against the stored {"name":"value",...}
            if ( 'header' === $term['field'] && preg_match( '/^([^:]+):(.+)$/', $value, $m ) ) {
                $pair = wp_json_encode( [ strtolower( $m[1] ) => $m[2] ] );
                $sql = "COALESCE(response_headers, '') LIKE %s";
                $args[] = '%' . $this->wpdb->esc_like( substr( $pair, 1, -2 ) ) . '%';
                return $term['negate'] ? "NOT ($sql)" : $sql;
            }

            $parts = [];

            foreach ( $columns[ $term['field'] ] as $column ) {
                $variants = [ $value ];
                // Rows without headers hold NULL, which would break NOT (...)
                $expr = ( 'response_headers' === $column ) ? "COALESCE($column, '')" : $column;

                // Request/response are stored as JSON, where "/" is "\/" etc.
                if ( 'url' !== $column ) {
                    $json = wp_json_encode( $value );
                    $json = is_string( $json ) ? substr( $json, 1, -1 ) : $value;
                    if ( $json !== $value ) {
                        $variants[] = $json;
                    }
                }

                foreach ( $variants as $variant ) {
                    $parts[] = "$expr LIKE %s";
                    $args[] = '%' . $this->wpdb->esc_like( $variant ) . '%';
                }
            }

            $sql = '(' . implode( ' OR ', $parts ) . ')';
        }

        return $term['negate'] ? "NOT ($sql)" : $sql;
    }


    function truncate_table() {
        $this->wpdb->query( "TRUNCATE TABLE {$this->wpdb->prefix}lhr_log" );
    }


    function paginate() {
        $params = $this->pager_args;

        $output = '';
        $page = (int) $params['page'];
        $per_page = (int) $params['per_page'];
        $total_rows = (int) $params['total_rows'];
        $total_pages = (int) $params['total_pages'];

        // Only show pagination when > 1 page
        if ( 1 < $total_pages ) {

            if ( 3 < $page ) {
                $output .= '<a class="lhr-page first-page" data-page="1">&lt;&lt;</a>';
            }
            if ( 1 < ( $page - 10 ) ) {
                $output .= '<a class="lhr-page" data-page="' . absint( $page - 10 ) . '">' . absint( $page - 10 ) . '</a>';
            }
            for ( $i = 2; $i > 0; $i-- ) {
                if ( 0 < ( $page - $i ) ) {
                    $output .= '<a class="lhr-page" data-page="' . absint( $page - $i ) . '">' . absint( $page - $i ) . '</a>';
                }
            }

            // Current page
            $output .= '<a class="lhr-page active" data-page="' . absint( $page ) . '">' . absint( $page ) . '</a>';

            for ( $i = 1; $i <= 2; $i++ ) {
                if ( $total_pages >= ( $page + $i ) ) {
                    $output .= '<a class="lhr-page" data-page="' . absint( $page + $i ) . '">' . absint( $page + $i ) . '</a>';
                }
            }
            if ( $total_pages > ( $page + 10 ) ) {
                $output .= '<a class="lhr-page" data-page="' . absint( $page + 10 ) . '">' . absint( $page + 10 ) . '</a>';
            }
            if ( $total_pages > ( $page + 2 ) ) {
                $output .= '<a class="lhr-page last-page" data-page="' . absint( $total_pages ) . '">&gt;&gt;</a>';
            }
        }

        return $output;
    }
}
