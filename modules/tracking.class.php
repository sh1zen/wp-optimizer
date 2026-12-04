<?php
/**
 * Tracking.
 *
 * @author    sh1zen
 * @copyright Copyright (C) 2024.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 *
 * @package WPOptimizer
 */

namespace WPOptimizer\modules;

use WPS\modules\Module;

/**
 * Mod tracking class.
 */
class Mod_Tracking extends Module
{

    /**
     * Context.
     *
     * @var string
     */
    protected string $context = 'wpopt';

    /**
     * Setting fields.
     *
     * @param string $filter Filter.
     * @return array
     */
    protected function setting_fields($filter = ''): array
    {
        return $this->group_setting_fields(

            $this->group_setting_fields(
                $this->setting_field(__('General', 'wp-optimizer'), false, "separator"),
                $this->setting_field(__('Allow tracking errors', 'wp-optimizer'), "errors", "checkbox"),
                $this->setting_field(__('Allow tracking usage', 'wp-optimizer'), "usage", "checkbox"),
            ),
        );
    }

    /**
     * Infos.
     *
     * @return array
     */
    protected function infos(): array
    {
        return [
            'errors' => __('If enabled, this feature allow sending report about THIS plugin errors, we will never collect any personal data.', 'wp-optimizer'),
            'usage'  => __('If enabled, this feature allow sending report about THIS plugin features used, just to know witch features are useful.', 'wp-optimizer'),
        ];
    }
}

