<?php
if (!defined('ABSPATH')) {
    exit;
}

class Video_Scanner_Fix_Scanner {

    /** Option holding videos that looked broken and are waiting to be re-verified. */
    const RECHECK_OPTION = 'vsf_recheck_queue';

    /** Default wait (in hours) before a "broken" video is re-verified. */
    const RECHECK_DEFAULT_HOURS = 3;

    /** How many times the re-check may hit a transient error before giving up. */
    const RECHECK_MAX_ATTEMPTS = 3;

    protected $settings;

    public function __construct() {
        $this->settings = get_option('vsf_settings', array());
    }

    /**
     * Regex Patterns for supported video platforms
     */
    public function get_patterns() {
        return array(
            'youtube' => array(
                'label' => 'YouTube',
                'regex' => array(
                    '/(?:https?:)?\/\/(?:www\.|m\.)?youtube(?:-nocookie)?\.com\/(?:watch\?(?:[^\s\'"<>]*&)?v=|embed\/|v\/|shorts\/)([\w_-]+)/i',
                    '/(?:https?:)?\/\/youtu\.be\/([\w_-]+)/i'
                )
            ),
            'vimeo' => array(
                'label' => 'Vimeo',
                'regex' => array(
                    '/(?:https?:)?\/\/(?:www\.|player\.)?vimeo\.com\/(?:video\/|channels\/[^\/\s\'"]+\/|groups\/[^\/\s\'"]+\/videos\/|manage\/videos\/)?([0-9]+)/i',
                    '/(?:https?:)?\/\/vimeo\.com\/([0-9]+)/i'
                )
            ),
            'dailymotion' => array(
                'label' => 'DailyMotion',
                'regex' => array(
                    '/(?:https?:)?\/\/(?:www\.|geo\.)?dailymotion\.com\/(?:embed\/video\/|video\/)([a-zA-Z0-9]+)/i',
                    '/(?:https?:)?\/\/dai\.ly\/([a-zA-Z0-9]+)/i'
                )
            ),
            'googledrive' => array(
                'label' => 'Google Drive',
                'regex' => array(
                    '/(?:https?:)?\/\/drive\.google\.com\/file\/d\/([a-zA-Z0-9_-]{25,})/i'
                )
            ),
            'archive' => array(
                'label' => 'Archive.org',
                'regex' => array(
                    '/(?:https?:)?\/\/(?:www\.)?archive\.org\/(?:embed|details|download)\/([a-zA-Z0-9_\%-\.]+)/i'
                )
            ),
            'doodstream' => array(
                'label' => 'DoodStream',
                'regex' => array(
                    '/(?:https?:)?\/\/(?:www\.)?(?:doodstream\.com|d0000d\.com|dood\.to|dood\.watch)\/[ed]\/([a-zA-Z0-9_-]+)/i'
                )
            ),
            'mixcloud' => array(
                'label' => 'MixCloud',
                'regex' => array(
                    '/(?:https?:)?\/\/(?:www\.)?mixcloud\.com\/(?:widget\/iframe\/\?[^\s\'"]*feed=)?([a-zA-Z0-9_\%-\/]+)/i'
                )
            )
        );
    }

