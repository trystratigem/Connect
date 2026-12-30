<?php
/**
 * Plugin Name: Connect – Food Assistance Locator
 * Description: Manage partner agencies and mobile food distributions using one shared location directory.
 * Version: 0.6.0
 * Update URI: https://github.com/trystratigem/Connect
 * Author: Stratigem Creative Group
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * License: GPL-2.0-or-later
 * Text Domain: scg-connect
 */
defined('ABSPATH') || exit;

final class SCG_Connect {
    const VERSION = '0.6.0';
    const LOCATION = 'scgc_location';
    const EVENT = 'scgc_distribution';
    const OPTION = 'scgc_maps';

    public static function init() {
        add_action('init', [self::class, 'types']);
        add_action('add_meta_boxes', [self::class, 'boxes']);
        add_action('save_post_' . self::LOCATION, [self::class, 'save'], 10, 2);
        add_action('save_post_' . self::EVENT, [self::class, 'save'], 10, 2);
        // The custom workspace owns navigation; native record screens remain available for recovery.
        add_filter('manage_' . self::LOCATION . '_posts_columns', [self::class, 'location_columns']);
        add_action('manage_' . self::LOCATION . '_posts_custom_column', [self::class, 'location_column'], 10, 2);
        add_filter('manage_' . self::EVENT . '_posts_columns', [self::class, 'event_columns']);
        add_action('manage_' . self::EVENT . '_posts_custom_column', [self::class, 'event_column'], 10, 2);
        add_action('admin_init', [self::class, 'settings']);
        add_action('admin_enqueue_scripts', [self::class, 'admin_assets']);
        add_shortcode('connect', [self::class, 'shortcode']);
        add_shortcode('connect_agencies', static function () { return self::shortcode(['view' => 'agencies']); });
        add_shortcode('connect_distributions', static function () { return self::shortcode(['view' => 'distributions']); });
    }

    public static function types() {
        foreach ([self::LOCATION => ['Locations', 'Location'], self::EVENT => ['Distributions', 'Distribution']] as $type => $labels) {
            register_post_type($type, [
                'labels' => ['name' => $labels[0], 'singular_name' => $labels[1], 'add_new_item' => 'Add ' . $labels[1], 'edit_item' => 'Edit ' . $labels[1]],
                'public' => false, 'show_ui' => true, 'show_in_menu' => false, 'supports' => ['title'],
                'show_in_rest' => false, 'map_meta_cap' => true,
            ]);
        }
    }

    public static function location_columns($columns) {
        return array_merge(array_slice($columns, 0, 2, true), [
            'scgc_address' => 'Public address', 'scgc_agency' => 'Partner agency', 'scgc_pin' => 'Map location',
        ], array_slice($columns, 2, null, true));
    }

    public static function location_column($column, $id) {
        if ($column === 'scgc_address') echo esc_html(self::meta($id, 'address') ?: 'Not entered');
        if ($column === 'scgc_agency') echo esc_html(self::meta($id, 'inactive') === '1' ? 'Hidden' : (self::meta($id, 'agency') === '1' ? 'Yes' : 'No'));
        if ($column === 'scgc_pin') echo esc_html(self::meta($id, 'place_id') ? 'Linked' : 'Needs map location');
    }

    public static function event_columns($columns) {
        return array_merge(array_slice($columns, 0, 2, true), [
            'scgc_location' => 'Location', 'scgc_schedule' => 'Scheduled for', 'scgc_visibility' => 'Public status',
        ], array_slice($columns, 2, null, true));
    }

