<?php

/** @noinspection ALL */
namespace WidgetForEventbriteAPI\Includes;

use WidgetForEventbriteAPI\Admin\Admin;
use WidgetForEventbriteAPI\Admin\Admin_Settings;
use WP_Error;
use WidgetForEventbriteAPI\Includes\Widgets\Elementor\Eventbrite_Widget_Elementor_Helpers;
defined( 'ABSPATH' ) || exit;
class Eventbrite_Manager {
    const API_BASE = 'https://www.eventbriteapi.com/v3/';

    /**
     * Last failed call per API key, for the admin notice. Cleared when a call with that key succeeds.
     */
    const STATUS_OPTION = 'wfea_eventbrite_status';

    /**
     * How long to wait before trying Eventbrite again after a failed call.
     */
    const RETRY_DELAY = 2 * MINUTE_IN_SECONDS;

    /**
     * Class instance used by themes and plugins.
     *
     * @var object
     */
    public static $instance;

    protected $token = false;

    /**
     * The key(s) the current call uses, for the status option.
     */
    private $status_token = false;

    /**
     * What is rendering the current list (shortcode, block or elementor), for the notice's "used on".
     */
    private static $render_source = null;

    /**
     * Where a background refresh's list was shown, read back from the transient saved when it was scheduled.
     */
    private $async_source = null;

    /**
     * Start recording what renders the list. Only the outermost caller sets it: an Elementor widget
     * renders through the shortcode, and is reported as the widget.
     *
     * @param string $via shortcode, block or elementor.
     *
     * @return bool Whether this call set it, to pass to end_render_source().
     */
    public static function begin_render_source( $via ) {
        if ( null !== self::$render_source ) {
            return false;
        }
        self::$render_source = $via;
        return true;
    }

    public static function end_render_source( $began ) {
        if ( $began ) {
            self::$render_source = null;
        }
    }

    /**
     * The class constructor.
     *
     * @access public
     */
    public function __construct() {
        // Assign our instance.
        self::$instance = $this;
    }

    /**
     * How long a background refresh keeps where its list is shown: two refresh cycles, so it lasts
     * while the action keeps rescheduling and goes soon after it stops.
     */
    private static function source_ttl() {
        return 2 * max( HOUR_IN_SECONDS, (int) apply_filters( 'wfea_eventbrite_cache_expiry', DAY_IN_SECONDS ) );
    }

    /**
     * Flush all transients.
     *
     */
    public function flush_transients( $service, $request = null ) {
        // Bail if it wasn't an Eventbrite connection that got deleted.
        if ( 'eventbrite' != $service ) {
            return;
        }
        delete_option( self::STATUS_OPTION );
        // Get the list of registered transients.
        $transients = $this->get_wfea_transients();
        // Bail if we have no transients.
        if ( !$transients ) {
            return;
        }
        // Loop through all registered transients, deleting each one.
        foreach ( $transients as $transient ) {
            delete_transient( $transient );
            delete_transient( $transient . '_bak' );
        }
    }

    function get_wfea_transients() {
        // need to cache this as it's a db call but persispent cache is not available yet so using transient
        $transients = get_transient( '_x_wfea_transients' );
        if ( false === $transients ) {
            global $wpdb;
            $prefix = $wpdb->prefix;
            $transients = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", '_transient_wfea%' ) );
            // Remove the "_transient_" part from the names
            $transients = str_replace( '_transient_', '', $transients );
            set_transient( '_x_wfea_transients', $transients, 120 );
        }
        global $wpdb;
        $prefix = $wpdb->prefix;
        $transients = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", '_transient_wfea%' ) );
        // Remove the "_transient_" part from the names
        $transients = str_replace( '_transient_', '', $transients );
        return $transients;
    }

    public function get_single_event( $params ) {
        // Remember an event Eventbrite doesn't have for a while, so a link naming one doesn't call
        // Eventbrite on every page load.
        $miss = 'wfea_miss_' . md5( (( isset( $params['ID'] ) ? (string) $params['ID'] : '' )) . '|' . (( isset( $params['token'] ) ? (string) $params['token'] : '' )) );
        $cached = get_transient( $miss );
        if ( is_wp_error( $cached ) ) {
            return $cached;
        }
        $event = $this->request(
            'events',
            $params,
            false,
            false
        );
        if ( is_wp_error( $event ) ) {
            if ( self::is_not_found( $event ) ) {
                // Only what the error message needs: not the whole response.
                $res = $event->get_error_message();
                set_transient( $miss, new WP_Error($event->get_error_code(), array(
                    'body'     => (string) wp_remote_retrieve_body( $res ),
                    'response' => array(
                        'code'    => 404,
                        'message' => (string) wp_remote_retrieve_response_message( $res ),
                    ),
                )), HOUR_IN_SECONDS );
            }
            return $event;
        }
        $events = array();
        // Fetched by ID, so the list's status didn't select it: a draft only when the list asks for drafts.
        $status = ( isset( $params['status'] ) && is_string( $params['status'] ) ? $params['status'] : 'live' );
        $draft = is_object( $event ) && isset( $event->status ) && 'draft' === $event->status;
        if ( !empty( $event ) && (!$draft || in_array( $status, array('all', 'draft'), true )) ) {
            $events[0] = $event;
            $events = array_map( array($this, 'map_event_keys'), $events );
        }
        $api_results = new \stdClass();
        $api_results->events = $events;
        return $api_results;
    }

