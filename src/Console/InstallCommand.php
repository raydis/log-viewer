<?php

namespace Raydis\LogViewer\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Raydis\LogViewer\RaydisLogViewer;

class InstallCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'raydis-log-viewer:install {--force : Overwrite existing configuration file}';

    /**
     * Backward-compatibility command aliases.
     *
     * @var array
     */
    protected $aliases = ['raytech-log-viewer:install'];

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Install and publish Raydis Log Viewer configuration (assets are served internally)';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $version = RaydisLogViewer::version();
        $composerVersion = RaydisLogViewer::installedComposerVersion();

        $this->info("🚀 Installing Raydis Log Viewer Plugin (v{$version})...");

        $params = ['--tag' => 'raydis-log-viewer-config'];
        if ($this->option('force')) {
            $params['--force'] = true;
        }

        $this->callSilent('vendor:publish', $params);

        // Remove any legacy published public/raydis directory so assets are served internally
        if (function_exists('public_path')) {
            $legacyRaydis = public_path('raydis');
            if (File::exists($legacyRaydis) || is_link($legacyRaydis)) {
                if (is_link($legacyRaydis)) {
                    strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' ? @rmdir($legacyRaydis) : @unlink($legacyRaydis);
                } else {
                    File::deleteDirectory($legacyRaydis);
                }
                $this->line('🧹 Removed legacy published folder: <fg=yellow>public/raydis/</> (assets now served internally)');
            }
        }

        $prefix = config('raydis-log-viewer.route.prefix', 'log-viewer');
        $url = url($prefix);

        $this->newLine();
        $this->info("✅ Raydis Log Viewer v{$version} installed successfully!");
        if ($composerVersion !== null) {
            $this->line("📦 Composer Lock Version: <fg=cyan>v{$composerVersion}</>");
        }
        $this->line("📍 Access URL: <fg=cyan>{$url}</>");
        $this->line('⚙️  Config File: <fg=yellow>config/raydis-log-viewer.php</>');
        $this->line('🎨 Assets: <fg=cyan>Served internally by plugin (no public/ files published)</>');
        $this->newLine();
        $this->line('⭐ <fg=yellow>Love Raydis Log Viewer? Please give us a star on GitHub:</> <fg=cyan>https://github.com/raydis/log-viewer</>');
        $this->newLine();
        $this->comment('Tip: You can customize theme color, route prefix, middleware, and extra log files in config/raydis-log-viewer.php');

        return Command::SUCCESS;
    }
}