    public static function event_column($column, $id) {
        $location = (int) self::meta($id, 'location');
        $start = (int) self::meta($id, 'start');
        $end = (int) self::meta($id, 'end');
        if ($column === 'scgc_location') {
            if (get_post_type($location) !== self::LOCATION) { echo 'Not selected'; return; }
            $link = get_edit_post_link($location);
            if ($link) printf('<a href="%s">%s</a>', esc_url($link), esc_html(get_the_title($location)));
            else echo esc_html(get_the_title($location));
        }
        if ($column === 'scgc_schedule') echo esc_html($start ? wp_date('M j, Y · g:i a', $start) : 'Not scheduled');
        if ($column === 'scgc_visibility') {
            if (get_post_status($id) !== 'publish') echo 'Not published';
            elseif (!$start || !self::active($location)) echo 'Missing date or active location';
            elseif (self::expiry($start, $end) < time()) echo 'Past';
            else echo $start <= time() ? 'In progress' : 'Upcoming';
        }
    }

    public static function settings() {
        register_setting('scgc_settings', self::OPTION, ['type' => 'array', 'sanitize_callback' => static function ($value) {
            $token = trim($value['mapbox'] ?? '');
            return ['mapbox'=>str_starts_with($token,'pk.') ? sanitize_text_field($token) : '', 'services'=>sanitize_textarea_field($value['services'] ?? ''), 'eligibility'=>sanitize_textarea_field($value['eligibility'] ?? ''), 'key' => sanitize_text_field($value['key'] ?? ''), 'map_id' => sanitize_text_field($value['map_id'] ?? '')];
        }]);
    }

    public static function choices($key) {
        $defaults = ['services'=>"Food pantry\nHot meals\nHome delivery", 'eligibility'=>"Open to everyone\nPhoto ID required\nProof of residence required\nSeniors only"];
        $settings = get_option(self::OPTION, []);
        return array_unique(array_filter(array_map('trim', explode("\n", $settings[$key] ?? $defaults[$key]))));
    }

    public static function settings_page() {
        if (!current_user_can('manage_options')) return;
        $settings = get_option(self::OPTION, []);
        echo '<div class="wrap"><h1>Connect settings</h1><form method="post" action="options.php">';
        settings_fields('scgc_settings');
        printf('<h2>Public finder map</h2><label>Mapbox public token <input class="regular-text" name="%s[mapbox]" value="%s" placeholder="pk.…"></label><p>Use a URL-restricted public token. This enables Mapbox address lookup and map tiles on the finder. Leave blank to use Google pins. Address searches count toward Mapbox usage.</p>', self::OPTION, esc_attr($settings['mapbox'] ?? ''));
        echo '<h2>Location checklists</h2><p>Enter one choice per line. Existing selections stay on saved locations until unchecked.</p>';
        foreach (['services'=>'Services','eligibility'=>'Eligibility'] as $key=>$label) {
            printf('<p><label>%s<br><textarea class="large-text" rows="5" name="%s[%s]">%s</textarea></label></p>', $label, self::OPTION, $key, esc_textarea(implode("\n", self::choices($key))));
        }
        echo '<table class="form-table"><tr><th><label for="scgc-key">Google Maps browser API key</label></th><td><input id="scgc-key" class="regular-text" name="' . self::OPTION . '[key]" value="' . esc_attr($settings['key'] ?? '') . '"><p class="description">Use a website-restricted browser key with Maps JavaScript API and Places API (New), and Geocoding API enabled. Billing is required. Never enter a server secret.</p></td></tr>';
        echo '<tr><th><label for="scgc-mapid">Google Maps map ID</label></th><td><input id="scgc-mapid" class="regular-text" name="' . self::OPTION . '[map_id]" value="' . esc_attr($settings['map_id'] ?? '') . '"><p class="description">Create a JavaScript map ID in Google Cloud; DEMO_MAP_ID is used for development if blank.</p></td></tr></table>';
        submit_button();
        echo '</form></div>';
    }

    public static function boxes() {
        add_meta_box('scgc-details', 'Location details', [self::class, 'location_box'], self::LOCATION, 'normal', 'high');
        add_meta_box('scgc-details', 'Distribution details', [self::class, 'event_box'], self::EVENT, 'normal', 'high');
    }

