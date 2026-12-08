<?php
namespace App\Manager\Wordpress;

use App\Models\Site;
use App\Manager\Manager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;

class Wordpress extends Manager
{
    // variáveis locais retornadas por exec
    public $info = [];
    public $cli = [];
    public $core = [];
    public $options = [];
    public $plugins = [];
    public $themes = [];
    public $settings = [];
    public $users = [];

    // creation of dynamic properties deprecated
    public $wp;
    public $sites = [];
    public $configs = [];
    private bool $remoteReady = false;


    public function __construct($site)
    {
        $this->wp = app_path('Manager/Wordpress/wp');
        parent::__construct($site);
    }

    /**
     * Coleta as informações da instalação WP e guarda no objeto
     *
     * Retorna: info, cli, core, plugins, themes, configs, options
     */
    public function info(bool $refresh = false)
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

    private function isSuccessfulResponse(array $ret): bool
    {
        return empty($ret['error']) && empty($ret['errorMsg']);
    }

    /**
     * Carrega o último snapshot do WordPress sem fazer chamadas remotas.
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

    private function infoCacheKey(): string
    {
        return sha1('info' . $this->host . $this->port . $this->path . $this->site->url);
    }

    private function hydrateInfo(array $ret, bool $persistSiteConfig = true): void
    {
        $this->info = [];
        $this->cli = [];
        $this->core = [];
        $this->options = [];
        $this->plugins = [];
        $this->themes = [];
        $this->settings = [];
        $this->users = [];
        $this->sites = [];
        $this->configs = [];

        if (isset($ret['data']) && is_array($ret['data'])) {
            foreach ($ret['data'] as $k => $v) {
                $value = $v ? json_decode($v, true) : null;
                $this->$k = $value ? $value : [];
            }
            unset($ret['data']);
        }

        foreach ($ret as $k => $v) {
            $this->info[$k] = $v;
        }

        $config = $this->site->config;

        // setando status do site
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

        // verificando remote login
        $config['remoteLogin'] = false;
        foreach ($this->plugins as $plugin) {
            if ($plugin['name'] == 'sites-login' && $plugin['status'] == 'must-use') {
                $config['remoteLogin'] = true;
                break;
            }
        }

        if ($persistSiteConfig) {
            $this->site->config = $config;
            $this->site->save();
        }
    }

    /**
     * Ações de plugin
     *
     * 'activate','deactivate','install','delete'
     */
    public function plugin($acao, $pluginName)
    {
        if (!in_array($acao, ['activate', 'deactivate', 'install', 'delete'], true)) {
            return false;
        }

        $exec = $this->exec('plugin ' . $acao . ' ' . escapeshellarg((string) $pluginName));

        if (is_string($exec['data'] ?? null) && str_contains($exec['data'], 'Success')) {
            Session::put('wp-info-refresh', true);
            return true;
        }

        return false;
    }

    protected function obterPluginStatus($pluginName)
    {
        foreach ($this->plugins as $plugin) {
            if ($plugin['name'] == $pluginName) {
                return $plugin['status'];
            }
        }
        return null;
    }

    /**
     * Retorna url para realizar login usando mu-plugins/sites-login
     * wp user sites-login admin
     */
    public function getLoginUrl($user)
    {
        $createUser = true;
        foreach ($this->users as $wpUser) {
            if (($wpUser['user_login'] ?? null) == $user->codpes) {
                $createUser = false;
                break;
            }
        }
        if ($createUser) {
            $now = date('Y-m-d-H-i-s');
            $this->exec(
                'user create '
                . escapeshellarg((string) $user->codpes) . ' '
                . escapeshellarg((string) $user->email)
                . ' --role=' . escapeshellarg('administrator')
                . ' --user_registered=' . escapeshellarg($now)
            );
        }
        $exec = $this->exec('user sites-login ' . escapeshellarg((string) $user->codpes));
        if (($exec['status'] ?? null) === 'success') {
            return $exec['data'] ?? false;
        }

        return false;
    }

