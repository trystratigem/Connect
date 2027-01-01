<?php
defined('ABSPATH') || exit;

/** A small server-rendered management workspace over Connect's existing records. */
final class SCGC_Admin {
    private const PAGES = [
        'scgc' => 'Overview',
        'scgc-locations' => 'Distribution locations',
        'scgc-agencies' => 'Partner agencies',
        'scgc-distributions' => 'Distributions',
        'scgc-market' => 'Market Fresh on the Move',
        'scgc-import' => 'Import',
        'scgc-settings' => 'Settings',
        'scgc-updates' => 'Updates',
    ];
    private const PER_PAGE = 25;
    private const DRAFT_LIMIT = 100;

    public static function init() {
        add_action('admin_post_scgc_publish', [self::class,'publish_batch']);
        add_action('admin_post_scgc_dates', [self::class, 'dates']);
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        add_action('admin_post_scgc_record_save', [self::class, 'save']);
        add_action('admin_post_scgc_record_trash', [self::class, 'trash']);
        add_action('admin_post_scgc_record_restore', [self::class, 'restore']);
        add_action('wp_ajax_scgc_workspace_locations', [self::class, 'locations_ajax']);
    }

    private static function capability($page) {
        if ($page === 'scgc-market' || $page === 'scgc-settings' || $page === 'scgc-import') return 'manage_options';
        if ($page === 'scgc-updates') return 'update_plugins';
        return 'edit_posts';
    }

    public static function menu() {
        add_menu_page('Connect', 'Connect', 'edit_posts', 'scgc', [self::class, 'render'], 'dashicons-location-alt', 26);
        foreach (self::PAGES as $page => $label) {
            if ($page === 'scgc-locations') {
                add_submenu_page('', $label, $label, self::capability($page), $page, [self::class,'render']);
                continue;
            }
            add_submenu_page('scgc', $label, $label, self::capability($page), $page, [self::class, 'render']);
        }
    }