    /**
     * Get events from a collection.
     *
     * @access public
     *
     * @param array $params Parameters to be passed during the API call.
     * @param bool $force Force a fresh API call, ignoring any existing transient.
     *
     * @return object Eventbrite_Manager
     */
    public function get_collection_events( $params = array(), $force = false ) {
        if ( !isset( $params['collection_id'] ) ) {
            return new WP_Error('wfea-no-collection-id', esc_html__( 'No collection ID provided', 'widget-for-eventbrite-api' ));
        }
        $collection_ids = $params['collection_id'];
        unset($params['collection_id']);
        unset($params['start_date.range_start']);
        unset($params['start_date.range_end']);
        // Store the status filter if it exists (will be applied post-query)
        $status_filter = ( isset( $params['status'] ) ? $params['status'] : null );
        // Handle multiple collection IDs (comma-separated)
        $collection_id_array = array_map( 'trim', explode( ',', $collection_ids ) );
        $merged_results = (object) array(
            'events' => array(),
        );
        foreach ( $collection_id_array as $collection_id ) {
            if ( empty( $collection_id ) ) {
                continue;
            }
            // Get the raw results for this collection
            $results = $this->request(
                'collection_events',
                $params,
                $collection_id,
                $force
            );
            if ( is_wp_error( $results ) ) {
                // If the collection doesn't exist (404), skip it silently
                // Use the utility function to properly extract error message from the API response
                $error_message = Utilities::get_instance()->get_api_error_string( $results );
                if ( strpos( $error_message, 'The path you requested does not exist' ) !== false || strpos( $error_message, 'NOT_FOUND' ) !== false || strpos( $error_message, '404' ) !== false ) {
                    continue;
                    // Skip this collection and try the next one
                }
                // For other errors (like auth errors), return them
                if ( count( $collection_id_array ) === 1 ) {
                    return $results;
                    // Single collection with non-404 error
                }
                // For multiple collections, skip on non-404 errors too
                continue;
            }
            // If we have events, map them and merge
            if ( !empty( $results ) && property_exists( $results, 'events' ) ) {
                if ( !empty( $results->events ) ) {
                    $results->events = array_map( array($this, 'map_event_keys'), $results->events );
                    $merged_results->events = array_merge( $merged_results->events, $results->events );
                }
            }
        }
        // Collections return a series as its parent record, expand to occurrences.
        $merged_results->events = $this->expand_series_parents( $merged_results->events, $params, $force );
        // Apply status filter post-query if it was provided
        if ( $status_filter && !empty( $merged_results->events ) ) {
            $filtered_events = array();
            foreach ( $merged_results->events as $event ) {
                // Check if event status matches the filter
                if ( $this->event_matches_status_filter( $event, $status_filter ) ) {
                    $filtered_events[] = $event;
                }
            }
            $merged_results->events = $filtered_events;
        }
        // Add pagination info for consistency
        if ( !property_exists( $merged_results, 'pagination' ) ) {
            $merged_results->pagination = new \stdClass();
            $merged_results->pagination->object_count = count( $merged_results->events );
            $merged_results->pagination->page_number = 1;
            $merged_results->pagination->page_size = 50;
            $merged_results->pagination->page_count = 1;
            $merged_results->pagination->has_more_items = false;
        }
        return $merged_results;
    }

    /**
     * Replace any series parent events with their individual occurrences.
     *
     * Eventbrite's collections endpoint returns a repeating event as a single
     * parent record whose start is the first occurrence and whose end is the
     * last, so the front end renders one row spanning the whole run. The
     * organisations endpoint returns the occurrences instead. This brings the
     * collection path into line with it.
     *
     * @param array $events Mapped event objects.
     * @param array $params Params to pass through to the API (token etc).
     * @param bool  $force  Force a fresh API call.
     *
     * @return array
     */
    private function expand_series_parents( $events, $params = array(), $force = false ) {
        if ( empty( $events ) ) {
            return $events;
        }
        $expanded = array();
        foreach ( $events as $event ) {
            if ( empty( $event->is_series_parent ) ) {
                $expanded[] = $event;
                continue;
            }
            $children = $this->get_series_events( $event->ID, $params, $force );
            // On any failure keep the parent so behaviour is no worse than before.
            if ( is_wp_error( $children ) || empty( $children ) ) {
                $expanded[] = $event;
                continue;
            }
            $expanded = array_merge( $expanded, $children );
        }
        return $expanded;
    }

    /**
     * Get the individual occurrences of a series.
     *
     * @param string $series_id Series parent event ID.
     * @param array  $params    Params to be passed during the API call.
     * @param bool   $force     Force a fresh API call.
     *
     * @return array|WP_Error Mapped event objects.
     */
    private function get_series_events( $series_id, $params = array(), $force = false ) {
        // Not accepted by this endpoint (HTTP 400), and removing it here keeps
        // the transient key independent of the status attribute.
        unset($params['status']);
        $results = $this->request(
            'series_events',
            $params,
            $series_id,
            $force
        );
        if ( is_wp_error( $results ) ) {
            return $results;
        }
        if ( empty( $results ) || !property_exists( $results, 'events' ) || empty( $results->events ) ) {
            return array();
        }
        return array_map( array($this, 'map_event_keys'), $results->events );
    }

    /**
     * Get user-owned private and public events.
     *
     * @access public
     *
     * @param array $params Parameters to be passed during the API call.
     * @param bool $force Force a fresh API call, ignoring any existing transient.
     *
     * @return object Eventbrite_Manager
     */
    public function get_organizations_events( $params = array(), $force = false ) {
        if ( isset( $params['organization_id'] ) ) {
            $organizations = (object) array(
                'organizations' => array((object) array(
                    'id' => $params['organization_id'],
                )),
            );
            unset($params['organization_id']);
        } else {
            $organizations = $this->request(
                'organizations',
                $params,
                false,
                $force
            );
            if ( is_wp_error( $organizations ) ) {
                return $organizations;
            }
        }
        $merged_results = (object) array(
            'events' => array(),
        );
        if ( !empty( $organizations ) && property_exists( $organizations, 'organizations' ) ) {
            foreach ( $organizations->organizations as $organization ) {
                $org_id = $organization->id;
                // Get the raw results.
                $results = $this->request(
                    'user_owned_events',
                    $params,
                    $org_id,
                    $force
                );
                if ( is_wp_error( $results ) ) {
                    return $results;
                }
                // If we have events, map them to the format expected by Eventbrite_Event
                if ( !empty( $results ) && property_exists( $results, 'events' ) ) {
                    if ( !empty( $results->events ) ) {
                        $results->events = array_map( array($this, 'map_event_keys'), $results->events );
                    }
                    $merged_results->events = array_merge( $merged_results->events, $results->events );
                }
            }
        }
        return $merged_results;
    }

    /**
     * Increase the timeout for Eventbrite API calls from the default 5 seconds to 30.
     *
     * @access public
     */
    public function increase_timeout() {
        return 30;
    }