    public static function meta($id, $key) {
        return get_post_meta($id, '_scgc_' . $key, true);
    }

    private static function input($post, $key, $label, $type = 'text', $value = null) {
        printf('<p><label for="scgc-%1$s"><strong>%2$s</strong></label><br><input class="widefat" id="scgc-%1$s" name="scgc[%1$s]" type="%3$s" value="%4$s"></p>',
            esc_attr($key), esc_html($label), esc_attr($type), esc_attr($value ?? self::meta($post->ID, $key)));
    }

    private static function textarea($post, $key, $label) {
        printf('<p><label for="scgc-%1$s"><strong>%2$s</strong></label><br><textarea class="widefat" rows="3" id="scgc-%1$s" name="scgc[%1$s]">%3$s</textarea></p>',
            esc_attr($key), esc_html($label), esc_textarea(self::meta($post->ID, $key)));
    }

    public static function location_box($post) {
        wp_nonce_field('scgc_save', 'scgc_nonce');
        self::input($post, 'address', 'Public address (staff-maintained)');
        echo '<p class="description">Enter a complete street address, city, state and ZIP code. Connect will look it up when you leave the field.</p><p><button type="button" class="button" id="scgc-geocode">Find address on map</button> <button type="button" class="button button-primary" id="scgc-confirm-place" hidden>Confirm map pin</button></p>';
        echo '<p><strong>Or find the organization on Google Maps</strong></p><div id="scgc-place-search"></div><p id="scgc-place-status" role="status"></p><div id="scgc-place-preview" hidden style="height:250px"></div>';
        echo '<input type="hidden" id="scgc-place_id" name="scgc[place_id]" value="' . esc_attr(self::meta($post->ID, 'place_id')) . '">';
        echo '<p><button type="button" class="button" id="scgc-clear-place">Remove Google location</button></p>';
        echo '<p class="description">Verify the map pin before publishing. The address above is your public address; only the Google Place ID is retained from the map lookup.</p>';
        echo '<p><label><input type="checkbox" name="scgc[agency]" value="1" ' . checked(self::meta($post->ID, 'agency'), '1', false) . '> Show in the partner agency locator</label></p>';
        echo '<p><label><input type="checkbox" name="scgc[inactive]" value="1" ' . checked(self::meta($post->ID, 'inactive'), '1', false) . '> Temporarily hide this location and its distributions</label></p>';
        self::input($post, 'phone', 'Public phone', 'tel');
        self::textarea($post, 'hours', 'Food assistance hours');
        self::textarea($post, 'services', 'Services');
        self::textarea($post, 'eligibility', 'Eligibility');
    }

