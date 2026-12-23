<?php
defined('ABSPATH') || exit;

/**
 * Explicit testing update channel. Updates are opt-in through WordPress;
 * no GitHub credentials are required for this public repository.
 */
final class SCGC_Updater {
    private const REPO = 'trystratigem/Connect';
    private const BRANCH = 'testing';
    private const CACHE = 'scgc_testing_updates_v1';
    private const SLUG = 'stratigem-connect';
    private static $plugin;

    public static function init($file) {
        self::$plugin = plugin_basename($file);
        add_filter('update_plugins_github.com', [self::class, 'update'], 10, 4);
        add_filter('plugins_api', [self::class, 'information'], 10, 3);
        add_filter('upgrader_source_selection', [self::class, 'source'], 10, 4);
        add_action('admin_menu', [self::class, 'menu']);
        add_filter('plugin_action_links_' . self::$plugin, [self::class, 'links']);
        add_action('admin_post_scgc_check_updates', [self::class, 'check']);
    }

    public static function links($links) {
        if (current_user_can('update_plugins')) {
            $links[] = '<a href="' . esc_url(admin_url('admin.php?page=scgc-updates')) . '">Updates</a>';
        }
        return $links;
    }

    public static function menu() {
        add_submenu_page('scgc', 'Connect updates', 'Updates', 'update_plugins', 'scgc-updates', [self::class, 'page']);
    }