    /**
     * Make a call to the Eventbrite v3 REST API, or return an existing transient.
     *
     * @access public
     *
     * @param string $endpoint Valid Eventbrite v3 API endpoint.
     * @param array $params Parameters passed to the API during a call.
     * @param int|string|bool $id A specific event ID used for calls to the event_details endpoint.
     * @param bool $force Force a fresh API call, ignoring any existing transient.
     *
     * @return object Request results
     *
     *
     * async all API calls using action scheduler
     *
     * Check if we have it cached
     * If not check if we have an action scheduled
     * If not schedule an action to get the cache
     *
     */
    public function request(
        $endpoint,
        $params = array(),
        $id = false,
        $force = false
    ) {
        if ( isset( $params['page'] ) ) {
            unset($params['page']);
        }
        // Sites that use only EventKiln have no Eventbrite key, so don't call Eventbrite or log a failure.
        if ( empty( $params['token'] ) && '' === EventKiln_Source::default_eventbrite_key() ) {
            return new WP_Error('wfea-no-api-key-set', esc_html__( 'No Eventbrite API key set, please set in settings', 'widget-for-eventbrite-api' ));
        }
        // Return a cached result if we have one.
        // if environment variable WFEA_DEV_NOCACHE is defined and true, force API request
        if ( defined( 'WFEA_DEV_NOCACHE' ) && true === WFEA_DEV_NOCACHE ) {
            $force = true;
        }
        $repeat = (int) apply_filters( 'wfea_eventbrite_cache_expiry', DAY_IN_SECONDS );
        if ( $repeat <= 60 || $force ) {
            return $this->process_request( $endpoint, $params, $id );
        }
        if ( !$force ) {
            $cached = $this->get_cache( $endpoint, $params, $id );
            if ( !empty( $cached ) ) {
                if ( defined( 'WP_DEBUG' ) && true === WP_DEBUG ) {
                    error_log( print_r( array(
                        'msg'  => 'Widget for Eventbrite: Debug:  Cache hit',
                        'call' => array(
                            'endpoint' => $endpoint,
                            'params'   => self::loggable_params( $params ),
                            'id'       => $id,
                        ),
                    ), true ) );
                }
                if ( in_array( $endpoint, array(
                    'organizations',
                    'user_owned_events',
                    'destination/events',
                    'collection_events',
                    'series_events'
                ) ) ) {
                    $cached->cached = true;
                }
                return $cached;
            } else {
                if ( defined( 'WP_DEBUG' ) && true === WP_DEBUG ) {
                    error_log( print_r( array(
                        'msg'  => 'Widget for Eventbrite: Debug:  No Cache so will try refresh',
                        'call' => array(
                            'endpoint' => $endpoint,
                            'params'   => self::loggable_params( $params ),
                            'id'       => $id,
                        ),
                    ), true ) );
                }
                /**
                 * @var \Freemius $wfea_fs Object for freemius.
                 */
                global $wfea_fs;
            }
            return $this->process_request( $endpoint, $params, $id );
        }
    }

    private function process_request( $endpoint, $params, $id ) {
        $options = get_option( 'widget-for-eventbrite-api-settings', Admin_Settings::option_defaults( 'widget-for-eventbrite-api-settings' ) );
        if ( false === $this->token ) {
            if ( !empty( $params['token'] ) || !empty( $options['key'] ) ) {
                if ( !empty( $params['token'] ) ) {
                    $this->token = $params['token'];
                } else {
                    $widget_helpers = new Eventbrite_Widget_Elementor_Helpers();
                    $this->token = $widget_helpers->get_default_api_key();
                }
            }
        }
        // Extend the HTTP timeout to account for Eventbrite API calls taking longer than ~5 seconds.
        add_filter( 'http_request_timeout', array($this, 'increase_timeout') );
        $this->status_token = ( !empty( $params['token'] ) ? $params['token'] : $this->token );
        // Make a fresh request. The settings hold an empty key on sites that use only EventKiln, and
        // Eventbrite answers an empty token with "Authorization header format invalid".
        if ( false !== $this->token && '' !== (string) $this->token ) {
            $request = $this->call( $endpoint, $params, $id );
        } else {
            $request = new WP_error('wfea-no-api-key-set', esc_html__( 'No Eventbrite API key set, please set in settings', 'widget-for-eventbrite-api' ));
        }
        // Remove the timeout extension for any non-Eventbrite calls.
        // Remove the timeout extension for any non-Eventbrite calls.
        remove_filter( 'http_request_timeout', array($this, 'increase_timeout') );
        // If we get back a proper response, cache it.
        if ( !is_wp_error( $request ) ) {
            $transient_name = $this->get_transient_name( $endpoint, $params, $id );
            // if there are backup transient and is is different to the request if so we need to flush cache
            $transient_name_bak = $transient_name . '_bak';
            // need a copy as we will remove pagination
            $current_request = $request;
            $transient_bak = get_transient( $transient_name_bak );
            // check if the request is the same as the backup transient if not then we will clear cache
            if ( false !== $transient_bak ) {
                // pagination is not part of the request so remove it
                if ( property_exists( $current_request, 'pagination' ) ) {
                    unset($current_request->pagination);
                }
                if ( property_exists( $transient_bak, 'pagination' ) ) {
                    unset($transient_bak->pagination);
                }
                $serialized_request = serialize( $current_request );
                $serialize_transient_bak = serialize( $transient_bak );
                if ( $serialized_request != $serialize_transient_bak ) {
                    Utilities::get_instance()->clear_all_caches_for_posts_with_shortcode();
                }
            }
            // No copy yet means this is the first fetch of this set, so no page shows older data
            // from it. Purging every page here would let any new set of values empty the page cache.
            set_transient( $transient_name, $request, apply_filters( 'wfea_eventbrite_cache_expiry', DAY_IN_SECONDS ) );
            // save a copy for a month incase EB is unavailable and useful to tell if data changes for cache clearing
            set_transient( $transient_name . '_bak', $request, MONTH_IN_SECONDS );
            // when the copy was fetched, so a failure only serves it while it is recent enough
            set_transient( $transient_name . '_bak_at', time(), MONTH_IN_SECONDS );
            $this->record_success();
        } else {
            if ( defined( 'WP_DEBUG' ) && true === WP_DEBUG ) {
                error_log( print_r( array(
                    'msg'   => 'Widget for Eventbrite: Debug: Call issue',
                    'call'  => array(
                        'endpoint' => $endpoint,
                        'params'   => self::loggable_params( $params ),
                        'id'       => $id,
                    ),
                    'error' => Utilities::get_instance()->get_api_error_string( $request ),
                ), true ) );
            }
            // An event Eventbrite doesn't have says nothing about the key, so it isn't a key failure.
            if ( 'wfea-no-api-key-set' !== $request->get_error_code() && !('events' === $endpoint && self::is_not_found( $request )) ) {
                $this->record_failure( $request );
            }
            // Go stale, never blank: serve the last good copy for any failure (a timeout, an Eventbrite
            // error or a revoked key) and try again shortly. The admin notice reports the failure.
            $transient_name = $this->get_transient_name( $endpoint, $params, $id );
            $transient_value = get_transient( $transient_name );
            if ( false === $transient_value ) {
                $transient_value = $this->get_recent_backup( $transient_name );
            } else {
                $this->record_backup_in_use( (int) get_transient( $transient_name . '_bak_at' ) );
            }
            if ( false !== $transient_value ) {
                set_transient( $transient_name, $transient_value, self::RETRY_DELAY );
                error_log( '[' . gmdate( 'F j, Y, g:i a e O' ) . '] ' . Utilities::get_instance()->get_api_error_string( $request ) . ' attempt: using back up' );
                return $transient_value;
            }
        }
        return $request;
    }

