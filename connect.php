<?php
/**
 * Plugin Name: Connect – Food Assistance Locator
 * Description: Manage partner agencies and mobile food distributions using one shared location directory.
 * Version: 0.8.4
 * Update URI: https://github.com/trystratigem/Connect
 * Author: Stratigem Creative Group
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * License: GPL-2.0-or-later
 * Text Domain: scg-connect
 */
defined('ABSPATH') || exit;

final class SCG_Connect {
    const VERSION = '0.8.4';
    const LOCATION = 'scgc_location';
    const EVENT = 'scgc_distribution';
    const OPTION = 'scgc_maps';

    public static function init() {
        add_action('init', [self::class, 'types']);
        register_activation_hook(__FILE__, [self::class, 'finder_page']);
        // Active installations do not run the activation hook on update.
        add_action('admin_init', [self::class, 'finder_page']);
        add_action('admin_post_scgc_repair_finder', [self::class,'repair_finder']);
        add_action('add_meta_boxes', [self::class, 'boxes']);
        add_action('save_post_' . self::LOCATION, [self::class, 'save'], 10, 2);
        add_action('save_post_' . self::EVENT, [self::class, 'save'], 10, 2);
        // The custom workspace owns navigation; native record screens remain available for recovery.
        add_filter('manage_' . self::LOCATION . '_posts_columns', [self::class, 'location_columns']);
        add_action('manage_' . self::LOCATION . '_posts_custom_column', [self::class, 'location_column'], 10, 2);
        add_filter('manage_' . self::EVENT . '_posts_columns', [self::class, 'event_columns']);
        add_action('manage_' . self::EVENT . '_posts_custom_column', [self::class, 'event_column'], 10, 2);
        add_action('admin_init', [self::class, 'settings']);
        // Explicit layout tags are stable even if a workspace default changes.
        add_shortcode('connect', [self::class, 'shortcode']);
        add_shortcode('connect_market', static fn()=>self::shortcode(['view'=>'market']));
        foreach (['week','month'] as $period) {
            add_shortcode('connect_market_' . $period, static fn()=>self::shortcode(['view'=>'market','period'=>$period]));
        }
        foreach (self::VIEWS as $view=>$label) {
            if ($view !== 'both') add_shortcode('connect_' . $view, static fn()=>self::shortcode(['view'=>$view]));
            foreach (array_keys(self::FORMATS + self::LEGACY_FORMATS) as $format) {
                add_shortcode(self::tag($view,$format), static fn()=>self::shortcode(['view'=>$view,'format'=>$format]));
            }
        }
    }

    public static function finder_page() {
        if (!current_user_can('manage_options') || !current_user_can('publish_pages')) return;
        $saved = (int)get_option('scgc_finder_page_id',0);
        if ($saved && get_post_type($saved) === 'page') return;
        if (!add_option('scgc_creating_page', time(), '', false)) {
            if ((int) get_option('scgc_creating_page', 0) < time() - 300) delete_option('scgc_creating_page');
            return;
        }
        try {
            $tag = self::tag('both', 'top');
            $pages = get_posts([
                'post_type'=>'page', 'post_status'=>['publish','draft','private','pending','future','trash'],
                's'=>$tag, 'posts_per_page'=>-1, 'orderby'=>'ID', 'order'=>'ASC',
            ]);
            $fallback = 0;
            foreach ($pages as $page) {
                if (!has_shortcode($page->post_content, $tag)) continue;
                if (($page->post_status ?? 'publish') !== 'publish') {
                    if (!$fallback || $page->post_status !== 'trash') $fallback = $page->ID;
                    continue;
                }
                update_option('scgc_finder_page_id', $page->ID);
                return;
            }
            if ($fallback) {
                update_option('scgc_finder_page_id',$fallback);
                return;
            }
            $id = wp_insert_post([
                'post_type'=>'page', 'post_title'=>'Find Food', 'post_name'=>'find-food',
                'post_status'=>'publish', 'post_content'=>"<!-- wp:shortcode -->\n[$tag]\n<!-- /wp:shortcode -->",
                'comment_status'=>'closed', 'ping_status'=>'closed',
            ], true);
            if (!is_wp_error($id) && $id) update_option('scgc_finder_page_id', $id);
        } finally {
            delete_option('scgc_creating_page');
        }
    }

    public static function repair_finder() {
        if (!current_user_can('manage_options') || !current_user_can('publish_pages')) wp_die('Access denied.');
        check_admin_referer('scgc_repair_finder','scgc_repair_nonce');
        $id = (int)get_option('scgc_finder_page_id',0);
        $page = $id ? get_post($id) : null;
        if ($page && $page->post_type === 'page') {
            if (!current_user_can('edit_post',$id)) wp_die('You cannot edit this page.');
            if ($page->post_status === 'trash' && (!current_user_can('delete_post',$id) || !wp_untrash_post($id))) wp_die('Could not restore the finder.');
            $page = get_post($id);
            $tag = self::tag('both','top');
            $content = $page->post_content;
            if (!has_shortcode($content,$tag)) $content .= "\n<!-- wp:shortcode -->\n[$tag]\n<!-- /wp:shortcode -->";
            $result = wp_update_post(wp_slash(['ID'=>$id,'post_content'=>$content,'post_status'=>'publish']),true);
            if (is_wp_error($result)) wp_die(esc_html($result->get_error_message()));
        } else self::finder_page();
        wp_safe_redirect(admin_url('admin.php?page=scgc-settings'));
        exit;
    }

