# Financeiro

Bot de Telegram, com IA, para controlar **dívidas a receber**: cadastra devedores, categorias e origens (cartões, bancos), lança compras e parcelas, consulta saldos e gera relatórios em PDF e XLSX, tudo por conversa em português. A IA **só propõe**; quem grava no banco é o código, depois de você tocar em ✅.

> A descrição completa, a arquitetura, as regras de negócio e o histórico de decisões estão no [`PROJETO.md`](PROJETO.md).
> Este arquivo é só a **operação**: instalar, subir, parar, atualizar, ler logs, fazer e restaurar backup.

⚠️ **O repositório é público.** Nunca versione `.env`, dump, backup nem relatório gerado: eles têm nomes e valores reais (o `.gitignore` já cobre `.env`, `*.sql`, `*.sql.gz` e `storage/backups/`; confira o `git status` antes de cada commit).

## O que precisa

- **PHP 8.3 ou mais** com as extensões `pcntl` (o bot só para com graça por causa dela), `pdo_mysql`, `mbstring`, `bcmath`, `intl`, `dom` e `json`. Confira qual é o `php` do seu terminal: `php -v`.
- **MySQL 8** e o cliente `mysqldump` (pacote `mysql-client`).
- **Composer**.
- **systemd**, para o bot e o agendador subirem sozinhos. No WSL, ligue em `/etc/wsl.conf` (`[boot]` e `systemd=true`) e reinicie o WSL.

## Primeira instalação

```bash
git clone git@github.com:For-Davi/financeiro.git && cd financeiro
composer install
cp .env.example .env && php artisan key:generate
```

Crie os bancos e o usuário dedicado no MySQL (troque a senha; **não** use o `root`):

```sql
CREATE DATABASE financeiro      CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE DATABASE financeiro_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER 'financeiro'@'localhost' IDENTIFIED BY 'uma-senha-forte';
GRANT ALL ON financeiro.*      TO 'financeiro'@'localhost';
GRANT ALL ON financeiro_test.* TO 'financeiro'@'localhost';
```

Preencha o `.env` (cada variável está comentada no `.env.example`): `DB_*`, `TELEGRAM_TOKEN` (do @BotFather), `TELEGRAM_ALLOWED_IDS` e `TELEGRAM_ADMIN_IDS` (seu ID numérico; o comando `/meuid` do bot responde o seu), `ANTHROPIC_API_KEY`. Depois:

```bash
php artisan migrate
```

Para trazer os dados do sistema antigo (`dalle-cost`), veja a seção 10 do `PROJETO.md` (`legacy:import`, `legacy:reconcile` e, para as parcelas sem grupo, `legacy:regroup`).

## Painel web (em construção, Fase 6)

O painel é Laravel + Inertia + React, no mesmo projeto e no mesmo banco do bot. **Não há cadastro aberto**: o primeiro administrador nasce de um seeder e os demais são criados por ele.

1. Monte as telas: `npm ci && npm run build` (para desenvolver, `npm run dev` junto de `php artisan serve`).
2. No `.env`, preencha `FINANCEIRO_ADMIN_NAME`, `FINANCEIRO_ADMIN_EMAIL` e `FINANCEIRO_ADMIN_PASSWORD` (12 caracteres ou mais, com letra e número).
3. Rode `php artisan migrate` e depois `php artisan db:seed --class=AdminUserSeeder`.
4. **Apague `FINANCEIRO_ADMIN_PASSWORD` do `.env`**: o seeder só usa a senha para criar a conta. Rodar de novo é seguro: se o e-mail já existe, nada muda (nem a senha).

Quem digita a senha errada 5 vezes no mesmo minuto (mesmo e-mail e mesmo IP) fica barrado até o minuto acabar. Conta desativada não entra, e perde a sessão na próxima tela.

**No servidor:** ponha `APP_ENV=production` no `.env` e o endereço real em `APP_URL` (pedidos que cheguem por outro endereço são recusados; `localhost` continua valendo, para o teste por túnel SSH). Fora de `local` e `testing` o `APP_DEBUG` é ignorado (fica desligado) e os cookies do painel só viajam por HTTPS; por isso o painel publicado **exige HTTPS**. Erros 403, 404, 500 e 503 mostram uma página em português, sem detalhes internos, e um formulário aberto há tempo demais volta com o aviso de que a página expirou.

**Esqueci a senha:** a tela "Esqueci a senha" manda um link por e-mail (vale 60 minutos e só serve uma vez; o pedido seguinte só sai depois de 60 segundos). A resposta é **sempre a mesma**, tenha o e-mail conta ou não, para ninguém descobrir quem usa o painel. Conta desativada não recebe link. Ao redefinir, a pessoa é desconectada de todos os aparelhos. Cada IP pode fazer 5 pedidos e 5 redefinições por minuto.

