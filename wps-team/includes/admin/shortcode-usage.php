<?php

namespace WPSpeedo_Team;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Finds where each team shortcode is embedded.
 *
 * The lookup is admin-only and runs in short steps so a site with many
 * posts cannot spend one request reading every post body into PHP.
 * Oversized documents are skipped, matches are capped, and a failed
 * database range is skipped instead of retried forever.
 */
class Shortcode_Usage {

    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

    const VERSION = 1;

    const TIME_BUDGET = 5.0;

    const POST_RANGE = 200;

    const META_RANGE = 800;

    const LOAD_BYTES = 200000;

    const SKIP_BYTES = 1500000;

    const MAX_BYTES_PER_REQUEST = 8000000;

    const MAX_STORED = 10;

    const MAX_SEEN = 4000;

    const MAX_HITS = 40;

    const STATE_KEY = 'wps_team_shortcode_usage_v1';

    const GEN_KEY = 'wps_team_shortcode_usage_gen';

    const POSTS_KEY = 'wps_team_shortcode_usage_posts';

    const ATTEMPT_KEY = 'wps_team_shortcode_usage_attempt';

    public static function register() {
        static $registered = false;
        if ( $registered ) {
            return;
        }
        $registered = true;

        add_action( 'save_post', [ __CLASS__, 'on_save_post' ], 20, 2 );
        add_action( 'before_delete_post', [ __CLASS__, 'on_post_removed' ] );
        add_action( 'wp_trash_post', [ __CLASS__, 'on_post_removed' ] );
        add_action( 'untrash_post', [ __CLASS__, 'on_post_removed' ] );
        add_action( 'added_post_meta', [ __CLASS__, 'on_meta_change' ], 10, 4 );
        add_action( 'updated_post_meta', [ __CLASS__, 'on_meta_change' ], 10, 4 );
        add_action( 'deleted_post_meta', [ __CLASS__, 'on_meta_change' ], 10, 4 );
        add_action( 'update_option_widget_text', [ __CLASS__, 'flush' ] );
        add_action( 'update_option_widget_custom_html', [ __CLASS__, 'flush' ] );
        add_action( 'update_option_widget_block', [ __CLASS__, 'flush' ] );
    }

    public static function flush() {
        delete_transient( self::STATE_KEY );
        delete_option( self::ATTEMPT_KEY );
        delete_option( self::POSTS_KEY );
        update_option( self::GEN_KEY, (int) get_option( self::GEN_KEY, 0 ) + 1, false );
    }

    /**
     * Drop a cached failure so the next request can scan again.
     * A finished, successful index is left alone.
     */
    public static function forget_error() {
        $state = get_transient( self::STATE_KEY );
        if ( is_array( $state ) && ! empty( $state['error'] ) ) {
            delete_transient( self::STATE_KEY );
            delete_option( self::ATTEMPT_KEY );
        }
    }

    /**
     * Continue the cached scan for a few seconds.
     *
     * @return array<string, mixed>
     */
    public static function advance() {
        global $wpdb;

        $suppress = $wpdb->suppress_errors( true );
        try {
            return self::advance_locked();
        } catch ( \Throwable $e ) {
            if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
                error_log( 'WPS Team shortcode usage: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
            return self::error_state();
        } finally {
            $wpdb->suppress_errors( $suppress );
        }
    }

    /**
     * @param array<string, mixed> $state
     * @param int[]                $ids
     * @return array<string, mixed>
     */
    public static function payload( array $state, array $ids ) {
        $usage = new \stdClass();

        if ( empty( $state['error'] ) && ( ! empty( $state['done'] ) || ! empty( $state['by_id'] ) ) ) {
            $entries = self::hydrate( $state, $ids );
            foreach ( $ids as $id ) {
                $key = (string) (int) $id;
                $usage->{$key} = isset( $entries[ $key ] ) ? $entries[ $key ] : [
                    'count'     => 0,
                    'locations' => [],
                ];
            }
        }

        return [
            'done'    => ! empty( $state['done'] ),
            'partial' => ! empty( $state['partial'] ),
            'pending' => ! empty( $state['pending'] ),
            'error'   => ! empty( $state['error'] ),
            'usage'   => $usage,
        ];
    }

    /**
     * Shortcode IDs embedded in a piece of builder or post content.
     *
     * @param string $text
     * @return int[]
     */
    public static function extract_shortcode_ids( $text ) {
        if ( ! is_string( $text ) || $text === '' ) {
            return [];
        }

        // Callers window large documents. This cap keeps a stray full-body
        // call from running regex across a multi-megabyte string.
        if ( strlen( $text ) > 350000 ) {
            $text = substr( $text, 0, 350000 );
        }

        $found = [];
        self::collect_ids( $found, self::elementor_ids( $text ) );
        self::collect_ids( $found, self::gutenberg_ids( $text ) );
        self::collect_ids( $found, self::shortcode_attr_ids( $text, 'wpspeedo-team', 'id', 2000 ) );
        self::collect_ids( $found, self::shortcode_attr_ids( $text, 'wps_team_divi', 'shortcode', 20000 ) );
        self::collect_ids( $found, self::divi5_ids( $text ) );

        $ids = array_map( 'intval', array_keys( $found ) );
        sort( $ids, SORT_NUMERIC );
        return $ids;
    }

    public static function on_save_post( $post_id, $post ) {
        if ( ! $post instanceof \WP_Post ) {
            return;
        }
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
            return;
        }
        if ( $post->post_type === 'revision' ) {
            return;
        }
        self::maybe_flush_post( (int) $post_id, (string) $post->post_content );
    }

    public static function on_post_removed( $post_id ) {
        $post = get_post( $post_id );
        $content = $post instanceof \WP_Post ? (string) $post->post_content : '';
        self::maybe_flush_post( (int) $post_id, $content );
    }

