<?php namespace Mercator\AssetVar;

use System\Classes\PluginBase;
use Cms\Models\ThemeData;
use Artisan;
use Log;
use Flash;

class Plugin extends PluginBase
{
    /**
     * Returns information about this plugin.
     */
    public function pluginDetails()
    {
        return [
            'name'        => 'AssetVar Manager',
            'description' => 'Writes site.yaml assetVars into theme-variables.less in assets/less of the current theme directory.',
            'author'      => 'Helmut Kaufmann (software@mercator.li)',
            'icon'        => 'icon-edit'
        ];
    }

    /**
     * Register the custom console command.
     */
    public function register()
    {
        $this->registerConsoleCommand(
            'mercator:export-vars', 
            \Mercator\AssetVar\Console\ExportThemeVars::class
        );
    }

    /**
     * Boot method, called right before the request route.
     */
    public function boot()
    {
        // Extend the ThemeData model to hook into the saving process
        ThemeData::extend(function($model) {
            $model->bindEvent('model.afterSave', function() use ($model) {
                try {
                    // Capture the raw POST data directly from the browser request
                    $postData = post('ThemeData');

                    // Execute the export command (PHP logic only, no Vite/Node involved here)
                    Artisan::call('mercator:export-vars', [
                        '--data' => $postData ? json_encode($postData) : null
                    ]);
                } catch (\Exception $e) {
                    Log::error("assetVar export failed: " . $e->getMessage());
                    Flash::error('assetVar export failed:.');
                }
            });
        });
    }
}