    /**
     * Scan a single WP_Post object
     *
     * @param WP_Post $post
     * @param string  $context 'cron' or 'manual' (full scans): a video that looks broken is NOT
     *                         reported right away, it is put in "re-check" and only reported once
     *                         it is still broken after the waiting period.
     *                         Anything else (default): the result is immediate (e.g. the post
     *                         meta box, where the editor wants the answer now).
     */
    public function scan_post($post, $context = 'single') {
        if (!$post || is_wp_error($post)) {
            return array('error' => 'Invalid Post');
        }

        // If post is in trash or auto-draft, prune any existing logs and do not scan
        if ($post->post_status === 'trash' || $post->post_status === 'auto-draft') {
            if (!empty($post->ID)) {
                Video_Scanner_Fix_Logger::delete_logs_by_post_id($post->ID);
            }
            return array(
                'post_id'       => $post->ID,
                'post_title'    => $post->post_title,
                'videos_found'  => 0,
                'results'       => array(),
                'has_broken'    => false
            );
        }

        // Check if post status is configured for scanning
        $allowed_statuses = isset($this->settings['scan_post_statuses']) ? (array)$this->settings['scan_post_statuses'] : array('publish');
        if (!in_array($post->post_status, $allowed_statuses, true)) {
            return array(
                'post_id'       => $post->ID,
                'post_title'    => $post->post_title,
                'videos_found'  => 0,
                'results'       => array(),
                'has_broken'    => false
            );
        }

        $all_platform_keys = array_keys($this->get_patterns());
        $enabled_platforms = (isset($this->settings['enabled_platforms']) && is_array($this->settings['enabled_platforms']) && !empty($this->settings['enabled_platforms']))
            ? $this->settings['enabled_platforms']
            : $all_platform_keys;
        $found_videos = array();

        // 1. Scan Post Content
        $content = $post->post_content;
        $found_videos = array_merge($found_videos, $this->extract_videos_from_text($content, $enabled_platforms));

        // 2. Scan Custom Meta Keys if configured
        $meta_keys = isset($this->settings['scan_meta_keys']) ? trim($this->settings['scan_meta_keys']) : '';
        if (!empty($meta_keys)) {
            $keys = array_map('trim', explode(',', $meta_keys));
            foreach ($keys as $key) {
                if (empty($key)) continue;
                $meta_value = get_post_meta($post->ID, $key, true);
                if (is_string($meta_value) && !empty($meta_value)) {
                    $found_videos = array_merge($found_videos, $this->extract_videos_from_text($meta_value, $enabled_platforms));
                }
            }
        }

        // De-duplicate found videos by URL
        $unique_videos = array();
        foreach ($found_videos as $vid) {
            $unique_videos[$vid['url']] = $vid;
        }

        $results = array();
        $post_has_broken = false;
        $post_has_geo    = false;
        $deferred        = in_array($context, array('cron', 'manual'), true);

        foreach ($unique_videos as $video) {
            if ($this->is_video_ignored($video['url'], $video['video_id'])) {
                $check = array(
                    'platform'      => $video['platform'],
                    'video_url'     => $video['url'],
                    'video_id'      => $video['video_id'],
                    'status'        => 'ignored',
                    'response_code' => 'Ignored',
                    'error_message' => 'Video link ignored by user settings',
                    'post_id'       => $post->ID,
                    'post_title'    => $post->post_title
                );
                if ($deferred) {
                    $this->forget_recheck($post->ID, $video['url']);
                }
            } else {
                $check = $this->verify_video($video);
                $check['post_id'] = $post->ID;
                $check['post_title'] = $post->post_title;

                if ($deferred) {
                    if ($check['status'] === 'broken') {
                        // Do not report yet: confirm it first (or confirm it now if the waiting period is over)
                        $check = $this->apply_recheck_policy($check, $post, $context);
                    } else {
                        // Valid / error / geo-restricted: any pending re-check is no longer needed
                        $this->forget_recheck($post->ID, $video['url']);
                    }
                }

                if ($check['status'] === 'broken') {
                    $post_has_broken = true;
                } else if ($check['status'] === 'geo_restricted') {
                    $post_has_geo = true;
                }
            }

            // Save to Log table
            Video_Scanner_Fix_Logger::log($check);
            $results[] = $check;
        }

        // Apply post-scan actions if broken or geo-restricted videos detected
        if ($post_has_broken || $post_has_geo) {
            $this->apply_broken_actions($post, $post_has_broken, $post_has_geo);
        }

        // Clean up old log entries for this post that are no longer present in post content
        if ($post->ID > 0) {
            global $wpdb;
            $table = Video_Scanner_Fix_Logger::get_table_name();
            $old_logs = $wpdb->get_results($wpdb->prepare("SELECT id, video_url FROM {$table} WHERE post_id = %d", $post->ID), ARRAY_A);

            if (!empty($old_logs)) {
                // Presence check across ALL platforms
                $all_platform_keys = array_keys($this->get_patterns());
                $all_found = $this->extract_videos_from_text($content, $all_platform_keys);
                if (!empty($meta_keys)) {
                    $keys = array_map('trim', explode(',', $meta_keys));
                    foreach ($keys as $key) {
                        if (empty($key)) continue;
                        $meta_value = get_post_meta($post->ID, $key, true);
                        if (is_string($meta_value) && !empty($meta_value)) {
                            $all_found = array_merge($all_found, $this->extract_videos_from_text($meta_value, $all_platform_keys));
                        }
                    }
                }
                $all_found_urls = wp_list_pluck($all_found, 'url');
                $all_found_urls_raw = array_map('esc_url_raw', $all_found_urls);

                foreach ($old_logs as $old_log) {
                    $url = $old_log['video_url'];
                    if (!in_array($url, $all_found_urls, true) && !in_array(esc_url_raw($url), $all_found_urls_raw, true)) {
                        // Video URL is no longer in post content/meta -> remove log entry
                        Video_Scanner_Fix_Logger::delete_log($old_log['id']);
                    }
                }
            }
        }

        return array(
            'post_id'       => $post->ID,
            'post_title'    => $post->post_title,
            'videos_found'  => count($results),
            'results'       => $results,
            'has_broken'    => $post_has_broken
        );
    }

    /* ------------------------------------------------------------------
     * Re-check ("confirm before reporting") logic
     * ------------------------------------------------------------------ */

    /**
     * Seconds a video that looks broken must wait before it is verified again.
     * 0 means the feature is disabled (broken videos are reported immediately, as in 1.1.6).
     */
    public function get_recheck_delay() {
        $hours = isset($this->settings['recheck_delay_hours']) && $this->settings['recheck_delay_hours'] !== ''
            ? intval($this->settings['recheck_delay_hours'])
            : self::RECHECK_DEFAULT_HOURS;
        $hours = max(0, min(48, $hours));
        return $hours * HOUR_IN_SECONDS;
    }

