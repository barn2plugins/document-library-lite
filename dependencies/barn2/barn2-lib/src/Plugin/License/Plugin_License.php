<?php

namespace Barn2\Plugin\Document_Library\Dependencies\Lib\Plugin\License;

use Barn2\Plugin\Document_Library\Dependencies\Lib\Registerable;
use Barn2\Plugin\Document_Library\Dependencies\Lib\Service\Core_Service;
use Barn2\Plugin\Document_Library\Dependencies\Lib\Util;
use DateTime;
/**
 * License magic.
 *
 * @package   Barn2\barn2-lib
 * @author    Barn2 Plugins <support@barn2.com>
 * @license   GPL-3.0
 * @copyright Barn2 Media Ltd
 * @version   1.2.1
 */
class Plugin_License implements Registerable, License, Core_Service
{
    const RENEWAL_STRING = 'UkVORVdBTDIw';
    private $item_id;
    private $license_group;
    private $license_api;
    private $legacy_db_prefix;
    private $license_option;
    private $license_data = null;
    private $home_url = null;
    /**
     * Creates a new plugin license instance.
     *
     * @param int         $item_id          The item ID for this plugin.
     * @param License_API $license_api      The API to perform the various license actions (activate, deactivate, etc).
     * @param string      $legacy_db_prefix Legacy plugins only - the database prefix for the license settings.
     */
    public function __construct($item_id, License_API $license_api, $legacy_db_prefix = '', $license_group = '')
    {
        $this->item_id = (int) $item_id;
        $this->license_api = $license_api;
        $this->legacy_db_prefix = \rtrim($legacy_db_prefix, '_');
        $this->license_option = 'barn2_plugin_license_' . $this->item_id;
        $this->license_group = $license_group;
    }
    public function register()
    {
        \add_action('plugins_loaded', [$this, 'migrate_legacy_license'], 0);
        // early, before any is_valid() checks.
    }
    public function get_item_id()
    {
        return $this->item_id;
    }
    public function exists()
    {
        return \get_option($this->license_option) ? \true : \false;
    }
    public function is_valid()
    {
        // A 'valid' license is one which is active or expired.
        // For expired licenses the plugin will still work (i.e. is valid) but plugin updates will be disabled.
        return $this->get_license_key() && \in_array($this->get_status(), ['active', 'expired']);
    }
    public function is_active()
    {
        return $this->get_license_key() && 'active' === $this->get_status();
    }
    public function is_expired()
    {
        return $this->get_license_key() && 'expired' === $this->get_status();
    }
    public function is_inactive()
    {
        return $this->get_license_key() && 'inactive' === $this->get_status();
    }
    public function is_disabled()
    {
        return $this->get_license_key() && 'disabled' === $this->get_status();
    }
    public function get_license_key()
    {
        $data = $this->get_license_data();
        return isset($data['license']) ? $data['license'] : '';
    }
    public function get_status()
    {
        $data = $this->get_license_data();
        return isset($data['status']) ? $data['status'] : '';
    }
    public function get_status_help_text()
    {
        $message = $this->get_error_message();
        switch ($this->get_status()) {
            case 'active':
                $message = __('Your license key is active.', 'barn2');
                break;
            case 'inactive':
                if (!$message) {
                    $message = $this->get_license_inactive_message();
                }
                break;
            case 'expired':
                if (!$message) {
                    $message = $this->get_license_expired_message();
                }
                break;
            case 'disabled':
                if (!$message) {
                    $message = $this->get_license_disabled_message();
                }
                break;
            case 'invalid':
            default:
                if (!$this->get_license_key()) {
                    $message = __('Please enter your license key.', 'barn2');
                } elseif (!$message) {
                    $message = __('Your license key is invalid.', 'barn2');
                }
                break;
        }
        return $message;
    }
    /**
     * Attempt to activate the specified license key.
     *
     * @param string $license_key The license key to activate.
     * @return boolean true if successfully activated, false otherwise.
     */
    public function activate($license_key)
    {
        // Check a license was supplied.
        if (!$license_key) {
            $this->set_missing_license();
            return \false;
        }
        $result = \false;
        $url_to_activate = $this->get_home_url();
        $license_data = ['license' => $license_key, 'url' => $url_to_activate];
        $api_result = $this->license_api->activate_license($license_key, $this->item_id, $url_to_activate, $this->license_group);
        if ($api_result->success) {
            // Successful response - now check whether license is valid.
            $response = $api_result->response;
            // $response->license will be 'valid' or 'invalid'.
            if ('valid' === $response->license) {
                $license_data = \array_merge($license_data, $this->get_active_license_data($response));
                $result = \true;
                \do_action("barn2_license_activated_{$this->item_id}", $license_key, $url_to_activate);
            } else {
                // Invalid license.
                $license_data['error_code'] = isset($response->error) ? $response->error : 'error';
                $license_data['status'] = $this->to_license_status($license_data['error_code']);
            }
            // Store the returned license info.
            $license_data['license_info'] = $this->format_license_info($response);
        } else {
            // API error - set license to invalid as we can't activate.
            $license_data['status'] = 'invalid';
            $license_data['error_code'] = 'error';
            $license_data['error_message'] = $api_result->response;
        }
        $this->set_license_data($license_data);
        /**
         * Fires after the activation process has completed.
         *
         * @param string  $license_key      The license key that was activated.
         * @param string  $url_to_activate  The URL that was used to activate the license.
         * @param array   $license_data     The license data after activation.
         * @param boolean $result           Whether the activation was successful.
         */
        \do_action("barn2_license_after_activate_{$this->item_id}", $license_key, $url_to_activate, $license_data, $result);
        return $result;
    }
    /**
     * Attempt to deactivate the current license key.
     *
     * @return boolean true if successfully deactivated, false otherwise.
     */
    public function deactivate()
    {
        // Bail early if already inactive.
        if ($this->is_inactive()) {
            return \true;
        }
        // If license is overridden bypass API and set status manually.
        if ($this->is_license_overridden()) {
            $this->set_status('inactive');
            return \true;
        }
        // We can't deactivate a license if it's not currently active.
        if (!$this->is_active()) {
            return \false;
        }
        $result = \false;
        $license_data = [];
        $license_key = $this->get_license_key();
        $url_to_deactivate = $this->get_active_url();
        $api_result = $this->license_api->deactivate_license($license_key, $this->item_id, $url_to_deactivate);
        if ($api_result->success) {
            // Successful response - now check whether license is valid.
            $response = $api_result->response;
            $result = \true;
            // $response->license will be 'deactivated' or 'failed'.
            if ('deactivated' === $response->license) {
                // License deactivated, so update status.
                $license_data['status'] = 'inactive';
                // Store returned license info.
                $license_data['license_info'] = $this->format_license_info($response);
                $this->update_license_data($license_data);
            } else {
                // Deactivation failed - reasons: already deactivated via Account page, license has expired, bad data, etc.
                // In this case we refresh license data to ensure we have correct state stored in database.
                $this->refresh();
            }
            \do_action("barn2_license_deactivated_{$this->item_id}", $license_key, $url_to_deactivate);
        } else {
            // API error
            $license_data['error_code'] = 'error';
            $license_data['error_message'] = $api_result->response;
            $this->update_license_data($license_data);
        }
        /**
         * Fires after the deactivation process has completed.
         *
         * @param string  $license_key         The license key that was deactivated.
         * @param string  $url_to_deactivate   The URL that was used to deactivate the license.
         * @param array   $license_data        The license data after deactivation.
         * @param boolean $result              Whether the deactivation was successful.
         */
        \do_action("barn2_license_after_deactivate_{$this->item_id}", $license_key, $url_to_deactivate, $license_data, $result);
        return $result;
    }
    /**
     * Refresh the current license key information from the EDD Licensing server. Ensures the correct
     * license state for this plugin is stored in the database.
     *
     * @return void
     */
    public function refresh()
    {
        $license_key = $this->get_license_key();
        // No point refreshing if license doesn't exist.
        if (!$license_key) {
            return;
        }
        // If license is overridden, we shouldn't refresh as it will lose override state.
        if ($this->is_license_overridden()) {
            return;
        }
        $stored_data = $this->get_license_data();
        if (!empty($stored_data['pending_release_url']) && $this->start_url_check()) {
            $this->release_url($stored_data['pending_release_url']);
        }
        $result = \false;
        $url_to_refresh = $this->get_home_url();
        $license_data = ['license' => $license_key];
        // We use the home url when checking the license, as the license result should reflect the current site, not any previous site.
        $api_result = $this->license_api->check_license($license_key, $this->item_id, $url_to_refresh, $this->license_group);
        // Only a response that states the license status can change it.
        if ($api_result->success && isset($api_result->response->license)) {
            $result = \true;
            // Successful response returned.
            $response = $api_result->response;
            if ('valid' === $response->license) {
                // Valid (and active) license.
                $license_data = \array_merge($license_data, $this->get_active_license_data($response));
            } else {
                // Invalid license - $response->license will contain the reason for the invalid license - e.g. expired, inactive, site_inactive, etc.
                $license_data['error_code'] = $response->license;
                $license_data['status'] = $this->to_license_status($response->license);
            }
            // Store returned license info.
            $license_data['license_info'] = $this->format_license_info($response);
            \do_action("barn2_license_refreshed_{$this->item_id}", $license_key, $url_to_refresh);
        } else {
            // API error, or a response without a license status - store the error but don't change license status
            // (e.g. temporary communication error, or a maintenance page returned by the licensing server).
            $license_data['error_code'] = 'error';
            $license_data['error_message'] = $api_result->success ? __('The licensing server returned an unexpected response, please try again later.', 'barn2') : $api_result->response;
        }
        $stored_data = $this->get_license_data();
        if (($stored_data['pending_release_url'] ?? '') === $url_to_refresh) {
            $license_data['status'] = 'inactive';
            $license_data['error_code'] = 'site_inactive';
        } elseif ('active' === ($license_data['status'] ?? '')) {
            $license_data['url'] = $url_to_refresh;
        }
        $this->update_license_data($license_data);
        /**
         * Fires after the refresh process has completed.
         *
         * When refreshing a license, the result only indicates
         * whether the refresh was successful, not whether the license is valid.
         * Use the license status in the `$license_data` parameter to determine the license validity.
         *
         * @param string  $license_key         The license key that was refreshed.
         * @param string  $url_to_refresh      The URL that was used to refresh the license.
         * @param array   $license_data        The license data after refresh.
         * @param boolean $result              Whether the refresh was successful.
         */
        \do_action("barn2_license_after_refresh_{$this->item_id}", $license_key, $url_to_refresh, $license_data, $result);
    }
    public function override($license_key, $status)
    {
        if (!$license_key || !$this->is_valid_status($status)) {
            return;
        }
        $url_to_activate = $this->get_home_url();
        $license_data = ['license' => $license_key, 'url' => $url_to_activate, 'status' => $status, 'override' => \true];
        $this->set_license_data($license_data);
        \do_action("barn2_license_activated_{$this->item_id}", $license_key, $url_to_activate);
        /**
         * Fires after the license has been overridden.
         *
         * The fourth parameter is always true as the override is always successful.
         * It is provided here for consistency with the other license actions.
         * Also, although override is effectively activating a license, we use the 'after_override' action
         * right after the 'activated' action to differentiate between the two actions.
         *
         * @param string $license_key         The license key that was overridden.
         * @param string $url_to_activate     The URL that was used to activate the license.
         * @param array  $license_data        The license data after override.
         * @param bool   $result              Whether the override was successful. Always true
         */
        \do_action("barn2_license_after_override_{$this->item_id}", $license_key, $url_to_activate, $license_data, \true);
    }
    public function get_setting_name()
    {
        return $this->license_option;
    }
    public function get_error_code()
    {
        $license_data = $this->get_license_data();
        return isset($license_data['error_code']) ? $license_data['error_code'] : '';
    }
    public function get_error_message()
    {
        if (!$this->get_error_code()) {
            return '';
        }
        $message = '';
        $license_info = $this->get_license_info();
        switch ($this->get_error_code()) {
            case 'missing':
                $message = \sprintf(
                    /* translators: 1: account page link start, 2: account page link end */
                    __('Invalid license key - please check your order confirmation email or %1$sAccount%2$s.', 'barn2'),
                    Util::format_store_link_open('account'),
                    '</a>'
                );
                break;
            case 'missing_url':
                $message = __('No URL was supplied for activation, please contact support.', 'barn2');
                break;
            case 'key_mismatch':
                $message = __('License key mismatch, please contact support.', 'barn2');
                break;
            case 'license_not_activable':
                $message = __('This license is for a bundled product and cannot be activated.', 'barn2');
                break;
            case 'item_name_mismatch':
            case 'invalid_item_id':
                $message = __('Your license key is not valid for this plugin.', 'barn2');
                break;
            case 'no_activations_left':
                $limit = '';
                if (isset($license_info['max_sites'])) {
                    /* translators: %s: The number of sites the license is activated on */
                    $limit = \sprintf(_n('%s site active', '%s sites active', \absint($license_info['max_sites']), 'barn2'), $license_info['max_sites']);
                }
                /* translators: %s: The sites active description, e.g. '2 sites active' */
                $message = \sprintf(__('Your license key has reached its activation limit (%s).', 'barn2'), $limit);
                $read_more_link = Util::format_store_link('kb/license-key-problems', __('Read more', 'barn2'));
                /* translators: support for RTL, 1: the license error, 2: a link */
                $message = \sprintf(__('%1$s %2$s', 'barn2'), $message, $read_more_link);
                break;
            case 'inactive':
            case 'site_inactive':
                $message = $this->get_license_inactive_message();
                break;
            case 'expired':
                $message = $this->get_license_expired_message();
                // See if we have a valid expiry date by checking first 4 chars are numbers (the expiry year).
                // This is only a rough check - createFromFormat() will validate fully and return a DateTime object if valid.
                if (!empty($license_info['expires']) && \is_numeric(\substr($license_info['expires'], 0, 4))) {
                    if ($expiry_datetime = DateTime::createFromFormat('Y-m-d H:i:s', $license_info['expires'])) {
                        /* translators: %s: The license expiry date */
                        $message = \sprintf(__('Your license key expired on %s.', 'barn2'), $expiry_datetime->format(\get_option('date_format')));
                    }
                }
                $renewal_link = Util::format_link($this->get_renewal_url(), __('Renew now for 20% discount.', 'barn2'), \true);
                /* translators: support for RTL, 1: the license error, 2: a link */
                $message = \sprintf(__('%1$s %2$s', 'barn2'), $message, $renewal_link);
                break;
            case 'disabled':
                $message = $this->get_license_disabled_message();
                break;
            default:
                $license_data = $this->get_license_data();
                if (!empty($license_data['error_message'])) {
                    $message = $license_data['error_message'];
                } else {
                    $message = __('Your license key is invalid.', 'barn2');
                }
                break;
        }
        return $message;
    }
    public function get_active_url()
    {
        $data = $this->get_license_data();
        return $this->clean_license_url($data['url']);
    }
    public function has_site_moved()
    {
        $active_url = $this->get_active_url();
        if (!$active_url) {
            return \false;
        }
        // Exclude overridden licenses - we don't want to automatically deactivate these or show admin notice to user.
        if (!$this->get_license_key() || $this->is_license_overridden()) {
            return \false;
        }
        $current_url = $this->get_home_url();
        $has_moved = $active_url !== $current_url;
        $license_data = $this->get_license_data();
        // If domain appears to have changed, check if current domain is in allowed domains list
        if ($has_moved) {
            // Check if API provided a list of allowed domains (for multidomain setups)
            if (!empty($license_data['allowed_domains']) && \is_array($license_data['allowed_domains'])) {
                // Clean current URL for comparison
                $cleaned_current = $this->clean_license_url(\get_option('home'));
                // Check if current domain is in the allowed list
                foreach ($license_data['allowed_domains'] as $allowed_domain) {
                    $cleaned_allowed = $this->clean_license_url($allowed_domain);
                    if ($cleaned_current === $cleaned_allowed) {
                        // Current domain is in allowed list, not actually moved
                        $has_moved = \false;
                        break;
                    }
                }
            }
        }
        // Before switching the license off, or while it's off because of a site move, try to activate the current URL.
        // This covers staging sites, which the licensing server activates without using up a site, and staging copies pushed back to live.
        $recover_current_url = $has_moved && $this->is_active() || $this->is_site_inactive();
        if ($recover_current_url || !empty($license_data['pending_release_url'])) {
            if ($this->maybe_activate_current_url($recover_current_url)) {
                return \false;
            }
        }
        $license_data = $this->get_license_data();
        if ($this->is_active() && ($has_moved || ($license_data['pending_release_url'] ?? '') === $current_url)) {
            $this->set_site_inactive();
        }
        return $has_moved;
    }
    public function get_renewal_notice()
    {
        $info = $this->get_license_info();
        return isset($info['renewal_notice']) ? $info['renewal_notice'] : '';
    }
    public function get_renewal_url($apply_discount = \true)
    {
        $discount_string = $apply_discount ? \base64_decode(self::RENEWAL_STRING) : '';
        $license_info = $this->get_license_info();
        if (!empty($license_info['item_id'])) {
            $price_id = !empty($license_info['price_id']) ? $license_info['price_id'] : 0;
            return Util::get_add_to_cart_url($license_info['item_id'], $price_id, $discount_string);
        } else {
            return Util::barn2_url('our-wordpress-plugins');
        }
    }
    public function migrate_legacy_license()
    {
        if (empty($this->legacy_db_prefix)) {
            return;
        }
        if ($this->exists()) {
            return;
        }
        $license_key = \get_option($this->legacy_db_prefix . '_license_key');
        if ($license_key && \is_string($license_key)) {
            // Migrate from legacy license data.
            $data = ['license' => $license_key, 'url' => $this->get_home_url()];
            $status = \get_option($this->legacy_db_prefix . '_license_status');
            if ('valid' === $status) {
                $data['status'] = 'active';
            } elseif ('deactivated' === $status) {
                $data['status'] = 'inactive';
            } else {
                $data['status'] = 'invalid';
            }
            // Remove legacy license data.
            \delete_option($this->legacy_db_prefix . '_license_key');
            \delete_option($this->legacy_db_prefix . '_license_status');
            \delete_option($this->legacy_db_prefix . '_license_error');
            \delete_option($this->legacy_db_prefix . '_license_debug');
            $this->set_license_data($data);
        }
    }
    private function get_home_url()
    {
        if (null === $this->home_url) {
            // We don't use home_url() here as this runs the 'home_url' filter which other plugins hook into (e.g. multi-lingual plugins).
            $this->home_url = $this->clean_license_url(\get_option('home'));
        }
        return $this->home_url;
    }
    /**
     * Cleans the URL to use for the license.
     *
     * As in EDD Software Licensing, we ignore www. and http/https in URL to prevent similar URLs causing separate license activations.
     *
     * @param string $url The URL to clean.
     * @return string Cleaned URL.
     */
    private function clean_license_url($url)
    {
        if (empty($url)) {
            return $url;
        }
        // To lowercase.
        $url = \strtolower($url);
        // Strip www.
        $url = \str_replace(['://www.', ':/www.'], '://', $url);
        // Strip scheme.
        $url = \str_replace(['http://', 'https://', 'http:/', 'https:/'], '', $url);
        // Remove trailing slash.
        $url = \untrailingslashit($url);
        return $url;
    }
    public function is_license_overridden()
    {
        $license_data = $this->get_license_data();
        return !empty($license_data['override']);
    }
    private function get_default_data()
    {
        return ['license' => '', 'status' => 'invalid', 'url' => '', 'error_code' => '', 'error_message' => '', 'license_info' => [], 'allowed_domains' => []];
    }
    private function get_license_data()
    {
        if (null === $this->license_data) {
            $license = \get_option($this->license_option, $this->get_default_data());
            if (\is_scalar($license)) {
                $license = ['license' => $license];
            }
            $this->license_data = \array_merge($this->get_default_data(), (array) $license);
        }
        return $this->license_data;
    }
    private function set_license_data(array $data)
    {
        $this->license_data = $this->sanitize_license_data($data);
        \update_option($this->license_option, $this->license_data, \false);
    }
    private function update_license_data(array $data)
    {
        $license_data = $this->get_license_data();
        // Clear any previous error before updating.
        $license_data['error_code'] = '';
        $license_data['error_message'] = '';
        // Merge current data with new $data before setting.
        $this->set_license_data(\array_merge($license_data, $data));
    }
    private function sanitize_license_data(array $data)
    {
        $default_data = $this->get_default_data();
        $data = \array_merge($default_data, $data);
        if (!$this->is_valid_status($data['status'])) {
            $data['status'] = $default_data['status'];
        }
        // License is invalid if there's no license key.
        if (empty($data['license'])) {
            $data['status'] = 'invalid';
        }
        return $data;
    }
    private function set_missing_license()
    {
        $this->set_license_data(['license' => '', 'status' => 'invalid', 'error_code' => 'missing']);
    }
    private function set_site_inactive()
    {
        $this->update_license_data(['status' => 'inactive', 'error_code' => 'site_inactive']);
    }
    /**
     * Whether the license was switched off because the site moved to a new URL.
     *
     * @return bool
     */
    private function is_site_inactive()
    {
        return $this->is_inactive() && 'site_inactive' === $this->get_error_code();
    }
    /**
     * Activates the license for the current URL after a site move, if this doesn't use up a site on the license.
     *
     * Uses the URL's existing activation if there is one (e.g. a staging copy pushed back to live). If the licensing
     * server confirms the URL isn't active, it activates the URL and keeps the activation only if the server reports
     * it as a local or staging site. Runs at most once a day for each URL, as it's called on admin page loads.
     *
     * @param bool $recover_current_url Whether site-move recovery may activate the current URL, independently of pending cleanup.
     * @return bool true if the license is now active for the current URL.
     */
    private function maybe_activate_current_url($recover_current_url)
    {
        $license_key = $this->get_license_key();
        $current_url = $this->get_home_url();
        $license_data = $this->get_license_data();
        if (!$this->start_url_check()) {
            return \false;
        }
        // Other-URL cleanup must not block an existing current activation or grant permission to reactivate it.
        $released = empty($license_data['pending_release_url']) || $this->release_url($license_data['pending_release_url']);
        if (!$recover_current_url || !$released && $license_data['pending_release_url'] === $current_url) {
            return \false;
        }
        $api_result = $this->license_api->check_license($license_key, $this->item_id, $current_url, $this->license_group);
        if (!$this->is_valid_api_result($api_result)) {
            // Only activate when the server confirms the URL isn't active. After a failed check, the URL may already be
            // active (e.g. on production), and releasing a non-local activation below would remove it.
            if (!$released || !$this->is_inactive_api_result($api_result)) {
                return \false;
            }
            // Don't activate and release the same URL every day once we know it uses up a site.
            if (isset($license_data['non_local_url']) && $current_url === $license_data['non_local_url']) {
                return \false;
            }
            // The server may save this activation even if its response never reaches us.
            $this->set_license_data(\array_merge($this->get_license_data(), ['pending_release_url' => $current_url]));
            $api_result = $this->license_api->activate_license($license_key, $this->item_id, $current_url, $this->license_group);
            if (!$this->is_valid_api_result($api_result)) {
                return \false;
            }
            // Leave activations that use up a site, such as a new live domain, to the user.
            if (empty($api_result->response->is_local)) {
                $this->set_license_data(\array_merge($this->get_license_data(), ['non_local_url' => $current_url]));
                $this->release_url($current_url);
                return \false;
            }
        }
        $license_data = $this->get_active_license_data($api_result->response);
        $license_data['url'] = $current_url;
        $license_data['license_info'] = $this->format_license_info($api_result->response);
        $license_data['non_local_url'] = '';
        $license_data['pending_release_url'] = $released ? '' : $this->get_license_data()['pending_release_url'];
        $this->update_license_data($license_data);
        \do_action("barn2_license_activated_{$this->item_id}", $license_key, $current_url);
        return \true;
    }
    /**
     * Deactivates a URL that was activated automatically. If the request fails, the URL is stored so the release is retried.
     *
     * @param string $url The URL to release.
     * @return bool true if removal or the absence of a paid activation was confirmed.
     */
    private function release_url($url)
    {
        $api_result = $this->license_api->deactivate_license($this->get_license_key(), $this->item_id, $url);
        $released = $api_result->success && \true === ($api_result->response->success ?? \false) && 'deactivated' === ($api_result->response->license ?? '');
        // A lost response can follow a successful removal. Check before forgetting the obligation.
        if (!$released) {
            $api_result = $this->license_api->check_license($this->get_license_key(), $this->item_id, $url, $this->license_group);
            $released = $this->is_inactive_api_result($api_result);
        }
        // set_license_data() keeps the error code, so the license stays marked as switched off by a site move.
        $this->set_license_data(\array_merge($this->get_license_data(), ['pending_release_url' => $released ? '' : $url]));
        return $released;
    }
    /**
     * Starts one daily automatic recovery or cleanup attempt for the current URL.
     *
     * @return bool
     */
    private function start_url_check()
    {
        $current_url = $this->get_home_url();
        $transient = 'barn2_license_url_checked_' . $this->item_id;
        if (\get_transient($transient) === $current_url) {
            return \false;
        }
        \set_transient($transient, $current_url, \DAY_IN_SECONDS);
        return \true;
    }
    /**
     * Whether a check proves the URL has no active paid activation.
     * An inactive license alone can still have activation rows on the server.
     *
     * @param \stdClass $api_result The result from the license API.
     * @return bool
     */
    private function is_inactive_api_result($api_result)
    {
        if (!$api_result->success || !isset($api_result->response->license)) {
            return \false;
        }
        $response = $api_result->response;
        return 'site_inactive' === $response->license || 'inactive' === $response->license && isset($response->site_count) && \is_numeric($response->site_count) && 0.0 === (float) $response->site_count;
    }
    /**
     * Whether an API result states that the license is valid for the URL it was sent for.
     *
     * @param \stdClass $api_result The result from the license API.
     * @return bool
     */
    private function is_valid_api_result($api_result)
    {
        return $api_result->success && isset($api_result->response->license) && 'valid' === $api_result->response->license;
    }
    /**
     * Gets the license data to store from an API response for a valid license.
     *
     * @param \stdClass $response The API response.
     * @return array
     */
    private function get_active_license_data($response)
    {
        $license_data = ['status' => 'active'];
        if (isset($response->bonus_downloads)) {
            $license_data['bonus_downloads'] = $response->bonus_downloads;
        }
        // Store allowed domains if provided by API (for multidomain support)
        if (isset($response->allowed_domains) && \is_array($response->allowed_domains)) {
            $license_data['allowed_domains'] = $response->allowed_domains;
        }
        return $license_data;
    }
    private function format_license_info($api_response)
    {
        $info = [];
        // License info should always return the expiry date, so it's considered valid if this is present.
        if (isset($api_response->expires)) {
            // Cast response to array.
            $info = (array) $api_response;
            // Remove the stuff we don't need.
            unset($info['success'], $info['license'], $info['checksum'], $info['error']);
        }
        return $info;
    }
    public function get_license_info()
    {
        $data = $this->get_license_data();
        return isset($data['license_info']) ? $data['license_info'] : [];
    }
    private function set_status($status)
    {
        // Status is sanitized during update_license_data().
        $this->update_license_data(['status' => $status]);
    }
    private function is_valid_status($status)
    {
        return $status && \in_array($status, ['active', 'inactive', 'expired', 'disabled', 'invalid']);
    }
    private function to_license_status($api_license_status)
    {
        if ('valid' === $api_license_status) {
            return 'active';
        } elseif (\in_array($api_license_status, ['inactive', 'site_inactive'])) {
            return 'inactive';
        } elseif (\in_array($api_license_status, ['expired', 'disabled'])) {
            return $api_license_status;
        }
        return 'invalid';
    }
    private function get_license_inactive_message()
    {
        return __('Your license key is not active. Please reactivate or save the settings.', 'barn2');
    }
    private function get_license_expired_message()
    {
        return __('Your license key has expired.', 'barn2');
    }
    private function get_license_disabled_message()
    {
        return \sprintf(
            /* translators: 1: purchase link start, 2: purchase link end. */
            __('Your license key has been disabled. Please %1$spurchase a new license key%2$s to continue using the plugin.', 'barn2'),
            Util::format_link_open($this->get_renewal_url(\false), \true),
            '</a>'
        );
    }
    public function get_bonus_downloads()
    {
        $license_data = $this->get_license_data();
        return $license_data['bonus_downloads'] ?? [];
    }
    /**
     * Retrieves a link to upgrade the customer's current license
     * to another version, if applicable. This link is updated with
     * each activation and check_license endpoint request. Not all
     * licenses will return an 'upgrade' property, so ensure your
     * usage can handle an empty return value.
     *
     * @since 2.4.1
     * @return string|null
     */
    public function get_upgrade_link()
    {
        $license_data = $this->get_license_data();
        return $license_data['license_info']['upgrade'] ?? null;
    }
}
