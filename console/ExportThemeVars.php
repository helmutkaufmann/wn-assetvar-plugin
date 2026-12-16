<?php namespace Mercator\AssetVar\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputOption;
use Cms\Classes\Theme;
use Cms\Models\ThemeData;
use Yaml;
use File;
use Cache;
use Process;
use Log;
use Flash;

class ExportThemeVars extends Command
{
    /**
     * @var string The console command name.
     */
    protected $name = 'mercator:export-vars';

    /**
     * @var string The console command description.
     */
    protected $description = 'Exports site.yaml assetVars using Cache to detect changes.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $theme = Theme::getActiveTheme();
        if (!$theme) {
            $this->error("No active theme found.");
            return 0;
        }

        $yamlPath = $theme->getPath() . '/site.yaml';
        if (!File::exists($yamlPath)) {
            $this->warn("site.yaml not found.");
            return 0;
        }

        $config = Yaml::parseFile($yamlPath);
        $fields = $config['tabs']['fields'] ?? [];

        // Determine Data Source (Priority: Passed Option > Database > YAML Default)
        $passedData = $this->option('data');
        $dbData = ThemeData::forTheme($theme)->attributes;
        $inputData = $passedData ? json_decode($passedData, true) : [];

        $currentValues = [];
        $varsContent = "";

        // Extract variables and build the Less content
        foreach ($fields as $name => $settings) {
            if (isset($settings['assetVar'])) {
                $value = $inputData[$name] 
                         ?? $dbData[$name] 
                         ?? $settings['default'] 
                         ?? '';
                
                if ($value !== '') {
                    $currentValues[$settings['assetVar']] = $value;
                    $varsContent .= sprintf("@%s: %s;\n", $settings['assetVar'], $value);
                }
            }
        }

        // Check against Cache to avoid unnecessary writes
        $cacheKey = 'mercator.assetvar.' . $theme->getDirName();
        $cachedValues = Cache::get($cacheKey);
        $outputPath = $theme->getPath() . '/assets/src/less/assetVars.less';

        // No assetVar changed
        if ($cachedValues === $currentValues && File::exists($outputPath)) {
            Flash::success("Changes to frontend style saved.");
            return 0;
        }

        // Write the file only if data changed or file is missing
        $finalOutput = "/* Generated: " . date('Y-m-d H:i:s') . " */\n\n" . $varsContent;
        
        File::put($outputPath, $finalOutput);
        Cache::forever($cacheKey, $currentValues);
        
       // Update .css
        try {
            $theme = Theme::getActiveTheme();
            $themeUrl = "/themes/" . $theme->getDirName() . "/";
            $theme = $theme->getPath();
            system(base_path("/node_modules/.bin/lessc") . " -rewrite-urls=all --rootpath=$themeUrl $theme/theme_less.less $theme/assets/dist/theme.css");
            Log::info(base_path("/node_modules/.bin/lessc") . " -rewrite-urls=all --rootpath=$themeUrl $theme/theme_less.less $theme/assets/dist/theme.css");
            $this->info("Frontend style changes detected and .css style sheet updated.");   
            Flash::success("Changes tofrontend styles saved and .css style sheet updated.");
        } catch (\Exception $e) {
            // Handle errors (e.g., program not found or crashed)
            Flash::error("Changes to .css style sheet failed.");
            Log::error("Changes to .css style sheet failed: " . $e->getMessage());
        }

        return 1;
    }

    /**
     * Register the data option for the command
     */
    protected function getOptions()
    {
        return [
            ['data', null, InputOption::VALUE_OPTIONAL, 'Current Model data as JSON.'],
        ];
    }
}