Em desenvolvimento, `MAIL_MAILER=log` (o padrão do `.env.example`) **não envia e-mail**: o link cai em `storage/logs/laravel-AAAA-MM-DD.log`. Peça o link na tela e procure por ele:

```bash
grep -h 'reset-password' storage/logs/laravel-*.log | tail -3
```

⚠️ Esse log guarda o token em texto: nunca o cole em lugar público, e na VPS use `MAIL_MAILER=smtp` (F7).

**Usuários (só administrador):** o menu "Usuários" (`/usuarios`) lista as contas e deixa o administrador **criar** (já com senha), **editar** (nome, e-mail, papel e, se quiser, uma senha nova), **desativar** e **reativar**. Ninguém é apagado: conta desativada perde o acesso e todas as sessões na hora, e pode voltar depois com a mesma senha e o mesmo papel. Papéis: *Administrador* vê tudo e gerencia usuários; *Visualizador* só vê e exporta. Regras que o servidor impõe (a tela só reflete): ninguém desativa a si mesmo, ninguém tira o próprio papel de administrador, e a **última conta de administrador ativa** não pode ser desativada nem rebaixada. Trocar a senha de uma conta encerra as sessões dela (menos a sua, se for a sua própria senha). Trocar a senha ou o e-mail, ou desativar a conta, também anula um link de "esqueci a senha" pedido antes. A senha segue a regra de sempre: 12 caracteres ou mais, com letra e número. O log (`painel.usuario_*`) guarda só ids, nunca e-mail nem senha.

**Histórico (os dois papéis):** o menu "Histórico" (`/historico`) mostra, do mais novo para o mais antigo, o que o bot e o painel gravaram: quando, quem, o que fez e o que mudou. É só consulta. As mudanças em contas do painel aparecem **só para o administrador**, e senha nunca é gravada (fica apenas que foi trocada). O `/desfazer` do bot continua desfazendo só o que foi feito no Telegram.

**Cadastros (os dois papéis veem; só o administrador grava):** os menus "Devedores" (`/devedores`), "Origens" (`/origens`) e "Categorias" (`/categorias`) listam os cadastros, ativos primeiro e arquivados no fim, e deixam o administrador **criar**, **editar**, **arquivar** e **desarquivar**. Devedor: nome e apelidos (um por linha). Origem: nome, tipo (cartão, banco, lote ou outro), dia de vencimento (1 a 31, opcional) e titular (opcional). Categoria: só o nome. Nada é apagado: arquivar tira o cadastro das escolhas novas, mas lançamentos e recebimentos antigos continuam apontando para ele. As regras são as do bot (as mesmas ações de domínio): nome ou apelido não pode repetir o de outro cadastro **ativo** do mesmo tipo (sem diferenciar acento, maiúscula nem pontuação), cadastro arquivado não se edita (desarquive antes), o titular novo de uma origem tem de estar ativo e desarquivar confere o nome de novo. Cada mudança entra no histórico, na mesma transação da gravação. O `/desfazer` do bot **recusa**, sem mudar nada, desfazer uma ação sobre um cadastro que o painel alterou depois (reverter apagaria a edição); as ações do painel não aparecem no `/desfazer`. O log (`painel.cadastro_gravado`) guarda só ação, tipo e ids, nunca nomes.

**Lançamentos e recebimentos (os dois papéis veem; só o administrador grava):** os menus "Lançamentos" (`/lancamentos`) e "Recebimentos" (`/recebimentos`) listam 50 por página, da competência mais nova para a mais antiga, com a soma de **tudo** o que o filtro pega (não só da página). Os filtros são devedor, competência (de/até) e texto da descrição; em lançamentos, também origem e categoria. O administrador **lança** (à vista ou em até 1.000 parcelas, informando o valor por parcela ou o total), **registra** recebimentos, **edita** e **apaga**. Numa compra parcelada, editar e apagar valem para **só aquela parcela**, para **ela e as seguintes** ou para **a compra inteira** (parcelas avulsas, como "da 3 à 5", só pelo bot). Na edição, só o que você mudar vai para as outras parcelas, e mudar a competência desloca todas pelo mesmo número de meses. Os erros e alertas são os do bot: erro bloqueia; alerta aparece na tela e **nada é gravado** até você escolher "Gravar assim mesmo". Apagar não remove do banco: o registro sai das telas e do saldo e continua no histórico. O `/desfazer` do bot **recusa**, sem mudar nada, desfazer uma ação sobre um registro que o painel alterou ou apagou depois. O log (`painel.lancamento_gravado`, `painel.recebimento_gravado`) guarda só a ação, quantas linhas e quem fez, nunca valor, devedor nem descrição.

