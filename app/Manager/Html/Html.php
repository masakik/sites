<?php
namespace App\Manager\Html;

use App\Manager\Manager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;

class Html extends Manager
{
    public array $info = [];

    public function __construct($site)
    {
        parent::__construct($site);
    }

    /**
     * Coleta informações básicas da pasta do site HTML (ex.: uso em disco).
     */
    public function info(bool $refresh = false): bool
    {
        $key = $this->infoCacheKey();
        if ($refresh || Session::pull('wp-info-refresh', false) == true) {
            $ret = $this->exec('info');
            if ($this->isSuccessfulResponse($ret)) {
                Cache::put($key, $ret);
            }
        } else {
            $ret = Cache::get($key);
            if (!is_array($ret)) {
                $ret = $this->exec('info');
                if ($this->isSuccessfulResponse($ret)) {
                    Cache::put($key, $ret);
                }
            }
        }

        $this->hydrateInfo($ret);

        return true;
    }

    /**
     * Carrega o último snapshot do site HTML sem fazer chamadas remotas.
     */
    public function loadCachedInfo(): bool
    {
        $ret = Cache::get($this->infoCacheKey());
        if (!is_array($ret)) {
            return false;
        }

        $this->hydrateInfo($ret, false);

        return true;
    }

    public static function runDaily(): void
    {
        $sites = \App\Models\Site::where('config->manager', 'html')->get();
        foreach ($sites as $site) {
            try {
                $html = new self($site);
                $html->info(true);
            } catch (\Throwable $e) {
                Log::channel('sites')->error('Erro ao atualizar site HTML no runDaily.', [
                    'site_id' => $site->id,
                    'url' => $site->url,
                    'message' => $e->getMessage(),
                ]);
            }
            if (app()->runningInConsole()) {
                echo '.';
            }
        }
    }

    private function isSuccessfulResponse(array $ret): bool
    {
        return empty($ret['error']) && empty($ret['errorMsg']);
    }

    private function infoCacheKey(): string
    {
        return sha1('html-info' . $this->host . $this->port . $this->path . $this->site->url);
    }

    private function hydrateInfo(array $ret, bool $persistSiteConfig = true): void
    {
        $this->gerenciador = $ret['gerenciador'] ?? [];
        unset($ret['gerenciador']);
        $this->info = $ret;

        $config = $this->site->config;
        $errorParts = array_filter([
            $this->info['error'] ?? null,
            $this->info['errorMsg'] ?? null,
        ]);

        if (!empty($errorParts)) {
            $config['status'] = 'erro';
            $config['statusMsg'] = implode(' - ', $errorParts);
        } else {
            $config['status'] = 'ok';
        }

        if ($persistSiteConfig) {
            $this->site->config = $config;
            $this->site->save();
        }
    }

    /**
     * Executa a coleta no servidor local ou remoto.
     */
    protected function exec(String $acao): array
    {
        $info = [
            'error' => null,
            'errorMsg' => null,
            'date' => now()->format('d/m/y H:i:s'),
            'gerenciador' => [],
        ];

        if (empty($this->path)) {
            $info['error'] = 'caminho do site não configurado';
            return $info;
        }

        if ($this->host == 'localhost') {
            $cmd = [
                'sh',
                '-c',
                'if [ ! -d "$1" ]; then echo "ERROR:path não é dir: $1"; exit 1; fi; printf "owner=%s\ndisk=%s\n" "$(stat -c %U "$1" 2>/dev/null)" "$(du -sh "$1" 2>/dev/null | cut -f1)"',
                'sh',
                $this->path,
            ];
        } else {
            if (!$this->testaSsh()) {
                $info['error'] = 'ssh sem conexão';
                return $info;
            }

            $escapedPath = escapeshellarg($this->path);
            $remoteScript = 'p=' . $escapedPath
                . '; if [ ! -d "$p" ]; then echo "ERROR:path não é dir: $p"; exit 1; fi'
                . '; printf "owner=%s\ndisk=%s\n" "$(stat -c %U "$p" 2>/dev/null)" "$(du -sh "$p" 2>/dev/null | cut -f1)"';

            $cmd = [
                'ssh',
                '-o', 'BatchMode=yes',
                '-o', 'ConnectTimeout=5',
                '-o', 'ServerAliveInterval=5',
                '-o', 'ServerAliveCountMax=2',
                '-p', (string) $this->port,
                $this->host,
                $remoteScript,
            ];
        }

        $result = $this->runCommand($cmd, 30);
        $stdout = trim($result['stdout'] ?? $result['output']);

        if (!$result['successful']) {
            $info['error'] = 'não foi possível coletar informações do site HTML';
            $info['errorMsg'] = trim($result['output']);
            Log::channel('sites')->warning('Execução remota do HTML falhou.', [
                'host' => $this->host,
                'port' => $this->port,
                'acao' => $acao,
                'message' => $info['errorMsg'],
            ]);

            return $info;
        }

        $gerenciador = [];
        foreach (preg_split('/\r?\n/', $stdout) as $line) {
            if (str_starts_with($line, 'owner=')) {
                $owner = trim(substr($line, 6));
                if ($owner !== '') {
                    $gerenciador['folder-owner'] = $owner;
                }
            } elseif (str_starts_with($line, 'disk=')) {
                $disk = trim(substr($line, 5));
                if ($disk !== '') {
                    $gerenciador['disk-usage'] = $disk;
                }
            }
        }

        $info['gerenciador'] = $gerenciador;

        Log::channel('sites')->info('Execução do HTML concluída.', [
            'host' => $this->host,
            'port' => $this->port,
            'acao' => $acao,
            'disk_usage' => $gerenciador['disk-usage'] ?? null,
        ]);

        return $info;
    }
}
