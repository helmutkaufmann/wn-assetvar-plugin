<?php namespace Mercator\AssetVar\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputOption;
use Cms\Classes\Theme;
use Cms\Models\ThemeData;
use Yaml;
use File;
use Cache;
use Illuminate\Support\Facades\Process;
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

        $outputPath = $theme->getPath() . '/assets/src/less/assetVars.less';
        $cssPath = $theme->getPath() . '/assets/dist/theme.css';
        $cacheKey = 'mercator.assetvar.' . $theme->getDirName();

        // Nothing to do when the values are the same and the last build succeeded
        if (Cache::get($cacheKey) === $currentValues && File::exists($outputPath) && File::exists($cssPath)) {
            Flash::success("Changes to frontend style saved.");
            return 0;
        }

        File::put($outputPath, "/* Generated: " . date('Y-m-d H:i:s') . " */\n\n" . $varsContent);
        Cache::forget($cacheKey);

        $error = $this->buildCss($theme, $cssPath);
        if ($error !== null) {
            Log::error("Changes to .css style sheet failed: " . $error);
            Flash::error("Settings saved, but the style sheet could not be rebuilt. See the event log.");
            $this->error($error);
            return 1;
        }

        Cache::forever($cacheKey, $currentValues);
        $this->info("Frontend style changes detected and .css style sheet updated.");
        Flash::success("Changes to frontend styles saved and .css style sheet updated.");
        return 0;
    }

    /**
     * Compile theme_less.less. Returns null on success, else the reason. The old style sheet
     * is kept when the build fails.
     */
    protected function buildCss(Theme $theme, string $cssPath): ?string
    {
        $node = $this->findNode();
        if (!$node) {
            return 'Node.js was not found. Set NODE_BINARY in .env to its full path.';
        }

        $temp = $cssPath . '.new';
        $result = Process::run([
            $node,
            base_path('node_modules/less/bin/lessc'),
            '-rewrite-urls=all',
            '--rootpath=/themes/' . $theme->getDirName() . '/',
            $theme->getPath() . '/theme_less.less',
            $temp,
        ]);

        if (!$result->successful() || !File::exists($temp)) {
            File::delete($temp);
            return trim($result->errorOutput() . $result->output()) ?: 'lessc exited with ' . $result->exitCode();
        }

        File::move($temp, $cssPath);
        return null;
    }

    /** The web server's PATH often lacks Node (nvm, Homebrew), so look in the usual places. */
    protected function findNode(): ?string
    {
        $home = function_exists('posix_getpwuid') ? (posix_getpwuid(fileowner(base_path()))['dir'] ?? '') : '';
        $nvm = glob($home . '/.nvm/versions/node/*/bin/node') ?: [];
        natsort($nvm);

        $candidates = array_merge(
            [env('NODE_BINARY'), '/opt/homebrew/bin/node', '/usr/local/bin/node', '/usr/bin/node'],
            array_reverse($nvm)
        );

        foreach (array_filter($candidates) as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }
        return null;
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