    /**
     * Lê os remotos e coloca as informações no cache local
     */
    public static function runDaily()
    {
        // aqui usa notação de json no where. Para isso funcionar no mariadb precisa DB_CONNECTION=mariadb no .env
        $sites = Site::where('config->manager', 'wordpress')->get();
        foreach ($sites as $site) {
            try {
                $wp = new self($site);
                $wp->info(true);
            } catch (\Throwable $e) {
                Log::channel('sites')->error('Erro ao atualizar site WordPress no runDaily.', [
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

    /**
     * Executa um comando do wp-cli
     *
     * Executa wp $acao $params
     *
     * Se for localhost, executa como usuário do script,
     * se for remoto conecta via root@ssh e faz sudo para
     * o dono da pasta onde está o WP
     *
     * @param String $acao
     * @return Array
     */
    protected function exec(String $acao, $params = [])
    {
        $info['error'] = null;
        $info['errorMsg'] = null;
        $info['date'] = now()->format('d/m/y H:i:s');

        if ($this->host == 'localhost') {
            // se localhost, vamos usar o wp-cli do projeto
            $params['wp'] = $this->wp;
            $cmd = ['php', app_path('Manager/Wordpress/sites-remoto.php')];
        } else {
            if (!$this->remoteReady) {
                if (!$this->testaSsh()) {
                    $info['error'] = 'ssh sem conexão';
                    return $info;
                }
                if (!$this->copy()) {
                    $info['error'] = 'não foi possível copiar os arquivos para o servidor remoto';
                    return $info;
                }
                $this->remoteReady = true;
            }
            $cmd = [
                'ssh',
                '-o', 'BatchMode=yes',
                '-o', 'ConnectTimeout=5',
                '-o', 'ServerAliveInterval=5',
                '-o', 'ServerAliveCountMax=2',
                '-p', (string) $this->port,
                $this->host,
                'php', '/root/sites-remoto.php',
            ];
        }

        if (isset($this->suUser)) {
            $params['suUser'] = $this->suUser;
        }
        $params['path'] = $this->path;
        $params['acao'] = $acao;

        $encodedParams = base64_encode(json_encode($params));
        $cmd[] = $encodedParams;

        // A consulta pode envolver wp-cli e serviços externos do site remoto.
        // Nunca deixe uma requisição web esperar indefinidamente por ela.
        $result = $this->runCommand($cmd, 45);
        if (!$result['successful']) {
            $info['error'] = 'exec remoto excedeu o limite ou falhou';
            $info['errorMsg'] = trim($result['output']);
            Log::channel('sites')->warning('Execução remota do WordPress falhou.', [
                'host' => $this->host,
                'port' => $this->port,
                'acao' => $acao,
                'message' => $info['errorMsg'],
            ]);

            return $info;
        }

        $execRaw = $result['stdout'] ?? $result['output'];
        $stderr = trim($result['stderr'] ?? '');

        $exec = json_decode($execRaw, true);
        $jsonError = json_last_error();
        $jsonErrorMsg = json_last_error_msg();

        Log::channel('sites')->info('Execução remota do WordPress concluída.', [
            'host' => $this->host,
            'port' => $this->port,
            'acao' => $acao,
            'status' => is_array($exec) ? ($exec['status'] ?? 'unknown') : 'invalid-json',
            'stderr' => $stderr !== '' ? mb_substr($stderr, 0, 500) : null,
        ]);

        if ($jsonError !== JSON_ERROR_NONE || !is_array($exec)) {
            $info['error'] = 'resposta inválida do servidor remoto';
            $info['errorMsg'] = $jsonError !== JSON_ERROR_NONE
                ? $jsonErrorMsg
                : 'resposta JSON não é um objeto/array válido';
            Log::channel('sites')->warning('Resposta inválida do WordPress remoto.', [
                'host' => $this->host,
                'port' => $this->port,
                'acao' => $acao,
                'json_error' => $jsonError !== JSON_ERROR_NONE ? $jsonErrorMsg : 'non-array-json',
                'raw_head' => mb_substr(trim($execRaw), 0, 500),
                'raw_tail' => mb_substr(trim($execRaw), -500),
                'stderr' => $stderr !== '' ? mb_substr($stderr, 0, 500) : null,
            ]);

            return $info;
        }
        $info = array_merge($info, $exec);
        return $info;
    }

    public function isWp()
    {
        if (!empty($this->info['error']) || !empty($this->info['errorMsg'])) {
            return false;
        }

        return ($this->info['status'] ?? null) !== 'error';
    }

    /**
     * Retorna atualizações do core
     *
     * @return String
     */
    public function coreUpdates()
    {
        $ret = '';
        $rawUpdates = $this->core['updates'] ?? null;
        $updates = is_string($rawUpdates)
            ? json_decode($rawUpdates, true)
            : [];

        if (!empty($updates)) {
            foreach ($updates as $update) {
                $ret .= $update['update_type'] . ': ' . $update['version'] . ', ';
            }
            $ret = substr($ret, 0, -2);
        } else {
            $ret .= 'none';
        }
        return $ret;
    }

    public function options($option_name)
    {
        foreach ($this->options as $option) {
            if ($option['option_name'] == $option_name) {
                return $option['option_value'];
            }
        }
        return null;
    }

}
