<?php
if (!defined('ABSPATH')) {
    exit;
}

class Video_Scanner_Fix_Cron {

    /** Single event that re-verifies the videos that looked broken. */
    const RECHECK_HOOK = 'vsf_recheck_event';

    public function __construct() {
        add_filter('cron_schedules', array(__CLASS__, 'add_cron_intervals'));
    }

    public static function register_schedule() {
        $settings = get_option('vsf_settings', array());
        if (empty($settings['cron_enabled'])) {
            self::clear_schedule();
            return;
        }

        $interval = isset($settings['cron_interval']) ? $settings['cron_interval'] : 'daily';

        // Ensure custom intervals are in schedules before checking/scheduling
        add_filter('cron_schedules', array(__CLASS__, 'add_cron_intervals'));

        $timestamp = wp_next_scheduled('vsf_cron_scan_event');
        $current_schedule = $timestamp ? wp_get_schedule('vsf_cron_scan_event') : false;

        // If not scheduled or scheduled with a different interval, re-schedule
        if (!$timestamp || $current_schedule !== $interval) {
            if ($timestamp) {
                wp_unschedule_event($timestamp, 'vsf_cron_scan_event');
            }
            wp_schedule_event(time() + 60, $interval, 'vsf_cron_scan_event');
        }
    }

    public static function clear_schedule() {
        $timestamp = wp_next_scheduled('vsf_cron_scan_event');
        while ($timestamp) {
            wp_unschedule_event($timestamp, 'vsf_cron_scan_event');
            $timestamp = wp_next_scheduled('vsf_cron_scan_event');
        }

        $batch_timestamp = wp_next_scheduled('vsf_cron_scan_batch_event');
        while ($batch_timestamp) {
            wp_unschedule_event($batch_timestamp, 'vsf_cron_scan_batch_event');
            $batch_timestamp = wp_next_scheduled('vsf_cron_scan_batch_event');
        }

        delete_option('vsf_cron_scan_queue');
        delete_option('vsf_cron_scan_progress');
        delete_option('vsf_cron_scan_started_at');
        delete_transient('vsf_cron_scan_lock');
    }

    /**
     * Makes sure the re-check event fires no later than $timestamp.
     */
    public static function schedule_recheck($timestamp) {
        $timestamp = max(intval($timestamp), time());
        $next = wp_next_scheduled(self::RECHECK_HOOK);
        if ($next && $next <= $timestamp) {
            return; // an earlier (or equal) event already covers it
        }
        if ($next) {
            wp_unschedule_event($next, self::RECHECK_HOOK);
        }
        wp_schedule_single_event($timestamp, self::RECHECK_HOOK);
    }

    /**
     * (Re)schedules the re-check event for the earliest pending video, or removes it if none is left.
     */
    public static function schedule_next_recheck() {
        $queue = get_option(Video_Scanner_Fix_Scanner::RECHECK_OPTION, array());
        if (empty($queue) || !is_array($queue)) {
            self::clear_recheck_event();
            return;
        }
        $due = intval(min(wp_list_pluck($queue, 'due')));
        // never fire in a tight loop: at least 30 seconds from now
        self::schedule_recheck(max($due, time() + 30));
    }

    public static function clear_recheck_event() {
        $timestamp = wp_next_scheduled(self::RECHECK_HOOK);
        while ($timestamp) {
            wp_unschedule_event($timestamp, self::RECHECK_HOOK);
            $timestamp = wp_next_scheduled(self::RECHECK_HOOK);
        }
    }

    /**
     * Fired by the single re-check event: verifies again the videos that looked broken
     * and, only for those still broken, applies the actions and sends the email report.
     */
    public function run_recheck() {
        $scanner   = new Video_Scanner_Fix_Scanner();
        $confirmed = $scanner->process_pending_rechecks();

        if (!empty($confirmed)) {
            // Email first, post actions (draft/private, tag) after: see apply_confirmed_actions()
            $scanner->send_recheck_report($confirmed);
            $scanner->apply_confirmed_actions($confirmed);
        }

        self::schedule_next_recheck();
    }

    public function init_hooks() {
        add_filter('cron_schedules', array(__CLASS__, 'add_cron_intervals'));
        add_action('vsf_cron_scan_event', array($this, 'run_cron_scan'));
        add_action('vsf_cron_scan_batch_event', array($this, 'run_cron_scan_batch'));
        add_action(self::RECHECK_HOOK, array($this, 'run_recheck'));
    }

