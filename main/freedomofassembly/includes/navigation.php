<?php
defined( 'ABSPATH' ) || exit;

trait FOA_Navigation {
    private function foa_navigation_hooks() {
        add_filter( 'register_block_type_args', [ $this, 'foa_page_list_block' ], 20, 2 );
        add_filter( 'wp_list_pages_excludes', [ $this, 'foa_page_exclusions' ] );
        add_filter( 'option_nav_menu_options', [ $this, 'foa_auto_menu_options' ] );
    }

    private function foa_event_page_ids() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current page associations prevent auto-navigation exposing newly assigned event pages.
        return array_map( 'intval', (array) $wpdb->get_col(
            $wpdb->prepare( "SELECT DISTINCT page_id FROM %i WHERE page_id > 0", $this->events_table )
        ) );
    }

    public function foa_page_exclusions( $excluded ) {
        return array_values( array_unique( array_merge( (array) $excluded, $this->foa_event_page_ids() ) ) );
    }

    // Limit the filter to this render so page selectors, REST queries and custom links stay intact.
    public function foa_page_list_block( $args, $name ) {
        if ( 'core/page-list' !== $name || !is_callable( $args['render_callback'] ?? null ) ) {
            return $args;
        }
        $render = $args['render_callback'];
        $args['render_callback'] = function ( ...$params ) use ( $render ) {
            $skip = array_fill_keys( $this->foa_event_page_ids(), true );
            if ( !$skip ) return $render( ...$params );
            $filter = static function ( $pages ) use ( $skip ) {
                return array_values( array_filter( $pages, static fn( $page ) => !isset( $skip[$page->ID] ) ) );
            };
            add_filter( 'get_pages', $filter, 20 );
            try {
                return $render( ...$params );
            } finally {
                remove_filter( 'get_pages', $filter, 20 );
            }
        };
        return $args;
    }

    // Classic menus can opt into auto-add. Only alter the in-memory options for
    // the core auto-add callback, never the saved preferences or manual entries.
    public function foa_auto_menu_options( $options ) {
        if ( empty( $options['auto_add'] ) || !doing_action( 'transition_post_status' ) ) return $options;
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Inspect only the bounded core auto-add call stack; never print or persist it.
        foreach ( debug_backtrace( 0, 8 ) as $frame ) {
            if ( '_wp_auto_add_pages_to_menu' !== $frame['function'] ) continue;
            $page = $frame['args'][2] ?? null;
            if ( !empty( $page->ID ) && $this->get_event_by_page_id( $page->ID ) ) {
                $options['auto_add'] = [];
            }
            break;
        }
        return $options;
    }
}