    /**
     * build up the call to make to EB and handle EB pagination merge into results array
     *
     * @param $endpoint
     * @param $query_params
     * @param $object_id
     *
     * @return mixed|null
     */
    /**
     * The backup copy of a call's result, if it is recent enough to show.
     *
     * The copy is not renewed on failure, so a site that can't reach Eventbrite stops showing it
     * once it is older than the wfea_eventbrite_backup_max_age filter (default a week, and never less
     * than two cache periods), rather than showing the same old events indefinitely.
     *
     * @param string $transient_name The call's transient name.
     *
     * @return mixed The copy, or false.
     */
    private function get_recent_backup( $transient_name ) {
        $backup = get_transient( $transient_name . '_bak' );
        if ( false === $backup ) {
            return false;
        }
        $fetched_at = get_transient( $transient_name . '_bak_at' );
        if ( false === $fetched_at ) {
            // Saved before the fetch time was kept, so its age is unknown: allow it one more period from now.
            $fetched_at = time();
            set_transient( $transient_name . '_bak_at', $fetched_at, MONTH_IN_SECONDS );
        }
        $cache_expiry = (int) apply_filters( 'wfea_eventbrite_cache_expiry', DAY_IN_SECONDS );
        $max_age = (int) apply_filters( 'wfea_eventbrite_backup_max_age', max( WEEK_IN_SECONDS, 2 * $cache_expiry ) );
        if ( time() - (int) $fetched_at > $max_age ) {
            return false;
        }
        $this->record_backup_in_use( (int) $fetched_at );
        return $backup;
    }

    /**
     * A key for the status option, so the API key itself is not stored a second time.
     */
    private function status_key() {
        return md5( serialize( $this->status_token ) );
    }

    private function get_status() {
        $status = get_option( self::STATUS_OPTION );
        return ( is_array( $status ) ? $status : array() );
    }

    /**
     * Whether a failed call was Eventbrite answering 404 (no such object). A failed call carries the
     * response as its message (request_api).
     *
     * @param WP_Error $error The failed call.
     *
     * @return bool
     */
    private static function is_not_found( $error ) {
        $res = $error->get_error_message();
        return is_array( $res ) && 404 === (int) wp_remote_retrieve_response_code( $res );
    }

    /**
     * Record a failed call. A repeat failure of the same key updates its entry, so a dismissal and the
     * pages it was used on are kept; a success removes the entry (record_success), so the next failure
     * after that is new and shows again.
     */
    private function record_failure( $error ) {
        $status = $this->get_status();
        $key = $this->status_key();
        $entry = ( isset( $status[$key] ) && is_array( $status[$key] ) ? $status[$key] : array() );
        $where = ( isset( $entry['where'] ) && is_array( $entry['where'] ) ? $entry['where'] : array() );
        $source = ( $this->async_source ? $this->async_source : $this->failure_source() );
        if ( $source ) {
            $where = array_filter( $where, function ( $seen ) use($source) {
                if ( !empty( $source['post_id'] ) ) {
                    return empty( $seen['post_id'] ) || (int) $seen['post_id'] !== (int) $source['post_id'];
                }
                return empty( $seen['url'] ) || $seen['url'] !== $source['url'];
            } );
            array_unshift( $where, $source );
            $where = array_slice( array_values( $where ), 0, 3 );
        }
        $status[$key] = array_merge( $entry, array(
            'error'       => Utilities::get_instance()->get_api_error_string( $error ),
            'at'          => time(),
            'label'       => $this->token_label(),
            'in_settings' => $this->token_in_settings(),
            'where'       => $where,
            'backup_from' => 0,
        ) );
        update_option( self::STATUS_OPTION, $status, false );
    }

    /**
     * Where the failing list is shown: the post and the path, and what rendered it.
     *
     * @return array|null { post_id, url, via }, or null when there is nothing to say.
     */
    private function failure_source() {
        $via = self::$render_source;
        $post_id = 0;
        $url = '';
        if ( wp_doing_ajax() || defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            // The details pop-up and calendar call back from the page, so the page is the referrer. The
            // caller sets the referrer, so only a post that shows a list is named, and never its path.
            $referer = wp_get_referer();
            if ( $referer ) {
                if ( false !== strpos( $referer, '/wp-admin/' ) ) {
                    // The block editor's preview: post.php?post=ID&action=edit.
                    $query = array();
                    wp_parse_str( (string) wp_parse_url( $referer, PHP_URL_QUERY ), $query );
                    $post_id = ( isset( $query['post'] ) ? absint( $query['post'] ) : 0 );
                } else {
                    $post_id = url_to_postid( $referer );
                }
                if ( !self::post_shows_list( $post_id ) ) {
                    $post_id = 0;
                }
            }
            if ( null === $via ) {
                $via = 'popup';
            }
        } elseif ( wp_doing_cron() ) {
            return null;
        } else {
            if ( is_404() ) {
                // Random paths from bots would push the real pages out of the list.
                return null;
            }
            // get_the_ID() on an archive is whatever post the loop left behind.
            $post_id = ( is_singular() ? (int) get_queried_object_id() : 0 );
            if ( isset( $_SERVER['REQUEST_URI'] ) ) {
                // Parsed as a path on this site, so '//host/x' is not read as another host.
                $request = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
                $url = (string) wp_parse_url( home_url( '/' . ltrim( $request, '/' ) ), PHP_URL_PATH );
            }
        }
        // A path on this site only: '//host/x' would otherwise become a link to another site.
        $url = ( '' === $url ? '' : '/' . ltrim( $url, '/' ) );
        if ( !$post_id && '' === $url ) {
            return null;
        }
        return array(
            'post_id' => (int) $post_id,
            'url'     => $url,
            'via'     => ( null === $via ? '' : (string) $via ),
        );
    }