    protected function recheck_key($post_id, $video_url) {
        return md5(intval($post_id) . '|' . esc_url_raw($video_url));
    }

    protected function get_recheck_queue() {
        $queue = get_option(self::RECHECK_OPTION, array());
        return is_array($queue) ? $queue : array();
    }

    protected function save_recheck_queue($queue) {
        if (empty($queue)) {
            delete_option(self::RECHECK_OPTION);
        } else {
            update_option(self::RECHECK_OPTION, $queue, false);
        }
    }

    /**
     * Decides what to do with a video that has just been found broken during a full scan.
     *
     * - Already confirmed broken by a previous scan  -> stays "broken" (reported as usual).
     * - Waiting for re-check and the waiting period is over -> confirmed: "broken" (reported).
     * - Waiting for re-check, period not over yet     -> stays "recheck" (NOT reported).
     * - First time it looks broken                    -> "recheck" + scheduled (NOT reported).
     *
     * @return array the (possibly modified) check result
     */
    protected function apply_recheck_policy($check, $post, $context) {
        $delay = $this->get_recheck_delay();
        if ($delay <= 0) {
            return $check; // feature disabled
        }

        $url   = esc_url_raw($check['video_url']);
        $key   = $this->recheck_key($post->ID, $url);
        $queue = $this->get_recheck_queue();
        $now   = time();

        if (isset($queue[$key])) {
            if ($now >= intval($queue[$key]['due'])) {
                // Still broken after the waiting period: confirmed.
                unset($queue[$key]);
                $this->save_recheck_queue($queue);
                return $check;
            }
            return $this->as_pending($check, $queue[$key]['first_detected'], $delay);
        }

        $existing = Video_Scanner_Fix_Logger::get_entry($post->ID, $url);
        if ($existing && $existing['status'] === 'broken') {
            return $check; // already confirmed earlier, keep reporting it
        }

        $queue[$key] = array(
            'post_id'        => intval($post->ID),
            'video_url'      => $url,
            'video_id'       => isset($check['video_id']) ? $check['video_id'] : '',
            'platform'       => isset($check['platform']) ? $check['platform'] : '',
            'first_detected' => $now,
            'due'            => $now + $delay,
            'attempts'       => 0,
            'origin'         => ($context === 'manual') ? 'manual' : 'cron',
        );
        $this->save_recheck_queue($queue);

        if (class_exists('Video_Scanner_Fix_Cron')) {
            Video_Scanner_Fix_Cron::schedule_recheck($queue[$key]['due']);
        }

        return $this->as_pending($check, $now, $delay);
    }

    protected function as_pending($check, $first_detected, $delay) {
        $check['status']        = 'recheck';
        $check['error_message'] = sprintf(
            'Looked broken (%s). Re-check scheduled; it will be reported only if still broken',
            isset($check['error_message']) ? $check['error_message'] : ''
        );
        return $check;
    }

    /**
     * Removes a video from the re-check queue (it turned out valid/ignored/etc.).
     */
    protected function forget_recheck($post_id, $video_url) {
        $queue = $this->get_recheck_queue();
        if (empty($queue)) {
            return;
        }
        $key = $this->recheck_key($post_id, $video_url);
        if (isset($queue[$key])) {
            unset($queue[$key]);
            $this->save_recheck_queue($queue);
        }
    }

    /**
     * Finds a given video (by URL or ID) among the videos currently present in the post
     * content and in the configured meta keys.
     */
    protected function find_video_in_post($post, $video_url, $video_id = '') {
        $all_platform_keys = array_keys($this->get_patterns());
        $found = $this->extract_videos_from_text($post->post_content, $all_platform_keys);

        $meta_keys = isset($this->settings['scan_meta_keys']) ? trim($this->settings['scan_meta_keys']) : '';
        if (!empty($meta_keys)) {
            foreach (array_map('trim', explode(',', $meta_keys)) as $key) {
                if (empty($key)) continue;
                $meta_val = get_post_meta($post->ID, $key, true);
                if (is_string($meta_val) && !empty($meta_val)) {
                    $found = array_merge($found, $this->extract_videos_from_text($meta_val, $all_platform_keys));
                }
            }
        }

        foreach ($found as $v) {
            if (
                $v['url'] === $video_url ||
                esc_url_raw($v['url']) === esc_url_raw($video_url) ||
                (!empty($v['video_id']) && !empty($video_id) && $v['video_id'] === $video_id)
            ) {
                return $v;
            }
        }
        return null;
    }

