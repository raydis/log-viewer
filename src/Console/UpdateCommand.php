<?php

namespace Raydis\LogViewer\Console;

use Illuminate\Console\Command;
use Raydis\LogViewer\RaydisLogViewer;

class UpdateCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'raydis-log-viewer:update 
                            {--config : Overwrite and update config/raydis-log-viewer.php to latest default}
                            {--all : Update both published assets and configuration file}
                            {--force : Force overwrite assets and config}';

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
    protected $description = 'Update Raydis Log Viewer published assets and configuration to latest version';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $version = RaydisLogViewer::VERSION;
        $this->info("🚀 Updating Raydis Log Viewer to v{$version}...");

        // 1. Update Assets
        $this->callSilent('vendor:publish', [
            '--tag' => 'raydis-log-viewer-assets',
            '--force' => true,
        ]);
        $this->line('✅ Assets (CSS, JS, logo) updated in <fg=cyan>public/raydis/css/, public/raydis/js/, public/raydis/img/</>');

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

        $this->newLine();
        $this->info("🎉 Raydis Log Viewer v{$version} update completed!");

        return Command::SUCCESS;
    }
}
