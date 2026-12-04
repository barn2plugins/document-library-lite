<?php

namespace Barn2\Plugin\Document_Library\Dependencies\Lib\Usage;

use Barn2\Plugin\Document_Library\Dependencies\Lib\Plugin\License\License;
use Barn2\Plugin\Document_Library\Dependencies\Lib\Registerable;
use Barn2\Plugin\Document_Library\Dependencies\Lib\Service\Standard_Service;
/**
 * Sends a usage snapshot for a plugin, once. It is sent again only when the plugin raises
 * 'snapshot_version' (a new version of what it collects).
 *
 * This class is deliberately generic. It owns only what every plugin shares: scheduling, retrying a failed
 * send, a temporary retry ID and the common context fields. What a plugin reports lives in
 * its own Snapshot_Collector, and every value is checked against that collector's schema first.
 *
 * Sites can switch it off with the 'barn2_usage_snapshot_enabled' filter.
 *
 * New installs send nothing. The plugin's 'license' is required (nothing is registered without it): the first time this runs on a site, no stored license key
 * means a new install (skipped for good, across snapshot versions, and an event queued by an earlier release is
 * removed), while a key (even an inactive or expired one) means an existing customer who has just updated. Register the service for every site, not only licensed ones, so this decision happens on the
 * first load.
 *
 * Usage:
 *
 *     $this->add_service( 'usage_snapshot', new Usage_Snapshot( [
 *         'plugin_slug'      => 'wpo',
 *         'plugin_file'      => $plugin->get_file(),
 *         'plugin_version'   => $plugin->get_version(),
 *         'snapshot_version' => 1,
 *         'collector'        => new My_Snapshot_Collector(),
 *         'license'          => $plugin->get_license(),
 *     ] ) );
 *
 * @package   Barn2\barn2-lib
 * @author    Barn2 Plugins <support@barn2.com>
 * @license   GPL-3.0
 * @copyright Barn2 Media Ltd
 */
