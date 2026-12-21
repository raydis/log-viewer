<?php

namespace Raydis\LogViewer\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Raydis\LogViewer\RaydisLogViewer;
use Raydis\LogViewer\Services\AssetCompiler;

class UpdateCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'raydis-log-viewer:update 
                            {--config : Overwrite and update config/raydis-log-viewer.php to latest default}
                            {--all : Update configuration file and clean legacy published assets}
                            {--force : Force overwrite config}';

    /**
     * Command aliases for backwards compatibility.
     *
     * @var array<string>
     */
    protected $aliases = ['raytech-log-viewer:update'];

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update Raydis Log Viewer, verify 3-part SemVer against composer.lock, and clean legacy public/raydis assets';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $version = RaydisLogViewer::version();
        $manifestVersion = RaydisLogViewer::composerManifestVersion();
        $lockVersion = RaydisLogViewer::installedComposerVersion();

        $this->info("🚀 Updating Raydis Log Viewer to v{$version}...");

        // Compare 3-part SemVer (X.Y.Z) across package, composer.json, and composer.lock
        if ($manifestVersion !== null && RaydisLogViewer::compareVersions($manifestVersion, $version) !== 0) {
            $this->warn("⚠️  composer.json version (v{$manifestVersion}) differs from package version (v{$version}).");
        }

        if ($lockVersion !== null) {
            $cmp = RaydisLogViewer::compareVersions($lockVersion, $version);
            if ($cmp < 0) {
                $this->warn("⚠️  composer.lock is on v{$lockVersion}, while package code is v{$version}. Run 'composer update raydis/raydis-log-viewer' to sync composer.lock.");
            } elseif ($cmp > 0) {
                $this->line("📦 Composer Lock Version: <fg=cyan>v{$lockVersion}</> (Package: <fg=cyan>v{$version}</>)");
            } else {
                $this->line("📦 Version verified: <fg=cyan>v{$version}</> (synced with composer.lock)");
            }
        } else {
            $this->line("📦 Package Version: <fg=cyan>v{$version}</>");
        }

        // 1. Remove published public/raydis (and legacy vendor) directories if they exist
        if (function_exists('public_path')) {
            $dirsToRemove = [
                public_path('raydis') => 'public/raydis/',
                public_path('vendor/raydis-log-viewer') => 'public/vendor/raydis-log-viewer/',
                public_path('vendor/raytech-log-viewer') => 'public/vendor/raytech-log-viewer/',
            ];

            foreach ($dirsToRemove as $dir => $label) {
                if (File::exists($dir) || is_link($dir)) {
                    if (is_link($dir)) {
                        strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' ? @rmdir($dir) : @unlink($dir);
                    } else {
                        File::deleteDirectory($dir);
                    }
                    $this->line("🗑️  Removed published folder: <fg=yellow>{$label}</>");
                }
            }
        }

        $this->line('✅ Plugin assets are served internally (no public/ files needed).');

        // 1b. If unminified dev sources exist locally, recompile encrypted .min.js and .min.css
        $packageBase = dirname(__DIR__, 2);
        if (is_file($packageBase . '/public/js/raydis-log-viewer.js') || is_file($packageBase . '/public/css/raydis-log-viewer.css')) {
            AssetCompiler::compile($packageBase);
            $this->line('🔒 Recompiled encrypted production assets (.min.css / .min.js).');
        }

        // 2. Update Configuration if requested
        if ($this->option('config') || $this->option('all')) {
            $this->callSilent('vendor:publish', [
                '--tag' => 'raydis-log-viewer-config',
                '--force' => true,
            ]);
            $this->line('✅ Configuration updated in <fg=cyan>config/raydis-log-viewer.php</>');
        } else {
            $this->newLine();
            $this->comment('ℹ️ Note: Your config/raydis-log-viewer.php was kept intact to protect custom settings.');
            $this->line('   To also overwrite it with the latest default config, run:');
            $this->line('   <fg=yellow>php artisan raydis-log-viewer:update --config</>');
        }

        // 3. Clear compiled views so updated package views load cleanly
        try {
            $this->callSilent('view:clear');
        } catch (\Throwable $e) {
        }

        $this->newLine();
        $this->info("🎉 Raydis Log Viewer v{$version} update completed!");

        return Command::SUCCESS;
    }
}