    private static function query($key, $default = '') {
        return isset($_GET[$key]) && is_string($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : $default;
    }

    private static function posted($key) {
        return isset($_POST[$key]) && is_string($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
    }

    private static function page() {
        $page = sanitize_key(self::query('page', 'scgc'));
        return isset(self::PAGES[$page]) ? $page : 'scgc';
    }

    private static function url($page = 'scgc', $args = []) {
        return add_query_arg(array_merge(['page' => $page], $args), admin_url('admin.php'));
    }

    private static function type($page) {
        return $page === 'scgc-distributions' ? SCG_Connect::EVENT : SCG_Connect::LOCATION;
    }

    private static function list_page($type, $origin = '') {
        if ($type === SCG_Connect::EVENT) return 'scgc-distributions';
        return $origin === 'scgc-agencies' ? 'scgc-agencies' : 'scgc-locations';
    }

    private static function can_create($type) {
        $obj = get_post_type_object($type);
        return $obj && current_user_can($obj->cap->create_posts);
    }

    private static function can_publish($type) {
        $obj = get_post_type_object($type);
        return $obj && current_user_can($obj->cap->publish_posts);
    }

    public static function assets($hook) {
        $page = self::page();
        if (self::query('page') !== $page || !current_user_can(self::capability($page))) return;
        add_filter('admin_body_class', static fn($classes) => $classes . ' connect-screen ');
        wp_enqueue_style('scgc-admin', plugins_url('assets/admin.css', dirname(__DIR__) . '/connect.php'), [], SCG_Connect::VERSION);
        wp_add_inline_style('scgc-admin',SCG_Connect::accent_style(true));
        wp_enqueue_script('scgc-admin', plugins_url('assets/admin.js', dirname(__DIR__) . '/connect.php'), [], SCG_Connect::VERSION, true);
        if ($page === 'scgc-distributions' && self::query('edit') !== '') {
            wp_localize_script('scgc-admin', 'SCGA_LOCATIONS', ['url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('scgc_workspace_locations')]);
        }
        if (in_array($page, ['scgc-locations','scgc-agencies'], true) && self::query('edit') !== '') {
            $saved = [];
            foreach (get_posts(['post_type'=>SCG_Connect::LOCATION,'post_status'=>'publish','numberposts'=>-1,'fields'=>'ids']) as $id) {
                $address = SCG_Connect::meta($id,'address');
                if ($address) $saved[$address] = true;
            }
            wp_localize_script('scgc-admin','SCGA_ADDRESS', ['saved'=>array_keys($saved)]);
        }
    }

    private static function header($page) {
        echo '<div class="wrap scgc-admin"><header class="scga-header"><div class="scga-brand"><span class="dashicons dashicons-location-alt" aria-hidden="true"></span><span>Connect</span></div><span class="scga-version">v' . esc_html(SCG_Connect::VERSION) . '</span></header><nav class="scga-nav" aria-label="Connect">';
        foreach (self::PAGES as $slug => $label) {
            if ($slug === 'scgc-locations') continue;
            $active = $page === 'scgc-locations' ? 'scgc-distributions' : $page;
            if (!current_user_can(self::capability($slug))) continue;
            printf('<a href="%s"%s>%s</a>', esc_url(self::url($slug)), $slug === $active ? ' aria-current="page"' : '', esc_html($label));
        }
        if (current_user_can('manage_options')) {
            $finder = (int)get_option('scgc_finder_page_id',0);
            $published = $finder && get_post_type($finder)==='page' && get_post_status($finder)==='publish';
            $target = $published ? get_permalink($finder) : self::url('scgc-settings');
            printf('<a class="scga-finder-link" href="%s">%s <span aria-hidden="true">↗</span></a>',esc_url($target),$published?'View finder':'Set up finder page');
        }
        echo '</nav><main class="scga-main">';
    }

    private static function footer() {
        echo '</main></div>';
    }

    private static function button($label, $url, $primary = false) {
        printf('<a class="scga-button%s" href="%s">%s</a>', $primary ? ' scga-primary' : '', esc_url($url), esc_html($label));
    }

    private static function heading($title, $description = '') {
        echo '<div><h1>' . esc_html($title) . '</h1>';
        if ($description !== '') echo '<p class="scga-muted">' . esc_html($description) . '</p>';
        echo '</div>';
    }

    public static function render() {
        $page = self::page();
        if (!current_user_can(self::capability($page))) wp_die('You do not have access to this Connect page.');
        self::header($page);
        if ($page === 'scgc-settings') SCG_Connect::settings_page();
        elseif ($page === 'scgc-market') SCGC_Market::page();
        elseif ($page === 'scgc-import') SCGC_Import::page();
        elseif ($page === 'scgc-updates') SCGC_Updater::page();
        elseif ($page === 'scgc') self::overview();
        elseif (self::query('edit') !== '') self::editor($page);
        else self::records($page);
        self::footer();
    }

    private static function editable_args($type) {
        $args = ['post_type' => $type, 'post_status' => ['publish', 'draft', 'pending', 'private', 'future'], 'ignore_sticky_posts' => true];
        $obj = get_post_type_object($type);
        if (!$obj || !current_user_can($obj->cap->edit_others_posts)) $args['author'] = get_current_user_id();
        if (!$obj || !current_user_can($obj->cap->edit_private_posts)) $args['post_status'] = array_diff($args['post_status'], ['private']);
        return $args;
    }

    private static function time_filter($future = true) {
        $today = (new DateTimeImmutable('today', wp_timezone()))->getTimestamp();
        $now = time();
        return [
            'relation' => 'OR',
            ['key' => '_scgc_end', 'value' => $now, 'compare' => $future ? '>=' : '<', 'type' => 'NUMERIC'],
            [
                'relation' => 'AND',
                ['relation' => 'OR', ['key' => '_scgc_end', 'compare' => 'NOT EXISTS'], ['key' => '_scgc_end', 'value' => 0, 'compare' => '=', 'type' => 'NUMERIC']],
                ['key' => '_scgc_start', 'value' => $today, 'compare' => $future ? '>=' : '<', 'type' => 'NUMERIC'],
            ],
        ];
    }

    private static function upcoming_query($limit = 5) {
        $args = self::editable_args(SCG_Connect::EVENT);
        $args['post_status'] = 'publish';
        $args['posts_per_page'] = $limit;
        // Use the scheduled start as the primary numerical sort key.
        $args['meta_query'] = [
            'relation' => 'AND',
            'schedule' => ['key' => '_scgc_start', 'value' => 0, 'compare' => '>', 'type' => 'NUMERIC'],
            self::time_filter(true),
        ];
        $args['orderby'] = ['schedule' => 'ASC', 'ID' => 'ASC'];
        return new WP_Query($args);
    }

    private static function tally($type, $meta = []) {
        $args = self::editable_args($type);
        $args['post_status'] = 'publish';
        $args['posts_per_page'] = 1;
        $args['fields'] = 'ids';
        if ($meta) $args['meta_query'] = $meta;
        return (new WP_Query($args))->found_posts;
    }

    private static function overview() {
        echo '<div class="scga-heading">';
        self::heading('Food assistance workspace', 'Manage partner agencies and schedule mobile food distributions from one place.');
        echo '<div class="scga-actions">';
        if (self::can_create(SCG_Connect::LOCATION)) self::button('Add partner agency', self::url('scgc-agencies', ['edit'=>'new']));
        if (self::can_create(SCG_Connect::LOCATION)) self::button('Add distribution location', self::url('scgc-locations', ['edit' => 'new']));
        if (self::can_create(SCG_Connect::EVENT)) self::button('Schedule distribution', self::url('scgc-distributions', ['edit' => 'new']), true);
        echo '</div></div>';
        $next = self::upcoming_query();
        $stats = [
            ['Distribution locations', self::tally(SCG_Connect::LOCATION, [['relation'=>'OR', ['key'=>'_scgc_agency','compare'=>'NOT EXISTS'], ['key'=>'_scgc_agency','value'=>'1','compare'=>'!=']]]), 'scgc-locations', 'dashicons-location-alt'],
            ['Listed partner agencies', self::tally(SCG_Connect::LOCATION, [['key' => '_scgc_agency', 'value' => '1'], ['relation' => 'OR', ['key' => '_scgc_inactive', 'compare' => 'NOT EXISTS'], ['key' => '_scgc_inactive', 'value' => '1', 'compare' => '!=']]]), 'scgc-agencies', 'dashicons-groups'],
            ['Scheduled distributions', $next->found_posts, 'scgc-distributions', 'dashicons-calendar-alt'],
            ['Published distributions', self::tally(SCG_Connect::EVENT), 'scgc-distributions', 'dashicons-calendar'],
        ];
        echo '<div class="scga-stats">';
        foreach ($stats as $item) printf('<a class="scga-stat" href="%s"><span class="dashicons %s" aria-hidden="true"></span><strong>%s</strong><span>%s</span></a>', esc_url(self::url($item[2])), esc_attr($item[3]), esc_html(number_format_i18n($item[1])), esc_html($item[0]));
        echo '</div><div class="scga-dashboard"><section class="scga-panel"><div class="scga-panel-heading"><h2>Upcoming distributions</h2>';
        self::button('View schedule', self::url('scgc-distributions'));
        echo '</div>';
        if (!$next->posts) echo '<p class="scga-empty">We’re working on scheduling upcoming distributions. Please check back soon.</p>';
        foreach ($next->posts as $event) {
            if (!current_user_can('edit_post', $event->ID)) continue;
            $start = (int) SCG_Connect::meta($event->ID, 'start');
            $location = (int) SCG_Connect::meta($event->ID, 'location');
            echo '<div class="scga-upcoming">';
            printf('<a class="scga-event"  href="%s"><span class="scga-calendar"><span>%s</span><strong>%s</strong></span><span><strong>%s</strong><span class="scga-muted">%s · %s</span></span><span class="scga-muted">%s</span></a>', esc_url(self::url('scgc-distributions', ['edit' => $event->ID])), esc_html(wp_date('M', $start)), esc_html(wp_date('j', $start)), esc_html($event->post_title), esc_html(($location ? get_the_title($location) : '') ?: 'Location not selected'), esc_html(wp_date('g:i A', $start)), esc_html(self::status($event)));
            self::button('Edit details', self::url('scgc-distributions', ['edit'=>$event->ID]));
            if (current_user_can('delete_post',$event->ID) && EMPTY_TRASH_DAYS) self::action_form('trash',$event->ID,'scgc-distributions','Cancel');
            echo '</div>';
        }
        echo '</section><section class="scga-panel"><h2>Website shortcodes</h2><p class="scga-muted">Place these in an Elementor Shortcode widget or a WordPress page.</p>';
        if (current_user_can('manage_options')) {
            self::button('See finder layouts and shortcodes',self::url('scgc-settings'));
        }
        foreach (['[connect_agencies]' => 'Partner agency locator', '[connect_distributions]' => 'Mobile distribution calendar', '[connect]' => 'Both views'] as $shortcode => $label) {
            printf('<div class="scga-code"><span>%s</span><div><code>%s</code><button type="button" class="scga-button scga-copy" data-copy="%s">Copy</button></div></div>', esc_html($label), esc_html($shortcode), esc_attr($shortcode));
        }
        echo '</section></div>';
    }

    private static function status($post) {
        if ($post->post_status === 'trash') return 'Trash';
        if ($post->post_status !== 'publish') return 'Draft / unpublished';
        if ($post->post_type === SCG_Connect::LOCATION) return SCG_Connect::meta($post->ID, 'inactive') === '1' ? 'Hidden' : 'Active';
        $start = (int) SCG_Connect::meta($post->ID, 'start');
        $end = (int) SCG_Connect::meta($post->ID, 'end');
        $location = (int) SCG_Connect::meta($post->ID, 'location');
        if (!$start || !SCG_Connect::active($location)) return 'Not visible';
        if (SCG_Connect::expiry($start, $end) < time()) return 'Past';
        return $start <= time() ? 'In progress' : 'Upcoming';
    }

    private static function badge($status) {
        $tone = in_array($status, ['Active', 'Upcoming', 'In progress', 'Linked'], true) ? 'good' : (in_array($status, ['Hidden', 'Not visible', 'Needs pin'], true) ? 'warn' : 'neutral');
        printf('<span class="scga-badge scga-%s">%s</span>', esc_attr($tone), esc_html($status));
    }

    public static function search_sql($search, $query) {
        if (!$query->get('scgc_workspace_search')) return $search;
        global $wpdb;
        $needle = '%' . $wpdb->esc_like($query->get('scgc_workspace_search')) . '%';
        // Deliberately scope this filter to the workspace query. All values are prepared.
        return $wpdb->prepare(" AND ({$wpdb->posts}.post_title LIKE %s OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} AS scga_address WHERE scga_address.post_id = {$wpdb->posts}.ID AND scga_address.meta_key = '_scgc_address' AND scga_address.meta_value LIKE %s) OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} AS scga_link JOIN {$wpdb->posts} AS scga_location ON scga_location.ID = CAST(scga_link.meta_value AS UNSIGNED) WHERE scga_link.post_id = {$wpdb->posts}.ID AND scga_link.meta_key = '_scgc_location' AND scga_location.post_type = %s AND scga_location.post_title LIKE %s))", $needle, $needle, SCG_Connect::LOCATION, $needle);
    }

    public static function dates() {
        check_admin_referer('scgc_dates');
        $changes = [];
        foreach ((array) ($_POST['dates'] ?? []) as $id => $date) {
            $id = absint($id);
            $post = get_post($id);
            if (!$id || !$post || $post->post_type !== SCG_Connect::EVENT || $post->post_status !== 'publish' || !current_user_can('edit_post', $id)) wp_die('Cannot edit this schedule.');
            $start = (int) SCG_Connect::meta($id, 'start');
            $end = (int) SCG_Connect::meta($id, 'end');
            if (!is_string($date) || !$start || ($_POST['original'][$id] ?? '') !== "$start/$end") wp_die('Schedule changed. Reload and review your dates.');
            if ($date === '' || $date === wp_date('Y-m-d', $start)) continue;
            if ($date < wp_date('Y-m-d')) wp_die('Choose today or a future date for the new distribution.');
            $next = SCG_Connect::timestamp($date . wp_date('\TH:i', $start));
            if (!$next) wp_die('Invalid start date or local time.');
            $finish = 0;
            if ($end) {
                $days = date_diff(date_create_immutable(wp_date('Y-m-d', $start)), date_create_immutable(wp_date('Y-m-d', $end)))->days;
                $last = date_create_immutable($date, wp_timezone())->modify("+$days days");
                $finish = SCG_Connect::timestamp($last->format('Y-m-d') . wp_date('\TH:i', $end));
                if (!$finish || $finish < $next) wp_die('Invalid end time. Check the distribution.');
            }
            $location = (int) SCG_Connect::meta($id, 'location');
            if (!self::can_create(SCG_Connect::EVENT) || !self::can_publish(SCG_Connect::EVENT) || !SCG_Connect::active($location)) wp_die('Check publishing access and location status.');
            if (SCG_Connect::expiry($next, $finish) < time()) wp_die('Choose a date that has not ended.');
            $key = "$location/$next";
            if (isset($changes[$key]) || SCG_Connect::scheduled($location,$next)) wp_die('This site already has a distribution at that time. Review your dates.');
            $changes[$key] = [$post, $next, $finish];
        }
        foreach ($changes as [$source, $next, $finish]) {
            $meta = ['_scgc_start'=>$next, '_scgc_end'=>$finish];
            foreach (['location', 'type', 'registration', 'required', 'notes'] as $field) {
                $meta['_scgc_' . $field] = SCG_Connect::meta($source->ID, $field);
            }
            $result = wp_insert_post(wp_slash(['post_type'=>SCG_Connect::EVENT, 'post_title'=>$source->post_title, 'post_status'=>'publish', 'meta_input'=>$meta]), true);
            if (is_wp_error($result) || !$result) wp_die('Save interrupted. Reload before adding remaining dates.');
        }
        $back = wp_get_referer() ?: self::url('scgc-distributions', ['status'=>'publish']);
        wp_safe_redirect(add_query_arg('moved', count($changes), $back));
        exit;
    }

    // Check all selected records and dependencies before publishing any of them.
    public static function publish_batch() {
        $page = self::posted('origin');
        if (!in_array($page, ['scgc-locations','scgc-agencies','scgc-distributions'], true)) wp_die('Invalid list.');
        check_admin_referer('scgc_publish_' . $page);
        $ids = array_unique(array_map('absint', (array) ($_POST['records'] ?? [])));
        if (!$ids || count($ids) > self::DRAFT_LIMIT) wp_die('Select drafts on this page first.');
        $type = self::type($page);
        if (!self::can_publish($type)) wp_die('You do not have permission to publish.');
        $sites = [];
        $events = [];
        $slots = [];
        foreach ($ids as $id) {
            $post = get_post($id);
            if (!$id || !$post || $post->post_type !== $type || $post->post_status !== 'draft' || !current_user_can('edit_post',$id)) wp_die('Reload the list and choose drafts you can publish.');
            if (!trim($post->post_title)) wp_die('Add a name to each selected draft.');
            if ($type === SCG_Connect::LOCATION) {
                if (($page === 'scgc-agencies') !== (SCG_Connect::meta($id,'agency') === '1')) wp_die('Select drafts from the same directory.');
                $sites[$id] = $id;
                continue;
            }
            $site = (int) SCG_Connect::meta($id,'location');
            $begin = (int) SCG_Connect::meta($id,'start');
            $finish = (int) SCG_Connect::meta($id,'end');
            $name = esc_html($post->post_title);
            if (!$begin || ($finish && $finish <= $begin) || SCG_Connect::expiry($begin,$finish) < time()) wp_die("Check dates and times for $name.");
            if (!$site || get_post_type($site) !== SCG_Connect::LOCATION || SCG_Connect::meta($site,'agency') === '1' || SCG_Connect::meta($site,'inactive') === '1') wp_die("Choose an active distribution location for $name.");
            if (!SCG_Connect::active($site)) {
                if (empty($_POST['sites']) || get_post_status($site) !== 'draft' || !current_user_can('edit_post',$site) || !self::can_publish(SCG_Connect::LOCATION)) wp_die("Publish the site for $name first or include draft sites.");
                $sites[$site] = $site;
            }
            $key = "$site/$begin";
            $other = array_diff(SCG_Connect::scheduled($site,$begin), [$id]);
            if (isset($slots[$key]) || $other) wp_die("Check for a duplicate at $name.");
            $slots[$key] = true;
            $events[] = $id;
        }
        foreach ($sites as $site) {
            if (!trim(get_the_title($site)) || !trim((string) SCG_Connect::meta($site,'address'))) wp_die('Complete each draft name and street address before publishing.');
        }
        $count = 0;
        foreach (array_merge(array_values($sites),$events) as $id) {
            if (get_post_status($id) !== 'draft' || !current_user_can('edit_post',$id)) break;
            if (get_post_type($id) === SCG_Connect::EVENT && !SCG_Connect::active((int) SCG_Connect::meta($id,'location'))) break;
            $result = wp_update_post(['ID'=>$id,'post_status'=>'publish'],true);
            if (is_wp_error($result) || !$result || get_post_status($id) !== 'publish') break;
            $count++;
        }
        wp_safe_redirect(self::url($page,['status'=>'drafts','released'=>$count,'remaining'=>count($sites)+count($events)-$count]));
        exit;
    }

    private static function records($page) {
        $type = self::type($page);
        $is_event = $type === SCG_Connect::EVENT;
        $agency = $page === 'scgc-agencies';
        $filter = self::query('status', $is_event ? 'upcoming' : 'all');
        $options = $is_event ? ['publish'=>'Monthly date editor', 'upcoming' => 'Scheduled / upcoming', 'all' => 'All records', 'unpublished' => 'Unpublished', 'trash' => 'Trash'] : ['all' => 'All records', 'publish' => 'Published', 'unpublished' => 'Unpublished', 'hidden' => 'Hidden', 'unmapped' => 'Missing address', 'trash' => 'Trash'];
        $can_publish = self::can_publish($type);
        if ($can_publish) $options['drafts'] = 'Drafts for bulk publishing';
        if (!isset($options[$filter])) $filter = $is_event ? 'upcoming' : 'all';
        $search = self::query('q');
        $paged = max(1, absint(self::query('scga_p', '1')));
        $args = self::editable_args($type);
        $args['posts_per_page'] = $filter === 'drafts' ? self::DRAFT_LIMIT : self::PER_PAGE;
        $args['paged'] = $paged;
        $args['orderby'] = $is_event ? ['date' => 'DESC', 'ID' => 'DESC'] : ['title' => 'ASC', 'ID' => 'ASC'];
        $meta = [];
        if ($filter === 'trash') $args['post_status'] = 'trash';
        elseif ($filter === 'drafts') $args['post_status'] = ['draft'];
        elseif ($filter === 'unpublished') $args['post_status'] = array_values(array_diff($args['post_status'], ['publish']));
        elseif (in_array($filter, ['publish', 'hidden', 'upcoming'], true)) $args['post_status'] = 'publish';
        if ($page === 'scgc-locations') $meta[] = ['relation'=>'OR', ['key'=>'_scgc_agency','compare'=>'NOT EXISTS'], ['key'=>'_scgc_agency','value'=>'1','compare'=>'!=']];
        if ($agency) $meta[] = ['key' => '_scgc_agency', 'value' => '1'];
        if ($filter === 'hidden') $meta[] = ['key' => '_scgc_inactive', 'value' => '1'];
        if ($filter === 'unmapped') $meta[] = ['relation' => 'OR', ['key' => '_scgc_address', 'compare' => 'NOT EXISTS'], ['key' => '_scgc_address', 'value' => '']];
        if ($filter === 'upcoming') {
            $meta['schedule'] = ['key' => '_scgc_start', 'value' => 0, 'compare' => '>', 'type' => 'NUMERIC'];
            $meta[] = self::time_filter(true);
            $args['orderby'] = ['schedule' => 'ASC', 'ID' => 'ASC'];
        }
        if ($meta) $args['meta_query'] = array_merge(['relation' => 'AND'], $meta);
        if ($search !== '') {
            $args['scgc_workspace_search'] = function_exists('mb_substr') ? mb_substr($search, 0, 200) : substr($search, 0, 200);
            add_filter('posts_search', [self::class, 'search_sql'], 10, 2);
        }
        $results = new WP_Query($args);
        if ($search !== '') remove_filter('posts_search', [self::class, 'search_sql'], 10);
        echo '<div class="scga-heading">';
        self::heading(self::PAGES[$page], $filter === 'drafts' ? 'Select drafts to publish. Only the checked records and any linked draft locations you include will go live.' : ($is_event ? 'Schedule and manage mobile food distributions.' : ($agency ? 'Locations shown in the partner agency locator.' : 'Reusable locations for agencies and mobile distributions.')));
        echo '<div class="scga-actions">';
        if ($is_event) self::button('Distribution locations', self::url('scgc-locations'));
        if ($page === 'scgc-locations') self::button('Back to distributions', self::url('scgc-distributions'));
        if ($can_publish) {
            if ($filter === 'drafts') self::button('Back to records', self::url($page));
            else self::button('Bulk publish', self::url($page, ['status'=>'drafts']), true);
        }
        if ($is_event) self::button('Monthly date editor', self::url($page, ['status'=>'publish']));
        if (current_user_can('manage_options')) self::button('Import CSV', self::url('scgc-import'));
        if (self::can_create($type)) self::button($is_event ? 'Schedule distribution' : ($agency ? 'Add agency' : 'Add distribution location'), self::url($page, ['edit' => 'new']), true);
        echo '</div></div>';
        self::notice();
        echo '<section class="scga-panel scga-records"><form class="scga-filters" action="' . esc_url(admin_url('admin.php')) . '" method="get"><input type="hidden" name="page" value="' . esc_attr($page) . '"><label class="scga-search"><span class="screen-reader-text">Search records</span><input type="search" name="q" value="' . esc_attr($search) . '" placeholder="' . esc_attr($is_event ? 'Search name or location' : 'Search name or address') . '"></label><label><span class="screen-reader-text">Filter status</span><select name="status">';
        foreach ($options as $value => $label) printf('<option value="%s"%s>%s</option>', esc_attr($value), selected($filter, $value, false), esc_html($label));
        echo '</select></label><button class="scga-button" type="submit">Filter</button>';
        if ($search !== '') self::button('Clear', self::url($page, ['status' => $filter]));
        printf('<span class="scga-record-count">%s records</span></form>', esc_html(number_format_i18n($results->found_posts)));
        $draft_ids = [];
        if ($can_publish && in_array($filter, ['all','unpublished','drafts'],true)) {
            foreach ($results->posts as $draft) {
                if ($draft->post_status === 'draft' && current_user_can('edit_post',$draft->ID)) $draft_ids[] = $draft->ID;
            }
        }
        $publish = count($draft_ids) > 0;
        if ($publish) {
            echo '<form id="scga-publish" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="scgc_publish"><input type="hidden" name="origin" value="' . esc_attr($page) . '">';
            wp_nonce_field('scgc_publish_' . $page);
            echo '<strong>Bulk publish</strong>';
            printf('<label><input type="checkbox" id="scga-all"> Select all drafts on this page (%d)</label>',count($draft_ids));
            if ($is_event && self::can_publish(SCG_Connect::LOCATION)) echo '<label><input type="checkbox" name="sites" value="1"> Also publish linked draft locations</label>';
            echo '<button class="scga-button scga-primary" type="submit">Publish selected</button></form>';
        }
        $bulk = $is_event && $filter === 'publish';
        if ($bulk) {
            if (self::query('moved') !== '') echo '<p role="status">New distributions published: ' . absint(self::query('moved')) . '</p>';
            echo '<form id="scga-dates" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="scgc_dates">';
            wp_nonce_field('scgc_dates');
            echo '<p>Pick a new date for each distribution you want to repeat. Blank rows are skipped. Original dates stay published. Copies keep the times, instructions and registration links.</p><button class="scga-button">Publish new dates</button></form>';
        }
        if (!$results->posts && $filter === 'drafts' && !$search) {
            echo '<div class="scga-empty"><h3>No drafts to publish</h3><p>New CSV imports and records saved as drafts appear here.</p>';
            self::button('View published records', self::url($page,['status'=>$is_event?'upcoming':'publish']));
            echo '</div>';
        }
        elseif (!$results->posts && $is_event && $filter === 'upcoming' && !$search) echo '<p class="scga-empty">We’re working on scheduling upcoming distributions. Please check back soon.</p>';
        elseif (!$results->posts) echo '<div class="scga-empty"><span class="dashicons dashicons-search" aria-hidden="true"></span><h3>No records found</h3><p>Try a different search or add a new record.</p></div>';
        else {
            echo '<div class="scga-table-scroll"><table class="scga-table"><thead><tr>' . ($publish ? '<th class="scga-select-col">Select</th>' : '') . '<th>Name</th><th>' . ($is_event ? 'Schedule' : 'Phone') . '</th><th>' . ($is_event ? 'Location' : 'Street address') . '</th><th>Status</th><th><span class="screen-reader-text">Actions</span></th></tr></thead><tbody>';
            foreach ($results->posts as $post) {
                if (!current_user_can('edit_post', $post->ID)) continue;
                $id = $post->ID;
                echo '<tr>';
                if ($publish) {
                    echo '<td class="scga-select-col">';
                    if (in_array($id,$draft_ids,true)) {
                        printf('<input form="scga-publish" type="checkbox" name="records[]" value="%d" aria-label="%s">', $id, esc_attr('Publish '.$post->post_title));
                    }
                    echo '</td>';
                }
                echo '<td>';
                echo '<strong>' . esc_html($post->post_title ?: '(Untitled)') . '</strong>';
                if ($is_event && SCG_Connect::meta($id, 'type')) echo '<span class="scga-subline">' . esc_html(SCG_Connect::meta($id, 'type')) . '</span>';
                echo '</td><td>';
                if ($is_event) {
                    $start = (int) SCG_Connect::meta($id, 'start');
                    if ($bulk && $start) {
                        $end = (int) SCG_Connect::meta($id, 'end');
                        printf('<input form="scga-dates" type="hidden" name="original[%d]" value="%d/%d"><input form="scga-dates" aria-label="%s" type="date" name="dates[%d]" min="%s"><br>%s', $id,$start,$end,esc_attr($post->post_title),$id,wp_date('Y-m-d'),esc_html(wp_date('M j, Y · g:i A',$start) . ($end ? ' – ' . wp_date('M j, g:i A',$end) : '')));
                    } else echo esc_html($start ? wp_date('M j, Y · g:i A', $start) : 'Not scheduled');
                } else echo esc_html(SCG_Connect::meta($id, 'phone') ?: '—');
                echo '</td><td>';
                if ($is_event) {
                    $location = (int) SCG_Connect::meta($id, 'location');
                    echo esc_html(($location ? get_the_title($location) : '') ?: 'Not selected');
                } else echo esc_html(SCG_Connect::public_address(SCG_Connect::meta($id,'address')) ?: 'Missing address');
                echo '</td><td>'; self::badge(self::status($post)); echo '</td><td class="scga-row-action">';
                if ($post->post_status === 'trash') {
                    if (current_user_can('delete_post', $id)) self::action_form('restore', $id, $page, 'Restore');
                } else self::button('Edit', self::url($page, ['edit' => $id]));
                echo '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        if ($results->max_num_pages > 1) {
            echo '<nav class="scga-pagination" aria-label="Record pages">';
            if ($paged > 1) self::button('Previous', self::url($page, ['q' => $search, 'status' => $filter, 'scga_p' => $paged - 1]));
            printf('<span>Page %d of %d</span>', $paged, $results->max_num_pages);
            if ($paged < $results->max_num_pages) self::button('Next', self::url($page, ['q' => $search, 'status' => $filter, 'scga_p' => $paged + 1]));
            echo '</nav>';
        }
        echo '</section>';
    }

    private static function notice() {
        if (self::query('released') !== '') {
            $remaining = absint(self::query('remaining'));
            printf('<p class="scga-notice" role="status">%d records published. %s</p>', absint(self::query('released')), $remaining ? esc_html("$remaining could not be published. Review remaining drafts.") : '');
        }
        $message = self::query('notice');
        $messages = ['saved' => 'Changes saved.', 'trashed' => 'Record moved to trash.', 'restored' => 'Record restored.', 'linked' => 'Reassign distributions using this location before moving it to trash.', 'failed' => 'That action could not be completed.'];
        if (isset($messages[$message])) printf('<div class="scga-notice%s" role="status">%s</div>', in_array($message, ['linked', 'failed'], true) ? ' scga-error' : '', esc_html($messages[$message]));
    }

    private static function field($values, $key, $label, $type = 'text', $hint = '') {
        printf('<label class="scga-field" for="scgc-%s"><span>%s</span><input id="scgc-%s" name="scgc[%s]" type="%s" value="%s">', esc_attr($key), esc_html($label), esc_attr($key), esc_attr($key), esc_attr($type), esc_attr($values[$key] ?? ''));
        if ($hint) printf('<span class="scga-hint">%s</span>', esc_html($hint));
        echo '</label>';
    }

    private static function textarea($values, $key, $label, $hint = '') {
        printf('<label class="scga-field" for="scgc-%s"><span>%s</span><textarea id="scgc-%s" name="scgc[%s]" rows="4">%s</textarea>', esc_attr($key), esc_html($label), esc_attr($key), esc_attr($key), esc_textarea($values[$key] ?? ''));
        if ($hint) printf('<span class="scga-hint">%s</span>', esc_html($hint));
        echo '</label>';
    }

    private static function section($title, $description = '') {
        echo '<section class="scga-panel scga-form-section"><h2>' . esc_html($title) . '</h2>';
        if ($description) echo '<p class="scga-muted">' . esc_html($description) . '</p>';
    }

    private static function stored($type, $id) {
        $values = [];
        $keys = $type === SCG_Connect::LOCATION ? ['address','display_address','place_id','agency','inactive','phone','hours','services','eligibility'] : ['location','display_address','start','end','type','registration','notes','required'];
        foreach ($keys as $key) {
            $value = $id ? SCG_Connect::meta($id, $key) : '';
            if (in_array($key, ['start', 'end'], true) && $value) $value = wp_date('Y-m-d\TH:i', (int) $value);
            $values[$key] = (string) $value;
        }
        return $values;
    }

    private static function editor($page) {
        $type = self::type($page);
        $is_event = $type === SCG_Connect::EVENT;
        $raw = self::query('edit');
        $id = $raw === 'new' ? 0 : absint($raw);
        $post = $id ? get_post($id) : null;
        if ($raw !== 'new' && !$id) wp_die('Invalid record.');
        if ($id && (!$post || $post->post_type !== $type || $post->post_status === 'trash' || !current_user_can('edit_post', $id))) wp_die('You do not have permission to edit this record.');
        if (!$is_event && $id && (SCG_Connect::meta($id, 'agency') === '1') !== ($page === 'scgc-agencies')) {
            wp_safe_redirect(self::url(SCG_Connect::meta($id,'agency') === '1' ? 'scgc-agencies' : 'scgc-locations', ['edit'=>$id]));
            exit;
        }
        if (!$id && !self::can_create($type)) wp_die('You cannot create this record.');
        $values = self::stored($type, $id);
        if (!$id && $page === 'scgc-agencies') $values['agency'] = '1';
        $title = $post ? $post->post_title : '';
        $status = $post ? $post->post_status : 'draft';
        $error = '';
        $token = self::query('flash');
        if (preg_match('/^[a-zA-Z0-9]{16}$/D', $token)) {
            $key = 'scga_flash_' . get_current_user_id() . '_' . $token;
            $flash = get_transient($key);
            delete_transient($key);
            if (is_array($flash) && $flash['id'] === $id && $flash['type'] === $type) {
                $values = array_merge($values, $flash['data']);
                $title = $flash['title'];
                $status = $flash['status'];
                $error = $flash['error'];
            }
        }
        echo '<div class="scga-heading"><div><a class="scga-back" href="' . esc_url(self::url($page)) . '">← ' . esc_html(self::PAGES[$page]) . '</a>';
        self::heading($id ? ('Edit ' . ($is_event ? 'distribution' : 'location')) : ($is_event ? 'Schedule a distribution' : ($page === 'scgc-agencies' ? 'Add partner agency' : 'Add location')));
        echo '</div></div>';
        if ($error) printf('<div class="scga-notice scga-error" role="alert">%s</div>', esc_html($error));
        echo '<form class="scga-editor"  method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="scgc_record_save"><input type="hidden" name="record_type" value="' . esc_attr($type) . '"><input type="hidden" name="origin" value="' . esc_attr($page) . '"><input type="hidden" name="record_id" value="' . (int) $id . '">';
        wp_nonce_field('scgc_record_save_' . $type . '_' . $id);
        echo '<div class="scga-editor-main">';
        self::section($is_event ? 'Distribution details' : 'Location details');
        printf('<label class="scga-field"><span>%s</span><input type="text" name="title" value="%s" required></label>', $is_event ? 'Distribution name' : ($page === 'scgc-agencies' ? 'Agency name' : 'Distribution location name'), esc_attr($title));
        SCGC_Market::fields($id ? SCGC_Market::record_terms($id) : []);
        if ($is_event) self::event_fields($values);
        else self::location_fields($values);
        echo '</div><aside class="scga-editor-side">';
        self::section('Publishing');
        printf('<input type="hidden" name="record_status" value="%s">', esc_attr($status));
        $published = $post && $post->post_status === 'publish';
        $label = $published ? 'Update' : 'Publish';
        echo '<div class="scga-publish-bar">';
        if ($published || ((!$post || $post->post_status === 'draft') && self::can_publish($type))) {
            printf('<button type="submit" name="save_as" value="publish" class="scga-button scga-primary">%s</button>', esc_html($label . ' ' . ($is_event ? 'distribution' : ($page === 'scgc-agencies' ? 'agency' : 'location'))));
        }
        if (!$post || in_array($post->post_status,['draft','publish'],true)) {
            echo '<button type="submit" class="scga-button" name="save_as" value="draft">' . ($published ? 'Move to draft' : 'Save draft') . '</button>';
        } else {
            echo '<button type="submit" class="scga-button">Save changes</button>';
        }
        echo '</div>';
        if (!$is_event) {
            printf('<label class="scga-check"><input type="checkbox" name="scgc[inactive]" value="1"%s><span><strong>Temporarily hidden</strong><span>Hide this location and its distributions from the public.</span></span></label>', checked($values['inactive'], '1', false));
        } else echo '<p class="scga-hint">Published distributions automatically disappear after their scheduled end or the end of the scheduled day.</p>';
        self::button('Cancel', self::url($page));
        echo '</section></aside></form>';
        if ($id && current_user_can('delete_post', $id) && defined('EMPTY_TRASH_DAYS') && EMPTY_TRASH_DAYS) {
            echo '<div class="scga-danger">';
            self::action_form('trash', $id, $page, 'Move to trash');
            echo '</div>';
        }
    }

    private const WEEK = ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];

    private static function schedule_row($index,$days=[],$start='09:00',$end='17:00') {
        echo '<fieldset class="scga-shift"><legend>Availability</legend><div class="scga-actions">';
        foreach (['Weekdays'=>'weekdays','Every day'=>'all','Clear'=>'clear'] as $label=>$preset) {
            printf('<button type="button" class="scga-button" data-days="%s">%s</button>',$preset,$label);
        }
        echo '</div><div class="scga-day-picks">';
        $prefix = 'scgc[weekly][' . $index . ']';
        foreach (self::WEEK as $day) {
            printf('<label><input type="checkbox" name="%s[days][]" value="%s"%s><span>%s</span></label>',$prefix,$day,in_array($day,$days,true)?' checked':'',$day);
        }
        echo '</div><div class="scga-actions">';
        foreach (['start'=>'Opens','end'=>'Closes'] as $field=>$label) {
            printf('<label class="scga-field"><span>%s</span><input type="time" data-clock="%s" name="%s[%s]" value="%s" required></label>',$label,$field,$prefix,$field,esc_attr($field==='start'?$start:$end));
        }
        echo '<button type="button" class="scga-button" data-remove-shift>Remove hours</button></div></fieldset>';
    }

    private static function weekly_editor($text) {
        echo '<div class="scga-weekly"><h3>Weekly hours</h3><p>Select all days with the same hours. Add another time range for split shifts or different days. Leave closed days unselected.</p><div class="scga-shifts">';
        $notes = [];
        $count = 0;
        foreach (preg_split('/\R/u',$text) as $line) {
            $line = trim($line);
            if ($line==='') continue;
            $formatted = SCG_Connect::display_hours($line);
            if (!preg_match('/^(.+?)\s+(\d{1,2}:\d{2} [AP]M)\s*[-–—]\s*(\d{1,2}:\d{2} [AP]M)$/uD',$formatted,$parts)) {
                $notes[] = $line;
                continue;
            }
            $days = [];
            if (in_array($parts[1],['Daily','Every day'],true)) $days = self::WEEK;
            elseif (in_array($parts[1],['Mon–Fri','Mon-Fri','Weekdays'],true)) $days = array_slice(self::WEEK,0,5);
            else {
                $labels = array_map('trim',explode(',',$parts[1]));
                if (!array_diff($labels,self::WEEK)) $days = $labels;
            }
            $start = DateTimeImmutable::createFromFormat('!g:i A',$parts[2]);
            $end = DateTimeImmutable::createFromFormat('!g:i A',$parts[3]);
            if (!$days || !$start || !$end || $start >= $end) {
                $notes[] = $line;
                continue;
            }
            self::schedule_row($count++,$days,$start->format('H:i'),$end->format('H:i'));
        }
        if (!$count) self::schedule_row(0);
        echo '</div><template>';
        self::schedule_row('__row__');
        echo '</template><button type="button" class="scga-button" data-add-shift>+ Add time range</button></div>';
        self::textarea(['hours'=>implode("\n",$notes)],'hours','Other hours and exceptions','Existing special schedules are kept here. Include holiday hours or appointment requirements.');
        echo '<input type="hidden" name="scgc[schedule_editor]" value="1">';
    }

    public static function weekly_hours($rows,$notes='') {
        $periods = [];
        foreach ((array)$rows as $row) {
            $days = array_intersect(self::WEEK,(array)($row['days'] ?? []));
            if (!$days) continue;
            $start = $row['start'] ?? '';
            $end = $row['end'] ?? '';
            foreach ([$start,$end] as $clock) {
                if (!is_string($clock) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$clock)) throw new InvalidArgumentException('Choose opening and closing times for each selected day.');
            }
            if ($start >= $end) throw new InvalidArgumentException('Closing time must be later than opening time.');
            foreach ($days as $day) {
                foreach ($periods[$day] ?? [] as [$a,$b]) {
                    if ($start < $b && $end > $a) throw new InvalidArgumentException('Overlapping hours on ' . $day . '. Adjust the time ranges.');
                }
                $periods[$day][] = [$start,$end];
            }
        }
        $lines = [];
        foreach (self::WEEK as $day) {
            $ranges = $periods[$day] ?? [];
            sort($ranges);
            foreach ($ranges as [$start,$end]) $lines[] = $day . ' ' . $start . '–' . $end;
        }
        if (trim($notes)!=='') $lines[] = trim($notes);
        return implode("\n",$lines);
    }

    private static function location_fields($values) {
        self::field($values, 'address', 'Street address', 'text', 'Include city, state and ZIP for directions. A custom description below changes only what visitors read.');
        SCG_Connect::address_description($values['display_address'] ?? '');
        echo '<p id="scga-address-status" role="status" class="scga-hint"></p>';
        self::field($values, 'phone', 'Public phone', 'tel');
        echo '</section>';
        if (self::page() !== 'scgc-agencies') return;
        self::section('Food assistance information');
        self::weekly_editor((string)($values['hours'] ?? ''));
        foreach (['services'=>'Services','eligibility'=>'Eligibility'] as $key=>$label) {
            $saved = array_filter(array_map('trim', explode("\n", $values[$key])));
            $choices = array_unique(array_merge(SCG_Connect::choices($key), $saved));
            echo '<fieldset><legend><strong>' . $label . '</strong></legend>';
            foreach ($choices as $choice) printf('<label class="scga-check"><input type="checkbox" name="scgc[%s][]" value="%s"%s> %s</label>', $key, esc_attr($choice), checked(in_array($choice,$saved,true),true,false), esc_html($choice));
            echo '<small>Edit available options in Connect settings.</small></fieldset>';
        }
        echo '</section>';
    }

    private static function locations() {
        $rows = [];
        foreach (get_posts(['post_type' => SCG_Connect::LOCATION, 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC']) as $location) {
            if (SCG_Connect::meta($location->ID, 'agency') === '1') continue;
            $address = SCG_Connect::public_address(SCG_Connect::meta($location->ID, 'address'));
            $inactive = SCG_Connect::meta($location->ID, 'inactive') === '1';
            $label = $location->post_title . ($address ? ' — ' . $address : '') . ($inactive ? ' (hidden)' : '');
            $rows[] = ['id' => $location->ID, 'label' => $label];
        }
        return $rows;
    }

    public static function locations_ajax() {
        if (!current_user_can('edit_posts')) wp_send_json_error(['message' => 'Permission denied.'], 403);
        check_ajax_referer('scgc_workspace_locations', 'nonce');
        wp_send_json_success(self::locations());
    }

    private static function event_fields($values) {
        echo '<label class="scga-field"><span>Distribution location</span><select name="scgc[location]" id="scgc-location"><option value="">Choose a saved location</option>';
        $current = (int) $values['location'];
        $found = false;
        foreach (self::locations() as $location) {
            if ($location['id'] === $current) $found = true;
            printf('<option value="%d"%s>%s</option>', $location['id'], selected($current, $location['id'], false), esc_html($location['label']));
        }
        if ($current && !$found) printf('<option value="%d" selected>%s (unpublished)</option>', $current, esc_html(get_post_type($current) === SCG_Connect::LOCATION ? get_the_title($current) : 'Missing location'));
        echo '</select></label><div class="scga-map-actions"><a class="scga-button" href="' . esc_url(self::url('scgc-locations', ['edit' => 'new'])) . '" target="_blank" rel="noopener noreferrer">Add a new location</a><button type="button" class="scga-button" id="scga-refresh-locations">Refresh locations</button></div><p class="scga-hint" id="scga-location-status" role="status">Choose a site by name or address. After adding one in a new tab, refresh the list here.</p>';
        SCG_Connect::address_description($values['display_address'] ?? '','scgc',true);
        SCG_Connect::type_select($values['type']);
        echo '</section>';
        self::section('Schedule', 'Times use the WordPress site timezone: ' . wp_timezone_string() . '.');
        echo '<div class="scga-field-grid">';
        $multiple = $values['end'] && substr($values['start'],0,10) !== substr($values['end'],0,10);
        self::field(['date'=>substr($values['start'],0,10)], 'date', 'Distribution date', 'date');
        self::field(['begin'=>substr($values['start'],11)], 'begin', 'Start time', 'time');
        self::field(['finish'=>substr($values['end'],11)], 'finish', 'End time (optional)', 'time');
        echo '<label><input id="long-event" type="checkbox" name="scgc[long]" value="1" ' . checked($multiple,true,false) . '> Ends on another day</label>';
        self::field(['until'=>substr($values['end'],0,10)], 'until', 'End date', 'date');
        echo '</div></section>';
        self::section('Registration and instructions');
        echo '<label><input type="checkbox" name="scgc[required]" value="1" ' . checked($values['required'],'1',false) . '> Pre-registration required</label>';
        self::field($values, 'registration', 'Registration URL (optional)', 'url');
        self::textarea($values, 'notes', 'What neighbors should know');
        echo '</section>';
    }

    private static function flash($type, $id, $page, $title, $status, $data, $error) {
        $token = wp_generate_password(16, false, false);
        set_transient('scga_flash_' . get_current_user_id() . '_' . $token, compact('type','id','title','status','data','error'), 10 * MINUTE_IN_SECONDS);
        wp_safe_redirect(self::url($page, ['edit' => $id ?: 'new', 'flash' => $token]));
        exit;
    }

    public static function save() {
        $type = self::posted('record_type');
        if (!in_array($type, [SCG_Connect::LOCATION, SCG_Connect::EVENT], true)) wp_die('Invalid record type.');
        $id = absint(self::posted('record_id'));
        $page = self::list_page($type, self::posted('origin'));
        check_admin_referer('scgc_record_save_' . $type . '_' . $id);
        $post = $id ? get_post($id) : null;
        if ($id ? (!$post || $post->post_type !== $type || $post->post_status === 'trash' || !current_user_can('edit_post', $id)) : !self::can_create($type)) wp_die('You do not have permission to save this record.');
        $title = self::posted('title');
        $status = self::posted('save_as') ?: self::posted('record_status');
        if (!in_array($status, ['draft', 'publish'], true) && (!$post || $post->post_status !== $status)) wp_die('Invalid publishing status.');
        if ($status === 'publish' && (!$post || $post->post_status !== 'publish') && !self::can_publish($type)) wp_die('You cannot publish this record.');
        $raw = isset($_POST['scgc']) && is_array($_POST['scgc']) ? wp_unslash($_POST['scgc']) : [];
        $data = ['custom_address'=>!empty($raw['custom_address']) ? '1' : '0'];
        foreach (self::stored($type, 0) as $key => $unused) {
            $value = is_string($raw[$key] ?? null) ? $raw[$key] : '';
            $data[$key] = in_array($key, ['notes','hours','services'], true) ? sanitize_textarea_field($value) : sanitize_text_field($value);
        }
        if ($type === SCG_Connect::LOCATION) {
            if ($page === 'scgc-locations' && $id) {
                foreach (['hours','services','eligibility'] as $field) $raw[$field] = $field === 'hours' ? SCG_Connect::meta($id,$field) : explode("\n", SCG_Connect::meta($id,$field));
                $data['hours'] = $raw['hours'];
            }
            if ($page === 'scgc-agencies' && !empty($raw['schedule_editor'])) {
                try {
                    $data['hours'] = self::weekly_hours($raw['weekly'] ?? [],$data['hours']);
                } catch (InvalidArgumentException $problem) {
                    wp_die(esc_html($problem->getMessage()),'', ['back_link'=>true]);
                }
            }
            $data['agency'] = $page === 'scgc-agencies' ? '1' : '0';
            if ($id && (SCG_Connect::meta($id,'agency') === '1') !== ($data['agency'] === '1')) wp_die('Open this record in its own directory.');
            foreach (['services','eligibility'] as $key) {
                $items = is_array($raw[$key] ?? null) ? $raw[$key] : [];
                $data[$key] = implode("\n", array_unique(array_map('sanitize_text_field', $items)));
            }
        } else {
            $date = sanitize_text_field($raw['date'] ?? '');
            $last = empty($raw['long']) ? $date : sanitize_text_field($raw['until'] ?? '');
            $data['start'] = $date || !empty($raw['begin']) ? $date . 'T' . sanitize_text_field($raw['begin'] ?? '') : '';
            $data['end'] = !empty($raw['long']) || !empty($raw['finish']) ? $last . 'T' . sanitize_text_field($raw['finish'] ?? '') : '';
        }
        $error = '';
        if ($title === '') $error = 'Enter a name.';
        elseif ($type === SCG_Connect::LOCATION) {
            $data['place_id'] = $id ? SCG_Connect::meta($id, 'place_id') : '';
            if ($id && $data['address'] !== SCG_Connect::meta($id, 'address')) {
                $data['place_id'] = '';
            }
            if ($status === 'publish' && !$data['address'] && !$data['place_id']) $error = 'Enter a street address before publishing.';
        } else {
            $start = SCG_Connect::timestamp($data['start']);
            $end = SCG_Connect::timestamp($data['end']);
            $location = absint($data['location']);
            $existing_type = $id ? SCG_Connect::meta($id,'type') : '';
            if ($data['type'] !== '' && $data['type'] !== $existing_type && !in_array($data['type'],array_column(SCG_Connect::distribution_types(),'name'),true)) $error = 'Select a saved distribution type.';
            elseif (($data['start'] && !$start) || ($data['end'] && !$end)) $error = 'Enter valid dates and times.';
            elseif ($end && (!$start || $end < $start)) $error = 'The end time must be after the start time.';
            elseif ($location && SCG_Connect::meta($location,'agency') === '1' && (!$id || (int) SCG_Connect::meta($id,'location') !== $location)) $error = 'Select a distribution location from Distributions.';
            elseif ($location && get_post_type($location) !== SCG_Connect::LOCATION) $error = 'Choose a valid saved location.';
            elseif ($status === 'publish' && (!$start || !SCG_Connect::active($location))) $error = 'Choose an active published location and a start date before publishing.';
            elseif ($data['registration'] && (!filter_var($data['registration'], FILTER_VALIDATE_URL) || !in_array(strtolower((string) wp_parse_url($data['registration'], PHP_URL_SCHEME)), ['http', 'https'], true))) $error = 'Enter a valid registration URL.';
        }
        if ($error) self::flash($type, $id, $page, $title, $status, $data, $error);
        $record = ['post_type' => $type, 'post_title' => $title, 'post_status' => $status, 'meta_input' => SCG_Connect::fields($type, $data)];
        if ($id) $record['ID'] = $id;
        $saved = $id ? wp_update_post(wp_slash($record), true) : wp_insert_post(wp_slash($record), true);
        if (is_wp_error($saved) || !$saved) self::flash($type, $id, $page, $title, $status, $data, 'WordPress could not save the record. Try again.');
        foreach (SCGC_Market::selections(wp_unslash($_POST['groups'] ?? [])) as $key=>$terms) {
            wp_set_object_terms($saved,$terms,$key);
        }
        wp_safe_redirect(self::url($page, ['notice' => 'saved', 'status' => $status === 'publish' ? 'all' : 'unpublished']));
        exit;
    }

    private static function action_form($action, $id, $page, $label) {
        echo '<form class="scga-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="scgc_record_' . esc_attr($action) . '"><input type="hidden" name="record_id" value="' . (int) $id . '"><input type="hidden" name="origin" value="' . esc_attr($page) . '">';
        wp_nonce_field('scgc_record_' . $action . '_' . $id);
        printf('<button type="submit" class="scga-button%s"%s>%s</button>', $action === 'trash' ? ' scga-destructive' : '', $action === 'trash' ? ' data-confirm="Move this record to trash?"' : '', esc_html($label));
        echo '</form>';
    }

    private static function action_record($action) {
        $id = absint(self::posted('record_id'));
        check_admin_referer('scgc_record_' . $action . '_' . $id);
        $post = get_post($id);
        if (!$post || !in_array($post->post_type, [SCG_Connect::LOCATION, SCG_Connect::EVENT], true) || !current_user_can('delete_post', $id)) wp_die('You cannot modify this record.');
        return $post;
    }

    public static function trash() {
        $post = self::action_record('trash');
        $page = self::list_page($post->post_type, self::posted('origin'));
        $notice = 'failed';
        if (defined('EMPTY_TRASH_DAYS') && EMPTY_TRASH_DAYS && $post->post_status !== 'trash') {
            if ($post->post_type === SCG_Connect::LOCATION) {
                $linked = get_posts(['post_type' => SCG_Connect::EVENT, 'post_status' => ['publish', 'draft', 'pending', 'private', 'future'], 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_scgc_location', 'meta_value' => $post->ID]);
                if ($linked) {
                    wp_safe_redirect(self::url($page, ['notice' => 'linked']));
                    exit;
                }
            }
            if (wp_trash_post($post->ID)) $notice = 'trashed';
        }
        wp_safe_redirect(self::url($page, ['notice' => $notice]));
        exit;
    }

    public static function restore() {
        $post = self::action_record('restore');
        $page = self::list_page($post->post_type, self::posted('origin'));
        $notice = $post->post_status === 'trash' && wp_untrash_post($post->ID) ? 'restored' : 'failed';
        wp_safe_redirect(self::url($page, ['notice' => $notice, 'status' => 'all']));
        exit;
    }
}