    /**
     * Verifies again every video whose waiting period is over.
     * Videos still broken are marked "broken" (confirmed); the others go back to their real status.
     * The caller reports the confirmed ones and then calls apply_confirmed_actions().
     *
     * @return array confirmed broken items (to be included in the report)
     */
    public function process_pending_rechecks() {
        $queue = $this->get_recheck_queue();
        if (empty($queue)) {
            return array();
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $now        = time();
        $started    = $now;
        $retry_in   = $this->get_recheck_delay();
        if ($retry_in <= 0) {
            $retry_in = HOUR_IN_SECONDS;
        }
        $allowed_statuses = isset($this->settings['scan_post_statuses']) ? (array)$this->settings['scan_post_statuses'] : array('publish');

        $confirmed = array();

        foreach ($queue as $key => $entry) {
            if ((time() - $started) > 40) {
                break; // time budget: the rest is picked up by the next event
            }
            if (empty($entry['due']) || intval($entry['due']) > $now) {
                continue;
            }

            $post_id = intval($entry['post_id']);
            $url     = $entry['video_url'];
            $post    = get_post($post_id);
            $row     = Video_Scanner_Fix_Logger::get_entry($post_id, $url);

            // Post gone, or the log entry was changed meanwhile (re-checked/ignored by the user, resolved by a scan)
            if (!$post || $post->post_status === 'trash' || $post->post_status === 'auto-draft' || !$row || $row['status'] !== 'recheck') {
                unset($queue[$key]);
                continue;
            }

            // Post no longer in the scanned statuses: video is not monitored anymore
            if (!in_array($post->post_status, $allowed_statuses, true)) {
                Video_Scanner_Fix_Logger::delete_log($row['id']);
                unset($queue[$key]);
                continue;
            }

            $video = $this->find_video_in_post($post, $url, isset($entry['video_id']) ? $entry['video_id'] : '');
            if (!$video) {
                // Link removed or replaced in the post: nothing to report
                Video_Scanner_Fix_Logger::delete_log($row['id']);
                unset($queue[$key]);
                continue;
            }

            if ($this->is_video_ignored($video['url'], $video['video_id'])) {
                Video_Scanner_Fix_Logger::mark_as_ignored($url, $row['id']);
                unset($queue[$key]);
                continue;
            }

            $check = $this->verify_video($video);
            $check['post_id']    = $post_id;
            $check['post_title'] = $post->post_title;

            if ($check['status'] === 'error') {
                // Could not get an answer (timeout, 5xx...): do not decide, try again later
                $attempts = intval($entry['attempts']) + 1;
                if ($attempts < self::RECHECK_MAX_ATTEMPTS) {
                    $queue[$key]['attempts'] = $attempts;
                    $queue[$key]['due']      = time() + $retry_in;
                } else {
                    Video_Scanner_Fix_Logger::log($check); // shows as "error"; the next full scan evaluates it again
                    unset($queue[$key]);
                }
                continue;
            }

            Video_Scanner_Fix_Logger::log($check); // valid | broken | geo_restricted
            unset($queue[$key]);

            if ($check['status'] === 'broken') {
                $check['origin'] = isset($entry['origin']) ? $entry['origin'] : 'cron';
                $confirmed[] = $check;
            }
        }

        $this->save_recheck_queue($queue);

        return $confirmed;
    }

    /**
     * Applies the "broken video" actions (post status, tag) to the posts of the confirmed videos.
     * Must run AFTER the email report: changing the post status (e.g. to draft) would otherwise make
     * the report skip the post, because it is no longer in a scanned status.
     */
    public function apply_confirmed_actions($confirmed) {
        $done = array();
        foreach ($confirmed as $item) {
            $pid = intval($item['post_id']);
            if ($pid <= 0 || isset($done[$pid])) {
                continue;
            }
            $post = get_post($pid);
            if ($post && $post->post_status !== 'trash' && $post->post_status !== 'auto-draft') {
                $this->apply_broken_actions($post, true, false);
            }
            $done[$pid] = true;
        }
    }

    /**
     * Emails the videos that have just been confirmed broken after the re-check.
     */
    public function send_recheck_report($confirmed) {
        $items = array();
        foreach ($confirmed as $item) {
            $origin = isset($item['origin']) ? $item['origin'] : 'cron';
            // Videos spotted by a manual scan follow the "manual scan" email setting
            if ($origin === 'manual' && empty($this->settings['notify_on_manual'])) {
                continue;
            }
            $items[] = $item;
        }
        if (empty($items)) {
            return false;
        }
        return $this->send_automated_scan_summary_email($items, 'recheck');
    }

    /**
     * Parse text content for video URLs
     */
    public function extract_videos_from_text($text, $enabled_platforms) {
        $all_patterns = $this->get_patterns();
        $videos = array();

        if (empty($text) || !is_string($text)) {
            return $videos;
        }

        // Decode HTML entities so encoded URLs like &amp; or quote entities are parsed cleanly
        $decoded_text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        foreach ($enabled_platforms as $platform_key) {
            if (!isset($all_patterns[$platform_key])) continue;

            $config = $all_patterns[$platform_key];
            foreach ($config['regex'] as $pattern) {
                if (preg_match_all($pattern, $decoded_text, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $match) {
                        $full_url = $match[0];
                        $video_id = isset($match[1]) ? $match[1] : '';

                        // Format full URL if missing protocol
                        if (strpos($full_url, 'http') !== 0) {
                            $full_url = 'https:' . $full_url;
                        }

                        $videos[] = array(
                            'platform' => $platform_key,
                            'url'      => $full_url,
                            'video_id' => $video_id
                        );
                    }
                }
            }
        }

        return $videos;
    }

    /**
     * Check if a video link is alive/valid
     */
    public function verify_video($video) {
        $platform = $video['platform'];
        $url      = $video['url'];
        $video_id = $video['video_id'];

        switch ($platform) {
            case 'youtube':
                return $this->verify_youtube($url, $video_id);
            case 'vimeo':
                return $this->verify_vimeo($url, $video_id);
            default:
                return $this->verify_oembed_or_http($url, $platform, $video_id);
        }
    }

    protected function verify_youtube($url, $video_id) {
        $api_key        = isset($this->settings['youtube_api_key']) ? trim($this->settings['youtube_api_key']) : '';
        $target_country = isset($this->settings['target_country']) && !empty($this->settings['target_country']) ? strtoupper(trim($this->settings['target_country'])) : 'IT';
        $check_geo      = !isset($this->settings['check_geo_restriction']) || !empty($this->settings['check_geo_restriction']);
        
        // If API key is present, use official YouTube v3 API
        if (!empty($api_key) && !empty($video_id)) {
            $api_url = add_query_arg(
                array(
                    'id'   => rawurlencode($video_id),
                    'key'  => rawurlencode($api_key),
                    'part' => 'contentDetails,status,id',
                ),
                'https://www.googleapis.com/youtube/v3/videos'
            );
            $response = wp_remote_get($api_url, array('timeout' => 8));

            if (!is_wp_error($response)) {
                $code = wp_remote_retrieve_response_code($response);
                if ($code === 200) {
                    $body = json_decode(wp_remote_retrieve_body($response), true);
                    if (isset($body['items']) && count($body['items']) > 0) {
                        $item = $body['items'][0];
                        
                        // Check region restriction if enabled
                        if ($check_geo && isset($item['contentDetails']['regionRestriction'])) {
                            $restriction = $item['contentDetails']['regionRestriction'];
                            $is_restricted = false;

                            if (isset($restriction['blocked']) && is_array($restriction['blocked']) && in_array($target_country, $restriction['blocked'])) {
                                $is_restricted = true;
                            } else if (isset($restriction['allowed']) && is_array($restriction['allowed']) && !in_array($target_country, $restriction['allowed'])) {
                                $is_restricted = true;
                            }

                            if ($is_restricted) {
                                return array(
                                    'platform'      => 'youtube',
                                    'video_url'     => $url,
                                    'video_id'      => $video_id,
                                    'status'        => 'geo_restricted',
                                    'response_code' => '403 Geo-Blocked',
                                    'error_message' => sprintf('Restricted in target country (%s)', $target_country)
                                );
                            }
                        }

                        return array(
                            'platform'      => 'youtube',
                            'video_url'     => $url,
                            'video_id'      => $video_id,
                            'status'        => 'valid',
                            'response_code' => '200 OK',
                            'error_message' => 'Video exists'
                        );
                    } else {
                        return array(
                            'platform'      => 'youtube',
                            'video_url'     => $url,
                            'video_id'      => $video_id,
                            'status'        => 'broken',
                            'response_code' => '404 Not Found',
                            'error_message' => 'Video removed or private (YouTube API)'
                        );
                    }
                } else if ($code >= 500) {
                    return array(
                        'platform'      => 'youtube',
                        'video_url'     => $url,
                        'video_id'      => $video_id,
                        'status'        => 'error',
                        'response_code' => (string)$code . ' Server Error',
                        'error_message' => 'YouTube API server error'
                    );
                } else if ($code === 403) {
                    $body_str = wp_remote_retrieve_body($response);
                    if (strpos($body_str, 'quotaExceeded') !== false) {
                        return array(
                            'platform'      => 'youtube',
                            'video_url'     => $url,
                            'video_id'      => $video_id,
                            'status'        => 'error',
                            'response_code' => '403 Quota Exceeded',
                            'error_message' => 'YouTube API quota exceeded'
                        );
                    }
                }
            } else {
                return array(
                    'platform'      => 'youtube',
                    'video_url'     => $url,
                    'video_id'      => $video_id,
                    'status'        => 'error',
                    'response_code' => 'Connection Error',
                    'error_message' => $response->get_error_message()
                );
            }
        }

        // Fallback: YouTube oEmbed validation (does not require API key)
        if (!empty($video_id)) {
            $check_url = "https://www.youtube.com/watch?v=" . $video_id;
            $oembed_url = "https://www.youtube.com/oembed?url=" . urlencode($check_url) . "&format=json";
            $response = wp_remote_get($oembed_url, array('timeout' => 8));

            if (!is_wp_error($response)) {
                $code = wp_remote_retrieve_response_code($response);
                if ($code === 200) {
                    return array(
                        'platform'      => 'youtube',
                        'video_url'     => $url,
                        'video_id'      => $video_id,
                        'status'        => 'valid',
                        'response_code' => '200 OK',
                        'error_message' => 'YouTube video exists (oEmbed)'
                    );
                } else if ($code === 404) {
                    return array(
                        'platform'      => 'youtube',
                        'video_url'     => $url,
                        'video_id'      => $video_id,
                        'status'        => 'broken',
                        'response_code' => '404 Not Found',
                        'error_message' => 'YouTube video deleted, removed, or invalid ID'
                    );
                } else if ($code === 401 || $code === 403) {
                    return array(
                        'platform'      => 'youtube',
                        'video_url'     => $url,
                        'video_id'      => $video_id,
                        'status'        => 'broken',
                        'response_code' => (string)$code . ' Forbidden',
                        'error_message' => 'YouTube video private or embedding disabled'
                    );
                } else if ($code >= 500) {
                    return array(
                        'platform'      => 'youtube',
                        'video_url'     => $url,
                        'video_id'      => $video_id,
                        'status'        => 'error',
                        'response_code' => (string)$code . ' Server Error',
                        'error_message' => 'YouTube server error'
                    );
                }
            } else {
                return array(
                    'platform'      => 'youtube',
                    'video_url'     => $url,
                    'video_id'      => $video_id,
                    'status'        => 'error',
                    'response_code' => 'Connection Error',
                    'error_message' => $response->get_error_message()
                );
            }
        }

        // Fallback to oEmbed check or HTTP head
        return $this->verify_oembed_or_http($url, 'youtube', $video_id);
    }

    protected function verify_vimeo($url, $video_id) {
        $check_url = !empty($video_id) ? "https://vimeo.com/" . $video_id : $url;
        $oembed_url = "https://vimeo.com/api/oembed.json?url=" . urlencode($check_url);
        $response = wp_remote_get($oembed_url, array('timeout' => 8));

        if (is_wp_error($response)) {
            return array(
                'platform' => 'vimeo',
                'video_url' => $url,
                'video_id' => $video_id,
                'status'   => 'error',
                'response_code' => 'Connection Error',
                'error_message' => $response->get_error_message()
            );
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code === 200) {
            return array(
                'platform' => 'vimeo',
                'video_url' => $url,
                'video_id' => $video_id,
                'status'   => 'valid',
                'response_code' => '200 OK',
                'error_message' => 'Vimeo oEmbed OK'
            );
        } else if ($code >= 500) {
            return array(
                'platform' => 'vimeo',
                'video_url' => $url,
                'video_id' => $video_id,
                'status'   => 'error',
                'response_code' => (string)$code . ' Server Error',
                'error_message' => 'Vimeo server error'
            );
        } else {
            return array(
                'platform' => 'vimeo',
                'video_url' => $url,
                'video_id' => $video_id,
                'status'   => 'broken',
                'response_code' => (string)$code . ' Not Found',
                'error_message' => 'Vimeo video unavailable, private, or deleted'
            );
        }
    }

    protected function verify_oembed_or_http($url, $platform, $video_id) {
        // HTTP HEAD request to check availability
        $response = wp_remote_head($url, array(
            'timeout' => 8,
            'redirection' => 5,
            'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) VideoScannerFix/1.0'
        ));

        if (is_wp_error($response)) {
            // Try GET request fallback
            $response = wp_remote_get($url, array('timeout' => 8, 'redirection' => 5));
        }

        if (is_wp_error($response)) {
            return array(
                'platform' => $platform,
                'video_url' => $url,
                'video_id' => $video_id,
                'status'   => 'error',
                'response_code' => 'Connection Error',
                'error_message' => $response->get_error_message()
            );
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 400) {
            return array(
                'platform' => $platform,
                'video_url' => $url,
                'video_id' => $video_id,
                'status'   => 'valid',
                'response_code' => $code . ' OK',
                'error_message' => 'Resource accessible'
            );
        } else if ($code >= 500) {
            return array(
                'platform' => $platform,
                'video_url' => $url,
                'video_id' => $video_id,
                'status'   => 'error',
                'response_code' => (string)$code . ' Server Error',
                'error_message' => 'Server error or temporarily unavailable'
            );
        } else {
            return array(
                'platform' => $platform,
                'video_url' => $url,
                'video_id' => $video_id,
                'status'   => 'broken',
                'response_code' => (string)$code,
                'error_message' => 'HTTP status code error'
            );
        }
    }

    /**
     * Check if a video URL or ID is in the ignore list
     */
    public function is_video_ignored($url, $video_id = '') {
        $ignored_raw = isset($this->settings['ignored_videos']) ? trim($this->settings['ignored_videos']) : '';
        if (empty($ignored_raw)) {
            return false;
        }

        $lines = array_map('trim', explode("\n", str_replace("\r", "", $ignored_raw)));
        foreach ($lines as $line) {
            if (empty($line)) continue;
            if ($line === $url || (!empty($video_id) && $line === $video_id)) {
                return true;
            }
            if (!empty($url) && strpos($url, $line) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Actions to apply on broken or geo-restricted post
     */
    protected function apply_broken_actions($post, $has_broken = true, $has_geo = false) {
        $status_action = isset($this->settings['on_broken_status']) ? $this->settings['on_broken_status'] : 'no_change';
        $tag_action    = isset($this->settings['on_broken_tag']) ? trim($this->settings['on_broken_tag']) : '';

        // 1. Change Post Status if broken links exist
        if ($has_broken && in_array($status_action, array('draft', 'private', 'pending'))) {
            wp_update_post(array(
                'ID'          => $post->ID,
                'post_status' => $status_action
            ));
        }

        // 2. Add Tag if configured
        if (($has_broken || $has_geo) && !empty($tag_action)) {
            wp_set_post_tags($post->ID, $tag_action, true);
        }
    }

    /**
     * Send a single consolidated summary email at the end of an automated scan
     */
    public function send_automated_scan_summary_email($scan_issues, $scan_type = 'automated') {
        if (empty($this->settings['notify_on_broken']) || empty($this->settings['notify_email']) || empty($scan_issues)) {
            return false;
        }

        $mute_geo_email    = !empty($this->settings['notify_ignore_geo_restricted']);
        $allowed_statuses  = isset($this->settings['scan_post_statuses']) ? (array)$this->settings['scan_post_statuses'] : array('publish');
        $all_platform_keys = array_keys($this->get_patterns());
        $meta_keys         = isset($this->settings['scan_meta_keys']) ? trim($this->settings['scan_meta_keys']) : '';

        $validated_issues = array();

        foreach ($scan_issues as $issue) {
            // Filter out geo-restricted items if muted
            if ($issue['status'] === 'geo_restricted' && $mute_geo_email) {
                continue;
            }

            $pid = isset($issue['post_id']) ? intval($issue['post_id']) : 0;
            if ($pid > 0) {
                $post = get_post($pid);

                // 1. Post must still exist and NOT be in trash or auto-draft
                if (!$post || $post->post_status === 'trash' || $post->post_status === 'auto-draft') {
                    // Post was deleted or moved to trash -> clean up logs and skip from email
                    Video_Scanner_Fix_Logger::delete_logs_by_post_id($pid);
                    continue;
                }

                // 2. Post status must still match the scan settings
                if (!in_array($post->post_status, $allowed_statuses, true)) {
                    continue;
                }

                // 3. The video URL must still be present in the post content or configured meta keys
                $current_videos = $this->extract_videos_from_text($post->post_content, $all_platform_keys);
                if (!empty($meta_keys)) {
                    $keys = array_map('trim', explode(',', $meta_keys));
                    foreach ($keys as $key) {
                        if (empty($key)) continue;
                        $meta_val = get_post_meta($post->ID, $key, true);
                        if (is_string($meta_val) && !empty($meta_val)) {
                            $current_videos = array_merge($current_videos, $this->extract_videos_from_text($meta_val, $all_platform_keys));
                        }
                    }
                }

                $target_url = isset($issue['video_url']) ? $issue['video_url'] : '';
                $target_id  = isset($issue['video_id']) ? $issue['video_id'] : '';
                $still_present = false;

                foreach ($current_videos as $cv) {
                    if (
                        $cv['url'] === $target_url ||
                        esc_url_raw($cv['url']) === esc_url_raw($target_url) ||
                        (!empty($cv['video_id']) && !empty($target_id) && $cv['video_id'] === $target_id)
                    ) {
                        $still_present = true;
                        break;
                    }
                }

                if (!$still_present) {
                    // Video was removed or replaced in the post -> clean up log and skip from email
                    global $wpdb;
                    $table = Video_Scanner_Fix_Logger::get_table_name();
                    $wpdb->delete($table, array('post_id' => $pid, 'video_url' => $target_url), array('%d', '%s'));
                    continue;
                }

                // 4. Ensure video was not added to the ignored list
                if ($this->is_video_ignored($target_url, $target_id)) {
                    continue;
                }
            }

            $validated_issues[] = $issue;
        }

        if (empty($validated_issues)) {
            return false;
        }

        // Group issues by Post ID
        $grouped_posts = array();
        foreach ($validated_issues as $issue) {
            $pid = $issue['post_id'];
            if (!isset($grouped_posts[$pid])) {
                $grouped_posts[$pid] = array(
                    'post_title' => isset($issue['post_title']) ? $issue['post_title'] : get_the_title($pid),
                    'permalink'  => get_permalink($pid),
                    'items'      => array()
                );
            }
            $grouped_posts[$pid]['items'][] = $issue;
        }

        $to = $this->settings['notify_email'];

        if ($scan_type === 'manual') {
            $scan_title_label = __('Manual Scan Summary', 'video-scanner-fix');
        } elseif ($scan_type === 'recheck') {
            $scan_title_label = __('Confirmed Broken Videos', 'video-scanner-fix');
        } else {
            $scan_title_label = __('Automated Scan Summary', 'video-scanner-fix');
        }

        /* translators: 1: scan title label, 2: number of issues detected, 3: number of posts affected */
        $subject = sprintf(
            __('[Video Scanner Fix] %1$s: %2$d issue(s) detected in %3$d post(s)', 'video-scanner-fix'),
            $scan_title_label,
            count($validated_issues),
            count($grouped_posts)
        );

        if ($scan_type === 'manual') {
            $intro_text = __('The manual scan by Video Scanner Fix has completed and detected broken or restricted video links in your content.', 'video-scanner-fix');
        } elseif ($scan_type === 'recheck') {
            $intro_text = __('These videos looked broken during a scan and were verified again after a waiting period: they are still broken.', 'video-scanner-fix');
        } else {
            $intro_text = __('The automated scan by Video Scanner Fix has completed and detected broken or restricted video links in your content.', 'video-scanner-fix');
        }

        $message  = __('Hello,', 'video-scanner-fix') . "\n\n";
        $message .= $intro_text . "\n\n";
        $message .= __('SUMMARY REPORT:', 'video-scanner-fix') . "\n";
        $message .= "--------------------------------------------------\n";

        foreach ($grouped_posts as $pid => $data) {
            /* translators: 1: post title, 2: post ID */
            $message .= sprintf(__('POST: %1$s (ID: %2$d)', 'video-scanner-fix'), $data['post_title'], $pid) . "\n";
            if (!empty($data['permalink'])) {
                /* translators: %s: post URL. Keep the spacing after the colon so that values stay aligned with the post title line. */
                $message .= sprintf(__('URL:  %s', 'video-scanner-fix'), $data['permalink']) . "\n";
            }
            $message .= __('ISSUES FOUND:', 'video-scanner-fix') . "\n";

            foreach ($data['items'] as $item) {
                if ($item['status'] === 'geo_restricted') {
                    $status_label = __('Geo-Blocked', 'video-scanner-fix');
                } elseif ($item['status'] === 'error') {
                    $status_label = __('Error', 'video-scanner-fix');
                } else {
                    $status_label = __('Broken', 'video-scanner-fix');
                }
                $message .= sprintf(
                    " - [%s] %s (%s - %s)\n",
                    $status_label,
                    $item['video_url'],
                    $item['response_code'],
                    $this->translate_scan_message($item['error_message'])
                );
            }
            $message .= "--------------------------------------------------\n";
        }

        $message .= "\n" . __('Please log into your WordPress admin dashboard to review and manage these videos.', 'video-scanner-fix') . "\n";
        $message .= "\n" . __('Regards,', 'video-scanner-fix') . "\nVideo Scanner Fix";

        $headers = array('Content-Type: text/plain; charset=UTF-8');
        $from_email = get_option('admin_email');
        $from_name  = get_bloginfo('name');
        if (!empty($from_email)) {
            $headers[] = 'From: ' . $from_name . ' <' . $from_email . '>';
        }

        return wp_mail($to, $subject, $message, $headers);
    }

    /**
     * Translate the scan result messages that end up in the summary email.
     *
     * Scan results (and the log table) store these messages in English, so they
     * are matched here by their exact text and translated only when a match is
     * found. Anything else (e.g. WP_Error messages from the HTTP API) is returned
     * unchanged, so no information is ever lost or altered.
     */
    protected function translate_scan_message($message) {
        if (!is_string($message)) {
            return $message;
        }

        switch ($message) {
            case 'Video removed or private (YouTube API)':
                return __('Video removed or private (YouTube API)', 'video-scanner-fix');
            case 'YouTube video deleted, removed, or invalid ID':
                return __('YouTube video deleted, removed, or invalid ID', 'video-scanner-fix');
            case 'YouTube video private or embedding disabled':
                return __('YouTube video private or embedding disabled', 'video-scanner-fix');
            case 'Vimeo video unavailable, private, or deleted':
                return __('Vimeo video unavailable, private, or deleted', 'video-scanner-fix');
            case 'HTTP status code error':
                return __('HTTP status code error', 'video-scanner-fix');
            case 'Connection Error':
                return __('Connection Error', 'video-scanner-fix');
            case 'Server error or temporarily unavailable':
                return __('Server error or temporarily unavailable', 'video-scanner-fix');
            case 'YouTube API server error':
                return __('YouTube API server error', 'video-scanner-fix');
            case 'YouTube API quota exceeded':
                return __('YouTube API quota exceeded', 'video-scanner-fix');
            case 'Vimeo server error':
                return __('Vimeo server error', 'video-scanner-fix');
        }

        if (preg_match('/^Restricted in target country \((.*)\)$/', $message, $matches)) {
            /* translators: %s: country code */
            return sprintf(__('Restricted in target country (%s)', 'video-scanner-fix'), $matches[1]);
        }

        return $message;
    }
}