    public static function event_box($post) {
        wp_nonce_field('scgc_save', 'scgc_nonce');
        $current = (int) self::meta($post->ID, 'location');
        echo '<p><label for="scgc-location"><strong>Distribution location</strong></label><br><select required class="widefat" id="scgc-location" name="scgc[location]"><option value="">Select a saved location</option>';
        foreach (get_posts(['post_type' => self::LOCATION, 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC']) as $location) {
            if (self::meta($location->ID, 'agency') === '1' && $location->ID !== $current) continue;
            printf('<option value="%d" %s>%s</option>', $location->ID, selected($current, $location->ID, false), esc_html($location->post_title));
        }
        echo '</select> <a href="' . esc_url(admin_url('post-new.php?post_type=' . self::LOCATION)) . '" target="_blank" rel="noopener">Add a new location</a></p>';
        foreach (['start' => 'Start date and time', 'end' => 'End date and time (optional)'] as $key => $label) {
            $timestamp = (int) self::meta($post->ID, $key);
            self::input($post, $key, $label, 'datetime-local', $timestamp ? wp_date('Y-m-d\TH:i', $timestamp) : '');
        }
        echo '<p class="description">Times use the WordPress site timezone. Without an end time, distributions remain visible through the scheduled day.</p>';
        self::input($post, 'type', 'Distribution type');
        echo '<label><input type="checkbox" name="scgc[required]" value="1" ' . checked(self::meta($post->ID,'required'),'1',false) . '> Pre-registration required</label>';
        self::input($post, 'registration', 'Registration URL (optional)', 'url');
        self::textarea($post, 'notes', 'What neighbors should know');
    }

    public static function timestamp($value) {
        if (!$value) return 0;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, wp_timezone());
        return $date && $date->format('Y-m-d\TH:i') === $value ? $date->getTimestamp() : 0;
    }

    public static function save($id, $post) {
        if (!isset($_POST['scgc_nonce'], $_POST['scgc']) || !is_array($_POST['scgc']) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['scgc_nonce'])), 'scgc_save') ||
            !current_user_can('edit_post', $id) || wp_is_post_revision($id) || wp_is_post_autosave($id)) return;
        $data = wp_unslash($_POST['scgc']);
        foreach (self::fields($post->post_type, $data) as $key => $value) update_post_meta($id, $key, wp_slash($value));
    }

    public static function fields($type, $data) {
        $get = static function ($key) use ($data) { return is_string($data[$key] ?? null) ? $data[$key] : ''; };
        $fields = [];
        if ($type === self::LOCATION) {
            foreach (['address', 'phone', 'place_id'] as $key) $fields[$key] = sanitize_text_field($get($key));
            foreach (['agency', 'inactive'] as $key) $fields[$key] = $get($key) === '1' ? '1' : '0';
            foreach (['hours', 'services', 'eligibility'] as $key) $fields[$key] = sanitize_textarea_field($get($key));
        } else {
            $location = absint($get('location'));
            $fields['location'] = get_post_type($location) === self::LOCATION ? $location : 0;
            $fields['start'] = self::timestamp($get('start'));
            $fields['end'] = self::timestamp($get('end'));
            if ($fields['start'] && $fields['end'] && $fields['end'] < $fields['start']) $fields['end'] = 0;
            $fields['type'] = sanitize_text_field($get('type'));
            $fields['registration'] = esc_url_raw($get('registration'), ['https', 'http']);
            $fields['required'] = $get('required') === '1' ? '1' : '0';
            $fields['notes'] = sanitize_textarea_field($get('notes'));
        }
        $meta = [];
        foreach ($fields as $key => $value) $meta['_scgc_' . $key] = $value;
        return $meta;
    }

    public static function assets() {
        wp_enqueue_style('scgc', plugins_url('assets/connect.css', __FILE__), [], self::VERSION);
        $token = get_option(self::OPTION, [])['mapbox'] ?? '';
        if ($token && !is_admin()) {
            wp_enqueue_style('scgc-mapbox', 'https://api.mapbox.com/mapbox-gl-js/v3.37.0/mapbox-gl.css', [], '3.37.0');
            wp_enqueue_script('scgc-mapbox', 'https://api.mapbox.com/mapbox-gl-js/v3.37.0/mapbox-gl.js', [], '3.37.0', true);
        }
        wp_enqueue_script('scgc', plugins_url('assets/connect.js', __FILE__), [], self::VERSION, true);
        $settings = get_option(self::OPTION, []);
        wp_localize_script('scgc', 'SCGC_CONFIG', ['mapbox'=>is_admin() ? '' : $token, 'key' => $settings['key'] ?? '', 'mapId' => ($settings['map_id'] ?? '') ?: 'DEMO_MAP_ID']);
    }

    public static function admin_assets() {
        $screen = get_current_screen();
        if ($screen && $screen->base === 'post' && $screen->post_type === self::LOCATION) self::assets();
    }

    public static function active($id) {
        return get_post_type($id) === self::LOCATION && get_post_status($id) === 'publish' && self::meta($id, 'inactive') !== '1';
    }

    private static function line($value, $class = '') {
        if ($value !== '') echo '<p class="' . esc_attr($class) . '">' . nl2br(esc_html($value)) . '</p>';
    }

    private static function card($location, $event = null) {
        $id = $location->ID;
        $address = self::meta($id, 'address');
        $place = self::meta($id, 'place_id');
        $title = $event ? $event->post_title : $location->post_title;
        $query = $address ?: $location->post_title;
        $url = 'https://www.google.com/maps/search/?' . http_build_query(array_filter(['api' => 1, 'query' => $query, 'query_place_id' => $place]));
        echo '<article class="scgc-card" data-address="' . esc_attr($address) . '" data-place="' . esc_attr($place) . '"' . ($event ? ' data-date="' . esc_attr(wp_date('Y-m-d', (int) self::meta($event->ID, 'start'))) . '" data-type="' . esc_attr(self::meta($event->ID, 'type')) . '"' : '') . '><h3>' . esc_html($title) . '</h3>';
        if ($event) {
            $start = (int) self::meta($event->ID, 'start');
            $end = (int) self::meta($event->ID, 'end');
            self::line(wp_date('D, M j, Y · g:i a', $start) . ($end ? ' – ' . wp_date(wp_date('Y-m-d', $start) === wp_date('Y-m-d', $end) ? 'g:i a' : 'M j, g:i a', $end) : ''), 'scgc-date');
            self::line($location->post_title);
            self::line(self::meta($event->ID, 'type'), 'scgc-type');
        }
        self::line($address, 'scgc-address');
        if (!$address && $place) echo '<p class="scgc-address"></p>';
        if ($event) {
            self::line(self::meta($event->ID, 'notes'));
            if (self::meta($event->ID, 'required') === '1') self::line('Pre-registration required', 'scgc-date');
            $reg = self::meta($event->ID, 'registration');
            if ($reg) echo '<p><a href="' . esc_url($reg) . '">Register</a></p>';
        } else {
            self::line(self::meta($id, 'hours'));
            self::line(self::meta($id, 'services'), 'scgc-services');
            $eligibility = self::meta($id, 'eligibility');
            if ($eligibility) self::line('Eligibility: ' . $eligibility);
            self::line(self::meta($id, 'phone'));
        }
        if ($place || $address) echo '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">Get directions</a>';
        if ($place || $address) echo ' <button type="button" class="scgc-show-map" hidden>Show on map</button>';
        echo '</article>';
    }

    public static function scheduled($location, $start) {
        return get_posts(['post_type'=>self::EVENT, 'post_status'=>['publish','draft','pending','private','future'], 'fields'=>'ids', 'numberposts'=>1,
            'meta_query'=>[['key'=>'_scgc_location','value'=>$location], ['key'=>'_scgc_start','value'=>$start]]]);
    }

    public static function cleanup() {
        if (!EMPTY_TRASH_DAYS) return;
        $cutoff = current_datetime()->modify('-2 days')->getTimestamp();
        $expired = get_posts(['post_type'=>self::EVENT,'post_status'=>'publish','numberposts'=>100,'fields'=>'ids',
            'meta_query'=>['relation'=>'OR',
                ['key'=>'_scgc_end','value'=>[1,$cutoff],'compare'=>'BETWEEN','type'=>'NUMERIC'],
                ['relation'=>'AND', ['key'=>'_scgc_start','value'=>[1,current_datetime()->modify('-2 days')->setTime(0,0)->getTimestamp()-1],'compare'=>'BETWEEN','type'=>'NUMERIC'],
                    ['relation'=>'OR',['key'=>'_scgc_end','compare'=>'NOT EXISTS'],['key'=>'_scgc_end','value'=>0,'type'=>'NUMERIC']]]]]);
        foreach ($expired as $id) {
            $start = (int) self::meta($id,'start');
            if ($start && self::expiry($start,(int) self::meta($id,'end')) <= $cutoff) wp_trash_post($id);
        }
    }

    public static function expiry($start, $end) {
        return $end ?: (new DateTimeImmutable('@' . $start))->setTimezone(wp_timezone())->setTime(23, 59, 59)->getTimestamp();
    }

    private static function panel($view) {
        echo '<section class="scgc-panel" data-view="' . esc_attr($view) . '"><div class="scgc-toolbar"><label>Search ' . ($view === 'agencies' ? 'agencies' : 'distributions') . '<input type="search" class="scgc-search" placeholder="Name, city or ZIP code"></label>';
        if ($view === 'distributions') {
            echo '<label>From date<input type="date" class="scgc-from"></label>';
        }
        if ($view === 'agencies') {
            echo '<label>Service<select class="scgc-service"><option value="">All services</option>';
            foreach (self::choices('services') as $choice) printf('<option>%s</option>', esc_html($choice));
            echo '</select></label>';
        }
        echo '<button type="button" class="scgc-reset" hidden>Clear filters</button></div><p class="scgc-result-count" role="status"></p><div class="scgc-layout"><div class="scgc-list">';
        $count = 0;
        if ($view === 'agencies') {
            $locations = get_posts(['post_type' => self::LOCATION, 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC', 'meta_key' => '_scgc_agency', 'meta_value' => '1']);
            foreach ($locations as $location) if (self::active($location->ID)) {
                self::card($location); $count++;
            }
        } else {
            $events = get_posts(['post_type' => self::EVENT, 'numberposts' => -1, 'meta_key' => '_scgc_start', 'orderby' => 'meta_value_num', 'order' => 'ASC']);
            foreach ($events as $event) {
                $start = (int) self::meta($event->ID, 'start');
                $end = (int) self::meta($event->ID, 'end');
                $location = (int) self::meta($event->ID, 'location');
                if (!$start || !self::active($location)) continue;
                $expiry = self::expiry($start, $end);
                if ($expiry < time()) continue;
                self::card(get_post($location), $event); $count++;
            }
        }
        if (!$count) echo '<p class="scgc-scheduling">' . ($view === 'agencies' ? 'No partner agencies are currently listed.' : 'We’re working on scheduling upcoming distributions. Please check back soon.') . '</p>';
        echo '<p class="scgc-no-results" hidden>No results match your search.</p></div><div class="scgc-map-column"><div class="scgc-map" aria-label="Location map"></div><p class="scgc-map-status" role="status">Select a location to see it on the map.</p></div></div></section>';
    }

    public static function shortcode($atts = []) {
        $atts = shortcode_atts(['view' => 'both'], $atts, 'connect');
        $view = in_array($atts['view'], ['agencies', 'distributions'], true) ? $atts['view'] : 'both';
        self::assets();
        ob_start();
        echo '<div class="scgc-connect"><h2>Find food near you</h2>';
        if ($view === 'both') {
            echo '<div class="scgc-switch" aria-label="Food assistance"><button type="button" data-view="agencies" aria-pressed="true">Partner agencies</button><button type="button" data-view="distributions" aria-pressed="false">Mobile distributions</button></div>';
            self::panel('agencies'); self::panel('distributions');
        } else self::panel($view);
        echo '</div>';
        return ob_get_clean();
    }
}
SCG_Connect::init();
add_action('scgc_cleanup', [SCG_Connect::class, 'cleanup']);
add_action('init', static function () {
    if (!wp_next_scheduled('scgc_cleanup')) wp_schedule_event(time()+60, 'hourly', 'scgc_cleanup');
});
register_deactivation_hook(__FILE__, static function () { wp_clear_scheduled_hook('scgc_cleanup'); });
require_once __DIR__ . '/includes/admin.php';
SCGC_Admin::init();
require_once __DIR__ . '/includes/import.php';
SCGC_Import::init();
require_once __DIR__ . '/includes/updater.php';
SCGC_Updater::init(__FILE__);