    /**
     * Whether a post holds one of this plugin's lists: the shortcode, a block or the Elementor widget.
     *
     * @param int $post_id Post ID.
     *
     * @return bool
     */
    private static function post_shows_list( $post_id ) {
        $post = ( $post_id ? get_post( $post_id ) : null );
        if ( !$post ) {
            return false;
        }
        if ( has_shortcode( $post->post_content, 'wfea' ) || false !== strpos( $post->post_content, '<!-- wp:widget-for-eventbrite-api/' ) ) {
            return true;
        }
        $elementor = get_post_meta( $post->ID, '_elementor_data', true );
        return is_string( $elementor ) && false !== strpos( $elementor, '"widgetType":"eventbrite-widget"' );
    }

    private function record_backup_in_use( $fetched_at ) {
        if ( !$fetched_at ) {
            return;
        }
        $status = $this->get_status();
        $key = $this->status_key();
        if ( isset( $status[$key] ) ) {
            $status[$key]['backup_from'] = ( isset( $status[$key]['backup_from'] ) && $status[$key]['backup_from'] ? min( $status[$key]['backup_from'], $fetched_at ) : $fetched_at );
            update_option( self::STATUS_OPTION, $status, false );
        }
    }

    private function record_success() {
        $status = $this->get_status();
        $key = $this->status_key();
        if ( isset( $status[$key] ) ) {
            unset($status[$key]);
            update_option( self::STATUS_OPTION, $status, false );
        }
    }

    /**
     * The settings label of the API key(s) in use, so the notice can name the failing key.
     */
    private function token_label() {
        $options = get_option( 'widget-for-eventbrite-api-settings', array() );
        $labels = array();
        foreach ( (array) $this->status_token as $token ) {
            $label = '';
            if ( isset( $options['key'] ) && is_array( $options['key'] ) ) {
                foreach ( $options['key'] as $index => $api_key ) {
                    if ( is_array( $api_key ) && isset( $api_key['key'] ) && $api_key['key'] === $token ) {
                        $label = ( !empty( $api_key['label'] ) ? $api_key['label'] : sprintf( 'API key %d', (int) $index + 1 ) );
                    }
                }
            }
            // Never show the key itself, only its last 4 characters if it has no label.
            $labels[] = ( '' !== $label ? $label : '…' . substr( (string) $token, -4 ) );
        }
        return implode( ', ', $labels );
    }

