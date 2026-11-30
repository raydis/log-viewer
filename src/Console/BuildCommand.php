<?php

namespace Raydis\LogViewer\Console;

use Illuminate\Console\Command;
use Raydis\LogViewer\Services\AssetCompiler;

class BuildCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'raydis-log-viewer:build 
                            {--css : Only compile minified CSS}
                            {--js : Only compile obfuscated JS}';

    /**
     * Command aliases for backwards compatibility.
     *
     * @var array<string>
     */
    protected $aliases = ['raytech-log-viewer:build'];

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Compile and obfuscate Raydis Log Viewer CSS and JS assets into production .min files';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $this->info('⚙️  Compiling Raydis Log Viewer production assets...');

        $basePath = dirname(__DIR__, 2);
        $results = AssetCompiler::compile($basePath);

        if (isset($results['css']) && !$this->option('js')) {
            $c = $results['css'];
            $kb = round($c['min_size'] / 1024, 1);
            $this->line("✔ <fg=green>CSS</>: public/css/raydis-log-viewer.min.css ({$kb} KB, {$c['reduction']} reduction)");
        }

        if (isset($results['js']) && !$this->option('css')) {
            $j = $results['js'];
            $kb = round($j['min_size'] / 1024, 1);
            $this->line("✔ <fg=green>JS</>:  public/js/raydis-log-viewer.min.js ({$kb} KB, {$j['reduction']} reduction, obfuscated & string-encrypted)");
        }

        $this->newLine();
        $this->info('✅ Production assets compiled successfully!');
        $this->comment('Tip: Run "php artisan raydis-log-viewer:update" to re-publish compiled assets to your host application public/ folder.');

        return Command::SUCCESS;
    }
}
