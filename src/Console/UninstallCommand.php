<?php

namespace Raydis\LogViewer\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class UninstallCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'raydis-log-viewer:uninstall 
                            {--force : Force removal without interactive confirmation}
                            {--keep-config : Keep published config/raydis-log-viewer.php}';

    /**
     * Command aliases for backwards compatibility.
     *
     * @var array<string>
     */
    protected $aliases = ['raytech-log-viewer:uninstall'];

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Uninstall Raydis Log Viewer and remove all published assets and configuration';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $this->warn('⚠️  Preparing to uninstall Raydis Log Viewer...');

        if (!$this->option('force')) {
            if (!$this->confirm('Are you sure you want to remove all published Raydis Log Viewer assets and configuration files?', true)) {
                $this->info('Uninstall cancelled.');
                return Command::SUCCESS;
            }
        }

        // 1. Remove published assets (public/raydis/ directory)
        if (function_exists('public_path')) {
            $raydisPath = public_path('raydis');
            if (File::exists($raydisPath) || is_link($raydisPath)) {
                if (is_link($raydisPath)) {
                    if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                        @rmdir($raydisPath);
                    } else {
                        @unlink($raydisPath);
                    }
                } else {
                    File::deleteDirectory($raydisPath);
                }
                $this->line('🗑️  Removed published assets: <fg=yellow>public/raydis/</>');
            }

            $publishedFiles = [
                public_path('css/raydis-log-viewer.min.css'),
                public_path('css/raydis-log-viewer.css'),
                public_path('js/raydis-log-viewer.min.js'),
                public_path('js/raydis-log-viewer.js'),
                public_path('img/default_logo.png'),
            ];

            foreach ($publishedFiles as $filePath) {
                if (File::exists($filePath)) {
                    File::delete($filePath);
                    $rel = str_replace(public_path(), 'public', $filePath);
                    $this->line("🗑️  Removed published asset: <fg=yellow>{$rel}</>");
                }
            }

            $legacyDirs = [
                public_path('vendor/raydis-log-viewer'),
                public_path('vendor/raytech-log-viewer'),
            ];
            foreach ($legacyDirs as $dir) {
                if (File::exists($dir) || is_link($dir)) {
                    if (is_link($dir)) {
                        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                            @rmdir($dir);
                        } else {
                            @unlink($dir);
                        }
                    } else {
                        File::deleteDirectory($dir);
                    }
                    $rel = str_replace(public_path(), 'public', $dir);
                    $this->line("🗑️  Removed legacy asset folder: <fg=yellow>{$rel}/</>");
                }
            }
        }

        // 2. Remove published views (if any)
        if (function_exists('resource_path')) {
            $viewsPaths = [
                resource_path('views/vendor/raydis-log-viewer'),
                resource_path('views/vendor/raytech-log-viewer'),
            ];
            foreach ($viewsPaths as $viewsPath) {
                if (File::exists($viewsPath) || is_link($viewsPath)) {
                    if (is_link($viewsPath)) {
                        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                            @rmdir($viewsPath);
                        } else {
                            @unlink($viewsPath);
                        }
                    } else {
                        File::deleteDirectory($viewsPath);
                    }
                    $this->line("🗑️  Removed published views: <fg=yellow>{$viewsPath}</>");
                }
            }
        }

        // 3. Remove published configuration
        if (!$this->option('keep-config')) {
            if (function_exists('config_path')) {
                $configPaths = [
                    config_path('raydis-log-viewer.php'),
                    config_path('raytech-log-viewer.php'),
                ];
                foreach ($configPaths as $configPath) {
                    if (File::exists($configPath)) {
                        File::delete($configPath);
                        $rel = str_replace(config_path(), 'config', $configPath);
                        $this->line("🗑️  Removed configuration file: <fg=yellow>{$rel}</>");
                    }
                }
            }
        } else {
            $this->line('ℹ️  Retained configuration file in config/');
        }

        // 4. Clear route, config, and view caches
        $this->clearApplicationCaches();

        $this->newLine();
        $this->info('✅ All published Raydis Log Viewer files have been removed!');
        $this->newLine();
        $this->alert('IMPORTANT: COMPLETE UNINSTALLATION STEP');
        $this->line('  Laravel packages remain registered in Composer until explicitly removed.');
        $this->line('  As long as the package code remains in your <fg=yellow>vendor/</> directory,');
        $this->line('  Laravel\'s ServiceProvider will still be loaded by Composer auto-discovery.');
        $this->newLine();
        $this->line('  To completely remove the package and disable all routes (<fg=cyan>/log-viewer</>), run:');
        $this->line('    <fg=yellow;options=bold>composer remove raydis/raydis-log-viewer</>');
        $this->newLine();

        return Command::SUCCESS;
    }

    /**
     * Flush route, config, and view caches.
     *
     * @return void
     */
    protected function clearApplicationCaches(): void
    {
        try {
            $this->callSilent('route:clear');
            $this->callSilent('config:clear');
            $this->callSilent('view:clear');
            $this->line('⚡ Flushed route, config, and view caches.');
        } catch (\Throwable $e) {
            // Ignore if running outside full application environment
        }
    }
}