**Dashboard (os dois papéis, só leitura):** a tela inicial ("Painel", `/dashboard`) filtra por **competência** (ano e mês, ou um intervalo de/até), devedor, origem e categoria. Sem escolher nada, vale o **ano corrente**; "Todos" no ano junta tudo. Mostra o total lançado, o recebido e o saldo (lançado − recebido, a mesma conta do bot), barras por competência, ano, devedor, categoria e origem, e a lista dos lançamentos filtrados, 50 por página. **Com filtro de origem ou categoria, recebido e saldo ficam ocultos**, porque recebimento não tem nenhuma das duas. Passar o mouse numa coluna mostra os valores, e cada gráfico de colunas também abre em tabela.

**Exportar (os dois papéis):** abaixo dos filtros, escolha o tipo de relatório (os mesmos cinco do bot) e baixe **PDF** ou **XLSX** do que está filtrado. Com filtro de origem ou categoria, só os relatórios por origem e por categoria. O **PDF vai até 1.000 linhas** (`FINANCEIRO_REPORT_MAX_ROWS`); acima disso o arquivo sai em **XLSX, que não tem limite**, com um aviso (no painel e no bot). O saldo geral, que não lista as linhas, continua em PDF.

## Subir, parar e acompanhar

São **dois serviços**, e os dois são necessários:

| Serviço | Faz | Sem ele |
|---|---|---|
| `financeiro-bot` | `php artisan nutgram:run`: recebe as mensagens do Telegram | o bot não responde |
| `financeiro-scheduler` | `php artisan schedule:work`: `pending:expire` a cada minuto e o backup às 03:00 | propostas não expiram e **não há backup** |

### Em produção (systemd)

```bash
deploy/install-systemd.sh --dry-run   # ensaio: gera e confere os arquivos, sem sudo e sem instalar nada
deploy/install-systemd.sh             # instala, habilita no boot e inicia (pede a senha do sudo)
```

O script descobre o seu usuário, a pasta do projeto e o **PHP em uso** (e recusa um PHP abaixo de 8.3 ou sem as extensões), gera os serviços a partir de `deploy/systemd/*.template` e instala em `/etc/systemd/system`. O `systemd-analyze` pode comentar unidades alheias do sistema (como `netplan` e `snapd`): isso não é do Financeiro.

⚠️ **Pare qualquer `php artisan nutgram:run` aberto num terminal antes de iniciar o serviço** (Ctrl+C). Dois bots com o mesmo token brigam: o Telegram responde `409 Conflict`. Se o script achar um, ele instala o serviço mas **não o inicia**, e diz como iniciar depois (`sudo systemctl start financeiro-bot`).

| Para | Comando |
|---|---|
| Ver se estão de pé | `systemctl status financeiro-bot financeiro-scheduler` |
| Acompanhar o bot ao vivo | `journalctl -u financeiro-bot -f` |
| Só avisos e erros da última hora | `journalctl -u financeiro-bot -u financeiro-scheduler -p warning --since "1 hour ago"` |
| Parar | `sudo systemctl stop financeiro-bot financeiro-scheduler` |
| Reiniciar | `sudo systemctl restart financeiro-bot financeiro-scheduler` |
| Não subir mais no boot | `sudo systemctl disable financeiro-bot financeiro-scheduler` |
| Remover os serviços | `deploy/install-systemd.sh --uninstall` (não toca no projeto nem no banco) |

Se o MySQL ou a rede ainda não estiverem de pé, o serviço tenta de novo a cada 5 segundos, sem desistir.

### Em desenvolvimento (sem systemd)

Dois terminais abertos, no projeto: `php artisan nutgram:run` e `php artisan schedule:work`.

## Atualizar

```bash
git pull --ff-only
composer install --no-interaction
php artisan migrate --force
sudo systemctl restart financeiro-bot financeiro-scheduler
```

O reinício é **obrigatório**: os dois processos ficam o tempo todo na memória e só leem o código e o `.env` quando sobem. Depois, mande `/ajuda` ao bot para conferir que ele voltou.

## Logs

- **Os serviços** escrevem no journal do systemd (`journalctl`, acima), que ele mesmo gira e limita.
- **A aplicação** escreve em `storage/logs/laravel-AAAA-MM-DD.log`, **um arquivo por dia, guardando 14** (`LOG_STACK=daily` e `LOG_DAILY_DAYS=14` no `.env`). Um `.env` antigo com `LOG_STACK=single` cresce sem limite: troque.
- Eventos úteis para procurar: `backup.falhou` (o backup não foi feito) e `telegram.chamada_falhou` (o Telegram recusou um envio).

```bash
grep -h 'backup.falhou' storage/logs/laravel-*.log
```

Um log pode ter nomes e valores: não o cole inteiro em lugar público.

