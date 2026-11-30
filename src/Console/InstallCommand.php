<?php

namespace Raydis\LogViewer\Console;

use Illuminate\Console\Command;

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
    protected $description = 'Install and publish Raydis Log Viewer configuration and assets';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $this->info('🚀 Installing Raydis Log Viewer Plugin...');

        $params = ['--tag' => 'raydis-log-viewer-config'];
        if ($this->option('force')) {
            $params['--force'] = true;
        }

        $this->callSilent('vendor:publish', $params);

        $assetParams = ['--tag' => 'raydis-log-viewer-assets'];
        if ($this->option('force')) {
            $assetParams['--force'] = true;
        }

        $this->callSilent('vendor:publish', $assetParams);

        $prefix = config('raydis-log-viewer.route.prefix', 'log-viewer');
        $url = url($prefix);

        $this->newLine();
        $this->info('✅ Raydis Log Viewer installed successfully!');
        $this->line("📍 Access URL: <fg=cyan>{$url}</>");
        $this->line('⚙️  Config File: <fg=yellow>config/raydis-log-viewer.php</>');
        $this->line('🎨 Published Assets: <fg=yellow>public/raydis/css/, public/raydis/js/, public/raydis/img/</>');
        $this->newLine();
        $this->line('⭐ <fg=yellow>Love Raydis Log Viewer? Please give us a star on GitHub:</> <fg=cyan>https://github.com/raydis/log-viewer</>');
        $this->newLine();
        $this->comment('Tip: You can customize theme color, route prefix, middleware, and extra log files in config/raydis-log-viewer.php');

        return Command::SUCCESS;
    }
}