class Usage_Snapshot implements Registerable, Standard_Service
{
    const ENDPOINT = 'https://api.barn2.com/wp-json/usage/v1/snapshot';
    // Use the 'barn2_usage_snapshot_endpoint' filter to test against a local or staging site.
    const TOKEN = 'barn2-snap-9x2k';
    // Public in the source: spam protection only, not a secret.
    const MAX_ATTEMPTS = 5;
    const SEND_WINDOW = 3 * \DAY_IN_SECONDS;
    // The send happens at a random time within this window.
    /**
     * @var array
     */
    private $args;
    /**
     * Why the current attempt failed (a fixed code, never site data). Read by record_status().
     *
     * @var string
     */
    private $failure = '';
    /**
     * The kind of error behind $failure: an exception class or a WP_Error code. Never a message, which could hold paths.
     *
     * @var string
     */
    private $failure_detail = '';
    /**
     * @param array $args {
     *     @type string             $plugin_slug      Short unique key, e.g. 'wpo'. Names the cron hook and options, and is sent as the plugin code.
     *     @type string             $plugin_file      The plugin's main file. The event is removed on deactivation.
     *     @type string             $plugin_version   The plugin version.
     *     @type int                $snapshot_version Version of the data collected. Sent once per version, so bump it to collect again.
     *     @type Snapshot_Collector $collector        What the plugin reports.
     *     @type License            $license          The plugin's license (required). A site with no license key stored the first time
     *                                                this runs is a new install and sends nothing (see is_first_install()).
     * }
     */
    public function __construct(array $args)
    {
        $this->args = \wp_parse_args($args, ['plugin_slug' => '', 'plugin_file' => '', 'plugin_version' => '', 'snapshot_version' => 1, 'collector' => null, 'license' => null]);
    }
    public function register()
    {
        if (!$this->args['plugin_slug'] || !$this->args['collector'] instanceof Snapshot_Collector || !$this->args['license'] instanceof License) {
            return;
        }
        \add_action($this->cron_hook(), [$this, 'send']);
        \add_action('init', [$this, 'maybe_schedule']);
        if ($this->args['plugin_file']) {
            \register_deactivation_hook($this->args['plugin_file'], [$this, 'unschedule']);
        }
    }
    public function is_enabled() : bool
    {
        return (bool) \apply_filters('barn2_usage_snapshot_enabled', \true, $this->args['plugin_slug']);
    }
    public function maybe_schedule()
    {
        // Before the enabled and pending-event checks, so the decision is always recorded and old events are removed.
        $first_install = $this->is_first_install();
        if (!$this->is_enabled() || $first_install) {
            if (\wp_next_scheduled($this->cron_hook())) {
                $this->unschedule();
            }
            return;
        }
        // The scheduled event is checked first: the cron list is already loaded, whereas "done" is an option that does not
        // exist until the snapshot has been sent, which can cost a database query on every page load.
        if (\wp_next_scheduled($this->cron_hook()) || $this->is_done()) {
            return;
        }
        // A random time within the window, so sites don't all report at once.
        \wp_schedule_single_event(\time() + \wp_rand(5 * \MINUTE_IN_SECONDS, self::SEND_WINDOW), $this->cron_hook());
    }
    public function unschedule()
    {
        \wp_clear_scheduled_hook($this->cron_hook());
        \delete_option($this->option('attempts'));
        // A fresh start if it is switched back on.
    }
    /**
     * Build and send the snapshot. It is sent once per snapshot_version.
     *
     * On failure it retries a day later, up to MAX_ATTEMPTS, then gives up until the plugin raises
     * snapshot_version. A receiver can use the temporary snapshot_id to detect retries after a lost response.
     */
    public function send()
    {
        if (!$this->is_enabled() || $this->is_first_install()) {
            $this->unschedule();
            return;
        }
        if ($this->is_done()) {
            return;
        }
        // Count the attempt before collecting anything. If the collector crashes or runs out of time on a very large
        // site, this request never reaches the end, so counting afterwards would retry for ever.
        $attempts = $this->attempts_so_far() + 1;
        if ($attempts > self::MAX_ATTEMPTS) {
            // The last attempt never recorded a result, so it did not finish (a crash or a timeout).
            $previous = $this->get_status();
            $this->give_up('attempting' === ($previous['state'] ?? '') ? 'interrupted' : (string) ($previous['reason'] ?? 'unknown'), $attempts - 1);
            return;
        }
        // Stored with the version, so failures of an older snapshot_version never count against a newer one.
        \update_option($this->option('attempts'), ['version' => (int) $this->args['snapshot_version'], 'count' => $attempts], \false);
        $this->record_status('attempting', '', $attempts);
        // Replaced below. If it is still here next time, the attempt did not finish.
        $this->failure = '';
        $this->failure_detail = '';
        $payload = $this->collect_payload();
        $body = null;
        if (null !== $payload) {
            $payload['snapshot_id'] = $this->snapshot_id();
            if (null === $payload['snapshot_id']) {
                $this->failure = 'id_unavailable';
            } else {
                $body = $this->encode($payload);
                // Encoded once: this is the size check and the request body.
            }
        }
        if ($this->post($body)) {
            $this->mark_done();
            $this->record_status('sent', '', $attempts);
            return;
        }
        $reason = $this->failure ? $this->failure : 'unknown';
        if ($attempts < self::MAX_ATTEMPTS) {
            $this->record_status('retrying', $reason, $attempts);
            // A page load during this send may already have scheduled one (WordPress removes the running event first).
            if (!\wp_next_scheduled($this->cron_hook())) {
                \wp_schedule_single_event(\time() + \DAY_IN_SECONDS, $this->cron_hook());
            }
            return;
        }
        $this->give_up($reason, $attempts);
    }
    /**
     * Attempts already made for the current snapshot_version. An older version's count (or the plain number older
     * releases stored) counts as zero.
     */
    private function attempts_so_far() : int
    {
        $stored = \get_option($this->option('attempts'));
        if (\is_array($stored) && (int) ($stored['version'] ?? 0) === (int) $this->args['snapshot_version']) {
            return \max(0, (int) ($stored['count'] ?? 0));
        }
        return 0;
    }
    /**
     * Stop trying for this snapshot_version, and keep the reason so it can be diagnosed later.
     */
    private function give_up(string $reason, int $attempts)
    {
        $this->mark_done();
        $this->record_status('gave_up', $reason, $attempts);
    }
    /**
     * What happened to this plugin's snapshot on this site, or null if nothing has been attempted yet. For support
     * and debugging only: it is stored on the site and never sent.
     *
     * @return array|null {
     *     @type string $state    'attempting', 'retrying', 'sent', 'gave_up' or 'skipped' (reason 'first_install').
     *     @type string $reason   Why the last attempt failed. A fixed code: 'collector_failed', 'collector_invalid',
     *                            'payload_too_large', 'encoding_failed', 'id_unavailable', 'request_failed', 'http_<status>'
     *                            or 'interrupted'.
     *     @type string $detail   The kind of error (an exception class or WP_Error code), when there is one.
     *     @type int    $attempts How many attempts have been made.
     *     @type int    $version  The snapshot_version this is about.
     *     @type int    $time     When it was recorded (Unix time).
     * }
     */
    public function get_status() : ?array
    {
        $status = \get_option($this->option('status'));
        return \is_array($status) ? $status : null;
    }
    private function record_status(string $state, string $reason, int $attempts)
    {
        $detail = $this->failure_detail;
        \update_option($this->option('status'), ['state' => $state, 'reason' => $reason, 'detail' => $detail, 'attempts' => $attempts, 'version' => (int) $this->args['snapshot_version'], 'time' => \time()], \false);
    }
    /**
     * Whether this site is a new install, which sends nothing. Decided once, the first time this runs, and stored apart from
     * done_version so it holds for every later snapshot_version. Customers who update from a release without the snapshot
     * already have a license key stored (even if inactive or expired), so they report. A new install has no key yet. A site
     * that already has a status was reporting before this check existed, so it is never excluded.
     */
    private function is_first_install() : bool
    {
        global $wpdb;
        $option = $this->option('first_install');
        $stored = \get_option($option);
        if ('yes' !== $stored && 'no' !== $stored) {
            $decision = null === $this->get_status() && '' === (string) $this->args['license']->get_license_key() ? 'yes' : 'no';
            // add_option() can overwrite a concurrent insert when its option cache is stale.
            // The unique option_name index makes this insert preserve the first decision.
            $inserted = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", $option, $decision, 'yes'));
            \wp_cache_delete($option, 'options');
            \wp_cache_delete('notoptions', 'options');
            \wp_cache_delete('alloptions', 'options');
            // Read the winner directly: this request may still have cached the option as missing.
            $stored = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option));
            if (1 === $inserted && 'yes' === $stored) {
                $this->record_status('skipped', 'first_install', 0);
            }
        }
        // Do not send unless a stored decision explicitly allows it.
        return 'no' !== $stored;
    }
    /**
     * Whether this snapshot_version has already been dealt with (sent, or given up on).
     */
    private function is_done() : bool
    {
        return (int) \get_option($this->option('done_version'), 0) >= (int) $this->args['snapshot_version'];
    }
    private function mark_done()
    {
        // Autoloaded on purpose: it is read on every page load, so it should come with the other options and not cost a query.
        \update_option($this->option('done_version'), (int) $this->args['snapshot_version'], \true);
        \delete_option($this->option('attempts'));
        \delete_option($this->option('id'));
    }
    /**
     * The data that would be sent, or null if the collector failed. Safe to call for a preview: it sends
     * and schedules nothing. The preview ID is not saved or used for sending.
     */
    public function build_payload() : ?array
    {
        $payload = $this->collect_payload();
        return null !== $payload && null !== $this->encode($payload) ? $payload : null;
    }
    /**
     * The collected data plus the shared fields, or null if the collector failed. Not checked for size: encode() does
     * that, so sending only has to encode the payload once.
     */
    private function collect_payload() : ?array
    {
        /** @var Snapshot_Collector $collector */
        $collector = $this->args['collector'];
        try {
            $data = $collector->collect();
        } catch (\Throwable $e) {
            $this->failure = 'collector_failed';
            $this->failure_detail = \get_class($e);
            return null;
        }
        if (!\is_array($data)) {
            $this->failure = 'collector_invalid';
            // Null or not an array: the collector could not read its data.
            return null;
        }
        // Site, store and common fields come last so a collector can never override them.
        return \array_merge(Snapshot_Schema::sanitize($data, $collector->schema()), $this->site_fields(), $this->store_fields(), $this->common_fields());
    }
    /**
     * The JSON to send, or null (with the reason in $this->failure) if the payload cannot be encoded or is too big.
     * The limit is on the whole payload. A partial snapshot is never sent: this attempt fails instead.
     */
    private function encode(array $payload) : ?string
    {
        $json = \wp_json_encode($payload);
        if (!\is_string($json)) {
            $this->failure = 'encoding_failed';
            return null;
        }
        if (\strlen($json) > Snapshot_Schema::MAX_BYTES) {
            $this->failure = 'payload_too_large';
            return null;
        }
        return $json;
    }
    /**
     * What the site is built with: theme and page builders. Sent for every site, store or not.
     *
     * Every value is a fixed label (anything unknown is 'other'), so a custom theme name never leaves the site.
     */
    private function site_fields() : array
    {
        $themes = ['twentytwentyfive', 'twentytwentyfour', 'twentytwentythree', 'twentytwentytwo', 'twentytwentyone', 'twentytwenty', 'twentynineteen', 'storefront', 'astra', 'kadence', 'generatepress', 'oceanwp', 'hello-elementor', 'blocksy', 'neve', 'divi', 'avada', 'flatsome', 'woodmart', 'enfold', 'the7', 'salient', 'porto', 'bricks', 'shoptimizer', 'betheme', 'bridge', 'impreza', 'sydney', 'botiga', 'zakra', 'other'];
        $theme = \strtolower(\get_template());
        // The parent theme, so a child theme counts as its parent.
        return Snapshot_Schema::sanitize(['theme' => \in_array($theme, $themes, \true) ? $theme : 'other', 'block_theme' => \function_exists('wp_is_block_theme') && \wp_is_block_theme(), 'child_theme' => \is_child_theme(), 'environment' => \wp_get_environment_type(), 'page_builders' => $this->active_page_builders()], ['theme' => ['type' => 'enum', 'values' => $themes], 'block_theme' => ['type' => 'bool'], 'child_theme' => ['type' => 'bool'], 'environment' => ['type' => 'enum', 'values' => ['production', 'staging', 'development', 'local']], 'page_builders' => ['type' => 'enum_list', 'values' => ['elementor', 'divi', 'beaver-builder', 'wpbakery', 'breakdance', 'bricks', 'oxygen']]]);
    }
    /**
     * What kind of store this is, for sites running WooCommerce. Empty when WooCommerce is not active, so
     * nothing here is sent for a site that is not a store.
     *
     * Every value is a fixed label or a size bucket, and goes through the same schema filter as a plugin's
     * data. We read WooCommerce's own setup answers (industry, product types and so on) and never anything the
     * merchant typed (the free-text industry description and the store email are not read). Sites that skipped
     * WooCommerce's setup simply have no setup answers.
     */
    private function store_fields() : array
    {
        if (!\defined('WC_VERSION') || !\function_exists('WC')) {
            return [];
        }
        $profile = \get_option('woocommerce_onboarding_profile');
        $profile = \is_array($profile) ? $profile : [];
        $data = [
            'store_products' => $this->count_bucket((int) (\wp_count_posts('product')->publish ?? 0), [0, 10, 50, 200, 1000]),
            // So a blank setup answer is not read as a real one. WooCommerce sets 'completed' or 'skipped' on the profile.
            'store_wizard_completed' => isset($profile['completed']) && \true === $profile['completed'],
        ];
        if (\function_exists('wc_orders_count')) {
            $data['store_orders'] = $this->count_bucket((int) \wc_orders_count('completed') + (int) \wc_orders_count('processing'), [0, 10, 100, 1000]);
        }
        // WooCommerce's setup answers. The slugs are the ones in WooCommerce's own setup lists.
        foreach (['industry' => 'store_industry', 'product_types' => 'store_product_types', 'selling_platforms' => 'store_previous_platforms'] as $key => $field) {
            $items = $profile[$key] ?? null;
            $items = \is_string($items) ? \explode(',', $items) : $items;
            // The setup stores platforms as a comma list.
            if (!empty($items) && \is_array($items)) {
                $data[$field] = $this->profile_slugs($items);
            }
        }
        if (!empty($profile['selling_online_answer']) && \is_string($profile['selling_online_answer'])) {
            $data['store_sells_online'] = \strtolower($profile['selling_online_answer']);
        }
        return Snapshot_Schema::sanitize($data, ['store_industry' => ['type' => 'enum_list', 'values' => ['fashion-apparel-accessories', 'health-beauty', 'electronics-computers', 'food-drink', 'home-furniture-garden', 'cbd-other-hemp-derived-products', 'education-and-learning', 'sports-and-recreation', 'arts-and-crafts', 'other']], 'store_product_types' => ['type' => 'enum_list', 'values' => ['physical', 'downloads', 'subscriptions', 'memberships', 'bookings', 'product-bundles', 'product-add-ons', 'other']], 'store_sells_online' => ['type' => 'enum', 'values' => ['yes_im_selling_online', 'no_im_selling_offline', 'im_selling_both_online_and_offline']], 'store_previous_platforms' => ['type' => 'enum_list', 'values' => ['amazon', 'ebay', 'etsy', 'shopify', 'squarespace', 'wix', 'wordpress', 'bigcommerce', 'other']], 'store_products' => ['type' => 'enum', 'values' => ['0', '1-10', '11-50', '51-200', '201-1000', '1000+']], 'store_orders' => ['type' => 'enum', 'values' => ['0', '1-10', '11-100', '101-1000', '1000+']], 'store_wizard_completed' => ['type' => 'bool']]);
    }
    /**
     * Slugs from one of WooCommerce's setup answers. Items are slugs or arrays with a 'slug' (and sometimes a
     * free-text 'detail', which is never read).
     */
    private function profile_slugs(array $items) : array
    {
        $slugs = [];
        foreach ($items as $item) {
            $slug = \is_array($item) ? $item['slug'] ?? '' : $item;
            if (\is_string($slug) && '' !== $slug) {
                $slugs[] = \str_replace('_', '-', \strtolower($slug));
            }
        }
        return $slugs;
    }
    /**
     * A count as a size bucket, never the exact number. $limits are the upper bounds of each bucket, e.g.
     * [ 0, 10, 50 ] gives '0', '1-10', '11-50' and '50+'.
     */
    private function count_bucket(int $count, array $limits) : string
    {
        $previous = 0;
        foreach ($limits as $i => $limit) {
            if ($count <= $limit) {
                return 0 === $i ? (string) $limit : $previous + 1 . '-' . $limit;
            }
            $previous = $limit;
        }
        return $previous . '+';
    }
    /**
     * Page builders that are active right now, from a fixed list. An empty list means none.
     */
    private function active_page_builders() : array
    {
        $builders = ['elementor' => \defined('Barn2\\Plugin\\Document_Library\\Dependencies\\ELEMENTOR_VERSION'), 'divi' => \defined('Barn2\\Plugin\\Document_Library\\Dependencies\\ET_BUILDER_VERSION') || \defined('Barn2\\Plugin\\Document_Library\\Dependencies\\ET_BUILDER_PLUGIN_VERSION'), 'beaver-builder' => \defined('Barn2\\Plugin\\Document_Library\\Dependencies\\FL_BUILDER_VERSION'), 'wpbakery' => \defined('Barn2\\Plugin\\Document_Library\\Dependencies\\WPB_VC_VERSION'), 'breakdance' => \defined('Barn2\\Plugin\\Document_Library\\Dependencies\__BREAKDANCE_VERSION'), 'bricks' => \defined('Barn2\\Plugin\\Document_Library\\Dependencies\\BRICKS_VERSION'), 'oxygen' => \defined('Barn2\\Plugin\\Document_Library\\Dependencies\\CT_VERSION')];
        return \array_keys(\array_filter($builders));
    }
    /**
     * The fields every plugin reports.
     */
    private function common_fields() : array
    {
        return ['token' => self::TOKEN, 'plugin' => $this->args['plugin_slug'], 'snapshot_version' => (int) $this->args['snapshot_version'], 'snapshot_id' => \wp_generate_uuid4(), 'plugin_version' => (string) $this->args['plugin_version'], 'wp_version' => \get_bloginfo('version'), 'wc_version' => \defined('WC_VERSION') ? \WC_VERSION : '', 'php_version' => \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION, 'locale' => \get_locale(), 'multisite' => \is_multisite()];
    }
    private function post(?string $body) : bool
    {
        if (null === $body) {
            return \false;
            // The reason is already in $this->failure.
        }
        $response = \wp_remote_post(\apply_filters('barn2_usage_snapshot_endpoint', self::ENDPOINT), [
            'timeout' => 20,
            // Never follow a redirect: WordPress turns a redirected POST into a GET, and a page that answers that with 200
            // would be counted as a successful send when no data arrived.
            'redirection' => 0,
            'user-agent' => 'Barn2-Usage-Snapshot/1.0',
            'headers' => ['Content-Type' => 'application/json'],
            'body' => $body,
        ]);
        if (\is_wp_error($response)) {
            $this->failure = 'request_failed';
            $this->failure_detail = \sanitize_key((string) $response->get_error_code());
            return \false;
        }
        // The API answers a plain 200 (also for a retry of a snapshot it already has). Anything else is a failure.
        $code = (int) \wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 300) {
            return \true;
        }
        $this->failure = 'http_' . $code;
        return \false;
    }
    /**
     * A random ID for this snapshot version, retained only while sending is in progress.
     */
    private function snapshot_id() : ?string
    {
        $option = $this->option('id');
        $version = (int) $this->args['snapshot_version'];
        $state = \get_option($option);
        if (!\is_array($state) || ($state['version'] ?? null) !== $version || empty($state['id']) || !\is_string($state['id'])) {
            $new_state = ['version' => $version, 'id' => \wp_generate_uuid4()];
            if (\false === $state) {
                \add_option($option, $new_state, '', \false);
            } else {
                \update_option($option, $new_state, \false);
            }
            $state = \get_option($option);
        }
        if (!\is_array($state) || ($state['version'] ?? null) !== $version || empty($state['id']) || !\is_string($state['id'])) {
            \error_log('Barn2 usage snapshot: could not store the temporary retry ID.');
            return null;
        }
        return $state['id'];
    }
    private function cron_hook() : string
    {
        return $this->option('send');
    }
    private function option(string $key) : string
    {
        return 'barn2_usage_snapshot_' . \sanitize_key($this->args['plugin_slug']) . '_' . $key;
    }
}