## Backup e restauração

O agendador faz o backup **todo dia às 03:00** (`FINANCEIRO_BACKUP_TIME`): `php artisan db:backup`, que também pode ser rodado à mão. Fica em `storage/backups/mysql/banco-AAAAMMDD-HHMMSS.sql.gz` (pasta `0700`, arquivos `0600`), conferido antes de ganhar o nome final. Guarda os **14 mais recentes e o último de cada um dos 6 meses mais novos**; só apaga os antigos depois de um novo dar certo (`FINANCEIRO_BACKUP_KEEP_LAST`, `FINANCEIRO_BACKUP_KEEP_MONTHLY`).

Para ver se está em dia: `ls -lt storage/backups/mysql | head -3`.

**Restaurar** (apaga e recria o banco inteiro, inclusive o que foi gravado depois do backup; **pare o bot antes**):

```bash
sudo systemctl stop financeiro-bot financeiro-scheduler
gunzip -c storage/backups/mysql/financeiro-AAAAMMDD-HHMMSS.sql.gz | mysql -u financeiro -p financeiro
sudo systemctl start financeiro-bot financeiro-scheduler
```

⚠️ **O backup fica no mesmo disco do banco.** Ele protege de apagão de dados e de erro, mas **não de perder a máquina**: copie a pasta `storage/backups/mysql` para outro lugar (outro computador, nuvem) de vez em quando. Ela tem dados reais.

## Quando algo dá errado

| Sintoma | Causa provável | O que fazer |
|---|---|---|
| O bot não responde nem ao `/ajuda` | serviço parado, ou o WSL foi desligado | `systemctl status financeiro-bot`; `journalctl -u financeiro-bot -n 50` |
| `409 Conflict: terminated by other getUpdates request` | dois `nutgram:run` com o mesmo token | pare o que está num terminal (Ctrl+C) |
| O serviço reinicia sem parar | MySQL fora, `TELEGRAM_TOKEN` inválido ou uma exceção num handler | `journalctl -u financeiro-bot -n 100` mostra o motivo |
| Propostas não expiram; não há backup novo | o agendador está parado | `systemctl status financeiro-scheduler`; `php artisan schedule:list` mostra o próximo horário de cada tarefa |
| O bot diz que atingiu o limite do dia | teto de gasto com IA (`FINANCEIRO_LLM_DAILY_BUDGET_USD`) | `/custo` mostra o gasto; o limite vira à meia-noite; comandos e botões continuam funcionando |
| `backup.falhou` no log | `mysqldump` falhou, ou a pasta é recusada | rode `php artisan db:backup` e leia a mensagem de erro (ela não mostra a senha) |

## O que vale saber sobre o processo

- **Parar** manda `SIGTERM`: o bot termina a volta atual (até 10 s do long polling mais a mensagem em andamento, que pode esperar a IA por até 60 s) e o systemd só usa `SIGKILL` depois de 90 s.
- **Subir** processa apenas a **última** mensagem que ficou pendente: o Nutgram descarta as anteriores. Se o bot ficar fora do ar, quem escreveu várias vezes precisa repetir.
- **Uma exceção num handler não derruba o bot.** O tratador geral registra o erro no log (`telegram.excecao`, com um **código de 6 caracteres**) e responde à pessoa com uma frase que traz esse código. Para achar o motivo, procure o código que ela passou: `grep -h -A8 'telegram.excecao' storage/logs/laravel-*.log` (o log não leva o texto da mensagem). Se o processo cair mesmo assim (falta de memória, falha fora dos handlers), o systemd o religa em 5 s.
- **Limites de uso** (só de quem já passou pelo porteiro): por padrão 10 mensagens e 30 cliques em botões por minuto, e mensagem de até 1.500 caracteres. Passou do limite de uso, o bot avisa uma vez e ignora o resto da janela; mensagem comprida, ele pede para dividir. Os valores estão no `.env` (`FINANCEIRO_RATE_LIMIT_*` e `FINANCEIRO_AGENT_MAX_INPUT_CHARS`; `0` desliga) e valem depois de reiniciar os serviços.
- No **WSL**, o bot só funciona com o Windows ligado e a distro rodando. Se a distro for encerrada quando você fecha os terminais, mantenha um aberto (ou uma tarefa do Agendador do Windows com `wsl.exe -d <distro> -- sleep infinity`) e confira se os serviços voltam no boot.

## Testes

```bash
PAO_DISABLE=1 vendor/bin/phpunit --no-progress   # a suíte inteira (banco financeiro_test)
vendor/bin/pint --test                            # estilo do código
```

`php artisan ai:eval` chama a API da Anthropic de verdade e **gasta dinheiro** (só roda em banco terminado em `_test` ou `_eval`).
