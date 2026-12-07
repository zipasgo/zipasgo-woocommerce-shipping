<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Plugin updates from GitHub releases.
 *
 * The plugin header's "Update URI" names a public GitHub repository
 * (https://github.com/{owner}/{repo}). For such plugins WordPress 5.8+ asks the
 * update_plugins_github.com filter whether an update exists. The answer comes from the
 * repository's latest release: its tag is the version (v1.2.3 or 1.2.3) and its
 * zipasgo-woocommerce-shipping.zip asset is the package. No token is sent, so the
 * repository must be public. Pre-releases and drafts are never offered.
 *
 * With the "Automatic Updates" setting on (the default), WordPress installs a new release by itself
 * during its twice-daily background update run, like a plugin from wordpress.org with auto-updates
 * enabled. Since WordPress 6.6 a release that breaks the site is rolled back.
 */
class ZIPASGO_WC_Updater
{
    /** Folder and ZIP name of the plugin, as built. */
    private const SLUG = 'zipasgo-woocommerce-shipping';

    private const CACHE_KEY = 'zipasgo_wc_update_release';

    /**
     * @var string Main plugin file.
     */
    private static $file = '';

    /**
     * @var string Plugin basename as installed, e.g. zipasgo-woocommerce-shipping/zipasgo-woocommerce-shipping.php.
     */
    private static $basename = '';

    public static function init(string $plugin_file): void
    {
        self::$file = $plugin_file;
        self::$basename = plugin_basename($plugin_file);

        add_filter('update_plugins_github.com', array(__CLASS__, 'check'), 10, 3);
        add_filter('plugins_api', array(__CLASS__, 'details'), 20, 3);
        add_filter('upgrader_source_selection', array(__CLASS__, 'keep_folder'), 10, 4);
        add_filter('plugin_row_meta', array(__CLASS__, 'row_links'), 10, 2);
        add_action('upgrader_process_complete', array(__CLASS__, 'flush'), 10, 0);
        add_filter('auto_update_plugin', array(__CLASS__, 'auto_update'), 20, 2);
        add_filter('plugin_auto_update_setting_html', array(__CLASS__, 'auto_update_html'), 10, 2);
    }

    /**
     * Whether new releases are installed automatically: the plugin's "Automatic Updates" setting, on by default.
     */
    public static function auto_update_enabled(): bool
    {
        $enabled = 'yes';
        if (class_exists('ZIPASGO_WC_Variant_Config')) {
            $settings = ZIPASGO_WC_Variant_Config::carrier_settings();
            $enabled = (string) ($settings['auto_update'] ?? 'yes');
        }

        return (bool) apply_filters('zipasgo_wc_auto_update', $enabled === 'yes');
    }

    /**
     * WordPress's background updater asks this before installing an update: the plugin's setting decides.
     *
     * @param bool|null $update
     * @param object    $item Update offer; $item->plugin is the plugin basename.
     * @return bool|null
     */
    public static function auto_update($update, $item)
    {
        if (! is_object($item) || ! isset($item->plugin) || (string) $item->plugin !== self::$basename) {
            return $update;
        }

        return self::auto_update_enabled();
    }

    /**
     * Plugins screen, Automatic Updates column: the setting decides, so point to it instead of a toggle.
     */
    public static function auto_update_html(string $html, string $plugin_file): string
    {
        if ($plugin_file !== self::$basename || ! class_exists('ZIPASGO_WC_Variant_Config')) {
            return $html;
        }

        if (self::auto_update_enabled()) {
            // WordPress hides the "Automatic update scheduled in …" line for plugins whose auto-updates a filter sets.
            $html = str_replace('auto-update-time hidden', 'auto-update-time', $html);
        }
        $url = admin_url('admin.php?page=wc-settings&tab=shipping&section=' . rawurlencode(ZIPASGO_WC_Variant_Config::settings_page_id()));

        return $html . '<br><a href="' . esc_url($url) . '">' . esc_html(sprintf(
            /* translators: %s: carrier name */
            __('Change in %s settings', 'zipasgo-woocommerce-shipping'),
            ZIPASGO_WC_Variant_Config::carrier_name()
        )) . '</a>';
    }

    /**
     * Repository as owner/name, read from the Update URI header; '' turns updates off.
     */
    public static function repository(): string
    {
        $headers = get_file_data(self::$file, array('uri' => 'Update URI'));
        $repository = '';
        if (preg_match('#^https://github\.com/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+?)/?$#', trim((string) $headers['uri']), $match)) {
            $repository = $match[1];
        }

        return (string) apply_filters('zipasgo_wc_update_repository', $repository);
    }

    /**
     * Latest release: version, package, url, notes, date; null when there is none or GitHub cannot be reached.
     * Cached for 6 hours (1 hour after a failure).
     */
    public static function release(bool $force = false): ?array
    {
        $repository = self::repository();
        if ($repository === '') {
            return null;
        }

        $cached = get_site_transient(self::CACHE_KEY);
        if (! $force && is_array($cached) && ($cached['repository'] ?? '') === $repository) {
            return is_array($cached['release'] ?? null) && $cached['release'] !== array() ? $cached['release'] : null;
        }

        $response = wp_remote_get(
            'https://api.github.com/repos/' . $repository . '/releases/latest',
            array(
                'timeout' => 10,
                'headers' => array('Accept' => 'application/vnd.github+json'),
            )
        );

        $release = null;
        if (! is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
            $body = json_decode((string) wp_remote_retrieve_body($response), true);
            $release = is_array($body) ? self::parse_release($body) : null;
        }

        set_site_transient(
            self::CACHE_KEY,
            array('repository' => $repository, 'release' => $release ?? array()),
            $release !== null ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS
        );

        return $release;
    }

    /**
     * Answers WordPress's update check for this plugin. WordPress compares the version itself.
     *
     * @param array|false $update
     * @return array|false
     */
    public static function check($update, $plugin_data, $plugin_file)
    {
        if ($plugin_file !== self::$basename) {
            return $update;
        }

        $release = self::release(self::forced());
        if ($release === null) {
            return $update;
        }

        return array(
            'slug'         => self::SLUG,
            'version'      => $release['version'],
            'url'          => $release['url'],
            'package'      => $release['package'],
            'requires'     => (string) ($plugin_data['RequiresWP'] ?? ''),
            'requires_php' => (string) ($plugin_data['RequiresPHP'] ?? ''),
        );
    }

    /**
     * Fills the "View details" window for this plugin: description and the release notes.
     *
     * @param false|object|array $result
     * @param string             $action
     * @param object             $args
     * @return false|object|array
     */
    public static function details($result, $action, $args)
    {
        if ($action !== 'plugin_information' || ! is_object($args) || ($args->slug ?? '') !== self::SLUG) {
            return $result;
        }

        if (! function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugin = get_plugin_data(self::$file, false, false);
        $release = self::release();
        $repository = self::repository();

        $sections = array(
            'description' => '<p>' . esc_html((string) $plugin['Description']) . '</p>',
        );
        if ($release !== null) {
            $sections['changelog'] = self::markdown_to_html($release['notes'])
                . '<p><a href="' . esc_url($release['url']) . '" target="_blank" rel="noopener">'
                . esc_html__('Release on GitHub', 'zipasgo-woocommerce-shipping') . '</a></p>';
        }

        return (object) array(
            'name'          => (string) $plugin['Name'],
            'slug'          => self::SLUG,
            'version'       => $release['version'] ?? (string) $plugin['Version'],
            'author'        => (string) $plugin['Author'],
            'homepage'      => $repository !== '' ? 'https://github.com/' . $repository : '',
            'requires'      => (string) $plugin['RequiresWP'],
            'requires_php'  => (string) $plugin['RequiresPHP'],
            'last_updated'  => $release['date'] ?? '',
            'download_link' => $release['package'] ?? '',
            'sections'      => $sections,
        );
    }

    /**
     * Installs an update into the folder the plugin already uses, whatever the ZIP's folder is called,
     * and refuses a package that does not hold this plugin.
     *
     * @param string|WP_Error $source
     * @return string|WP_Error
     */
    public static function keep_folder($source, $remote_source, $upgrader = null, $hook_extra = array())
    {
        if (is_wp_error($source) || ! is_array($hook_extra) || ($hook_extra['plugin'] ?? '') !== self::$basename) {
            return $source;
        }

        global $wp_filesystem;
        $main_file = basename(self::$file);
        if (! $wp_filesystem || ! $wp_filesystem->exists(trailingslashit($source) . $main_file)) {
            return new WP_Error(
                'zipasgo_wc_update_package',
                /* translators: %s: main plugin file name */
                sprintf(__('The update package does not contain %s.', 'zipasgo-woocommerce-shipping'), $main_file)
            );
        }

        $folder = dirname(self::$basename);
        if ($folder === '.' || basename(untrailingslashit($source)) === $folder) {
            return $source;
        }

        $target = trailingslashit($remote_source) . $folder;
        if (! $wp_filesystem->move(untrailingslashit($source), $target, true)) {
            return new WP_Error('zipasgo_wc_update_folder', __('The update could not be moved into the plugin folder.', 'zipasgo-woocommerce-shipping'));
        }

        return trailingslashit($target);
    }

    /**
     * Adds "Check for updates" to the plugin's row on the Plugins screen.
     */
    public static function row_links(array $links, string $plugin_file): array
    {
        if ($plugin_file === self::$basename && self::repository() !== '' && current_user_can('update_plugins')) {
            $links[] = '<a href="' . esc_url(self_admin_url('update-core.php?force-check=1')) . '">'
                . esc_html__('Check for updates', 'zipasgo-woocommerce-shipping') . '</a>';
        }

        return $links;
    }

    public static function flush(): void
    {
        delete_site_transient(self::CACHE_KEY);
    }

    /**
     * Release fields this plugin uses, or null if the release has no usable version or package.
     */
    private static function parse_release(array $body): ?array
    {
        if (! empty($body['draft']) || ! empty($body['prerelease'])) {
            return null;
        }

        $version = ltrim((string) ($body['tag_name'] ?? ''), 'vV');
        if (! preg_match('/^\d+(\.\d+){0,3}$/', $version)) {
            return null;
        }

        $package = '';
        foreach ((array) ($body['assets'] ?? array()) as $asset) {
            if (is_array($asset) && ($asset['name'] ?? '') === self::SLUG . '.zip') {
                $package = (string) ($asset['browser_download_url'] ?? '');
                break;
            }
        }
        if (strpos($package, 'https://github.com/') !== 0) {
            return null;
        }

        return array(
            'version' => $version,
            'package' => $package,
            'url'     => (string) ($body['html_url'] ?? ''),
            'notes'   => (string) ($body['body'] ?? ''),
            'date'    => (string) ($body['published_at'] ?? ''),
        );
    }

    /**
     * "Check again" on Dashboard > Updates skips the cache.
     */
    private static function forced(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only refresh, same as core.
        return is_admin() && ! empty($_GET['force-check']) && current_user_can('update_plugins');
    }

    /**
     * Minimal Markdown for release notes: headings, bullet lists, paragraphs, **bold** and `code`.
     */
    private static function markdown_to_html(string $markdown): string
    {
        $html = '';
        $in_list = false;
        $paragraph = array();
        $flush_paragraph = static function () use (&$paragraph, &$html): void {
            if ($paragraph !== array()) {
                $html .= '<p>' . implode(' ', $paragraph) . '</p>';
                $paragraph = array();
            }
        };
        $inline = static function (string $text): string {
            $text = esc_html($text);
            $text = (string) preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $text);

            return (string) preg_replace('/`([^`]+)`/', '<code>$1</code>', $text);
        };

        foreach (preg_split('/\r\n|\r|\n/', $markdown) ?: array() as $line) {
            $line = rtrim($line);
            if (preg_match('/^\s*[-*]\s+(.*)$/', $line, $match)) {
                $flush_paragraph();
                if (! $in_list) {
                    $html .= '<ul>';
                    $in_list = true;
                }
                $html .= '<li>' . $inline($match[1]) . '</li>';
                continue;
            }
            if ($in_list) {
                $html .= '</ul>';
                $in_list = false;
            }
            if (preg_match('/^#{1,6}\s+(.*)$/', $line, $match)) {
                $flush_paragraph();
                $html .= '<h4>' . $inline($match[1]) . '</h4>';
            } elseif (trim($line) === '') {
                $flush_paragraph();
            } else {
                $paragraph[] = $inline(trim($line));
            }
        }
        if ($in_list) {
            $html .= '</ul>';
        }
        $flush_paragraph();

        return $html;
    }
}
