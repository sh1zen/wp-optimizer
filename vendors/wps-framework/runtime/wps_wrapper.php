<?php
/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

namespace WPS\core;

class wps_wrapper
{
    /** @var array<string, self> */
    private static array $registered = [];

    public ?Services $services = null;

    public ?Cache $cache = null;

    public ?Storage $storage = null;

    public ?Settings $settings = null;

    public ?CronForModules $cron = null;

    public ?Ajax $ajax = null;

    public ?Options $options = null;

    public ?ModuleHandler $moduleHandler = null;

    private string $context = '';

    private string $table_name = '';

    /** @var array|string|null */
    private $module_catalog = null;

    private string $activation_module = '';

    private ?string $cron_settings_path = null;

    private bool $services_enabled = false;
    private bool $cache_enabled = false;
    private bool $storage_enabled = false;
    private bool $ajax_enabled = false;

    public static function registered(string $context): ?self
    {
        return self::$registered[$context] ?? null;
    }

    public static function registered_names(): array
    {
        return array_keys(self::$registered);
    }

    public function set_name(string $name): self
    {
        $this->assert_unregistered();
        $this->context = $name;

        return $this;
    }

    public function set_table(string $table_name): self
    {
        $this->assert_unregistered();
        $this->table_name = $table_name;

        return $this;
    }

    public function set_module_catalog(string $path): self
    {
        $this->assert_unregistered();
        $this->module_catalog = $path;

        return $this;
    }

    public function set_module_catalog_data(array $catalog): self
    {
        $this->assert_unregistered();
        $this->module_catalog = $catalog;

        return $this;
    }

    public function set_activation_module(string $slug): self
    {
        $this->assert_unregistered();
        $this->activation_module = $slug;

        return $this;
    }

    public function set_cron_settings_path(string $path): self
    {
        $this->assert_unregistered();
        $this->cron_settings_path = $path;

        return $this;
    }

    public function enable_services(): self
    {
        $this->assert_unregistered();
        $this->services_enabled = true;

        return $this;
    }

    public function enable_cache(): self
    {
        $this->assert_unregistered();
        $this->cache_enabled = true;

        return $this;
    }

    public function enable_storage(): self
    {
        $this->assert_unregistered();
        $this->storage_enabled = true;

        return $this;
    }

    public function enable_ajax(): self
    {
        $this->assert_unregistered();
        $this->ajax_enabled = true;

        return $this;
    }

    public function configure(): self
    {
        if (trim($this->context) === '' || $this->context === 'dump') {
            throw new \InvalidArgumentException('Set a valid WPS context name with set_name() before calling configure().');
        }

        $registered = self::registered($this->context);
        if ($registered === $this) {
            return $this;
        }
        if ($registered !== null) {
            throw new \LogicException("WPS context '$this->context' is already registered.");
        }

        if ($this->module_catalog === null && ($this->activation_module !== '' || $this->cron_settings_path !== null)) {
            throw new \LogicException('Configure a module catalog before setting the activation module or enabling cron.');
        }

        wps_core()->meter->lap("$this->context-loading");

        // Components look up this context through wps() during setup.
        self::$registered[$this->context] = $this;
        try {
            $this->setup();
        }
        catch (\Throwable $error) {
            unset(self::$registered[$this->context]);
            throw $error;
        }

        return $this;
    }

    private function assert_unregistered(): void
    {
        if (self::registered($this->context) === $this) {
            throw new \LogicException("WPS context '$this->context' is already configured.");
        }
    }

    private function setup(): void
    {
        if ($this->services_enabled and is_null($this->services)) {
            $this->services = new Services();
            $this->services->register('html_output_buffer', static function (): HtmlOutputBuffer {
                return new HtmlOutputBuffer();
            });
        }

        if (($this->cache_enabled || $this->table_name !== '') && is_null($this->cache)) {
            $this->cache = new Cache($this->context, defined('WP_PERSISTENT_CACHE') and WP_PERSISTENT_CACHE);
        }

        if ($this->storage_enabled and is_null($this->storage)) {
            $this->storage = new Storage($this->context);
        }

        if ($this->table_name !== '' && is_null($this->options)) {
            $this->options = new Options($this->context, $this->table_name);
        }

        if (is_null($this->settings)) {
            $this->settings = new Settings($this->context);
        }

        if ($this->module_catalog !== null && is_null($this->moduleHandler)) {
            $this->moduleHandler = new ModuleHandler($this->context, $this->module_catalog, $this->activation_module);
        }

        if ($this->ajax_enabled and wp_doing_ajax() and is_null($this->ajax)) {
            $this->ajax = new Ajax($this->context);
        }

        if ($this->cron_settings_path !== null && is_null($this->cron)) {
            $this->cron = new CronForModules($this->context, $this->cron_settings_path);
        }
    }

    public function switch_to_blog(bool $create_options_table = false): void
    {
        if ($this->cache_enabled || $this->table_name !== '') {
            $this->cache = new Cache($this->context, defined('WP_PERSISTENT_CACHE') and WP_PERSISTENT_CACHE);
        }

        if ($this->storage_enabled) {
            $this->storage = new Storage($this->context);
        }

        $this->settings = new Settings($this->context);

        if ($this->table_name !== '') {
            $this->options = new Options($this->context, $this->table_name, $this->cache, $create_options_table);
        }

        if ($this->module_catalog !== null) {
            $this->moduleHandler = new ModuleHandler($this->context, $this->module_catalog, $this->activation_module);
        }

        if ($this->cron_settings_path !== null) {
            $this->cron = new CronForModules($this->context, $this->cron_settings_path);
        }
    }

    public function __get($name)
    {
        wps_debug_log("WPS Framework >> object $name not defined");
    }
}
