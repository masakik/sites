# AGENTS.md

## Conexão com WordPress e SSH

A integração com instalações WordPress é feita por `App\Manager\Wordpress\Wordpress` (`app/Manager/Wordpress/Wordpress.php`), que estende `App\Manager\Manager` (`app/Manager/Manager.php`), utilizando `host`, `port` e `path` definidos em `$site->config`.

### Fluxo de execução (`Wordpress::exec()`)

- **Local (`$this->host == 'localhost'`):**
  - Não utiliza SSH.
  - Executa localmente `php app/Manager/Wordpress/sites-remoto.php` usando o binário `app/Manager/Wordpress/wp` e passando os parâmetros codificados em JSON + Base64.

- **Remoto (`$this->host != 'localhost'`):**
  1. **Teste de conexão (`Manager::testaSsh()`):** executa `ssh -o BatchMode=yes -o ConnectTimeout=5 -o ConnectionAttempts=1 -p <port> <host> echo ok`.
  2. **Cópia dos scripts (`Manager::copy()`):** envia `sites-remoto.php`, `wp` e `sites-login.php` (de `app/Manager/Wordpress/`) via `scp -o BatchMode=yes ... -P <port>` para `/root/` no servidor remoto.
  3. **Execução remota (`Wordpress::exec()`):** executa `ssh -o BatchMode=yes -o ConnectTimeout=5 -o ServerAliveInterval=5 -o ServerAliveCountMax=2 -p <port> <host> php /root/sites-remoto.php <params_base64>` com timeout de 45 segundos via `Symfony\Component\Process\Process` (`Manager::runCommand()`).

### Chave SSH e autenticação

- **Sem configuração explícita no código ou `.env`:** o projeto não passa a flag `-i` nem lê caminhos de chave SSH de variáveis de ambiente ou arquivos de configuração do Laravel.
- **Autenticação não interativa (`BatchMode=yes`):** todos os comandos `ssh` e `scp` rodam com `-o BatchMode=yes`, impedindo qualquer prompt de senha, passphrase ou confirmação de host key.
- **Resolução da chave:** o `ssh`/`scp` utiliza a configuração padrão do OpenSSH do **usuário do sistema operacional que executa o PHP** (ex.: usuário do PHP-FPM/servidor web nas requisições HTTP ou usuário do cron em `Wordpress::runDaily()`):
  - Chaves padrão em `~/.ssh/` (como `id_ed25519` ou `id_rsa`) sem passphrase (ou com `ssh-agent` acessível ao processo); ou
  - Configuração em `~/.ssh/config` (como `IdentityFile`, `User`, `Port`) associada ao valor de `$site->config['host']`.
- **Requisitos no servidor remoto:**
  - O usuário SSH remoto precisa de permissão de escrita e execução em `/root/` (pois `copy()` envia arquivos para `/root/` e `exec()` executa `/root/sites-remoto.php`); normalmente `$site->config['host']` deve ser `root@servidor` ou um alias no `~/.ssh/config` com `User root`.
  - A host key do servidor remoto deve estar previamente registrada no `known_hosts` do usuário que executa o PHP, caso contrário o `BatchMode=yes` falha.
