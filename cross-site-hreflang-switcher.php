<?php
/**
 * Plugin Name: Cross-Site Hreflang Switcher
 * Description: Manages hreflang tags across a multi-domain setup and provides a country switcher shortcode.
 * Version: 2.0.1
 * Author: Gemini
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: cshs
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) exit;

// =================================================================
// Constants & i18n
// =================================================================

define('CSHS_OPT_NAME', 'cshs_options');
define('CSHS_META_EXCLUDE', '_cshs_exclude_hreflang');

add_action('init', function() {
    load_plugin_textdomain('cshs', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

// =================================================================
// Default Options
// =================================================================

function cshs_get_default_options(): array {
    return [
        'sites' => [
            ['host' => 'example.ca', 'hreflang' => 'en-CA', 'label' => 'Canada', 'country' => 'ca'],
            ['host' => 'example.nz', 'hreflang' => 'en-NZ', 'label' => 'New Zealand', 'country' => 'nz'],
        ],
        'add_x_default' => false,
        'x_default_host' => 'example.ca',
        'cache_flags_locally' => true,
        'switcher_opts' => [
            'class' => 'cshs-switcher',
            'show_labels' => true,
            'show_flags' => true,
            'flags_source' => 'svg_cdn_local', // 'svg_cdn_local' | 'emoji'
            'on_excluded' => 'home', // 'home' | 'current' | 'hide'
        ],
        'exclude_uri_contains' => ['/wp-login.php', '/wp-admin/', '/feed/', '/embed/'],
    ];
}

function cshs_get_options(): array {
    $defaults = cshs_get_default_options();
    $options = get_option(CSHS_OPT_NAME, []);
    
    $options = wp_parse_args($options, $defaults);
    $options['switcher_opts'] = wp_parse_args($options['switcher_opts'] ?? [], $defaults['switcher_opts']);

    // Ensure sites is a non-empty array
    if (empty($options['sites']) || !is_array($options['sites'])) {
        $options['sites'] = $defaults['sites'];
    }

    return $options;
}

// =================================================================
// Core Logic & Utility Functions
// =================================================================

function cshs_is_excluded_uri(array $opts): bool {
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $is_excluded = false;

    if (function_exists('is_404') && is_404()) {
        $is_excluded = true;
    }

    if (!$is_excluded) {
        foreach ($opts['exclude_uri_contains'] as $needle) {
            if (!empty($needle) && stripos($uri, $needle) !== false) {
                $is_excluded = true;
                break;
            }
        }
    }

    if (!$is_excluded && is_singular() && get_post_meta(get_queried_object_id(), CSHS_META_EXCLUDE, true)) {
        $is_excluded = true;
    }

    return (bool) apply_filters('cshs_is_excluded_uri', $is_excluded, $uri, $opts);
}

function cshs_get_alt_url(string $target_host): string {
    $scheme = is_ssl() ? 'https' : 'http';
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $url = sprintf('%s://%s%s', $scheme, rtrim($target_host, '/'), $uri);
    return (string) apply_filters('cshs_alt_url', $url, $target_host, $scheme, $uri);
}

// =================================================================
// Flag Management (Local Caching)
// =================================================================

function cshs_get_flag_paths(string $country_code): array {
    $uploads = wp_upload_dir();
    $base_dir = trailingslashit($uploads['basedir']) . 'cshs-flags/';
    $base_url = trailingslashit($uploads['baseurl']) . 'cshs-flags/';
    $file_path = $base_dir . strtolower($country_code) . '.svg';
    $file_url = $base_url . strtolower($country_code) . '.svg';
    return [$file_path, $file_url, $base_dir];
}

function cshs_get_flag_url(string $country_code, bool $cache_locally): string {
    $country_code = strtolower(trim($country_code));
    if (empty($country_code)) return '';

    $cdn_url = 'https://unpkg.com/circle-flags/flags/' . rawurlencode($country_code) . '.svg';

    if (!$cache_locally) {
        return $cdn_url;
    }

    list($local_path, $local_url) = cshs_get_flag_paths($country_code);

    if (file_exists($local_path)) {
        return $local_url;
    }

    // Attempt to download
    if (cshs_download_flag($country_code)) {
        return $local_url;
    }

    return $cdn_url; // Fallback to CDN if download fails
}

function cshs_download_flag(string $country_code): bool {
    $country_code = strtolower(trim($country_code));
    if (empty($country_code)) return false;

    list($local_path, $_, $base_dir) = cshs_get_flag_paths($country_code);

    if (!is_dir($base_dir)) {
        wp_mkdir_p($base_dir);
    }
    
    if (!is_writable($base_dir)) {
        return false; // Cannot write to directory
    }

    $cdn_url = 'https://unpkg.com/circle-flags/flags/' . rawurlencode($country_code) . '.svg';
    $response = wp_remote_get($cdn_url, ['timeout' => 10]);

    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return false;
    }

    $svg_content = wp_remote_retrieve_body($response);
    return file_put_contents($local_path, $svg_content) !== false;
}


// =================================================================
// Frontend Output (Hreflang Tags & Shortcode)
// =================================================================

add_action('wp_head', function() {
    if (is_admin()) return;

    $opts = cshs_get_options();
    if (empty($opts['sites']) || cshs_is_excluded_uri($opts)) {
        return;
    }

    $current_host = $_SERVER['HTTP_HOST'];
    $sites = apply_filters('cshs_sites', $opts['sites'], $opts);

    foreach ($sites as $site) {
        if (empty($site['host']) || empty($site['hreflang'])) continue;
        $href = ($site['host'] === $current_host) ? home_url($_SERVER['REQUEST_URI']) : cshs_get_alt_url($site['host']);
        printf('<link rel="alternate" hreflang="%s" href="%s" />' . "\n", esc_attr($site['hreflang']), esc_url($href));
    }

    if ($opts['add_x_default'] && !empty($opts['x_default_host'])) {
        $href = ($opts['x_default_host'] === $current_host) ? home_url($_SERVER['REQUEST_URI']) : cshs_get_alt_url($opts['x_default_host']);
        echo '<link rel="alternate" hreflang="x-default" href="' . esc_url($href) . "\" />\n";
    }
}, 5);

add_shortcode('country_switcher', function($atts) {
    static $css_printed = false;
    $opts = cshs_get_options();
    
    $args = shortcode_atts([
        'on_excluded' => $opts['switcher_opts']['on_excluded'],
        'show_labels' => $opts['switcher_opts']['show_labels'],
        'show_flags' => $opts['switcher_opts']['show_flags'],
        'class' => $opts['switcher_opts']['class'],
    ], $atts, 'country_switcher');

    $is_excluded = cshs_is_excluded_uri($opts);
    if ($is_excluded && $args['on_excluded'] === 'hide') {
        return '';
    }

    $current_host = $_SERVER['HTTP_HOST'];
    $sites = apply_filters('cshs_sites', $opts['sites'], $opts);
    $output = '<nav class="' . esc_attr($args['class']) . '" role="navigation" aria-label="' . esc_attr__('Country switcher', 'cshs') . '">';

    foreach ($sites as $site) {
        if (empty($site['host'])) continue;

        $href = ($is_excluded && $args['on_excluded'] === 'home')
            ? (is_ssl() ? 'https' : 'http') . '://' . $site['host'] . '/'
            : cshs_get_alt_url($site['host']);

        $flag_html = '';
        if ($args['show_flags']) {
            if ($opts['switcher_opts']['flags_source'] === 'emoji' && !empty($site['flag'])) {
                $flag_html = '<span class="cshs-flag cshs-flag-emoji">' . esc_html($site['flag']) . '</span>';
            } elseif ($opts['switcher_opts']['flags_source'] === 'svg_cdn_local' && !empty($site['country'])) {
                $flag_url = cshs_get_flag_url($site['country'], $opts['cache_flags_locally']);
                $flag_html = '<span class="cshs-flag cshs-flag-svg" style="background-image:url(' . esc_url($flag_url) . ');"></span>';
            }
        }
        
        $label_html = $args['show_labels'] && !empty($site['label']) ? '<span class="cshs-label">' . esc_html($site['label']) . '</span>' : '';
        $is_active_class = ($site['host'] === $current_host) ? ' is-active' : '';

        $output .= sprintf(
            '<a href="%s" class="cshs-item%s" title="%s"%s>%s%s</a>',
            esc_url($href),
            $is_active_class,
            esc_attr($site['label']),
            ($site['host'] === $current_host) ? ' aria-current="page"' : '',
            $flag_html,
            $label_html
        );
    }
    $output .= '</nav>';

    if (!$css_printed) {
        $output .= '<style>
        .cshs-switcher { display: flex; gap: .5rem; align-items: center; }
        .cshs-item { display: inline-flex; align-items: center; gap: .5rem; text-decoration: none; padding: .25rem .75rem; border-radius: 1rem; border: 1px solid #ddd; }
        .cshs-item:hover { background-color: #f0f0f0; }
        .cshs-item.is-active { font-weight: bold; border-color: #999; }
        .cshs-flag { display: inline-block; width: 1.25em; height: 1.25em; }
        .cshs-flag-svg { background-size: cover; border-radius: 50%; }
        </style>';
        $css_printed = true;
    }

    return $output;
});

// Admin area will be added in the next step.

if (is_admin()) {

    // Main admin initialization
    add_action('admin_init', function() {
        register_setting(
            'cshs_settings_group',
            CSHS_OPT_NAME,
            ['sanitize_callback' => 'cshs_sanitize_options_callback']
        );

        // Add columns to post lists
        foreach (get_post_types(['public' => true], 'names') as $pt) {
            add_filter("manage_{$pt}_posts_columns", 'cshs_add_admin_column');
            add_action("manage_{$pt}_posts_custom_column", 'cshs_render_admin_column', 10, 2);
        }

        // Add fields to quick/bulk edit
        add_action('quick_edit_custom_box', 'cshs_quick_edit_fields', 10, 2);
        add_action('bulk_edit_custom_box', 'cshs_bulk_edit_fields', 10, 2);
    });
    
    // Add settings page
    add_action('admin_menu', function() {
        add_options_page(
            __('Cross-Site Hreflang', 'cshs'),
            __('Cross-Site Hreflang', 'cshs'),
            'manage_options',
            'cshs-settings',
            'cshs_render_settings_page'
        );
    });

    // Save meta from quick/bulk edit
    add_action('save_post', function($post_id) {
        // Handle Quick Edit
        if (isset($_POST['cshs_hreflang_nonce_field']) && wp_verify_nonce($_POST['cshs_hreflang_nonce_field'], 'cshs_quick_edit')) {
            if (!current_user_can('edit_post', $post_id)) return;
            if (isset($_POST['cshs_exclude_hreflang'])) {
                update_post_meta($post_id, CSHS_META_EXCLUDE, '1');
            } else {
                delete_post_meta($post_id, CSHS_META_EXCLUDE);
            }
        }
        // Handle Metabox Save
        if (isset($_POST['cshs_metabox_nonce']) && wp_verify_nonce($_POST['cshs_metabox_nonce'], 'cshs_metabox_save')) {
             if (!current_user_can('edit_post', $post_id)) return;
             if (isset($_POST['cshs_exclude_from_hreflang'])) {
                update_post_meta($post_id, CSHS_META_EXCLUDE, '1');
            } else {
                delete_post_meta($post_id, CSHS_META_EXCLUDE);
            }
        }
    });
    add_action('bulk_edit_posts', function($post_ids) {
        if (empty($_REQUEST['cshs_bulk_edit_exclude']) || $_REQUEST['cshs_bulk_edit_exclude'] === '-1') return;
        if (!current_user_can('edit_posts')) return;
        
        $action = $_REQUEST['cshs_bulk_edit_exclude']; // '1' for exclude, '0' for include
        foreach ((array)$post_ids as $post_id) {
            if (!current_user_can('edit_post', (int)$post_id)) continue;
            if ($action === '1') update_post_meta((int)$post_id, CSHS_META_EXCLUDE, '1');
            else delete_post_meta((int)$post_id, CSHS_META_EXCLUDE);
        }
    });

    // Sanitization callback
    function cshs_sanitize_options_callback($input): array {
        $defaults = cshs_get_default_options();
        $output = [];

        // Sanitize sites
        $output['sites'] = [];
        if (!empty($input['sites']) && is_array($input['sites'])) {
            foreach ($input['sites'] as $site) {
                $host = trim(sanitize_text_field($site['host'] ?? ''));
                $hreflang = trim(sanitize_text_field($site['hreflang'] ?? ''));
                if (!empty($host) && !empty($hreflang)) {
                    $output['sites'][] = [
                        'host' => $host,
                        'hreflang' => $hreflang,
                        'label' => sanitize_text_field($site['label'] ?? ''),
                        'country' => sanitize_text_field($site['country'] ?? ''),
                        'flag' => sanitize_text_field($site['flag'] ?? ''),
                    ];
                }
            }
        }
        if (empty($output['sites'])) {
             $output['sites'] = $defaults['sites']; // Prevent wipeout
        }

        // Sanitize other fields
        $output['add_x_default'] = !empty($input['add_x_default']);
        $output['x_default_host'] = sanitize_text_field($input['x_default_host'] ?? '');
        $output['cache_flags_locally'] = !empty($input['cache_flags_locally']);
        
        // Sanitize switcher options
        $switcher_input = $input['switcher_opts'] ?? [];
        $output['switcher_opts']['class'] = sanitize_text_field($switcher_input['class'] ?? $defaults['switcher_opts']['class']);
        $output['switcher_opts']['show_labels'] = !empty($switcher_input['show_labels']);
        $output['switcher_opts']['show_flags'] = !empty($switcher_input['show_flags']);
        $output['switcher_opts']['flags_source'] = in_array($switcher_input['flags_source'], ['emoji', 'svg_cdn_local']) ? $switcher_input['flags_source'] : $defaults['switcher_opts']['flags_source'];
        $output['switcher_opts']['on_excluded'] = in_array($switcher_input['on_excluded'], ['home', 'current', 'hide']) ? $switcher_input['on_excluded'] : $defaults['switcher_opts']['on_excluded'];

        // Sanitize exclusion list
        if (!empty($input['exclude_uri_contains']) && is_string($input['exclude_uri_contains'])) {
            $output['exclude_uri_contains'] = array_filter(array_map('trim', explode("\n", $input['exclude_uri_contains'])));
        } else {
            $output['exclude_uri_contains'] = $defaults['exclude_uri_contains'];
        }
        
        // Pre-download flags
        if ($output['cache_flags_locally']) {
            foreach($output['sites'] as $site) {
                if(!empty($site['country'])) cshs_download_flag($site['country']);
            }
        }

        return $output;
    }

    // Admin columns
    function cshs_add_admin_column($columns) {
        $columns['cshs_exclude'] = __('Hreflang', 'cshs');
        return $columns;
    }

    function cshs_render_admin_column($column, $post_id) {
        if ($column === 'cshs_exclude') {
            echo get_post_meta($post_id, CSHS_META_EXCLUDE, true) ? __('Excluded', 'cshs') : __('Included', 'cshs');
        }
    }
    
    // Quick/Bulk Edit fields
    function cshs_quick_edit_fields($column_name, $post_type) {
        if ($column_name !== 'cshs_exclude') return;
        wp_nonce_field('cshs_quick_edit', 'cshs_hreflang_nonce_field');
        echo '<fieldset class="inline-edit-col-right"><div class="inline-edit-col">
            <label><input type="checkbox" name="cshs_exclude_hreflang" value="1" /> ' . __('Exclude from hreflang', 'cshs') . '</label>
        </div></fieldset>';
    }

    function cshs_bulk_edit_fields($column_name, $post_type) {
        if ($column_name !== 'cshs_exclude') return;
        echo '<fieldset class="inline-edit-col-right"><div class="inline-edit-col">
            <label>' . __('Hreflang', 'cshs') . '
                <select name="cshs_bulk_edit_exclude">
                    <option value="-1">' . __('— No change —', 'cshs') . '</option>
                    <option value="1">' . __('Exclude', 'cshs') . '</option>
                    <option value="0">' . __('Include', 'cshs') . '</option>
                </select>
            </label>
        </div></fieldset>';
    }

    // Metabox
    add_action('add_meta_boxes', function() {
        foreach (get_post_types(['public' => true]) as $post_type) {
            add_meta_box(
                'cshs_exclude_metabox',
                __('Hreflang Settings', 'cshs'),
                'cshs_render_metabox',
                $post_type,
                'side'
            );
        }
    });

    function cshs_render_metabox($post) {
        wp_nonce_field('cshs_metabox_save', 'cshs_metabox_nonce');
        $is_excluded = get_post_meta($post->ID, CSHS_META_EXCLUDE, true);
        echo '<label><input type="checkbox" name="cshs_exclude_from_hreflang" value="1" ' . checked($is_excluded, true, false) . ' /> ' . __('Exclude this page from hreflang tags.', 'cshs') . '</label>';
    }
    
    // Settings Page Renderer
    function cshs_render_settings_page() {
        ?>
        <div class="wrap">
            <h1><?php _e('Cross-Site Hreflang Settings', 'cshs'); ?></h1>
            <form method="post" action="options.php">
                <?php
                settings_fields('cshs_settings_group');
                $opts = cshs_get_options();
                ?>
                <table class="form-table">
                    <tr valign="top">
                        <th scope="row"><?php _e('Sites', 'cshs'); ?></th>
                        <td>
                            <table id="cshs-sites-table" class="widefat">
                                <thead>
                                    <tr>
                                        <th><?php _e('Host (domain)', 'cshs'); ?></th>
                                        <th><?php _e('Hreflang Code', 'cshs'); ?></th>
                                        <th><?php _e('Label', 'cshs'); ?></th>
                                        <th><?php _e('Country Code (for flag)', 'cshs'); ?></th>
                                        <th><?php _e('Flag (Emoji)', 'cshs'); ?></th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($opts['sites'] as $i => $site) : ?>
                                        <tr>
                                            <td><input type="text" name="cshs_options[sites][<?php echo $i; ?>][host]" value="<?php echo esc_attr($site['host']); ?>" class="regular-text" /></td>
                                            <td><input type="text" name="cshs_options[sites][<?php echo $i; ?>][hreflang]" value="<?php echo esc_attr($site['hreflang']); ?>" class="regular-text" /></td>
                                            <td><input type="text" name="cshs_options[sites][<?php echo $i; ?>][label]" value="<?php echo esc_attr($site['label']); ?>" class="regular-text" /></td>
                                            <td><input type="text" name="cshs_options[sites][<?php echo $i; ?>][country]" value="<?php echo esc_attr($site['country']); ?>" class="regular-text" /></td>
                                            <td><input type="text" name="cshs_options[sites][<?php echo $i; ?>][flag]" value="<?php echo esc_attr($site['flag'] ?? ''); ?>" class="regular-text" /></td>
                                            <td><button type="button" class="button cshs-remove-row"><?php _e('Remove', 'cshs'); ?></button></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                            <button type="button" class="button" id="cshs-add-row"><?php _e('Add Site', 'cshs'); ?></button>
                            <p class="description"><?php _e('Enter each site in your network. Host must be just the domain (e.g., `example.com`). Hreflang code should be `language-COUNTRY` (e.g., `en-US`).', 'cshs'); ?></p>
                        </td>
                    </tr>
                    <tr valign="top">
                        <th scope="row"><?php _e('x-default Tag', 'cshs'); ?></th>
                        <td>
                            <label><input type="checkbox" name="cshs_options[add_x_default]" value="1" <?php checked($opts['add_x_default']); ?> /> <?php _e('Add hreflang="x-default"', 'cshs'); ?></label><br/>
                            <select name="cshs_options[x_default_host]">
                                <?php foreach ($opts['sites'] as $site) : ?>
                                    <option value="<?php echo esc_attr($site['host']); ?>" <?php selected($opts['x_default_host'], $site['host']); ?>><?php echo esc_html($site['host']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr valign="top">
                        <th scope="row"><?php _e('Flag Settings', 'cshs'); ?></th>
                        <td>
                            <label><input type="checkbox" name="cshs_options[cache_flags_locally]" value="1" <?php checked($opts['cache_flags_locally']); ?> /> <?php _e('Download and cache SVG flags locally', 'cshs'); ?></label>
                             <p class="description"><?php _e('Recommended. Downloads circle flags from CDN to your server to reduce external requests.', 'cshs'); ?></p>
                        </td>
                    </tr>
                    <tr valign="top">
                        <th scope="row"><?php _e('Switcher Options', 'cshs'); ?></th>
                        <td>
                            <p><?php _e('CSS Class:', 'cshs'); ?> <input type="text" name="cshs_options[switcher_opts][class]" value="<?php echo esc_attr($opts['switcher_opts']['class']); ?>" /></p>
                            <p><label><input type="checkbox" name="cshs_options[switcher_opts][show_labels]" value="1" <?php checked($opts['switcher_opts']['show_labels']); ?> /> <?php _e('Show labels', 'cshs'); ?></label></p>
                            <p><label><input type="checkbox" name="cshs_options[switcher_opts][show_flags]" value="1" <?php checked($opts['switcher_opts']['show_flags']); ?> /> <?php _e('Show flags', 'cshs'); ?></label></p>
                            <p>
                                <?php _e('Flag source:', 'cshs'); ?><br>
                                <label><input type="radio" name="cshs_options[switcher_opts][flags_source]" value="svg_cdn_local" <?php checked($opts['switcher_opts']['flags_source'], 'svg_cdn_local'); ?>> <?php _e('SVG (CDN with local cache)', 'cshs'); ?></label><br>
                                <label><input type="radio" name="cshs_options[switcher_opts][flags_source]" value="emoji" <?php checked($opts['switcher_opts']['flags_source'], 'emoji'); ?>> <?php _e('Emoji', 'cshs'); ?></label>
                            </p>
                             <p>
                                <?php _e('Behavior on excluded pages:', 'cshs'); ?><br>
                                <label><input type="radio" name="cshs_options[switcher_opts][on_excluded]" value="home" <?php checked($opts['switcher_opts']['on_excluded'], 'home'); ?>> <?php _e('Link to homepage', 'cshs'); ?></label><br>
                                <label><input type="radio" name="cshs_options[switcher_opts][on_excluded]" value="current" <?php checked($opts['switcher_opts']['on_excluded'], 'current'); ?>> <?php _e('Link to same URL', 'cshs'); ?></label><br>
                                <label><input type="radio" name="cshs_options[switcher_opts][on_excluded]" value="hide" <?php checked($opts['switcher_opts']['on_excluded'], 'hide'); ?>> <?php _e('Hide switcher', 'cshs'); ?></label>
                            </p>
                        </td>
                    </tr>
                    <tr valign="top">
                        <th scope="row"><?php _e('URL Exclusions', 'cshs'); ?></th>
                        <td>
                            <textarea name="cshs_options[exclude_uri_contains]" rows="5" class="large-text"><?php echo esc_textarea(implode("\n", $opts['exclude_uri_contains'])); ?></textarea>
                            <p class="description"><?php _e('Add URL parts to exclude, one per line. Example: /cart/', 'cshs'); ?></p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <script type="text/javascript">
            jQuery(document).ready(function($) {
                let table = $('#cshs-sites-table tbody');
                $('#cshs-add-row').on('click', function() {
                    let rowCount = table.find('tr').length;
                    let newRow = `<tr>
                        <td><input type="text" name="cshs_options[sites][${rowCount}][host]" class="regular-text" /></td>
                        <td><input type="text" name="cshs_options[sites][${rowCount}][hreflang]" class="regular-text" /></td>
                        <td><input type="text" name="cshs_options[sites][${rowCount}][label]" class="regular-text" /></td>
                        <td><input type="text" name="cshs_options[sites][${rowCount}][country]" class="regular-text" /></td>
                        <td><input type="text" name="cshs_options[sites][${rowCount}][flag]" class="regular-text" /></td>
                        <td><button type="button" class="button cshs-remove-row"><?php _e('Remove', 'cshs'); ?></button></td>
                    </tr>`;
                    table.append(newRow);
                });

                table.on('click', '.cshs-remove-row', function() {
                    $(this).closest('tr').remove();
                });
            });
        </script>
        <?php
    }
} 
