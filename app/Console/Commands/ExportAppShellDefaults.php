<?php

namespace App\Console\Commands;

use App\Support\Bootstrap\RuntimeEmbeds;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

final class ExportAppShellDefaults extends Command
{
    protected $signature = 'app-shell:export {output} {--origin=https://zulors.com}';
    protected $description = 'Export account-neutral, public SPA defaults for the packaged Android shell';

    public function handle(RuntimeEmbeds $embeds): int
    {
        if (auth_check()) { $this->error('Defaults must be exported without a user.'); return self::FAILURE; }
        $origin = rtrim($this->option('origin'), '/');
        if (!filter_var($origin, FILTER_VALIDATE_URL) || parse_url($origin, PHP_URL_SCHEME) !== 'https') {
            $this->error('An HTTPS origin is required.'); return self::FAILURE;
        }
        app()->instance('request', Request::create($origin));
        URL::forceRootUrl($origin);
        URL::forceScheme('https');
        URL::useAssetOrigin($origin);
        app()->setLocale('en');
        $data = ['schema'=>1, 'embeds'=>$embeds->toArray()];
        $output = $this->argument('output');
        if (!is_dir(dirname($output))) { mkdir(dirname($output), 0755, true); }
        file_put_contents($output, json_encode($data, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        $this->info('Public shell defaults exported.');
        return self::SUCCESS;
    }
}