    private static function finder_links() {
        $id = (int)get_option('scgc_finder_page_id',0);
        $page = $id ? get_post($id) : null;
        if (!$page || ($page->post_type ?? '') !== 'page') $page = null;
        $tag = self::tag('both','top');
        $ready = $page && has_shortcode($page->post_content,$tag);
        echo '<section class="scga-panel"><h2>Default finder page</h2>';
        if ($page) {
            echo '<p>' . esc_html($page->post_title . ' · ' . $page->post_status) . ' · <code>[' . esc_html($tag) . ']</code></p>';
            if (!$ready) echo '<p>This page is missing the default shortcode. You can add it below or open the editor to review the page.</p>';
            if ($page->post_status !== 'trash') {
                printf('<a class="scga-button" href="%s">Edit page</a> ',esc_url(get_edit_post_link($id,'raw')));
            }
            if ($page->post_status === 'publish' && $ready) {
                printf('<a class="scga-button scga-primary" href="%s">View finder</a> <code>%s</code>',esc_url(get_permalink($id)),esc_html(get_permalink($id)));
            }
        } else echo '<p>The finder page is missing. Check that your account can publish pages.</p>';
        if ((!$ready || $page->post_status !== 'publish') && current_user_can('publish_pages')) {
            $label = !$page ? 'Create finder page' : ($page->post_status === 'trash' ? 'Restore and publish finder' : ($ready ? 'Publish finder page' : 'Append finder shortcode and publish'));
            echo '<button type="submit" class="scga-button scga-primary" form="scgc-finder-repair">' . esc_html($label) . '</button>';
        }
        echo '</section>';
    }

    public static function accent() {
        $value = get_option(self::OPTION,[])['accent'] ?? '';
        return is_string($value) && preg_match('/^#[a-f0-9]{6}$/iD',$value) ? $value : '#08654c';
    }