    public static function add_cron_intervals($schedules) {
        if (!isset($schedules['weekly'])) {
            $schedules['weekly'] = array(
                'interval' => 604800, // 7 days
                'display'  => __('Once Weekly', 'video-scanner-fix')
            );
        }
        if (!isset($schedules['monthly'])) {
            $schedules['monthly'] = array(
                'interval' => 2592000, // 30 days
                'display'  => __('Once Monthly (30 Days)', 'video-scanner-fix')
            );
        }
        return $schedules;
    }

    // Same batch size used by the manual scan (see class-vsf-ajax.php default).
    private static $batch_size = 15;

    /**
     * Entry point fired by the weekly/monthly WP-Cron event.
     * Builds the full queue of posts to scan and kicks off batch processing.
     */
    public function run_cron_scan() {
        $settings = get_option('vsf_settings', array());
        if (empty($settings['cron_enabled'])) {
            return;
        }

        // Clean up any orphaned log entries from deleted or trashed posts
        Video_Scanner_Fix_Logger::clean_orphaned_logs();

        // Safety net: if videos are waiting for a re-check but the event got lost, schedule it again
        if (!wp_next_scheduled(self::RECHECK_HOOK)) {
            self::schedule_next_recheck();
        }

        $started_at     = intval(get_option('vsf_cron_scan_started_at', 0));
        $is_locked      = (bool) get_transient('vsf_cron_scan_lock');
        $existing_queue = get_option('vsf_cron_scan_queue', array());
        $is_active_run  = $is_locked && !empty($existing_queue) && ($started_at > 0) && ((time() - $started_at) < 2 * HOUR_IN_SECONDS);

        // If an automated scan is actively chaining its batches within the safe 2-hour window, let it continue
        if ($is_active_run) {
            if (!wp_next_scheduled('vsf_cron_scan_batch_event')) {
                wp_schedule_single_event(time() + 5, 'vsf_cron_scan_batch_event');
                if (function_exists('spawn_cron')) {
                    spawn_cron();
                }
            }
            return;
        }

        // Otherwise, any existing queue or progress is stale or from a previous cycle. Clear it completely.
        delete_option('vsf_cron_scan_queue');
        delete_option('vsf_cron_scan_progress');
        delete_option('vsf_cron_scan_started_at');
        delete_transient('vsf_cron_scan_lock');

        $batch_timestamp = wp_next_scheduled('vsf_cron_scan_batch_event');
        while ($batch_timestamp) {
            wp_unschedule_event($batch_timestamp, 'vsf_cron_scan_batch_event');
            $batch_timestamp = wp_next_scheduled('vsf_cron_scan_batch_event');
        }

        // Start a fresh scheduled scan
        set_transient('vsf_cron_scan_lock', 1, 2 * HOUR_IN_SECONDS);
        update_option('vsf_cron_scan_started_at', time(), false);

        $post_types = isset($settings['scan_post_types']) ? (array)$settings['scan_post_types'] : array('post', 'page');
        $statuses   = isset($settings['scan_post_statuses']) ? (array)$settings['scan_post_statuses'] : array('publish');

        $query_args = array(
            'post_type'              => $post_types,
            'post_status'            => $statuses,
            'posts_per_page'         => -1,
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        );
        $post_ids = get_posts($query_args);

        update_option('vsf_cron_scan_queue', $post_ids, false);
        update_option('vsf_cron_scan_progress', array(
            'scanned_posts'  => 0,
            'videos_checked' => 0,
            'broken_found'   => 0,
            'issues'         => array(),
        ), false);

        self::process_next_batch();
    }

    /**
     * Fired by the short-lived chained event; just continues the queue.
     */
    public function run_cron_scan_batch() {
        $started_at = intval(get_option('vsf_cron_scan_started_at', 0));
        // If the scan was started more than 2 hours ago, do not continue processing a stale scan
        if ($started_at > 0 && (time() - $started_at) > 2 * HOUR_IN_SECONDS) {
            delete_option('vsf_cron_scan_queue');
            delete_option('vsf_cron_scan_progress');
            delete_option('vsf_cron_scan_started_at');
            delete_transient('vsf_cron_scan_lock');
            return;
        }

        self::process_next_batch();
    }