    public static function on_meta_change( $meta_id, $post_id, $meta_key, $meta_value = '' ) {
        unset( $meta_id );
        if ( $meta_key !== '_elementor_data' ) {
            return;
        }
        if ( self::value_has_elementor_widget( $meta_value ) || self::index_has_post( (int) $post_id ) ) {
            self::flush();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function advance_locked() {
        $generation = (int) get_option( self::GEN_KEY, 0 );
        $state      = get_transient( self::STATE_KEY );

        if ( ! self::state_is_current( $state, $generation ) ) {
            $state = null;
        }

        if ( is_array( $state ) && ! empty( $state['done'] ) ) {
            $state['pending'] = false;
            return $state;
        }

        if ( ! self::acquire_lock() ) {
            if ( ! is_array( $state ) ) {
                $state = [
                    'version'    => self::VERSION,
                    'generation' => $generation,
                    'done'       => false,
                    'partial'    => false,
                    'error'      => false,
                    'by_id'      => [],
                ];
            }
            $state['pending'] = true;
            $state['done']    = false;
            return $state;
        }

        try {
            if ( ! is_array( $state ) ) {
                $state = self::fresh_state( $generation );
                if ( ! empty( $state['error'] ) ) {
                    self::persist( $state );
                    return $state;
                }
            }

            $deadline = microtime( true ) + self::TIME_BUDGET;
            $bytes    = 0;
            $guard    = 0;

            while ( empty( $state['done'] ) && microtime( true ) < $deadline && $guard < 80 ) {
                $guard++;
                $marker = ( isset( $state['phase'] ) ? $state['phase'] : '' ) . ':' . (int) ( isset( $state['cursor'] ) ? $state['cursor'] : 0 );
                self::step( $state, $deadline, $bytes );
                $next = ( isset( $state['phase'] ) ? $state['phase'] : '' ) . ':' . (int) ( isset( $state['cursor'] ) ? $state['cursor'] : 0 );
                if ( $marker === $next && empty( $state['done'] ) ) {
                    break;
                }
            }

            if ( (int) get_option( self::GEN_KEY, 0 ) !== $generation ) {
                return [
                    'version'    => self::VERSION,
                    'generation' => (int) get_option( self::GEN_KEY, 0 ),
                    'done'       => false,
                    'pending'    => true,
                    'partial'    => false,
                    'error'      => false,
                    'by_id'      => [],
                ];
            }

            $state['pending'] = false;
            self::persist( $state );
            return $state;
        } finally {
            self::release_lock();
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function step( array &$state, $deadline, &$bytes ) {
        $phase = isset( $state['phase'] ) ? $state['phase'] : 'widgets';

        if ( ! empty( $state['capped'] ) && $phase !== 'done' ) {
            $state['phase']   = 'done';
            $state['done']    = true;
            $state['partial'] = true;
            return;
        }

        if ( $phase === 'widgets' ) {
            self::scan_widgets( $state );
            $state['phase']  = 'posts';
            $state['cursor'] = 0;
            return;
        }

        if ( $phase === 'posts' ) {
            self::step_posts( $state, $deadline, $bytes );
            return;
        }

        if ( $phase === 'meta' ) {
            self::step_meta( $state, $deadline, $bytes );
            return;
        }

        $state['done'] = true;
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function step_posts( array &$state, $deadline, &$bytes ) {
        $loops = 0;
        while ( $loops < 40 && microtime( true ) < $deadline && empty( $state['done'] ) && empty( $state['capped'] ) ) {
            $loops++;
            $cursor = (int) $state['cursor'];
            $max    = (int) $state['max_id'];

            if ( $cursor >= $max ) {
                $state['phase']  = 'meta';
                $state['cursor'] = 0;
                return;
            }

            $end = min( $max, $cursor + self::POST_RANGE );
            if ( self::range_should_skip( 'posts', $cursor ) ) {
                $state['cursor']  = $end;
                $state['partial'] = true;
                continue;
            }

            self::mark_attempt( 'posts', $cursor );
            $rows = self::query_posts( $cursor, $end );
            if ( $rows === null ) {
                self::mark_failed( $state );
                return;
            }

            $stop = self::consume_rows( $state, $rows, $deadline, $bytes, 'content', false );
            if ( $stop ) {
                self::clear_attempt();
                return;
            }

            self::clear_attempt();
            $state['cursor'] = $end;
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function step_meta( array &$state, $deadline, &$bytes ) {
        $loops = 0;
        while ( $loops < 40 && microtime( true ) < $deadline && empty( $state['done'] ) && empty( $state['capped'] ) ) {
            $loops++;
            $cursor = (int) $state['cursor'];
            $max    = (int) $state['max_meta_id'];

            if ( $cursor >= $max ) {
                $state['phase']  = 'done';
                $state['done']   = true;
                $state['cursor'] = 0;
                return;
            }

            $end = min( $max, $cursor + self::META_RANGE );
            if ( self::range_should_skip( 'meta', $cursor ) ) {
                $state['cursor']  = $end;
                $state['partial'] = true;
                continue;
            }

            self::mark_attempt( 'meta', $cursor );
            $rows = self::query_elementor_meta( $cursor, $end );
            if ( $rows === null ) {
                self::mark_failed( $state );
                return;
            }

            $stop = self::consume_rows( $state, $rows, $deadline, $bytes, 'elementor', true );
            if ( $stop ) {
                self::clear_attempt();
                return;
            }

            self::clear_attempt();
            $state['cursor'] = $end;
        }
    }

    /**
     * @param array<string, mixed> $state
     * @param array<int, array<string, mixed>> $rows
     * @return bool True when this request should stop.
     */
    private static function consume_rows( array &$state, array $rows, $deadline, &$bytes, $context, $is_meta ) {
        foreach ( $rows as $row ) {
            if ( ! empty( $state['capped'] ) ) {
                $state['partial'] = true;
                return true;
            }

            $row_id  = $is_meta ? (int) $row['meta_id'] : (int) $row['ID'];
            $post_id = $is_meta ? (int) $row['post_id'] : (int) $row['ID'];
            $length  = isset( $row['content_length'] ) ? (int) $row['content_length'] : 0;

            if ( microtime( true ) >= $deadline ) {
                self::pause_on_row( $state, $row_id );
                return true;
            }

            if ( $length > self::SKIP_BYTES ) {
                $state['partial'] = true;
                $state['cursor']  = $row_id;
                continue;
            }

            $cost = $length > self::LOAD_BYTES ? 60000 : $length;
            if ( ( $bytes + $cost ) > self::MAX_BYTES_PER_REQUEST ) {
                self::pause_on_row( $state, $row_id );
                return true;
            }

            $bytes += $cost;
            $error = false;
            self::consume_document( $state, $post_id, $length, $context, $is_meta ? (int) $row['meta_id'] : 0, $error );
            if ( $error ) {
                self::mark_failed( $state );
                return true;
            }

            if ( (int) ( isset( $state['spin_row'] ) ? $state['spin_row'] : 0 ) === $row_id ) {
                $state['spin_row']   = 0;
                $state['spin_count'] = 0;
            }
            $state['cursor'] = $row_id;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function pause_on_row( array &$state, $row_id ) {
        $row_id = (int) $row_id;
        if ( (int) ( isset( $state['spin_row'] ) ? $state['spin_row'] : 0 ) === $row_id ) {
            $state['spin_count'] = (int) ( isset( $state['spin_count'] ) ? $state['spin_count'] : 0 ) + 1;
        } else {
            $state['spin_row']   = $row_id;
            $state['spin_count'] = 1;
        }

        if ( (int) $state['spin_count'] >= 2 ) {
            $state['cursor']     = $row_id;
            $state['partial']    = true;
            $state['spin_count'] = 0;
            $state['spin_row']   = 0;
            return;
        }

        $state['cursor'] = max( 0, $row_id - 1 );
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function consume_document( array &$state, $post_id, $length, $context, $meta_id, &$error ) {
        $error = false;
        if ( $length <= 0 || $post_id < 1 ) {
            return;
        }

        if ( $length <= self::LOAD_BYTES ) {
            $text = $meta_id ? self::load_meta( $meta_id ) : self::load_post_content( $post_id );
            if ( $text === null ) {
                $error = true;
                return;
            }
        } else {
            $windowed = self::collect_windows( $meta_id ? 'meta' : 'post', $meta_id ? $meta_id : $post_id );
            if ( $windowed === null ) {
                $error = true;
                return;
            }
            $text = $windowed['text'];
            if ( ! empty( $windowed['capped'] ) ) {
                $state['partial'] = true;
            }
        }

        if ( $text === '' ) {
            return;
        }

        foreach ( self::extract_shortcode_ids( $text ) as $shortcode_id ) {
            self::add_location(
                $state,
                $shortcode_id,
                [
                    'kind'    => 'post',
                    'post_id' => (int) $post_id,
                    'context' => $context,
                ]
            );
            if ( ! empty( $state['capped'] ) ) {
                break;
            }
        }
        unset( $text );
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function scan_widgets( array &$state ) {
        $map = [
            'widget_text'        => [ 'field' => 'text', 'label' => __( 'Text', 'wps-team' ), 'prefix' => 'text' ],
            'widget_custom_html' => [ 'field' => 'content', 'label' => __( 'Custom HTML', 'wps-team' ), 'prefix' => 'custom_html' ],
            'widget_block'       => [ 'field' => 'content', 'label' => __( 'Block', 'wps-team' ), 'prefix' => 'block' ],
        ];

        $sidebar_names = self::widget_sidebar_names();

        foreach ( $map as $option => $info ) {
            if ( self::option_is_too_large( $option ) ) {
                $state['partial'] = true;
                continue;
            }
            $raw = get_option( $option, [] );
            if ( ! is_array( $raw ) ) {
                continue;
            }

            $seen = 0;
            foreach ( $raw as $number => $instance ) {
                if ( $number === '_multiwidget' || ! is_array( $instance ) ) {
                    continue;
                }
                $seen++;
                if ( $seen > 300 ) {
                    $state['partial'] = true;
                    break;
                }

                $field   = $info['field'];
                $content = isset( $instance[ $field ] ) && is_string( $instance[ $field ] ) ? $instance[ $field ] : '';
                if ( $content === '' ) {
                    continue;
                }
                if ( strlen( $content ) > self::LOAD_BYTES ) {
                    $state['partial'] = true;
                    continue;
                }
                if ( ! self::content_might_embed( $content ) && strpos( $content, 'shortcode_id' ) === false ) {
                    continue;
                }

                $ids = self::extract_shortcode_ids( $content );
                if ( ! $ids ) {
                    continue;
                }

                $instance_id = $info['prefix'] . '-' . $number;
                $sidebar     = isset( $sidebar_names[ $instance_id ] ) ? $sidebar_names[ $instance_id ] : '';
                $label       = $info['label'];
                if ( $sidebar !== '' ) {
                    $label .= ' — ' . $sidebar;
                }

                foreach ( $ids as $shortcode_id ) {
                    self::add_location(
                        $state,
                        $shortcode_id,
                        [
                            'kind'        => 'widget',
                            'instance_id' => $instance_id,
                            'label'       => $label,
                            'context'     => 'widget',
                        ]
                    );
                }
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function widget_sidebar_names() {
        global $wp_registered_sidebars;

        $names    = [];
        $sidebars = get_option( 'sidebars_widgets', [] );
        if ( ! is_array( $sidebars ) ) {
            return $names;
        }

        foreach ( $sidebars as $sidebar_id => $widgets ) {
            if ( $sidebar_id === 'array_version' || ! is_array( $widgets ) ) {
                continue;
            }

            if ( $sidebar_id === 'wp_inactive_widgets' ) {
                $sidebar_label = __( 'Inactive widgets', 'wps-team' );
            } elseif ( isset( $wp_registered_sidebars[ $sidebar_id ]['name'] ) ) {
                $sidebar_label = wp_strip_all_tags( (string) $wp_registered_sidebars[ $sidebar_id ]['name'] );
            } else {
                $sidebar_label = '';
            }

            foreach ( $widgets as $widget_id ) {
                if ( is_string( $widget_id ) && $widget_id !== '' ) {
                    $names[ $widget_id ] = $sidebar_label;
                }
            }
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $location
     */
    private static function add_location( array &$state, $shortcode_id, array $location ) {
        $shortcode_id = (int) $shortcode_id;
        if ( $shortcode_id < 1 || $shortcode_id > 999999999 ) {
            return;
        }
        if ( ! empty( $state['capped'] ) ) {
            return;
        }

        if ( isset( $location['kind'] ) && $location['kind'] === 'widget' ) {
            $dedupe = 'w:' . $shortcode_id . ':' . ( isset( $location['instance_id'] ) ? $location['instance_id'] : md5( (string) $location['label'] ) );
        } else {
            $dedupe = 'p:' . $shortcode_id . ':' . (int) $location['post_id'];
        }

        if ( isset( $state['seen'][ $dedupe ] ) ) {
            return;
        }

        if ( ! isset( $state['seen'] ) || ! is_array( $state['seen'] ) ) {
            $state['seen'] = [];
        }
        if ( count( $state['seen'] ) >= self::MAX_SEEN ) {
            $state['capped']  = true;
            $state['partial'] = true;
            return;
        }

        $state['seen'][ $dedupe ] = 1;

        if ( ! isset( $state['by_id'][ $shortcode_id ] ) || ! is_array( $state['by_id'][ $shortcode_id ] ) ) {
            $state['by_id'][ $shortcode_id ] = [
                'count'     => 0,
                'locations' => [],
            ];
        }

        $state['by_id'][ $shortcode_id ]['count']++;

        if ( isset( $location['kind'] ) && $location['kind'] === 'post' ) {
            if ( ! isset( $state['post_ids'] ) || ! is_array( $state['post_ids'] ) ) {
                $state['post_ids'] = [];
            }
            $state['post_ids'][ (int) $location['post_id'] ] = 1;
        }

        if ( count( $state['by_id'][ $shortcode_id ]['locations'] ) < self::MAX_STORED ) {
            $stored = $location;
            unset( $stored['instance_id'] );
            $state['by_id'][ $shortcode_id ]['locations'][] = $stored;
        }
    }

    /**
     * @param array<string, mixed> $state
     * @param int[]                $ids
     * @return array<string, array<string, mixed>>
     */
    private static function hydrate( array $state, array $ids ) {
        $by_id   = isset( $state['by_id'] ) && is_array( $state['by_id'] ) ? $state['by_id'] : [];
        $post_ids = [];

        foreach ( $ids as $id ) {
            if ( empty( $by_id[ $id ]['locations'] ) || ! is_array( $by_id[ $id ]['locations'] ) ) {
                continue;
            }
            foreach ( $by_id[ $id ]['locations'] as $location ) {
                if ( isset( $location['kind'] ) && $location['kind'] === 'post' ) {
                    $post_ids[] = (int) $location['post_id'];
                }
            }
        }

        $post_ids = array_values( array_unique( array_filter( $post_ids ) ) );
        $posts    = self::load_posts( $post_ids );
        if ( $post_ids ) {
            _prime_post_caches( $post_ids, false, false );
        }

        $out = [];
        foreach ( $ids as $id ) {
            $key   = (string) (int) $id;
            $entry = isset( $by_id[ $id ] ) && is_array( $by_id[ $id ] ) ? $by_id[ $id ] : null;
            if ( ! $entry ) {
                $out[ $key ] = [
                    'count'     => 0,
                    'locations' => [],
                ];
                continue;
            }

            $locations = [];
            $stored    = isset( $entry['locations'] ) && is_array( $entry['locations'] ) ? $entry['locations'] : [];

            foreach ( $stored as $index => $location ) {
                if ( ! is_array( $location ) ) {
                    continue;
                }
                if ( isset( $location['kind'] ) && $location['kind'] === 'widget' ) {
                    $locations[] = [
                        'title'         => self::clean_title( isset( $location['label'] ) ? $location['label'] : __( 'Widget', 'wps-team' ) ),
                        'type_label'    => __( 'Widget', 'wps-team' ),
                        'status'        => '',
                        'status_label'  => '',
                        'edit_url'      => esc_url_raw( admin_url( 'widgets.php' ) ),
                        'context'       => 'widget',
                        'context_label' => '',
                    ];
                    continue;
                }

                $post_id = isset( $location['post_id'] ) ? (int) $location['post_id'] : 0;
                if ( $post_id < 1 || ! isset( $posts[ $post_id ] ) ) {
                    continue;
                }

                $post     = $posts[ $post_id ];
                $edit_url = get_edit_post_link( $post_id, 'raw' );
                $context  = isset( $location['context'] ) ? (string) $location['context'] : 'content';

                $locations[] = [
                    'title'         => self::clean_title( $post['post_title'] !== '' ? $post['post_title'] : ( '#' . $post_id ) ),
                    'type_label'    => self::post_type_label( $post['post_type'] ),
                    'status'        => $post['post_status'],
                    'status_label'  => self::status_label( $post['post_status'] ),
                    'edit_url'      => is_string( $edit_url ) && $edit_url !== '' ? esc_url_raw( $edit_url ) : '',
                    'context'       => $context,
                    'context_label' => $context === 'elementor' ? 'Elementor' : '',
                ];
                unset( $index );
            }

            $overflow = max( 0, (int) $entry['count'] - count( $stored ) );
            $out[ $key ] = [
                'count'     => count( $locations ) + $overflow,
                'locations' => $locations,
            ];
        }

        return $out;
    }

    /**
     * @param int[] $post_ids
     * @return array<int, array<string, string>>
     */
    private static function load_posts( array $post_ids ) {
        global $wpdb;

        $posts = [];
        foreach ( array_chunk( $post_ids, 100 ) as $chunk ) {
            if ( ! $chunk ) {
                continue;
            }
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT ID, post_title, post_type, post_status FROM {$wpdb->posts} WHERE ID IN (" . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
                    ...$chunk
                ),
                ARRAY_A
            );
            if ( ! is_array( $rows ) ) {
                continue;
            }
            foreach ( $rows as $row ) {
                $posts[ (int) $row['ID'] ] = [
                    'post_title'  => (string) $row['post_title'],
                    'post_type'   => (string) $row['post_type'],
                    'post_status' => (string) $row['post_status'],
                ];
            }
        }

        return $posts;
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private static function query_posts( $after_id, $through_id ) {
        global $wpdb;

        $statuses = self::scanned_statuses();
        $excluded = self::excluded_types();

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID, LENGTH(post_content) AS content_length
                FROM {$wpdb->posts}
                WHERE ID > %d AND ID <= %d
                AND post_status IN (" . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')
                AND post_type NOT IN (' . implode( ', ', array_fill( 0, count( $excluded ), '%s' ) ) . ')
                AND (
                    post_content LIKE %s
                    OR post_content LIKE %s
                    OR post_content LIKE %s
                )
                ORDER BY ID ASC',
                (int) $after_id,
                (int) $through_id,
                ...array_merge(
                    $statuses,
                    $excluded,
                    [
                        '%' . $wpdb->esc_like( 'wpspeedo-team' ) . '%',
                        '%' . $wpdb->esc_like( 'wps_team_divi' ) . '%',
                        '%' . $wpdb->esc_like( 'wpspeedo/team' ) . '%',
                    ]
                )
            ),
            ARRAY_A
        );

        if ( ! is_array( $rows ) || $wpdb->last_error ) {
            return null;
        }
        return $rows;
    }

    /**
     * Elementor keeps the widget in post meta, not post content.
     * The ID range keeps one request from reading the whole meta table.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private static function query_elementor_meta( $after_id, $through_id ) {
        global $wpdb;

        $statuses = self::scanned_statuses();
        $excluded = self::excluded_types();

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pm.meta_id, pm.post_id, LENGTH(pm.meta_value) AS content_length
                FROM {$wpdb->postmeta} pm
                INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                WHERE pm.meta_id > %d AND pm.meta_id <= %d
                AND pm.meta_key = '_elementor_data'
                AND p.post_status IN (" . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')
                AND p.post_type NOT IN (' . implode( ', ', array_fill( 0, count( $excluded ), '%s' ) ) . ')
                AND pm.meta_value LIKE %s
                ORDER BY pm.meta_id ASC',
                (int) $after_id,
                (int) $through_id,
                ...array_merge( $statuses, $excluded, [ '%' . $wpdb->esc_like( 'wpspeedo_team' ) . '%' ] )
            ),
            ARRAY_A
        );
        if ( ! is_array( $rows ) || $wpdb->last_error ) {
            return null;
        }
        return $rows;
    }

    /**
     * @return string|null Null when the query fails.
     */
    private static function load_post_content( $post_id ) {
        global $wpdb;

        $value = $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", (int) $post_id ) );
        if ( $wpdb->last_error ) {
            return null;
        }
        return is_string( $value ) ? $value : '';
    }

    /**
     * @return string|null
     */
    private static function load_meta( $meta_id ) {
        global $wpdb;

        $value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_id = %d", (int) $meta_id ) );
        if ( $wpdb->last_error ) {
            return null;
        }
        return is_string( $value ) ? $value : '';
    }

    /**
     * @return array{text: string, capped: bool}|null
     */
    private static function collect_windows( $kind, $row_id ) {
        if ( $kind === 'meta' ) {
            $needles = [
                'shortcode_id'   => 240,
                'wpspeedo_team'  => 900,
            ];
        } else {
            $needles = [
                '[wpspeedo-team'           => 2000,
                'wpspeedo-team/shortcodes' => 800,
                '[wps_team_divi'           => 20000,
                'wpspeedo/team'            => 30000,
            ];
        }

        $chunks = [];
        $bytes  = 0;
        $capped = false;

        foreach ( $needles as $needle => $window ) {
            $offset = 1;
            $found  = 0;
            while ( $found < 12 ) {
                $pos = $kind === 'meta'
                    ? self::locate_meta( $row_id, $needle, $offset )
                    : self::locate_post( $row_id, $needle, $offset );
                if ( $pos === null ) {
                    return null;
                }
                if ( $pos < 1 ) {
                    break;
                }
                $found++;
                $start   = max( 1, $pos - 80 );
                $snippet = $kind === 'meta'
                    ? self::substr_meta( $row_id, $start, $window + 80 )
                    : self::substr_post( $row_id, $start, $window + 80 );
                if ( $snippet === null ) {
                    return null;
                }
                if ( $snippet !== '' ) {
                    $chunks[] = $snippet;
                    $bytes   += strlen( $snippet );
                    if ( $bytes > 400000 ) {
                        return [
                            'text'   => implode( "\n", $chunks ),
                            'capped' => true,
                        ];
                    }
                }
                $offset = $pos + strlen( $needle );
            }

            if ( $found >= 12 ) {
                $extra = $kind === 'meta'
                    ? self::locate_meta( $row_id, $needle, $offset )
                    : self::locate_post( $row_id, $needle, $offset );
                if ( $extra === null ) {
                    return null;
                }
                if ( $extra > 0 ) {
                    $capped = true;
                }
            }
        }

        return [
            'text'   => implode( "\n", $chunks ),
            'capped' => $capped,
        ];
    }

    /**
     * @return int|null
     */
    private static function locate_post( $post_id, $needle, $offset ) {
        global $wpdb;

        $pos = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT LOCATE(%s, post_content, %d) FROM {$wpdb->posts} WHERE ID = %d",
                $needle,
                (int) $offset,
                (int) $post_id
            )
        );
        if ( $wpdb->last_error ) {
            return null;
        }
        return (int) $pos;
    }

    /**
     * @return int|null
     */
    private static function locate_meta( $meta_id, $needle, $offset ) {
        global $wpdb;

        $pos = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT LOCATE(%s, meta_value, %d) FROM {$wpdb->postmeta} WHERE meta_id = %d",
                $needle,
                (int) $offset,
                (int) $meta_id
            )
        );
        if ( $wpdb->last_error ) {
            return null;
        }
        return (int) $pos;
    }

    /**
     * @return string|null
     */
    private static function substr_post( $post_id, $start, $length ) {
        global $wpdb;

        $value = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT SUBSTRING(post_content, %d, %d) FROM {$wpdb->posts} WHERE ID = %d",
                (int) $start,
                (int) $length,
                (int) $post_id
            )
        );
        if ( $wpdb->last_error ) {
            return null;
        }
        return is_string( $value ) ? $value : '';
    }

    /**
     * @return string|null
     */
    private static function substr_meta( $meta_id, $start, $length ) {
        global $wpdb;

        $value = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT SUBSTRING(meta_value, %d, %d) FROM {$wpdb->postmeta} WHERE meta_id = %d",
                (int) $start,
                (int) $length,
                (int) $meta_id
            )
        );
        if ( $wpdb->last_error ) {
            return null;
        }
        return is_string( $value ) ? $value : '';
    }

    /**
     * @param array<int, int> $found
     * @param array<int, int> $ids
     */
    private static function collect_ids( array &$found, array $ids ) {
        foreach ( $ids as $id => $unused ) {
            $id = (int) $id;
            if ( $id > 0 && $id <= 999999999 ) {
                $found[ $id ] = $id;
            }
            unset( $unused );
        }
    }

    /**
     * @return array<int, int>
     */
    private static function elementor_ids( $text ) {
        $found  = [];
        $offset = 0;
        $hits   = 0;
        $length = strlen( $text );

        while ( $hits < self::MAX_HITS && $offset < $length ) {
            if ( ! preg_match( '/shortcode_id\\\\?"\s{0,20}:\s{0,20}\\\\?"shortcode-(\d{1,9})/', $text, $matches, PREG_OFFSET_CAPTURE, $offset ) ) {
                break;
            }
            $hits++;
            $id = (int) $matches[1][0];
            if ( $id > 0 ) {
                $found[ $id ] = $id;
            }
            $offset = (int) $matches[0][1] + strlen( $matches[0][0] );
        }

        return $found;
    }

    /**
     * @return array<int, int>
     */
    private static function gutenberg_ids( $text ) {
        $found  = [];
        $needle = 'wpspeedo-team/shortcodes';
        $offset = 0;
        $hits   = 0;
        $span   = strlen( $needle );

        while ( $hits < self::MAX_HITS && ( $pos = strpos( $text, $needle, $offset ) ) !== false ) {
            $hits++;
            $region = substr( $text, $pos, 800 );
            if ( preg_match( '/"shortcode"\s{0,20}:\s{0,20}(?:"(\d{1,9})"|(\d{1,9})(?![\d"]))/', $region, $matches ) ) {
                $raw = ( isset( $matches[1] ) && $matches[1] !== '' ) ? $matches[1] : ( isset( $matches[2] ) ? $matches[2] : '' );
                $id  = (int) $raw;
                if ( $id > 0 ) {
                    $found[ $id ] = $id;
                }
            }
            $offset = $pos + $span;
        }

        return $found;
    }

    /**
     * @return array<int, int>
     */
    private static function divi5_ids( $text ) {
        $found  = [];
        $needle = 'wpspeedo/team';
        $offset = 0;
        $hits   = 0;
        $span   = strlen( $needle );

        while ( $hits < self::MAX_HITS && ( $pos = strpos( $text, $needle, $offset ) ) !== false ) {
            $hits++;
            $region = substr( $text, $pos, 30000 );
            $key    = strpos( $region, 'shortcodeId' );
            if ( $key !== false ) {
                $slice = substr( $region, $key, 800 );
                if ( preg_match( '/value\\\\?"\s{0,20}:\s{0,20}\\\\?"(\d{1,9})/', $slice, $matches ) ) {
                    $id = (int) $matches[1];
                    if ( $id > 0 ) {
                        $found[ $id ] = $id;
                    }
                }
            }
            $offset = $pos + $span;
        }

        return $found;
    }

    /**
     * Read one attribute from shortcode tags without matching the same
     * text inside a quoted attribute value.
     *
     * @return array<int, int>
     */
    private static function shortcode_attr_ids( $text, $tag, $attr, $max_tag ) {
        $found  = [];
        $search = '[' . $tag;
        $offset = 0;
        $hits   = 0;
        $length = strlen( $text );
        $span   = strlen( $search );

        while ( $hits < self::MAX_HITS && ( $pos = strpos( $text, $search, $offset ) ) !== false ) {
            $after = $pos + $span;
            // [[shortcode]] is the WordPress way to show a shortcode without running it.
            if ( $pos > 0 && $text[ $pos - 1 ] === '[' ) {
                $offset = $after;
                continue;
            }
            $hits++;
            $next  = $after < $length ? $text[ $after ] : ']';
            if ( $next !== ' ' && $next !== "\n" && $next !== "\r" && $next !== "\t" && $next !== ']' && $next !== '/' ) {
                $offset = $after;
                continue;
            }

            $limit = min( $length, $after + (int) $max_tag );
            $end   = $limit;
            $quote = '';
            for ( $i = $after; $i < $limit; $i++ ) {
                $char = $text[ $i ];
                if ( $quote !== '' ) {
                    if ( $char === $quote && $text[ $i - 1 ] !== '\\' ) {
                        $quote = '';
                    }
                    continue;
                }
                if ( $char === '"' || $char === "'" ) {
                    $quote = $char;
                    continue;
                }
                if ( $char === ']' ) {
                    $end = $i;
                    break;
                }
            }

            $body = substr( $text, $after, $end - $after );
            $body = str_replace( [ '&quot;', '&#34;', '&#039;', '&apos;' ], [ '"', '"', "'", "'" ], $body );
            $value = self::read_attr( $body, $attr );
            if ( $value !== '' && strlen( $value ) <= 9 && ctype_digit( $value ) ) {
                $id = (int) $value;
                if ( $id > 0 ) {
                    $found[ $id ] = $id;
                }
            }

            $offset = $end > $pos ? $end : $after;
        }

        return $found;
    }

    /**
     * @param string $body
     * @param string $name
     * @return string
     */
    private static function read_attr( $body, $name ) {
        $length   = strlen( $body );
        $name_len = strlen( $name );
        $quote    = '';

        for ( $i = 0; $i < $length; $i++ ) {
            $char = $body[ $i ];
            if ( $quote !== '' ) {
                if ( $char === $quote && $body[ $i - 1 ] !== '\\' ) {
                    $quote = '';
                }
                continue;
            }
            if ( $char === '"' || $char === "'" ) {
                $quote = $char;
                continue;
            }
            if ( $i + $name_len > $length || substr( $body, $i, $name_len ) !== $name ) {
                continue;
            }
            if ( $i > 0 && ! ctype_space( $body[ $i - 1 ] ) ) {
                continue;
            }

            $j = $i + $name_len;
            if ( $j < $length && ( ctype_alnum( $body[ $j ] ) || $body[ $j ] === '_' || $body[ $j ] === '-' ) ) {
                continue;
            }
            while ( $j < $length && ctype_space( $body[ $j ] ) ) {
                $j++;
            }
            if ( $j >= $length || $body[ $j ] !== '=' ) {
                continue;
            }
            $j++;
            while ( $j < $length && ctype_space( $body[ $j ] ) ) {
                $j++;
            }
            if ( $j >= $length ) {
                return '';
            }
            if ( $body[ $j ] === '"' || $body[ $j ] === "'" ) {
                $mark  = $body[ $j ];
                $j++;
                $start = $j;
                while ( $j < $length && $body[ $j ] !== $mark ) {
                    $j++;
                }
                return substr( $body, $start, $j - $start );
            }

            $start = $j;
            while ( $j < $length && ! ctype_space( $body[ $j ] ) && $body[ $j ] !== ']' && $body[ $j ] !== '/' ) {
                $j++;
            }
            return substr( $body, $start, $j - $start );
        }

        return '';
    }

    /**
     * @return array<string, mixed>
     */
    private static function fresh_state( $generation ) {
        global $wpdb;

        $max_id   = $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
        $max_meta = $wpdb->get_var( "SELECT MAX(meta_id) FROM {$wpdb->postmeta}" );
        if ( $wpdb->last_error ) {
            return self::error_state();
        }

        return [
            'version'     => self::VERSION,
            'generation'  => (int) $generation,
            'done'        => false,
            'partial'     => false,
            'error'       => false,
            'pending'     => false,
            'capped'      => false,
            'phase'       => 'widgets',
            'cursor'      => 0,
            'max_id'      => (int) $max_id,
            'max_meta_id' => (int) $max_meta,
            'by_id'       => [],
            'seen'        => [],
            'post_ids'    => [],
            'spin_row'    => 0,
            'spin_count'  => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function error_state() {
        return [
            'version'    => self::VERSION,
            'generation' => (int) get_option( self::GEN_KEY, 0 ),
            'done'       => true,
            'partial'    => true,
            'error'      => true,
            'pending'    => false,
            'by_id'      => [],
        ];
    }

    /**
     * @param mixed $state
     */
    private static function state_is_current( $state, $generation ) {
        return is_array( $state )
            && (int) ( isset( $state['version'] ) ? $state['version'] : 0 ) === self::VERSION
            && (int) ( isset( $state['generation'] ) ? $state['generation'] : -1 ) === (int) $generation
            && isset( $state['by_id'] ) && is_array( $state['by_id'] );
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function persist( array $state ) {
        $generation = (int) get_option( self::GEN_KEY, 0 );
        if ( (int) ( isset( $state['generation'] ) ? $state['generation'] : -1 ) !== $generation ) {
            return;
        }

        unset( $state['pending'] );
        if ( ! empty( $state['error'] ) ) {
            $ttl = 2 * MINUTE_IN_SECONDS;
        } elseif ( ! empty( $state['done'] ) ) {
            $ttl = 12 * HOUR_IN_SECONDS;
        } else {
            $ttl = HOUR_IN_SECONDS;
        }

        $post_ids = ( isset( $state['post_ids'] ) && is_array( $state['post_ids'] ) ) ? $state['post_ids'] : [];
        update_option( self::POSTS_KEY, $post_ids, false );
        set_transient( self::STATE_KEY, $state, $ttl );
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function mark_failed( array &$state ) {
        $state['error']   = true;
        $state['partial'] = true;
        $state['done']    = true;
    }

    private static function mark_attempt( $phase, $cursor ) {
        $attempt = get_option( self::ATTEMPT_KEY, [] );
        $tries   = 1;
        if ( is_array( $attempt ) && isset( $attempt['phase'], $attempt['cursor'] ) && $attempt['phase'] === $phase && (int) $attempt['cursor'] === (int) $cursor ) {
            $tries = (int) ( isset( $attempt['tries'] ) ? $attempt['tries'] : 0 ) + 1;
        }
        update_option(
            self::ATTEMPT_KEY,
            [
                'phase'  => $phase,
                'cursor' => (int) $cursor,
                'tries'  => $tries,
            ],
            false
        );
    }

    private static function range_should_skip( $phase, $cursor ) {
        $attempt = get_option( self::ATTEMPT_KEY, [] );
        if ( ! is_array( $attempt ) ) {
            return false;
        }
        return isset( $attempt['phase'], $attempt['cursor'], $attempt['tries'] )
            && $attempt['phase'] === $phase
            && (int) $attempt['cursor'] === (int) $cursor
            && (int) $attempt['tries'] >= 2;
    }

    private static function clear_attempt() {
        delete_option( self::ATTEMPT_KEY );
    }

    /**
     * Connection-scoped so a killed request cannot leave the scan stuck.
     * Name is per database so two sites on one server do not block each other.
     */
    private static function lock_name() {
        global $wpdb;
        return 'wpsu' . substr( md5( (string) $wpdb->dbname . '|' . (string) $wpdb->prefix ), 0, 16 );
    }

    private static function acquire_lock() {
        global $wpdb;

        $got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) );
        if ( $wpdb->last_error ) {
            return true;
        }
        return (string) $got === '1';
    }

    private static function release_lock() {
        global $wpdb;
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
    }

    private static function maybe_flush_post( $post_id, $content ) {
        if ( self::content_might_embed( $content ) || self::index_has_post( $post_id ) ) {
            self::flush();
        }
    }

    private static function index_has_post( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id < 1 ) {
            return false;
        }
        $ids = get_option( self::POSTS_KEY, [] );
        return is_array( $ids ) && isset( $ids[ $post_id ] );
    }

    /**
     * Avoid pulling a multi-megabyte widget option into PHP.
     */
    private static function option_is_too_large( $option_name ) {
        global $wpdb;

        $length = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT LENGTH(option_value) FROM {$wpdb->options} WHERE option_name = %s",
                $option_name
            )
        );
        if ( $wpdb->last_error ) {
            return false;
        }
        return (int) $length > 1000000;
    }

    private static function content_might_embed( $text ) {
        if ( ! is_string( $text ) || $text === '' ) {
            return false;
        }
        return strpos( $text, 'wpspeedo-team' ) !== false
            || strpos( $text, 'wps_team_divi' ) !== false
            || strpos( $text, 'wpspeedo/team' ) !== false;
    }

    /**
     * @param mixed $value
     */
    private static function value_has_elementor_widget( $value ) {
        if ( is_string( $value ) ) {
            return strpos( $value, 'wpspeedo_team' ) !== false;
        }
        if ( ! is_array( $value ) ) {
            return false;
        }
        $visited = 0;
        return self::array_has_widget( $value, $visited, 0 );
    }

    /**
     * @param array<mixed> $value
     */
    private static function array_has_widget( array $value, &$visited, $depth ) {
        if ( $depth > 12 ) {
            return true;
        }
        foreach ( $value as $item ) {
            $visited++;
            if ( $visited > 5000 ) {
                return true;
            }
            if ( $item === 'wpspeedo_team' ) {
                return true;
            }
            if ( is_string( $item ) && strpos( $item, 'wpspeedo_team' ) !== false ) {
                return true;
            }
            if ( is_array( $item ) && self::array_has_widget( $item, $visited, $depth + 1 ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Post statuses whose content is scanned for the shortcode.
     *
     * @return string[]
     */
    private static function scanned_statuses() {
        return [ 'publish', 'draft', 'pending', 'private', 'future' ];
    }

    /**
     * Post types that never hold the shortcode.
     *
     * @return string[]
     */
    private static function excluded_types() {
        return [
            'revision',
            'attachment',
            'nav_menu_item',
            'custom_css',
            'customize_changeset',
            'oembed_cache',
            'user_request',
            'wp_global_styles',
            'wp_font_family',
            'wp_font_face',
        ];
    }

    private static function clean_title( $title ) {
        $title = sanitize_text_field( wp_strip_all_tags( (string) $title ) );
        if ( $title === '' ) {
            return '#';
        }
        if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
            if ( mb_strlen( $title ) > 180 ) {
                $title = mb_substr( $title, 0, 177 ) . '...';
            }
        } elseif ( strlen( $title ) > 180 ) {
            $title = substr( $title, 0, 177 ) . '...';
        }
        return $title;
    }

    private static function post_type_label( $post_type ) {
        static $labels = [];
        if ( isset( $labels[ $post_type ] ) ) {
            return $labels[ $post_type ];
        }
        $object = get_post_type_object( $post_type );
        $label  = ( $object && isset( $object->labels->singular_name ) ) ? (string) $object->labels->singular_name : (string) $post_type;
        $labels[ $post_type ] = $label;
        return $label;
    }

    private static function status_label( $status ) {
        $labels = [
            'draft'   => _x( 'Draft', 'Editor', 'wps-team' ),
            'pending' => _x( 'Pending', 'Editor', 'wps-team' ),
            'private' => _x( 'Private', 'Editor', 'wps-team' ),
            'future'  => _x( 'Scheduled', 'Editor', 'wps-team' ),
        ];
        return isset( $labels[ $status ] ) ? $labels[ $status ] : '';
    }
}