    private static function request($url, $limit) {
        $response = wp_safe_remote_get($url, [
            'timeout' => 8,
            'redirection' => 0,
            'limit_response_size' => $limit,
            'user-agent' => 'Stratigem-Connect-WordPress',
            'headers' => ['Accept' => 'application/vnd.github+json, text/plain, */*'],
        ]);
        if (is_wp_error($response)) return new WP_Error('scgc_connection', 'Could not reach GitHub. Check outbound HTTPS access and try again.');
        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) return new WP_Error('scgc_http', 'GitHub returned HTTP ' . (int) $code . '. Try again later.');
        return wp_remote_retrieve_body($response);
    }

    private static function header($contents, $name) {
        return preg_match('/^[\t \/\*#@]*' . preg_quote($name, '/') . ':[\t ]*([^\r\n]+)/mi', substr($contents, 0, 8192), $match)
            ? trim($match[1]) : '';
    }

    private static function remote() {
        // Resolve the branch once, then read and offer an immutable commit.
        // A later branch push cannot change the ZIP associated with this check.
        $ref = self::request('https://api.github.com/repos/' . self::REPO . '/git/ref/heads/' . self::BRANCH, 16384);
        if (is_wp_error($ref)) return $ref;
        $data = json_decode($ref, true);
        $sha = $data['object']['sha'] ?? '';
        if (!is_string($sha) || !preg_match('/^[a-f0-9]{40}$/D', $sha) || ($data['object']['type'] ?? '') !== 'commit') {
            return new WP_Error('scgc_ref', 'GitHub did not return a valid testing commit.');
        }
        $file = self::request('https://raw.githubusercontent.com/' . self::REPO . '/' . $sha . '/connect.php', 65536);
        if (is_wp_error($file)) return $file;
        $version = self::header($file, 'Version');
        $requires = self::header($file, 'Requires at least');
        $php = self::header($file, 'Requires PHP');
        if (!preg_match('/^\d+\.\d+\.\d+$/D', $version) ||
            !preg_match('/^\d+\.\d+(?:\.\d+)?$/D', $requires) ||
            !preg_match('/^\d+\.\d+(?:\.\d+)?$/D', $php) ||
            self::header($file, 'Update URI') !== 'https://github.com/' . self::REPO ||
            !str_starts_with(self::header($file, 'Plugin Name'), 'Connect')) {
            return new WP_Error('scgc_manifest', 'The testing commit does not contain valid Connect update metadata.');
        }
        return [
            'version' => $version,
            'requires' => $requires,
            'requires_php' => $php,
            'sha' => $sha,
            'checked' => time(),
        ];
    }

    private static function release() {
        $saved = get_site_transient(self::CACHE);
        if (is_array($saved) && isset($saved['checked'])) return $saved;
        $result = self::remote();
        if (is_wp_error($result)) {
            $result = ['error' => $result->get_error_message(), 'checked' => time()];
            set_site_transient(self::CACHE, $result, 5 * MINUTE_IN_SECONDS);
        } else {
            set_site_transient(self::CACHE, $result, 30 * MINUTE_IN_SECONDS);
        }
        return $result;
    }

    private static function compatible($release) {
        global $wp_version;
        return !empty($release['version']) &&
            version_compare($wp_version, $release['requires'], '>=') &&
            version_compare(PHP_VERSION, $release['requires_php'], '>=');
    }

    private static function package($sha) {
        return 'https://github.com/' . self::REPO . '/archive/' . $sha . '.zip';
    }

    public static function update($update, $plugin_data, $plugin_file, $locales) {
        if ($plugin_file !== self::$plugin) return $update;
        $release = self::release();
        if (!self::compatible($release)) return false;
        // An equal/older remote version must never replace the installed build.
        $newer = version_compare($release['version'], $plugin_data['Version'], '>');
        return [
            'id' => 'https://github.com/' . self::REPO,
            'slug' => self::SLUG,
            'version' => $newer ? $release['version'] : $plugin_data['Version'],
            'url' => 'https://github.com/' . self::REPO . '/tree/' . self::BRANCH,
            'package' => $newer ? self::package($release['sha']) : '',
            'requires' => $release['requires'],
            'requires_php' => $release['requires_php'],
        ];
    }

    public static function information($result, $action, $args) {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== self::SLUG) return $result;
        $release = self::release();
        if (empty($release['version'])) return new WP_Error('scgc_details', 'Connect update details are temporarily unavailable.');
        return (object) [
            'name' => 'Connect – Food Assistance Locator',
            'slug' => self::SLUG,
            'version' => $release['version'],
            'author' => 'Stratigem Creative Group',
            'homepage' => 'https://github.com/' . self::REPO,
            'requires' => $release['requires'],
            'requires_php' => $release['requires_php'],
            'download_link' => self::compatible($release) ? self::package($release['sha']) : '',
            'sections' => [
                'description' => 'Testing-channel builds of Connect, a partner agency and mobile food distribution locator.',
                'changelog' => '<p>See the <a href="https://github.com/trystratigem/Connect/commits/testing/">testing branch commit history</a> for changes. Test on staging before production deployment.</p>',
            ],
        ];
    }

    public static function source($source, $remote_source, $upgrader, $hook_extra) {
        // Use the existing plugin folder, not GitHub's commit-named ZIP folder.
        // Never rename another plugin or an unrelated manual upload.
        if (is_wp_error($source) || ($hook_extra['plugin'] ?? '') !== self::$plugin ||
            !($upgrader instanceof Plugin_Upgrader) ||
            (isset($hook_extra['action']) && $hook_extra['action'] !== 'update')) return $source;
        $folder = dirname(self::$plugin);
        $archive = basename(untrailingslashit($source));
        if ($folder === '.' || strpos($folder, '/') !== false) {
            return new WP_Error('scgc_folder', 'Connect must be installed in its own plugin directory before updating.');
        }
        global $wp_filesystem;
        $file = $wp_filesystem->get_contents(trailingslashit($source) . 'connect.php');
        if (!is_string($file) ||
            self::header($file, 'Update URI') !== 'https://github.com/' . self::REPO ||
            !version_compare(self::header($file, 'Version'), SCG_Connect::VERSION, '>') ||
            !$wp_filesystem->is_file(trailingslashit($source) . 'includes/updater.php') ||
            !$wp_filesystem->is_file(trailingslashit($source) . 'includes/import.php') ||
            !$wp_filesystem->is_file(trailingslashit($source) . 'assets/connect.js')) {
            return new WP_Error('scgc_package', 'The downloaded package is not a valid newer Connect build.');
        }
        if ($archive === $folder) return $source;
        $updates = get_site_transient('update_plugins');
        $expected = $updates->response[self::$plugin] ?? null;
        if (!preg_match('/^Connect-([a-f0-9]{40})$/Di', $archive, $match) ||
            !is_object($expected) ||
            ($expected->package ?? '') !== self::package(strtolower($match[1])) ||
            ($expected->new_version ?? '') !== self::header($file, 'Version')) {
            return new WP_Error('scgc_archive', 'The downloaded Connect archive does not match the update metadata. Check for updates again.');
        }
        $destination = trailingslashit($remote_source) . $folder;
        if ($wp_filesystem->exists($destination) || !$wp_filesystem->move(untrailingslashit($source), $destination, false)) {
            return new WP_Error('scgc_rename', 'Could not prepare the Connect update folder. The installed plugin has not been replaced.');
        }
        return trailingslashit($destination);
    }

    public static function check() {
        if (!current_user_can('update_plugins')) wp_die('You do not have permission to check for plugin updates.');
        check_admin_referer('scgc_check_updates');
        delete_site_transient(self::CACHE);
        delete_site_transient('update_plugins');
        wp_update_plugins();
        wp_safe_redirect(admin_url('admin.php?page=scgc-updates'));
        exit;
    }

    public static function page() {
        if (!current_user_can('update_plugins')) return;
        $release = self::release();
        echo '<div class="wrap"><h1>Connect updates</h1><p>Development builds are delivered from the GitHub testing branch. Use this channel on a staging site only.</p>';
        if (empty($release['error']) && self::compatible($release) && version_compare($release['version'], SCG_Connect::VERSION, '>')) {
            echo '<div class="notice notice-info inline"><p>A newer testing build is available. Check for updates, then install it from the Plugins screen.</p></div>';
        }
        echo '<table class="widefat striped" style="max-width:700px"><tbody>';
        printf('<tr><th>Installed version</th><td>%s</td></tr>', esc_html(SCG_Connect::VERSION));
        echo '<tr><th>Update channel</th><td><a href="https://github.com/trystratigem/Connect/tree/testing" target="_blank" rel="noopener noreferrer">GitHub / testing</a></td></tr>';
        if (!empty($release['error'])) printf('<tr><th>Connection</th><td>%s</td></tr>', esc_html($release['error']));
        else {
            printf('<tr><th>Available version</th><td>%s</td></tr>', esc_html($release['version']));
            $state = version_compare($release['version'], SCG_Connect::VERSION, '>') ? 'Update available' : 'Up to date';
            if (!self::compatible($release)) $state = 'Requires a newer WordPress or PHP version';
            printf('<tr><th>Status</th><td>%s</td></tr>', esc_html($state));
            printf('<tr><th>Commit</th><td><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></td></tr>', esc_url('https://github.com/' . self::REPO . '/commit/' . $release['sha']), esc_html(substr($release['sha'], 0, 7)));
        }
        printf('<tr><th>Last checked</th><td>%s</td></tr></tbody></table>', esc_html(wp_date('M j, Y · g:i a', $release['checked'])));
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="scgc_check_updates">';
        wp_nonce_field('scgc_check_updates');
        submit_button('Check for updates now', 'secondary');
        echo '</form><p><a class="button button-primary" href="' . esc_url(self_admin_url('plugins.php')) . '">Manage plugin updates</a></p>';
        echo '<p>Automatic updates remain off unless enabled through the WordPress Plugins screen or your hosting platform. Keep a backup before installing new development builds.</p></div>';
    }
}