    /**
     * Whether every key the call used is in Settings. A key that is not was typed into a shortcode,
     * block or widget, and has to be changed there.
     */
    private function token_in_settings() {
        $options = get_option( 'widget-for-eventbrite-api-settings', array() );
        $saved = array();
        if ( isset( $options['key'] ) && is_array( $options['key'] ) ) {
            foreach ( $options['key'] as $api_key ) {
                if ( is_array( $api_key ) && isset( $api_key['key'] ) ) {
                    $saved[] = $api_key['key'];
                }
            }
        }
        foreach ( (array) $this->status_token as $token ) {
            if ( !in_array( $token, $saved, true ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * The failures to report: not dismissed, and less than a month old (a key that is never called
     * again stops being reported).
     *
     * @return array Entries keyed as in the status option.
     */
    private static function visible_failures() {
        $status = get_option( self::STATUS_OPTION );
        if ( !is_array( $status ) ) {
            return array();
        }
        return array_filter( $status, function ( $failure ) {
            return is_array( $failure ) && empty( $failure['dismissed'] ) && !empty( $failure['at'] ) && time() - (int) $failure['at'] <= MONTH_IN_SECONDS;
        } );
    }

    /**
     * Dismiss every failure the notice shows. A dismissed key stays hidden while it keeps failing; it
     * shows again only after a call with it succeeds and it then fails again.
     *
     * @param string $nonce The nonce from the dismiss link.
     *
     * @return bool Whether the dismissal was allowed and made.
     */
    public static function dismiss_failures( $nonce ) {
        if ( !current_user_can( 'install_plugins' ) || !wp_verify_nonce( $nonce, 'wfea_dismiss_eventbrite_status' ) ) {
            return false;
        }
        $status = get_option( self::STATUS_OPTION );
        if ( !is_array( $status ) ) {
            return true;
        }
        foreach ( array_keys( self::visible_failures() ) as $key ) {
            $status[$key]['dismissed'] = true;
        }
        update_option( self::STATUS_OPTION, $status, false );
        return true;
    }

    /**
     * The admin-post handler for the notice's "Dismiss all" link.
     */
    public static function handle_dismiss_failures() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- this is the nonce, verified in dismiss_failures().
        $nonce = ( isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '' );
        if ( !self::dismiss_failures( $nonce ) ) {
            wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'widget-for-eventbrite-api' ), 403 );
        }
        wp_safe_redirect( ( wp_get_referer() ? wp_get_referer() : admin_url() ) );
        exit;
    }

    /**
     * Tell admins when Eventbrite calls are failing, as visitors are shown saved events instead.
     * One notice, one row per API key, with the pages each key is used on.
     */
    public static function admin_notice() {
        if ( !Admin::can_display_admin_notice() ) {
            return;
        }
        $failures = self::visible_failures();
        if ( empty( $failures ) ) {
            return;
        }
        $rows = array();
        foreach ( $failures as $failure ) {
            $rows[] = self::failure_row( $failure );
        }
        $shown = array_slice( $rows, 0, 3 );
        $hidden = array_slice( $rows, 3 );
        echo '<div class="notice notice-warning wfea-eventbrite-status"><p><strong>';
        echo esc_html( _n(
            'Display Eventbrite Events: Eventbrite events could not be refreshed for this API key.',
            'Display Eventbrite Events: Eventbrite events could not be refreshed for these API keys.',
            count( $rows ),
            'widget-for-eventbrite-api'
        ) );
        echo '</strong></p><ul>';
        echo implode( '', $shown );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in failure_row()
        echo '</ul>';
        if ( $hidden ) {
            printf( 
                '<details><summary>%s</summary><ul>%s</ul></details>',
                /* translators: %d: number of further API keys */
                esc_html( sprintf( _n(
                    'Show %d more',
                    'Show %d more',
                    count( $hidden ),
                    'widget-for-eventbrite-api'
                ), count( $hidden ) ) ),
                implode( '', $hidden )
             );
        }
        printf(
            '<p><a href="%1$s">%2$s</a> | <a href="%3$s">%4$s</a></p></div>',
            esc_url( admin_url( 'options-general.php?page=widget-for-eventbrite-api-settings' ) ),
            esc_html__( 'Check the API key settings', 'widget-for-eventbrite-api' ),
            esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wfea_dismiss_eventbrite_status' ), 'wfea_dismiss_eventbrite_status' ) ),
            esc_html__( 'Dismiss all', 'widget-for-eventbrite-api' )
        );
    }

    /**
     * One escaped <li> for the notice.
     */
    private static function failure_row( $failure ) {
        $format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
        $failure = array_merge( array(
            'label' => '',
            'error' => '',
        ), $failure );
        if ( !empty( $failure['backup_from'] ) ) {
            $fallback = sprintf( 
                /* translators: %s: date and time */
                esc_html__( 'Visitors are being shown the events fetched on %s.', 'widget-for-eventbrite-api' ),
                esc_html( wp_date( $format, (int) $failure['backup_from'] ) )
             );
        } else {
            $fallback = esc_html__( 'Lists using this key show no events until a call succeeds.', 'widget-for-eventbrite-api' );
        }
        // Entries saved by older versions have no in_settings: a key named only by its last 4 characters was not in Settings.
        $in_settings = ( isset( $failure['in_settings'] ) ? (bool) $failure['in_settings'] : 0 !== strpos( (string) $failure['label'], '…' ) );
        if ( $in_settings ) {
            $advice = esc_html__( 'This clears once a call with this key succeeds.', 'widget-for-eventbrite-api' );
        } else {
            $advice = esc_html__( 'This key is not in Settings: it is set on a shortcode, block or widget. Update or remove it there.', 'widget-for-eventbrite-api' );
        }
        $used = array();
        if ( !empty( $failure['where'] ) && is_array( $failure['where'] ) ) {
            foreach ( $failure['where'] as $where ) {
                $used[] = self::where_link( $where );
            }
        }
        $used = array_filter( $used );
        return sprintf(
            '<li><strong>%1$s</strong> %2$s %3$s %4$s%5$s</li>',
            sprintf( 
                /* translators: %s: API key label */
                esc_html__( 'API key "%s".', 'widget-for-eventbrite-api' ),
                esc_html( (string) $failure['label'] )
             ),
            sprintf( 
                /* translators: 1: date and time, 2: error message */
                esc_html__( 'Last failure %1$s: %2$s.', 'widget-for-eventbrite-api' ),
                esc_html( wp_date( $format, (int) $failure['at'] ) ),
                esc_html( rtrim( (string) $failure['error'], '. ' ) )
             ),
            $fallback,
            $advice,
            ( $used ? ' ' . esc_html__( 'Used on:', 'widget-for-eventbrite-api' ) . ' ' . implode( ', ', $used ) : '' )
        );
    }

    /**
     * An escaped link to where a key is used: the post's title with an edit link, or the page's path.
     */
    private static function where_link( $where ) {
        $via_labels = array(
            'shortcode' => __( 'shortcode', 'widget-for-eventbrite-api' ),
            'block'     => __( 'block', 'widget-for-eventbrite-api' ),
            'elementor' => __( 'Elementor widget', 'widget-for-eventbrite-api' ),
            'popup'     => __( 'details pop-up or calendar', 'widget-for-eventbrite-api' ),
        );
        $via = ( !empty( $where['via'] ) && isset( $via_labels[$where['via']] ) ? ' (' . esc_html( $via_labels[$where['via']] ) . ')' : '' );
        if ( !empty( $where['post_id'] ) && get_post( (int) $where['post_id'] ) ) {
            $title = get_the_title( (int) $where['post_id'] );
            $title = ( '' !== $title ? $title : sprintf( '#%d', (int) $where['post_id'] ) );
            $edit = get_edit_post_link( (int) $where['post_id'], 'raw' );
            $link = ( $edit ? sprintf( '<a href="%1$s">%2$s</a>', esc_url( $edit ), esc_html( $title ) ) : esc_html( $title ) );
            return $link . $via;
        }
        if ( !empty( $where['url'] ) ) {
            $path = '/' . ltrim( (string) $where['url'], '/' );
            return sprintf( '<a href="%1$s">%2$s</a>', esc_url( home_url( $path ) ), esc_html( $path ) ) . $via;
        }
        return '';
    }

    private function call( $endpoint, $query_params = array(), $object_id = null ) {
        global $wfea_fs;
        // IDs are path segments: encode them, so a value can only ever name one object, never another path.
        if ( null !== $object_id && false !== $object_id ) {
            $object_id = rawurlencode( (string) $object_id );
        }
        if ( isset( $query_params['ID'] ) ) {
            $query_params['ID'] = rawurlencode( (string) $query_params['ID'] );
        }
        $endpoint_map = array(
            'user_owned_events' => 'organizations/' . $object_id . '/events',
            'organizations'     => 'users/me/organizations',
            'description'       => 'events/' . $object_id . '/description',
            'organizers'        => 'organizers/' . $object_id,
            'events'            => 'events/',
            'collection_events' => 'collections/' . $object_id . '/events',
            'series_events'     => 'series/' . $object_id . '/events',
        );
        $endpoint_base = trailingslashit( self::API_BASE . $endpoint_map[$endpoint] );
        $endpoint_url = $endpoint_base;
        if ( 'user_owned_events' == $endpoint ) {
            // Query for 'live' events by default (rather than 'all', which includes events in the past).
            if ( !isset( $query_params['status'] ) ) {
                $query_params['status'] = 'live';
            }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Plugin's custom filter hook
            $query_params['expand'] = apply_filters(
                'eventbrite_api_expansions',
                'event_sales_status,ticket_availability,external_ticketing,music_properties,logo,organizer,venue,ticket_classes,format,category,subcategory',
                $endpoint,
                $query_params,
                $object_id
            );
            $endpoint_url = $this->safe_add_query_arg( $query_params, $endpoint_url );
        } elseif ( 'collection_events' == $endpoint ) {
            // Remove status parameter as it's not valid for collections endpoint
            if ( isset( $query_params['status'] ) ) {
                unset($query_params['status']);
            }
            // Set default time filter for collections (from API documentation)
            if ( !isset( $query_params['time_filter'] ) ) {
                $query_params['time_filter'] = 'current_future';
            }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Plugin's custom filter hook
            $query_params['expand'] = apply_filters(
                'eventbrite_api_expansions',
                'series,venue,event_sales_status,ticket_availability,external_ticketing,music_properties,logo,organizer,ticket_classes,format,category,subcategory',
                $endpoint,
                $query_params,
                $object_id
            );
            $endpoint_url = $this->safe_add_query_arg( $query_params, $endpoint_url );
        } elseif ( 'series_events' == $endpoint ) {
            // The series events endpoint rejects `status` with a 400.
            if ( isset( $query_params['status'] ) ) {
                unset($query_params['status']);
            }
            if ( !isset( $query_params['time_filter'] ) ) {
                $query_params['time_filter'] = 'current_future';
            }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Plugin's custom filter hook
            $query_params['expand'] = apply_filters(
                'eventbrite_api_expansions',
                'venue,event_sales_status,ticket_availability,external_ticketing,music_properties,logo,organizer,ticket_classes,format,category,subcategory',
                $endpoint,
                $query_params,
                $object_id
            );
            $endpoint_url = $this->safe_add_query_arg( $query_params, $endpoint_url );
        } elseif ( 'organizations' == $endpoint ) {
            $url = explode( '?', esc_url_raw( $endpoint_base ) );
            $endpoint_url = $url[0];
        }
        if ( !isset( $query_params['token'] ) && false !== $this->token ) {
            $query_params['token'] = $this->token;
        }
        $tokens = $query_params['token'];
        if ( is_string( $tokens ) ) {
            $tokens = array($tokens);
        }
        $items = array();
        foreach ( $tokens as $token ) {
            $query_params['token'] = $token;
            $token_response = $this->request_api( $endpoint_url, $query_params );
            if ( !is_wp_error( $token_response ) && empty( $response ) ) {
                $response = $token_response;
            }
            if ( !is_wp_error( $token_response ) ) {
                if ( 'organizations' === $endpoint ) {
                    if ( !empty( $token_response->organizations ) && is_array( $token_response->organizations ) ) {
                        $items = array_merge( $items, $token_response->organizations );
                    }
                } elseif ( 'user_owned_events' === $endpoint || 'events' === $endpoint || 'collection_events' === $endpoint || 'series_events' === $endpoint ) {
                    if ( !empty( $token_response->events ) && is_array( $token_response->events ) ) {
                        $items = array_merge( $items, $token_response->events );
                    }
                }
                if ( isset( $token_response->pagination->has_more_items ) ) {
                    while ( $token_response->pagination->has_more_items ) {
                        // Use our safe_add_query_arg method instead of add_query_arg to preserve dot notation
                        $continuation_url = $this->safe_add_query_arg( array(
                            'continuation' => $token_response->pagination->continuation,
                        ), $endpoint_url );
                        $next_response = $this->request_api( $continuation_url, array(
                            'token' => $token,
                        ) );
                        if ( !is_wp_error( $next_response ) && !empty( $next_response->events ) && is_array( $next_response->events ) ) {
                            $items = array_merge( $items, $next_response->events );
                            $token_response->pagination = $next_response->pagination;
                        } else {
                            break;
                        }
                    }
                }
            }
        }
        if ( is_wp_error( $token_response ) ) {
            $response = $token_response;
        } elseif ( 'organizations' === $endpoint ) {
            $response->organizations = $items;
        } elseif ( 'user_owned_events' === $endpoint || 'events' === $endpoint || 'collection_events' === $endpoint || 'series_events' === $endpoint ) {
            $response->events = $items;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Plugin's custom action hook
        return apply_filters(
            'eventbrite_api_call_response',
            $response,
            $endpoint,
            $query_params,
            $object_id
        );
    }

    /**
     * Call to Eventbrite API
     *
     * @param $url
     * @param array $query_params
     *
     * @return mixed|WP_Error
     */
    private function request_api( $url, array $query_params = array() ) {
        $params = array(
            'method' => 'GET',
        );
        if ( !isset( $query_params['token'] ) || empty( $query_params['token'] ) ) {
            $params['headers']['Authorization'] = 'Bearer' . ' ' . (string) $this->token;
        } else {
            $params['headers']['Authorization'] = 'Bearer' . ' ' . (string) $query_params['token'];
        }
        $res = wp_remote_get( $url, $params );
        if ( in_array( wp_remote_retrieve_response_code( $res ), array(200, 201, 202) ) ) {
            return json_decode( wp_remote_retrieve_body( $res ) );
        }
        return new WP_Error('eventbrite-api-request-error', $res);
    }

    /**
     * Determine a transient's name based on endpoint and parameters.
     *
     * @access protected
     *
     * @param string $endpoint Endpoint being called.
     * @param array $params Parameters to be passed during the API call.
     * @param integer $id specifuc id of organisation or event
     *
     * @return string
     */
    protected function get_transient_name( $endpoint, $params, $id ) {
        // Results in 62 characters for the timeout option name (maximum is 64).
        $transient_name = 'wfea_' . md5( $endpoint . implode( $params ) . $id );
        return $transient_name;
    }

    /**
     * Get the transient for a certain endpoint and combination of parameters and id.
     * get_transient() returns false if not found.
     *
     * @access protected
     *
     * @param string $endpoint Endpoint being called.
     * @param array $params Parameters to be passed during the API call.
     * @param integer $id specifuc id of organisation or event
     *
     * @return mixed Transient if found, false if not.
     */
    protected function get_cache( $endpoint, $params, $id ) {
        $transient_name = $this->get_transient_name( $endpoint, $params, $id );
        $transient_value = $this->get_cache_transient( $endpoint, $params, $id );
        return $transient_value;
    }

    protected function get_cache_transient( $endpoint, $params, $id ) {
        return get_transient( $this->get_transient_name( $endpoint, $params, $id ) );
    }

    /**
     * Request params safe to write to a debug log: the API token is masked to its last 4 characters.
     *
     * @param array $params Request params.
     * @return array
     */
    protected static function loggable_params( $params ) {
        if ( is_array( $params ) && !empty( $params['token'] ) ) {
            $params['token'] = '****' . substr( (string) $params['token'], -4 );
        }
        return $params;
    }

    /**
     * Custom version of add_query_arg that preserves dot notation in parameter names
     * Safely adds query parameters to a URL without converting dots to underscores
     *
     * @param array $params Query parameters to add to the URL
     * @param string $url The URL to add parameters to
     * @return string The modified URL with parameters added
     */
    protected function safe_add_query_arg( $params, $url ) {
        // The token goes in the Authorization header only, never the URL, which ends up in errors and logs.
        unset($params['token']);
        // If no parameters or empty URL, return the URL as is
        if ( empty( $params ) || empty( $url ) ) {
            return $url;
        }
        // Check if URL already has query parameters
        $separator = ( strpos( $url, '?' ) !== false ? '&' : '?' );
        // Build query string manually to preserve dot notation
        $query_parts = array();
        foreach ( $params as $key => $value ) {
            if ( $value !== false && $value !== null ) {
                $query_parts[] = urlencode( $key ) . '=' . urlencode( $value );
            }
        }
        // If we have query parts, add them to the URL
        if ( !empty( $query_parts ) ) {
            $url .= $separator . implode( '&', $query_parts );
        }
        return $url;
    }

    /**
     * Return an array of valid request parameters by endpoint.
     *
     * @access protected
     *
     * @return array All valid request parameters for supported endpoints.
     */
    protected function get_endpoint_params() {
        $params = array(
            'description'       => array(
                'id' => array(),
            ),
            'user_owned_events' => array(
                'status'   => array(
                    'all',
                    'cancelled',
                    'draft',
                    'ended',
                    'live',
                    'started'
                ),
                'order_by' => array(
                    'start_asc',
                    'start_desc',
                    'created_asc',
                    'created_desc',
                    'published_asc',
                    'published_desc'
                ),
            ),
            'organizations'     => array(
                'token'    => array(),
                'status'   => array(
                    'all',
                    'cancelled',
                    'draft',
                    'ended',
                    'live',
                    'started'
                ),
                'order_by' => array(
                    'start_asc',
                    'start_desc',
                    'created_asc',
                    'created_desc',
                    'published_asc',
                    'published_desc'
                ),
            ),
        );
        return $params;
    }

    /**
     * Check if an event matches the status filter
     *
     * @param object $event The event object to check
     * @param string $status_filter The status filter to apply (all, draft, live, started, ended, completed, canceled)
     * @return bool True if event matches the filter, false otherwise
     */
    protected function event_matches_status_filter( $event, $status_filter ) {
        // If no filter or filter is 'all', include all events
        if ( !$status_filter || $status_filter === 'all' ) {
            return true;
        }
        // Get the event status
        $event_status = ( isset( $event->status ) ? $event->status : '' );
        // Direct status match
        if ( $event_status === $status_filter ) {
            return true;
        }
        // Handle special case for 'live' filter which should include both 'live' and 'started' events
        if ( $status_filter === 'live' && in_array( $event_status, array('live', 'started') ) ) {
            return true;
        }
        // Handle compatibility: if filter uses 'cancelled' (two l's) but API returns 'canceled' (one l)
        if ( $status_filter === 'cancelled' && $event_status === 'canceled' ) {
            return true;
        }
        // Handle compatibility: if filter uses 'canceled' (one l) but somehow event has 'cancelled' (two l's)
        if ( $status_filter === 'canceled' && $event_status === 'cancelled' ) {
            return true;
        }
        return false;
    }

    /**
     * Convert the Eventbrite API properties into properties used by Eventbrite_Event.
     *
     * @access protected
     *
     * @param object $api_event A single event from the API results.
     *
     * @return object Event with Eventbrite_Event keys.
     */
    protected function map_event_keys( $api_event ) {
        /**
         * @var \Freemius $wfea_fs Object for freemius.
         */
        global $wfea_fs;
        $event = array();
        $event['ID'] = ( isset( $api_event->id ) ? $api_event->id : '' );
        $event['id'] = ( isset( $api_event->id ) ? $api_event->id : '' );
        // incase of object cache
        $event['post_title'] = ( isset( $api_event->name->text ) ? $api_event->name->text : '' );
        /* in case of object cache */
        $event['name']['text'] = ( isset( $api_event->name->text ) ? $api_event->name->text : '' );
        $event['name']['html'] = ( isset( $api_event->name->html ) ? $api_event->name->html : '' );
        if ( is_array( $event['name'] ) ) {
            $event['name'] = (object) $event['name'];
        }
        /*  end - in case of object cache */
        $event['post_type'] = 'wfea_eventbrite';
        $event['post_content'] = ( isset( $api_event->summary ) ? $api_event->summary : '' );
        $event['summary'] = ( isset( $api_event->summary ) ? $api_event->summary : '' );
        $event['post_excerpt'] = ( isset( $api_event->summary ) ? $api_event->summary : '' );
        $event['post_date'] = ( isset( $api_event->start->local ) ? str_replace( 'T', ' ', $api_event->start->local ) : '' );
        $event['created'] = ( isset( $api_event->created ) ? $api_event->created : '' );
        $event['post_date_gmt'] = ( isset( $api_event->start->utc ) ? str_replace( 'T', ' ', $api_event->start->utc ) : '' );
        $event['logo_url'] = ( isset( $api_event->logo->url ) ? $api_event->logo->url : '' );
        $event['logo'] = ( isset( $api_event->logo ) ? $api_event->logo : '' );
        $event['start'] = ( isset( $api_event->start ) ? $api_event->start : '' );
        $event['end'] = ( isset( $api_event->end ) ? $api_event->end : '' );
        $event['eb_url'] = ( isset( $api_event->url ) ? $api_event->url : '' );
        $event['url'] = $event['eb_url'];
        $event['status'] = ( isset( $api_event->status ) ? $api_event->status : '' );
        $event['public'] = ( isset( $api_event->listed ) ? $api_event->listed : '' );
        return (object) $event;
    }

}

new Eventbrite_Manager();