    public static function accent_style($admin=false) {
        $color = self::accent();
        $rgb = sscanf($color,'#%02x%02x%02x');
        $light = array_map(static fn($channel)=>($channel/255 <= .04045 ? $channel/3294.6 : (($channel/255+.055)/1.055)**2.4),$rgb);
        $ink = .2126*$light[0]+.7152*$light[1]+.0722*$light[2] > .179 ? '#000000' : '#ffffff';
        if ($admin) return ".scgc-admin{--scga-primary:$color;--accent-text:$ink}";
        return ".scgc-connect{--green:$color;--accent-text:$ink}";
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
            'scgc_address' => 'Public address', 'scgc_agency' => 'Partner agency',
        ], array_slice($columns, 2, null, true));
    }

    public static function location_column($column, $id) {
        if ($column === 'scgc_address') echo esc_html(self::public_address(self::meta($id, 'address')) ?: 'Not entered');
        if ($column === 'scgc_agency') echo esc_html(self::meta($id, 'inactive') === '1' ? 'Hidden' : (self::meta($id, 'agency') === '1' ? 'Yes' : 'No'));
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
        if ($column === 'scgc_schedule') echo esc_html($start ? wp_date('M j, Y · g:i A', $start) : 'Not scheduled');
        if ($column === 'scgc_visibility') {
            if (get_post_status($id) !== 'publish') echo 'Not published';
            elseif (!$start || !self::active($location)) echo 'Missing date or active location';
            elseif (self::expiry($start, $end) < time()) echo 'Past';
            else echo $start <= time() ? 'In progress' : 'Upcoming';
        }
    }

    public static function settings() {
        register_setting('scgc_settings', self::OPTION, ['type'=>'array', 'sanitize_callback'=>[self::class,'clean_options']]);
    }

    // Store only simple geometry. Never insert uploaded markup into the page.
    private static function marker_image($xml) {
        if (!class_exists('DOMDocument') || strlen($xml) > 32768 || str_contains($xml, '<!')) return '';
        $doc = new DOMDocument();
        if (!@$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype) return '';
        $svg = $doc->documentElement;
        if ($svg->tagName !== 'svg' || $svg->namespaceURI !== 'http://www.w3.org/2000/svg') return '';
        $shapes = 0;
        foreach ($doc->getElementsByTagName('*') as $node) {
            if (!in_array($node->tagName, ['svg','g','path','circle','ellipse','rect','polygon','polyline','line','title','desc'], true)) return '';
            if (!in_array($node->tagName, ['svg','g','title','desc'], true)) $shapes++;
            foreach ($node->attributes as $attr) {
                if (!in_array($attr->name, ['viewBox','width','height','x','y','x1','x2','y1','y2','cx','cy','r','rx','ry','d','points','transform','fill','fill-rule','stroke','stroke-width','stroke-linecap','stroke-linejoin','opacity','id','version'], true)
                    || preg_match('/url|[^a-z0-9.,#%()+ \t\r\n-]/i', $attr->value)) return '';
            }
        }
        return $shapes ? base64_encode($doc->saveXML($svg)) : '';
    }

    // The saved service names and distribution type records keep their original shape.
    private const ICON_PATHS = [
        'Basket'=>'M1 9h22l-3 12H4L1 9Zm5 3 1 6h2l-1-6H6Zm5 0v6h2v-6h-2Zm5 0-1 6h2l1-6h-2ZM4 8l5-7 2 1-4 6H4Zm13 0-4-6 2-1 5 7h-3Z',
        'Bag'=>'M4 6h4a4 4 0 0 1 8 0h4l2 16H2L4 6Zm6 0h4a2 2 0 0 0-4 0Zm-2 4a4 4 0 0 0 8 0h-2a2 2 0 0 1-4 0H8Z',
        'Truck'=>'M1 4h13v3h5l4 6v6h-2a3.5 3.5 0 0 1-7 0H9a3.5 3.5 0 0 1-7 0H1V4Zm15 5v4h4.5L18 9h-2ZM4 19a1.5 1.5 0 1 0 3 0 1.5 1.5 0 1 0-3 0Zm12 0a1.5 1.5 0 1 0 3 0 1.5 1.5 0 1 0-3 0Z',
        'Meal'=>'M1 11h22a11 11 0 0 1-8 10H9A11 11 0 0 1 1 11Zm5-2C8 6 3 5 6 1h2c-3 4 2 5 0 8H6Zm5 0c2-3-3-4 0-8h2c-3 4 2 5 0 8h-2Zm5 0c2-3-3-4 0-8h2c-3 4 2 5 0 8h-2Z',
        'House'=>'M1 11 12 1l11 10-2 2-2-2v11h-5v-8h-4v8H5V11l-2 2-2-2Z',
        'Heart'=>'M12 22 3 13C-4 5 6-2 12 5c6-7 16 0 9 8Z',
        'Box'=>'M2 6 12 1l10 5-10 5L2 6Zm0 2 9 5v10l-9-5V8Zm11 5 9-5v10l-9 5V13Z',
        'Pin'=>'M12 23S3 14 3 10a9 9 0 1 1 18 0c0 5-9 13-9 13Zm0-17a4 4 0 1 0 0 8 4 4 0 1 0 0-8Z',
        'Star'=>'M12 1 15 8l8 1-6 6 2 8-7-4-7 4 2-8-6-6 8-1Z',
    ];

    private static function symbol_data($item) {
        $shape = $item['shape'] ?? 'dot';
        if (isset(self::ICON_PATHS[$shape])) {
            return base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill-rule="evenodd" d="' . self::ICON_PATHS[$shape] . '"/></svg>');
        }
        return $shape === 'svg' ? ($item['image'] ?? '') : '';
    }

    private static function symbols($key) {
        $saved = get_option(self::OPTION,[]);
        if (isset($saved['symbols'])) return $saved['symbols'][$key] ?? [];
        // An existing site may have chosen a single SVG before per-service icons existed.
        if (($saved['marker_shape'] ?? '') !== 'svg' || empty($saved['marker_svg'])) return [];
        $names = $key === 'types' ? array_column(self::distribution_types(),'name') : self::choices('services');
        return array_fill_keys($names,['shape'=>'svg','image'=>$saved['marker_svg']]);
    }

    private static function symbol_field($key,$index,$name) {
        $item = self::symbols($key)[$name] ?? [];
        $shape = $item['shape'] ?? 'dot';
        $image = $item['image'] ?? '';
        $prefix = self::OPTION . '[marker_rows][' . $key . '][' . $index . ']';
        echo '<div class="scga-symbol" data-symbol>';
        printf('<span class="scga-symbol-preview" aria-hidden="true"></span><label>Icon<select name="%s[shape]" data-symbol-select>',esc_attr($prefix));
        foreach (['dot'=>'Dot'] + array_combine(array_keys(self::ICON_PATHS),array_keys(self::ICON_PATHS)) + ['svg'=>'Custom SVG'] as $value=>$label) {
            $svg = self::symbol_data(['shape'=>$value,'image'=>$image]);
            printf('<option value="%s" data-image="%s"%s>%s</option>',esc_attr($value),esc_attr($svg),$value === $shape ? ' selected':'',esc_html($label));
        }
        echo '</select></label>';
        printf('<input type="hidden" name="%s[image]" value="%s">',esc_attr($prefix),esc_attr($image));
        printf('<label data-symbol-upload%s>%s<input type="file" accept=".svg,image/svg+xml" name="scgc_symbols[%s][%s]"></label>', $shape === 'svg'?'':' hidden',$image?'Replace saved SVG':'Upload SVG',esc_attr($key),esc_attr($index));
        echo '</div>';
    }

    private static function symbol_options($input,$key,$index,$name) {
        $row = $input['marker_rows'][$key][$index] ?? $input['symbols'][$key][$name] ?? [];
        if (!is_array($row)) return [];
        $shape = $row['shape'] ?? 'dot';
        if (!is_string($shape) || (!isset(self::ICON_PATHS[$shape]) && $shape !== 'svg')) return [];
        if ($shape !== 'svg') return ['shape'=>$shape];
        $encoded = $row['image'] ?? '';
        $image = is_string($encoded) && $encoded !== '' ? self::marker_image(base64_decode($encoded,true) ?: '') : '';
        $files = $_FILES['scgc_symbols'] ?? [];
        $error = $files['error'][$key][$index] ?? UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_NO_FILE && isset($input['marker_rows'])) {
            $path = $files['tmp_name'][$key][$index] ?? '';
            $valid = $error === UPLOAD_ERR_OK && is_string($path) && is_uploaded_file($path) && filesize($path) <= 32768;
            $svg = $valid ? self::marker_image(file_get_contents($path) ?: '') : '';
            if ($svg) $image = $svg;
            else add_settings_error(self::OPTION,'symbol_'.$key.'_'.$index,'Choose a plain SVG up to 32 KB for ' . esc_html($name) . '. Remove styles, scripts and embedded images.');
        } elseif (!$image) {
            add_settings_error(self::OPTION,'missing_'.$key.'_'.$index,'Upload an SVG for ' . esc_html($name) . ' or choose a built-in icon.');
        }
        return $image ? ['shape'=>'svg','image'=>$image] : [];
    }

    public static function clean_options($input) {
        $token = is_string($input['mapbox'] ?? null) ? trim($input['mapbox']) : '';
        if ($token !== '' && !str_starts_with($token, 'pk.')) {
            add_settings_error(self::OPTION, 'token', 'Enter a public Mapbox token beginning with pk.');
            $token = get_option(self::OPTION, [])['mapbox'] ?? '';
        }
        $options = ['mapbox'=>sanitize_text_field($token), 'types'=>[]];
        $options['groups'] = SCGC_Market::clean($input['groups'] ?? []);
        $color = $input['marker_color'] ?? '';
        $accent = $input['accent'] ?? self::accent();
        $options['accent'] = is_string($accent) && preg_match('/^#[0-9a-f]{6}$/iD',$accent) ? $accent : self::accent();
        $options['marker_color'] = is_string($color) && preg_match('/^#[a-f0-9]{6}$/iD', $color) ? $color : '#137261';
        $options['single_color'] = !empty($input['single_color']);
        $options['symbols'] = [];
        foreach (self::VIEWS as $view=>$label) {
            $options['formats'][$view] = self::layout($input['formats'][$view] ?? '');
        }
        foreach (['services','eligibility'] as $key) {
            $list = $input[$key] ?? [];
            if (is_string($list)) $list = explode("\n", $list);
            $labels = array_map('sanitize_text_field', array_filter((array) $list, 'is_string'));
            if ($key === 'services') {
                foreach ($labels as $index=>$name) {
                    if ($name === '') continue;
                    $symbol = self::symbol_options($input,$key,$index,$name);
                    if ($symbol) $options['symbols'][$key][$name] = $symbol;
                }
            }
            $options[$key] = implode("\n", array_unique(array_filter($labels,'strlen')));
        }
        foreach ((array) ($input['types'] ?? []) as $index=>$row) {
            if (!is_array($row)) continue;
            $name = sanitize_text_field($row['name'] ?? '');
            if ($name === '') continue;
            $symbol = self::symbol_options($input,'types',$index,$name);
            if ($symbol) $options['symbols']['types'][$name] = $symbol;
            $options['types'][strtolower($name)] = ['name'=>$name, 'description'=>sanitize_textarea_field($row['description'] ?? '')];
        }
        $options['types'] = array_values($options['types']);
        return $options;
    }

    public static function distribution_types() {
        $settings = get_option(self::OPTION, []);
        return $settings['types'] ?? [
            ['name'=>'Drive-Thru', 'description'=>'Stay in your vehicle while volunteers load groceries.'],
            ['name'=>'Walk-Up', 'description'=>'Pick up groceries on foot. Bring bags or a cart if you have one.'],
            ['name'=>'Mobile distribution', 'description'=>'Food is available at a scheduled neighborhood stop.'],
        ];
    }

    public static function type_select($current) {
        $types = self::distribution_types();
        if ($current !== '' && !in_array($current, array_column($types,'name'), true)) {
            $types[] = ['name'=>$current, 'description'=>''];
        }
        echo '<label class="scga-field"><span>Distribution type</span><select name="scgc[type]" id="scgc-type"><option value="">Choose a type</option>';
        foreach ($types as $row) {
            printf('<option value="%s" data-description="%s"%s>%s</option>', esc_attr($row['name']), esc_attr($row['description']), selected($current,$row['name'],false), esc_html($row['name']));
        }
        echo '</select><small id="scga-type-description"></small></label>';
    }

    public static function choices($key) {
        $defaults = ['services'=>"Food pantry\nHot meals\nHome delivery", 'eligibility'=>"Open to everyone\nPhoto ID required\nProof of residence required\nSeniors only"];
        $settings = get_option(self::OPTION, []);
        return array_unique(array_filter(array_map('trim', explode("\n", $settings[$key] ?? $defaults[$key]))));
    }

    private static function option_row($key, $index, $name, $description = '') {
        $is_type = $key === 'types';
        $prefix = self::OPTION . '[' . $key . '][' . $index . ']';
        echo '<div class="scga-option-row"><span class="dashicons dashicons-tag" aria-hidden="true"></span><div>';
        printf('<input type="text" aria-label="%s" placeholder="%s" name="%s" value="%s">', esc_attr($is_type ? 'Distribution type' : 'Option name'), $is_type ? 'Type name' : 'Option name', esc_attr($prefix . ($is_type ? '[name]' : '')), esc_attr($name));
        if ($is_type) printf('<textarea rows="2" aria-label="Public description" placeholder="What should visitors know?" name="%s[description]">%s</textarea>', esc_attr($prefix), esc_textarea($description));
        if (in_array($key,['services','types'],true)) self::symbol_field($key,$index,$name);
        echo '</div><button type="button" class="scga-button" data-remove>Remove</button></div>';
    }

    private const VIEWS = ['agencies'=>'Partner agencies', 'distributions'=>'Mobile distributions', 'both'=>'Unified finder'];
    private const FORMATS = [
        'list'=>'List only',
        'stacked'=>'Filters, map, then list',
        'sidebar'=>'Filters and list beside map',
        'top'=>'Top filters, list beside map',
    ];

    // Keep pages built with the original map and split shortcodes working.
    private const LEGACY_FORMATS = ['map'=>'stacked','split'=>'sidebar'];

    private static function layout($format, $fallback='stacked') {
        if (!is_string($format)) return $fallback;
        $format = self::LEGACY_FORMATS[$format] ?? $format;
        return isset(self::FORMATS[$format]) ? $format : $fallback;
    }

    private static function tag($view, $format) {
        return 'connect_' . ($view === 'both' ? 'unified' : $view) . '_' . $format;
    }

    private static function shortcode_settings() {
        self::finder_links();
        $defaults = get_option(self::OPTION, [])['formats'] ?? [];
        echo '<section class="scga-panel scga-formats"><h2>Finder layouts and shortcodes</h2>';
        echo '<p>Choose a default for each finder or copy a fixed shortcode. All three map layouts include the results list. On small screens, filters appear first, followed by the map and results.</p>';
        foreach (['both','agencies','distributions'] as $view) {
            $heading = self::VIEWS[$view];
            $legacy = $view === 'both' ? 'connect' : 'connect_' . $view;
            echo '<details class="scga-finder-group"' . ($view === 'both' ? ' open' : '') . '><summary>' . esc_html($heading) . '</summary>';
            printf('<label>Default for <code>[%s]</code> <select name="%s[formats][%s]">', esc_html($legacy), self::OPTION, esc_attr($view));
            foreach (self::FORMATS as $format=>$title) {
                printf('<option value="%s"%s>%s</option>',esc_attr($format),selected(self::layout($defaults[$view] ?? ''),$format,false),esc_html($title));
            }
            echo '</select></label><div class="scga-format-grid">';
            foreach (self::FORMATS as $format=>$title) {
                $code = '[' . self::tag($view,$format) . ']';
                echo '<div class="scga-format-card"><div aria-hidden="true" class="scga-demo scga-demo-' . esc_attr($format) . '"><i></i><i></i><i></i></div>';
                printf('<strong>%s</strong><code>%s</code><button type="button" class="scga-button scga-copy" data-copy="%s" aria-label="%s">Copy</button></div>',esc_html($title),esc_html($code),esc_attr($code),esc_attr('Copy '.$heading.' '.$title.' shortcode'));
            }
            echo '</div></details>';
        }
        echo '<details class="scga-finder-group"><summary>Market Fresh on the Move</summary>';
        echo '<p>Choose the opening view. Visitors can switch between week and month. The calendar is map-free.</p>';
        foreach (['week'=>'Weekly schedule','month'=>'Monthly calendar'] as $period=>$label) {
            $code = '[connect_market_' . $period . ']';
            printf('<div class="scga-code"><span>%s</span><div><code>%s</code><button type="button" class="scga-button scga-copy" data-copy="%s" aria-label="Copy %s">Copy</button></div></div>',esc_html($label),esc_html($code),esc_attr($code),esc_attr($label));
        }
        echo '</details>';
        echo '</section>';
    }

    public static function settings_page() {
        if (!current_user_can('manage_options')) return;
        $settings = get_option(self::OPTION, []);
        $tabs = [
            'layouts'=>'Finder layouts',
            'types'=>'Distribution types',
            'agencies'=>'Agency options',
            'groups'=>'Taxonomies',
            'maps'=>'Mapbox',
        ];
        echo '<div class="wrap"><h1>Connect settings</h1>';
        if (function_exists('settings_errors')) settings_errors(self::OPTION);
        if (isset($_GET['settings-updated']) && !get_settings_errors(self::OPTION)) echo '<p class="scga-notice" role="status">Settings saved.</p>';
        echo '<form id="scgc-finder-repair" action="' . esc_url(admin_url('admin-post.php')) . '" method="post"><input type="hidden" name="action" value="scgc_repair_finder">';
        wp_nonce_field('scgc_repair_finder','scgc_repair_nonce',false);
        echo '</form>';
        echo '<form action="options.php" enctype="multipart/form-data" method="post" class="scga-settings">';
        settings_fields('scgc_settings');
        echo '<div class="scga-pref-tabs" role="tablist" aria-label="Connect settings" hidden>';
        foreach ($tabs as $key=>$title) {
            printf('<button type="button" role="tab" id="scga-tab-%1$s" aria-controls="scga-pref-%1$s" aria-selected="%2$s">%3$s</button>', esc_attr($key), $key === 'layouts' ? 'true' : 'false', esc_html($title));
        }
        echo '</div>';
        foreach ($tabs as $key=>$title) {
            printf('<div id="scga-pref-%1$s" class="scga-pref-panel" role="tabpanel" aria-labelledby="scga-tab-%1$s" tabindex="0">',esc_attr($key));
            if ($key === 'layouts') {
                printf('<section class="scga-panel"><h2>Connect appearance</h2><label class="scga-field"><span>Universal accent color</span><input type="color" name="%s[accent]" value="%s"></label><p>Applies to Connect buttons, active fields and the current stop. Map marker colors are set separately.</p></section>',self::OPTION,esc_attr(self::accent()));
                self::shortcode_settings();
            } elseif ($key === 'groups') {
                SCGC_Market::settings($settings['groups'] ?? []);
            } elseif ($key === 'types') {
                self::options_panel('types','Distribution types');
            } elseif ($key === 'agencies') {
                self::options_panel('services','Agency services');
                self::options_panel('eligibility','Eligibility requirements');
            } else {
                echo '<section class="scga-panel"><h2>Map markers</h2>';
                $color = $settings['marker_color'] ?? '#137261';
                echo '<p>Pick individual icons in Agency options and Distribution types. Uploading an icon in one row affects only that row. Color settings here apply across the finder.</p>';
                printf('<label class="scga-check"><input type="checkbox" name="%s[single_color]" value="1"%s> Use one color for all locations</label>', self::OPTION, empty($settings['single_color']) ? '' : ' checked');
                printf('<label class="scga-field">Marker color<input type="color" name="%s[marker_color]" value="%s"></label></section>', self::OPTION, esc_attr($color));
                echo '<section class="scga-panel"><h2>Mapbox</h2>';
                printf('<label class="scga-field"><span>Public access token</span><input type="text" name="%s[mapbox]" value="%s" placeholder="pk.…"></label>', self::OPTION, esc_attr($settings['mapbox'] ?? ''));
                echo '<p>Use a public Mapbox token restricted to this website. Without a token, the searchable list and directions still work.</p>';
                echo '<p>Staff can enter an address or reuse a saved one. Mapbox locates published addresses when the finder loads.</p></section>';
            }
            echo '</div>';
        }
        submit_button('Save all settings');
        echo '</form></div>';
    }

    private static function options_panel($key,$title) {
        $items = $key === 'types' ? self::distribution_types() : array_map(static fn($name)=>['name'=>$name], self::choices($key));
        echo '<section class="scga-panel" data-options><h2>' . esc_html($title) . '</h2>';
        if ($key === 'types') echo '<p>Visitors can tap the information icon for details. The Mobile distribution label and description appear together in its tooltip.</p>';
        if (in_array($key,['types','services'],true)) echo '<p>Choose an icon for each row. Custom SVGs must be simple shapes under 32 KB. Icons use the marker color and appear on the map, cards and filters.</p>';
        foreach (array_values($items) as $i=>$row) self::option_row($key,$i,$row['name'],$row['description'] ?? '');
        echo '<template>';
        self::option_row($key,'__row__','');
        echo '</template><button type="button" class="scga-button" data-add>+ Add ' . esc_html(['types'=>'type','services'=>'service','eligibility'=>'requirement'][$key]) . '</button></section>';
    }

    public static function address_description($value,$prefix='scgc',$event=false) {
        $value = trim((string)$value);
        $key = $prefix ? $prefix . '[display_address]' : 'display_address';
        $toggle = $prefix ? $prefix . '[custom_address]' : 'custom_address';
        echo '<div class="scga-address-description">';
        printf('<label class="scga-check"><input type="checkbox" name="%s" value="1" data-public-toggle%s> Use a different address description on the finder</label>',esc_attr($toggle),$value !== '' ? ' checked':'');
        printf('<label class="scga-field" data-public-field><span>Address shown to visitors</span><input type="text" name="%s" value="%s" placeholder="Corner of Main St and 3rd Ave, next to the library"><small class="scga-hint">%s</small></label>',esc_attr($key),esc_attr($value),esc_html($event ? 'This distribution only. Leave blank to use the saved location’s display address. Directions use its street address.' : 'Only this text appears as the address. Maps, ZIP searches and directions use the street address above.'));
        echo '</div>';
    }

    public static function public_address($address) {
        // Keep the complete stored address for routing and ZIP searches.
        $value = preg_replace('/\s+/u',' ',trim($address));
        $value = preg_replace('/,?\s+(?:USA|United States(?: of America)?)\.?$/i','',$value);
        $value = preg_replace('/[ ,]+\d{5}(?:-\d{4})?$/','',$value);
        $value = preg_replace('/[ ,]+(?:Florida|FL)\.?$/i',', FL',$value);
        $value = preg_replace('/\s*,\s*/',', ',$value);
        // Some imported addresses omit the comma between the street and city.
        $value = preg_replace('/^([^,]+?)\s+((?:Fort Pierce|Port St\.? Lucie|Stuart|Vero Beach|Sebastian|Fellsmere|Okeechobee|Hobe Sound|Indiantown|Jensen Beach|Palm City|Port Salerno|St\.? Lucie West)), FL$/i', '$1, $2, FL', $value);
        $value = preg_replace('/\b(St|Ft)\.\s+/i', '$1 ', $value);
        if (strtoupper($value) === $value || strtolower($value) === $value) $value = ucwords(strtolower($value));
        $value = preg_replace_callback('/\b([0-9]+)(st|nd|rd|th)\b/i', static fn($m)=>strtolower($m[0]), $value);
        $value = preg_replace_callback('/\b(fl|ne|nw|se|sw|us|sr|cr)\b/i', static fn($m)=>strtoupper($m[0]), $value);
        return preg_replace_callback('/\b(road|rd|avenue|ave|street|st|drive|dr|boulevard|blvd|lane|ln|highway|hwy|court|ct|parkway|pkwy|circle|cir|place|pl)\.?(?=,|$)/i', static function ($match) {
            $word = strtolower(rtrim($match[0], '.'));
            $short = ['road'=>'rd','avenue'=>'ave','street'=>'st','drive'=>'dr','boulevard'=>'blvd','lane'=>'ln','highway'=>'hwy','court'=>'ct','parkway'=>'pkwy','circle'=>'cir','place'=>'pl'];
            return ucfirst($short[$word] ?? $word);
        }, $value);
    }

    public static function display_hours($hours) {
        // Only transform recognizable clock times. Keep day rules and exceptions intact.
        $hours = preg_replace('/\bnoon\b/i','12:00 PM',$hours);
        $hours = preg_replace('/\bmidnight\b/i','12:00 AM',$hours);
        $hours = preg_replace_callback('/\b(1[0-2]|[1-9])(:[0-5][0-9])?\s*[-–—]\s*(1[0-2]|[1-9])(:[0-5][0-9])?\s*([ap]m)\b/i', static function ($m) {
            if ((int)$m[1] >= (int)$m[3] || $m[3] === '12') return $m[0];
            return $m[1].$m[2].' '.$m[5].' – '.$m[3].$m[4].' '.$m[5];
        }, $hours);
        $value = preg_replace_callback('/(?<![\d:])(\d{1,2})(?::([0-5]\d))?\s*([ap])\.?m\.?(?!\w)|(?<![\d:])([01]?\d|2[0-3]):([0-5]\d)(?![\d:])/i', static function ($m) {
            if (!empty($m[3])) {
                if ((int)$m[1] > 12 || !$m[1]) return $m[0];
                return (int)$m[1] . ':' . ($m[2] ?: '00') . ' ' . strtoupper($m[3]) . 'M';
            }
            $hour = (int)$m[4];
            return ($hour % 12 ?: 12) . ':' . $m[5] . ($hour < 12 ? ' AM' : ' PM');
        }, $hours);
        return preg_replace('/(AM|PM)\s*(?:-|–|—|to)\s*(?=\d)/i', '$1 – ', $value);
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
        self::input($post, 'address', 'Street address for maps and directions');
        self::address_description(self::meta($post->ID,'display_address'));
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
        self::address_description(self::meta($post->ID,'display_address'),'scgc',true);
        foreach (['start' => 'Start date and time', 'end' => 'End date and time (optional)'] as $key => $label) {
            $timestamp = (int) self::meta($post->ID, $key);
            self::input($post, $key, $label, 'datetime-local', $timestamp ? wp_date('Y-m-d\TH:i', $timestamp) : '');
        }
        echo '<p class="description">Times use the WordPress site timezone. Without an end time, distributions remain visible through the scheduled day.</p>';
        self::type_select(self::meta($post->ID,'type'));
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
        if (array_key_exists('display_address',$data) || isset($data['custom_address'])) {
            $fields['display_address'] = $get('custom_address') === '1' ? sanitize_text_field($get('display_address')) : '';
        }
        if ($type === self::LOCATION) {
            foreach (['address', 'phone'] as $key) $fields[$key] = sanitize_text_field($get($key));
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

    public static function assets($with_map = true) {
        wp_enqueue_style('scgc', plugins_url('assets/connect.css', __FILE__), [], self::VERSION);
        wp_add_inline_style('scgc',self::accent_style());
        $token = get_option(self::OPTION, [])['mapbox'] ?? '';
        if ($with_map && $token && !is_admin()) {
            wp_enqueue_style('scgc-mapbox', 'https://api.mapbox.com/mapbox-gl-js/v3.37.0/mapbox-gl.css', [], '3.37.0');
            wp_enqueue_script('scgc-mapbox', 'https://api.mapbox.com/mapbox-gl-js/v3.37.0/mapbox-gl.js', [], '3.37.0', true);
        }
        wp_enqueue_script('scgc', plugins_url('assets/connect.js', __FILE__), [], self::VERSION, true);
        $settings = get_option(self::OPTION, []);
        wp_localize_script('scgc', 'SCGC_CONFIG', [
            'mapbox'=>$token,
            'color'=>empty($settings['single_color']) ? '' : $settings['marker_color'],
        ]);
    }

    public static function active($id) {
        return get_post_type($id) === self::LOCATION && get_post_status($id) === 'publish' && self::meta($id, 'inactive') !== '1';
    }

    private static function line($value, $class = '') {
        if ($value !== '') echo '<p class="' . esc_attr($class) . '">' . nl2br(esc_html($value)) . '</p>';
    }

    private static function distribution_info($name, $description) {
        if ($name === '') return;
        $mobile = strcasecmp(trim($name),'Mobile distribution') === 0;
        $text = trim($description);
        if ($mobile) $text = $name . ($text !== '' ? ': ' . $text : '');
        if (!$mobile) echo '<p class="scgc-type">' . esc_html($name);
        if ($text !== '') {
            printf(' <button type="button" class="scgc-info" data-help="%s" aria-label="%s" aria-expanded="false"><span aria-hidden="true">i</span></button>', esc_attr($text), esc_attr('About ' . $name));
        }
        if (!$mobile) echo '</p>';
    }

    private static function card($location, $event = null, $can_map = true) {
        $id = $location->ID;
        $address = self::meta($id, 'address');
        $place = self::meta($id, 'place_id');
        $display = $event ? trim((string)self::meta($event->ID,'display_address')) : '';
        if ($display === '') $display = trim((string)self::meta($id,'display_address'));
        if ($display === '') $display = self::public_address($address);
        if ($address) $place = '';
        $title = $event && trim($event->post_title) !== '' ? $event->post_title : $location->post_title;
        $query = $address ?: $location->post_title;
        $url = 'https://www.google.com/maps/dir/?' . http_build_query(array_filter(['api' => 1, 'destination' => $query, 'destination_place_id' => $place]));
        $category = $event ? 'event' : 'pantry';
        $services = self::meta($id,'services');
        if (!$event && preg_match('/hot meal|soup kitchen|prepared meal/i', $services)) $category = 'meal';
        if (!$event && preg_match('/delivery/i', $services)) $category = 'delivery';
        $groups = SCGC_Market::record_terms($id);
        if ($event) {
            foreach (SCGC_Market::record_terms($event->ID) as $key=>$terms) {
                if ($terms) $groups[$key] = $terms;
            }
        }
        $attributes = '';
        if ($event) {
            $begin = (int) self::meta($event->ID,'start');
            $finish = self::expiry($begin, (int) self::meta($event->ID,'end'));
            $attributes = sprintf(' data-start="%d" data-end="%d" data-until="%s"', $begin,$finish,esc_attr(wp_date('Y-m-d',$finish)));
        }
        echo '<article class="scgc-card" data-groups="' . esc_attr(json_encode($groups)) . '" data-category="' . esc_attr($category) . '"' . $attributes . ' data-services="' . esc_attr($event ? '' : $services) . '" data-address="' . esc_attr($address) . '"' . ($event ? ' data-date="' . esc_attr(wp_date('Y-m-d', (int) self::meta($event->ID, 'start'))) . '" data-type="' . esc_attr(self::meta($event->ID, 'type')) . '"' : '') . '><h3>' . esc_html($title) . '</h3>';
        if ($event) {
            $start = (int) self::meta($event->ID, 'start');
            $end = (int) self::meta($event->ID, 'end');
            self::line(wp_date('D, M j, Y · g:i A', $start) . ($end ? ' – ' . wp_date(wp_date('Y-m-d', $start) === wp_date('Y-m-d', $end) ? 'g:i A' : 'M j, g:i A', $end) : ''), 'scgc-date');
            $type = self::meta($event->ID, 'type');
            $description = '';
            foreach (self::distribution_types() as $row) {
                if (strcasecmp($row['name'], $type) === 0) {
                    $description = $row['description'] ?? '';
                    break;
                }
            }
            $mobile = strcasecmp(trim($type),'Mobile distribution') === 0;
            if ($mobile) {
                self::distribution_info($type,$description);
            }
            $site = trim($location->post_title);
            $clean = static fn($text) => preg_replace('/\s+/u', ' ', trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ($site !== '' && strcasecmp($clean($site),$clean($title)) !== 0) self::line($site);
            if (!$mobile) {
                self::distribution_info($type,$description);
            }
        }
        if ($display || $place || $address) {
            printf('<a class="scgc-address" href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url($url), esc_html($display ?: 'Open location in Google Maps'));
        }
        if ($event) {
            self::line(self::meta($event->ID, 'notes'));
            if (self::meta($event->ID, 'required') === '1') self::line('Pre-registration required', 'scgc-date');
            $reg = self::meta($event->ID, 'registration');
            if ($reg) echo '<p><a href="' . esc_url($reg) . '">Register</a></p>';
        } else {
            self::line(self::display_hours(self::meta($id, 'hours')), 'scgc-hours');

            $eligibility = self::meta($id, 'eligibility');
            if ($eligibility) self::line('Eligibility: ' . $eligibility);
        }
        echo '<p class="scgc-distance" hidden></p>';
        echo '<div class="scgc-card-footer"><div class="scgc-contact">';
        if ($event && ($place || $address)) {
            echo '<a class="scgc-directions" href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">Get directions</a>';
        } elseif (!$event) {
            self::line($services, 'scgc-services');
            self::line(self::meta($id, 'phone'));
        }
        echo '</div>';
        if ($can_map && $address) echo '<button type="button" class="scgc-show-map" hidden>Show on map</button>';
        echo '</div>';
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

    private static function filters($view) {
        $agencies = $view === 'agencies';
        $choices = $agencies ? self::choices('services') : array_column(self::distribution_types(),'name');
        echo '<div class="scgc-toolbar">';
        echo '<div class="scgc-search-pair"><label>ZIP code<input type="search" class="scgc-zip" inputmode="numeric" maxlength="5" placeholder="Enter ZIP"></label>';
        printf('<label>%s<input type="search" class="scgc-search" placeholder="Name or city"></label></div>', $agencies ? 'Agency name or city' : 'Site name or city');
        echo '<div class="scgc-actions"><button type="button" class="scgc-near" aria-pressed="false" hidden><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>Near me</button><button type="button" class="scgc-refine" aria-expanded="false"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 7h4m4 0h10M3 17h10m4 0h4"/><circle cx="9" cy="7" r="2"/><circle cx="15" cy="17" r="2"/></svg>Filters</button></div>';
        echo '<div class="scgc-options"><fieldset><legend>Choose a day</legend><div class="scgc-days">';
        foreach (['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'] as $index=>$name) {
            printf('<label><input type="checkbox" data-day="%d">%s</label>', ($index+1)%7, $name);
        }
        echo '</div></fieldset>';
        echo '<fieldset><legend>' . ($agencies ? 'Services' : 'Distribution types') . '</legend><div class="scgc-choices">';
        $symbols = self::symbols($agencies ? 'services' : 'types');
        foreach ($choices as $index=>$choice) {
            $image = self::symbol_data($symbols[$choice] ?? []);
            printf('<label><input type="checkbox" data-choice="%d" value="%s"%s><i aria-hidden="true"></i>%s</label>', $index,esc_attr($choice),$image ? ' data-icon="' . esc_attr($image) . '"' : '',esc_html($choice));
        }
        echo '</div></fieldset>';
        SCGC_Market::filters();
        if (!$agencies) echo '<label class="scgc-date-filter">Starting on<input type="date" class="scgc-from"></label>';
        echo '</div></div>';
    }

    private static function map_column() {
        echo '<div class="scgc-map-column"><div class="scgc-map" aria-label="Food assistance map"></div>';
        echo '<p class="scgc-map-status" role="status"></p></div>';
    }

    private static function panel($view, $format, $period='week') {
        printf('<section class="scgc-panel" data-view="%s">',esc_attr($view));
        if ($view === 'market') {
            SCGC_Market::calendar($period);
            echo '</section>';
            return;
        }
        if ($format !== 'sidebar') self::filters($view);
        if ($format === 'stacked') self::map_column();

        echo '<div class="scgc-layout"><div class="scgc-sidebar">';
        if ($format === 'sidebar') self::filters($view);
        echo '<div class="scgc-results">';
        echo '<div class="scgc-meta"><span class="scgc-result-count" role="status"></span><button type="button" class="scgc-reset" hidden>Reset</button></div><div class="scgc-list" tabindex="0" role="region" aria-label="Matching locations">';
        $count = 0;
        if ($view === 'agencies') {
            $locations = get_posts(['post_type' => self::LOCATION, 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC', 'meta_key' => '_scgc_agency', 'meta_value' => '1']);
            foreach ($locations as $location) if (self::active($location->ID)) {
                self::card($location, null, $format !== 'list'); $count++;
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
                self::card(get_post($location), $event, $format !== 'list'); $count++;
            }
        }
        if (!$count) echo '<p class="scgc-scheduling">' . ($view === 'agencies' ? 'No partner agencies are currently listed.' : 'We’re working on scheduling upcoming distributions. Please check back soon.') . '</p>';
        echo '<p class="scgc-no-results" hidden>No matches. Try another ZIP or clear the filters.</p></div></div>';
        echo '</div>';
        if ($format === 'sidebar' || $format === 'top') self::map_column();
        echo '</div></section>';
    }

    public static function shortcode($atts = []) {
        $atts = shortcode_atts(['view' => 'both','format'=>'','period'=>'week'], $atts, 'connect');
        $view = in_array($atts['view'], ['agencies', 'distributions','market'], true) ? $atts['view'] : 'both';
        $default = self::layout(get_option(self::OPTION, [])['formats'][$view] ?? '');
        $format = self::layout($atts['format'], $default);
        self::assets($view !== 'market' && $format !== 'list');
        ob_start();
        $title = $view === 'market' ? 'Market Fresh on the Move' : 'Find food near you';
        printf('<div class="scgc-connect" data-format="%s"><div class="scgc-top"><h2>%s</h2>',esc_attr($format),esc_html($title));
        if ($view === 'both') {
            echo '<div class="scgc-switch" aria-label="Food assistance"><button type="button" data-view="agencies" aria-pressed="true">Partner agencies</button><button type="button" data-view="distributions" aria-pressed="false">Mobile distributions</button><button type="button" data-view="market" aria-pressed="false">Market Fresh on the Move</button></div>';
        }
        echo '</div>';
        if ($view === 'both') {
            self::panel('agencies',$format);
            self::panel('distributions',$format);
            self::panel('market',$format);
        } else self::panel($view,$format,$atts['period'] === 'month' ? 'month' : 'week');
        echo '</div>';
        return ob_get_clean();
    }
}
require_once __DIR__ . '/includes/market.php';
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