    /**
     * Processes batches of posts within a safe execution time budget.
     * Loops through multiple batches per PHP run so sites with hundreds of posts
     * complete quickly, and chains the next batch event via spawn_cron() if time expires.
     */
    private static function process_next_batch() {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('admin');
        }

        $queue    = get_option('vsf_cron_scan_queue', array());
        $progress = get_option('vsf_cron_scan_progress', array(
            'scanned_posts'  => 0,
            'videos_checked' => 0,
            'broken_found'   => 0,
            'issues'         => array(),
        ));

        if (empty($queue)) {
            self::finish_scan($progress);
            return;
        }

        $scanner = new Video_Scanner_Fix_Scanner();
        $start_time = time();
        $max_batch_time = 35; // Safe time budget per execution on all hosts

        while (!empty($queue) && (time() - $start_time) < $max_batch_time) {
            $batch = array_splice($queue, 0, self::$batch_size);
            update_option('vsf_cron_scan_queue', $queue, false);

            foreach ($batch as $pid) {
                $post = get_post($pid);
                // Skip non-existent, trashed, or auto-draft posts
                if (!$post || $post->post_status === 'trash' || $post->post_status === 'auto-draft') {
                    if ($pid > 0) {
                        Video_Scanner_Fix_Logger::delete_logs_by_post_id($pid);
                    }
                    continue;
                }

                $res = $scanner->scan_post($post, 'cron');
                $progress['scanned_posts']++;

                if (isset($res['results']) && is_array($res['results'])) {
                    foreach ($res['results'] as $item) {
                        $progress['videos_checked']++;
                        if ($item['status'] === 'broken') {
                            $progress['broken_found']++;
                            $progress['issues'][] = $item;
                        } elseif ($item['status'] === 'error') {
                            if (!isset($progress['errors_found'])) {
                                $progress['errors_found'] = 0;
                            }
                            $progress['errors_found']++;
                            $progress['issues'][] = $item;
                        } elseif ($item['status'] === 'geo_restricted') {
                            $progress['issues'][] = $item;
                        } elseif ($item['status'] === 'recheck') {
                            // Looked broken: NOT reported (no email) until the re-check confirms it
                            if (!isset($progress['rechecks_pending'])) {
                                $progress['rechecks_pending'] = 0;
                            }
                            $progress['rechecks_pending']++;
                        }
                    }
                }
            }

            update_option('vsf_cron_scan_progress', $progress, false);
            $queue = get_option('vsf_cron_scan_queue', array());
        }

        if (empty($queue)) {
            self::finish_scan($progress);
        } else {
            wp_schedule_single_event(time() + 5, 'vsf_cron_scan_batch_event');
            if (function_exists('spawn_cron')) {
                spawn_cron();
            }
        }
    }

    /**
     * Finalizes the automated scan once the whole queue has been processed:
     * sends the summary email and records last-scan time/stats, exactly as
     * a completed manual scan would.
     */
    private static function finish_scan($progress) {
        delete_option('vsf_cron_scan_queue');
        delete_option('vsf_cron_scan_progress');
        delete_option('vsf_cron_scan_started_at');
        delete_transient('vsf_cron_scan_lock');

        $batch_timestamp = wp_next_scheduled('vsf_cron_scan_batch_event');
        while ($batch_timestamp) {
            wp_unschedule_event($batch_timestamp, 'vsf_cron_scan_batch_event');
            $batch_timestamp = wp_next_scheduled('vsf_cron_scan_batch_event');
        }

        if (!empty($progress['issues'])) {
            $scanner = new Video_Scanner_Fix_Scanner();
            $scanner->send_automated_scan_summary_email($progress['issues'], 'automated');
        }

        update_option('vsf_last_scan_time', time());
        update_option('vsf_last_scan_stats', array(
            'posts_scanned'   => $progress['scanned_posts'],
            'videos_checked'  => $progress['videos_checked'],
            'broken_found'    => $progress['broken_found'],
            'errors_found'    => isset($progress['errors_found']) ? $progress['errors_found'] : 0,
            'rechecks_pending'=> isset($progress['rechecks_pending']) ? $progress['rechecks_pending'] : 0,
            'completed_at'    => time(),
            'type'            => 'cron'
        ));
    }
}
