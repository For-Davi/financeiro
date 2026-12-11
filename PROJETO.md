# Financeiro — Bot de Telegram + IA (Laravel + MySQL)

> **Documento vivo.** É a fonte de verdade do projeto: descrição, arquitetura e tarefas por etapa.
> Plano original aprovado: `/home/carlosdavi/.claude/plans/quero-criar-um-sistema-greedy-wombat-of-5ade0ba0-18d6-4b35-809a-0ecd368f6be8.md`

## Como usar este arquivo

1. Em cada sessão, leia as seções 1–4 para contexto e vá direto à **primeira tarefa `[ ]`** da seção 13.
2. Ao terminar uma tarefa, troque `[ ]` por `[x]` e anote qualquer decisão nova na seção 17 (Log).
3. Não pule etapas: cada fase só começa quando o "Pronto quando" da anterior estiver verdadeiro.
4. **Regra de trabalho:** antes de rodar qualquer comando de terminal, mostrar o comando, explicar em português por que é necessário e esperar confirmação. Logins interativos (`gh auth login`, etc.) o usuário roda no próprio terminal.
5. Dúvida de API de biblioteca → consultar a documentação atual (Context7) antes de escrever código.
6. **Commit e push a cada etapa:** ao concluir cada tarefa (`[x]`), e sempre ao fechar uma fase, com testes e `pint` passando, **commitar e dar `git push` em `origin/dev`** para não perder progresso. Padrão dos commits: um `feat:` com o código e um `docs:` com o registro no `PROJETO.md` (ver `git log`). Antes de commitar, conferir `git status`: o repositório é **público**, então nada de `.env`, dump, backup, relatório ou nome/valor real (F0-05). A regra 4 continua valendo: mostrar os comandos git, explicar e esperar confirmação (a menos que o Carlos dispense).

Legenda: `[ ]` pendente · `[~]` em andamento · `[x]` concluída · 🔒 segurança · ⚠️ atenção

---

## 1. Visão geral

Sistema de **gestão financeira pessoal de dívidas a receber**, operado **somente pelo Telegram**. Não há interface web.

- Você cadastra **devedores** (pessoas que lhe devem), **categorias** e **origens** (cartões, bancos, lotes).
- Você conversa em português com um bot: *"lance 10 reais para Beatriz, cartão Nubank, pagar em janeiro de 2027, compra em 10/12/2026"*.
- A IA interpreta, **monta uma tabela de confirmação**, e só depois que você toca em ✅ o lançamento entra no banco.
- O mesmo chat serve para **consultar** ("quanto o Fulano deve em dezembro/2027?"), **editar**, **apagar** e **gerar relatórios** (PDF/CSV).
- O sistema substitui o painel `dalle-cost` (`/home/carlosdavi/dalle/dalle-cost`, Laravel 12 + Inertia/Vue + MySQL `dalle_cost`) e **reaproveita os dados** dele via dump.

**Princípio central:** a IA **nunca escreve no banco**. Ela só *propõe*; código PHP determinístico grava, disparado por **clique em botão**. Isso é o que torna seguro deixar a IA "administrar tudo".

## 2. Decisões fechadas

| Tema | Decisão |
|---|---|
| Framework | **Laravel 13** (exige PHP ≥ 8.3; ambiente tem 8.3.33 — confirmado na F0-01) |
| Banco | **MySQL 8** (mesmo do legado → dump compatível) |
| Interface | Somente Telegram (bot), sem web |
| Biblioteca Telegram | `nutgram/laravel` (polling por padrão, webhook opcional) |
| IA | Claude **Haiku 5.5** (`claude-haiku-5-5`) via `laravel/ai` (provider `anthropic`); escalar para Sonnet 5.5 (`claude-sonnet-5-5`) só em casos ambíguos |
| Acesso | Allowlist de `from.id` do Telegram no `.env` + verificação opcional de telefone (compartilhar contato) |
| Papéis | `admin` (lê e escreve) e `viewer` (somente leitura) |
| PDF | `barryvdh/laravel-dompdf` (já usado no legado) |
| Fila/cache | No próprio MySQL (`database`), sem Redis |
| Hospedagem | Polling (sem domínio/HTTPS); webhook só se necessário |
| Escopo de IA | Muitos tipos de pergunta e relatório em linguagem natural |

> **Telefone:** bot do Telegram não tem número e não vê o telefone de quem escreve; recebe só o `user_id` numérico. O telefone só chega se a pessoa tocar em "Compartilhar contato" — e é obrigatório conferir `contact.user_id == from.id` (senão alguém encaminha o contato de outra pessoa).

## 3. Glossário (português ↔ banco ↔ IA)

| Termo do usuário | Tabela / campo | Observação |
|---|---|---|
| devedor, pessoa, membro | `members` | quem deve dinheiro |
| categoria | `categories` | ex.: Mercado, Saúde |
| origem | `origins` | cartão, banco ou lote; `kind` = `card`/`bank`/`batch`/`other` |
| titular | `origins.member_id` | dono do cartão/conta |
| vencimento, dia de pagamento | `origins.payday` | dia do mês (1–31) |
| lançamento, gasto, compra | `movements` | uma linha por parcela |
| período, competência, "pagar em…" | `movements.period` (`YYYY-MM`) | mês em que será pago |
| data da compra | `movements.date_buy` | data real da compra |
| parcela | `movements.installment` (`i/N`) + `group_id` | parcelas do mesmo grupo |
| recebimento, pagamento recebido | `receipts` | dinheiro que o devedor pagou |
| saldo devedor | calculado | `Σ movimentos − Σ recebimentos` |

---

## 4. Arquitetura

```
Telegram ──► Nutgram (polling `nutgram:run`  |  webhook opcional)
              │
              ├─ Middleware AllowedUsers ── from.id ∈ TELEGRAM_ALLOWED_IDS, só chat privado,
              │                              não autorizado = silêncio + log
              │
              ├─ Comandos (/ajuda /meuid /desfazer /custo /cancelar) ──► handlers determinísticos
              │
              ├─ callback_query (✅ ❌ ✏️ 🔎) ──► PendingActionService  (SEM IA)
              │
              └─ texto (depois: voz/foto) ──► AgentHandler ──► FinanceAgent (Laravel AI SDK → Claude Haiku 5.5)
                                                │  contexto: data de hoje (America/Sao_Paulo), glossário,
                                                │  catálogo compacto de membros/origens/categorias,
                                                │  pendências ativas do chat, últimos N turnos
                                                │
                                                ├─ Tools de LEITURA  → Eloquent parametrizado → resultado volta ao modelo
                                                └─ Tools de ESCRITA  → valida em PHP → cria PendingAction
                                                                          │
                          Preview gerado pelo PHP (<pre> + botões) ◄──────┘
                                    │ toque em ✅
                                    ▼
                          PendingActionService::confirm
                          revalida → DB::transaction → grava → audit_logs → edita a mensagem
```

### 4.1 Fluxo de uma mensagem de texto

1. Telegram entrega o update ao Nutgram (`allowed_updates`: apenas `message` e `callback_query`).
2. **Middleware** descarta chats que não sejam privados e IDs fora da allowlist (exceção controlada: `/meuid`, ver F0-08). Atualiza `telegram_users` (perfil, `last_seen_at`) e define o papel.
3. Roteamento: comando → handler fixo; callback → `PendingActionHandler`; texto → `AgentHandler`.
4. `AgentHandler`: trava por chat (`Cache::lock`) para serializar mensagens; checa teto diário e rate limit; envia `sendChatAction typing`; monta contexto; chama o agente.
5. Tools de leitura devolvem dados ao modelo, que redige a resposta em texto.
6. Tools de escrita (`propose_*`) **validam em PHP**, gravam um `PendingAction` e devolvem ao modelo um resumo curto.
7. ⚠️ **O preview mostrado ao usuário é gerado pelo PHP a partir do `payload`, nunca copiado do texto do modelo** — assim o que aparece na tabela é exatamente o que será gravado.
8. A mensagem do bot sai com botões `[✅ Confirmar] [✏️ Corrigir] [❌ Cancelar]`.

### 4.2 Fluxo de confirmação e correção

- `callback_data` usa `a:{uuid}:ok|no|ed` (≤ 64 bytes, limite do Telegram).
- 🔒 No callback: `from.id` deve ser o autor da pendência **e** ter papel `admin`.
- Confirmar é **idempotente**: `UPDATE pending_actions SET status='confirmed' WHERE id=? AND status='pending' AND expires_at > now()`; se 0 linhas afetadas, não grava nada (clique duplo / reenvio seguro).
- A gravação revalida tudo (entidades ainda existem e não estão arquivadas) dentro de `DB::transaction` e escreve `audit_logs` com `before/after`.
- **Corrigir:** o usuário responde em texto ("é 2026", "muda para 12x"); o agente vê a pendência ativa no contexto e chama `revise_proposal(id, mudanças)`. O PHP revalida, atualiza o payload e **edita a mesma mensagem** (`editMessageText`). Se o usuário usar *reply* numa mensagem do bot, essa pendência tem prioridade.
- Pendências expiram (padrão 30 min) via `php artisan pending:expire` agendado.

### 4.3 Componentes

| Componente | Responsabilidade |
|---|---|
| `AllowedUsers` (middleware) | Allowlist, papéis, chat privado |
| `AgentHandler` | Orquestra chamada à IA, limites, erros, registro de uso |
| `FinanceAgent` | Prompt de sistema + tools, via `laravel/ai` |
| Tools (`app/Ai/Tools/*`) | Interface entre IA e domínio; cada uma valida entrada |
| `Domain/Actions/*` | Regras de escrita (criar parcelas, atualizar, apagar, receber, entidades) |
| `NameResolver` | Resolve nomes digitados → IDs (acento/caixa, alias, aproximação) |
| `ProposalValidator` | Erros e alertas (datas absurdas, valores altos, etc.) |
| `PendingActionService` | Criar, revisar, confirmar, cancelar, expirar |
| `PreviewFormatter` | Tabela em `<pre>`, truncamento (4096 chars), escape de HTML |
| `BalanceService` | Saldo = recebimentos − movimentos por membro/período |
| `ReportService` | Dados + PDF/CSV dos relatórios |
| `AuditLog` + `/desfazer` | Rastreio e reversão da última ação confirmada |

---

## 5. Stack e dependências

| Pacote | Uso |
|---|---|
| `laravel/framework` | Núcleo |
| `nutgram/laravel` (1.8.x) | Bot Telegram (polling, webhook, middleware, teclados inline). A 2.x exige PHP 8.4 |
| `laravel/ai` (1.x) | Agentes, tools, memória de conversa; exige PHP ≥ 8.3, Laravel 12/13 |
| `barryvdh/laravel-dompdf` | PDF dos relatórios |
| `pestphp/pest` (ou PHPUnit) | Testes |
| `laravel/pint` | Estilo de código |

Alternativa registrada: se o `laravel/ai` não expuser algo necessário da Anthropic (cache de prompt, contagem de tokens), usar o SDK oficial `anthropics/anthropic-sdk-php` — decidir no *spike* da F3-01. **Decidido na F3-01 (2026-12-10): o `laravel/ai` 1.6 expõe tudo o que o agente precisa; o SDK oficial não será usado** (provas em `tests/Feature/Ai/AnthropicSdkContractTest.php`).

Extensões PHP necessárias: `pdo_mysql`, `mbstring`, `bcmath`, `intl`, `dom`, `json` (e `gd` se o PDF usar imagens).

---

## 6. Banco de dados (MySQL 8)

### 6.1 Convenções

- Charset `utf8mb4`; collation `utf8mb4_0900_ai_ci` (ou `utf8mb4_unicode_ci`): **sem distinção de acento e caixa**, o que ajuda a casar "beatriz" com "Beatriz".
- **Dinheiro:** `DECIMAL(15,2)` no banco e `bcmath` no PHP. Nunca `float`.
- **Período:** `CHAR(7)` no formato `YYYY-MM` (permite comparação e ordenação como texto).
- Fuso da aplicação: `America/Sao_Paulo` (`APP_TIMEZONE`).
- Chaves estrangeiras com `RESTRICT`; entidades são **arquivadas** (`archived_at`), não apagadas; `movements` e `receipts` usam **soft delete** (`deleted_at`).
- Fila e cache no MySQL (`QUEUE_CONNECTION=database`, `CACHE_STORE=database`).

### 6.2 Bancos e usuários

| Banco | Para quê |
|---|---|
| `financeiro` | Produção/desenvolvimento do novo sistema |
| `financeiro_test` | Testes automatizados |
| `dalle_cost_legacy` | Restauração do dump do legado, usado só na importação (conexão `legacy`) |

Usuário MySQL **dedicado** (`financeiro`) com privilégios apenas nesses bancos — o legado usa `root`; o novo não. Na Fase 5 (opcional) um segundo usuário só com `SELECT`.

### 6.3 Tabelas de domínio (reaproveitadas do legado, IDs preservados)

**`members`** — devedores

| Coluna | Tipo | Notas |
|---|---|---|
| id | bigint unsigned PK | |
| name | varchar(120) | indexado |
| aliases | json null | apelidos ("Bia", "Ful") |
| archived_at | timestamp null | |
| created_at / updated_at | timestamp | |

**`categories`** — `id`, `name` varchar(120), `archived_at`, timestamps.

**`origins`** — cartões, bancos, lotes

| Coluna | Tipo | Notas |
|---|---|---|
| id | bigint unsigned PK | |
| name | varchar(120) | |
| kind | enum(`card`,`bank`,`batch`,`other`) default `other` | **novo** |
| payday | tinyint unsigned null | **1–31**; no legado era string |
| member_id | bigint unsigned null FK → members | titular |
| archived_at, timestamps | | |

**`movements`** — lançamentos (uma linha por parcela)

| Coluna | Tipo | Notas |
|---|---|---|
| id | bigint unsigned PK | |
| group_id | char(36) null, index | uuid; agrupa parcelas |
| value | decimal(15,2) | **por parcela** |
| date_buy | date null | data da compra |
| period | char(7) | `YYYY-MM` (competência) |
| member_id / origin_id / category_id | bigint unsigned null FK | RESTRICT |
| description | text null | |
| installment | varchar(10) null | `i/N`, ex. `2/5` |
| deleted_at | timestamp null | **novo** (soft delete) |
| created_at / updated_at | timestamp | |

Índices: `(member_id, period)`, `(origin_id, period)`, `(period)`, `(group_id)`.

**`receipts`** — recebimentos

| Coluna | Tipo | Notas |
|---|---|---|
| id | bigint unsigned PK | |
| value | decimal(15,2) | |
| period | char(7) | competência que o pagamento quita |
| date_receipt | date null | data em que recebeu |
| member_id | bigint unsigned null FK | |
| description | varchar(255) null | **novo** |
| deleted_at | timestamp null | **novo** |
| timestamps | | |

Índice: `(member_id, period)`.

### 6.4 Tabelas de controle (novas)

| Tabela | Colunas principais | Função |
|---|---|---|
| `telegram_users` | id, `telegram_id` (unique), name, username, phone, phone_verified_at, `role` (`admin`/`viewer`), last_seen_at | Perfil de quem fala com o bot. **A autoridade é o `.env`**; a tabela é só registro |
| `pending_actions` | `id` uuid PK, telegram_user_id, chat_id, message_id, `type`, `payload` json (já resolvido em IDs), `status` (`pending`/`confirmed`/`cancelled`/`expired`/`failed`), expires_at, executed_at, `result` json | Propostas aguardando clique; índices `(status, expires_at)`, `(telegram_user_id, status)` |
| `audit_logs` | id, telegram_user_id, pending_action_id, `action`, subject_type, subject_id, group_id, `before` json, `after` json, created_at | Rastro de tudo que foi gravado; base do `/desfazer` |
| `llm_usage` | id, telegram_user_id, model, input_tokens, output_tokens, cost_usd decimal(10,6), created_at | `/custo` e teto diário |
| tabelas de conversa | `agent_conversations` e `agent_conversation_messages`: migration do `laravel/ai` **copiada** para `database/migrations/` (a tag `ai-migrations` não existe na 1.6; ver F3-01) | Memória curta do chat (usar ou não o armazenamento do SDK é decisão da F3-07) |
| `jobs`, `cache`, `cache_locks`, `migrations` | padrão Laravel | |

---

## 7. Regras de negócio

1. **Saldo.** `saldo devedor = Σ movements.value − Σ receipts.value`, filtrado por membro e **`period`** (não por `date_buy`). Positivo = ainda deve; negativo = pagou a mais. Se o ano não for informado, usa o ano corrente (fuso Brasil), como o painel antigo.
2. **Parcelas.** Para `quantity = N`: cria N linhas; linha *i* tem `period = início + (i−1) meses`, `installment = "i/N"`, mesmo `group_id` (uuid). Compra à vista = `1/1`, com seu próprio `group_id`.
3. **Valor por parcela vs total.** `movements.value` é sempre *por parcela*.
   - "3x de 100" → 100 por parcela.
   - "300 em 3x" / "total 300" → divide; arredonda para baixo ao centavo e a **última parcela absorve a diferença**.
   - Ambíguo → o bot **pergunta**. O preview sempre mostra *por parcela* e *total*.
4. **Datas e períodos.**
   - "janeiro" sem ano → próxima ocorrência futura; o preview mostra o resolvido.
   - Data de compra omitida → hoje, marcada como "assumido" no preview.
   - Recebimento sem período → pergunta a competência (sugere o mês corrente).
5. **Entidades.** Nome inexistente → oferece criar na mesma confirmação; nome ambíguo → botões para escolher; nome parecido (aproximação) → pede confirmação.
6. **Exclusão.** Apagar parcelas aceita escopo: *só esta*, *todas do grupo*, *a partir da parcela N*, ou *IDs específicos*. Sempre soft delete + confirmação.
7. **Entidades em uso** (membro/origem/categoria com lançamentos) → só podem ser **arquivadas**, nunca excluídas.

### 7.1 Validações e alertas (em PHP, não no prompt)

| Regra | Tipo |
|---|---|
| `value` ≥ 0,01 | erro |
| `quantity` entre 1 e 1000 | erro (alerta acima de 60) |
| `period` válido `YYYY-MM` | erro |
| `date_buy` válida | erro |
| `date_buy` mais de `FINANCEIRO_MAX_FUTURE_DAYS` (padrão 7) à frente de hoje | ⚠️ alerta |
| `period` anterior ao mês da compra | ⚠️ alerta |
| `period` a mais de 60 meses à frente | ⚠️ alerta |
| `value` acima de `FINANCEIRO_HIGH_VALUE` (padrão R$ 50.000) | ⚠️ alerta |
| possível duplicata (mesmo membro, valor, origem e data nos últimos 10 min) | ⚠️ alerta |

Erros bloqueiam a proposta; alertas aparecem no preview e o usuário decide.

---

## 8. Camada de IA

### 8.1 Agente

- Provider `anthropic`, modelo padrão `claude-haiku-5-5`.
- Máximo de **~6 passos** de tool por mensagem; janela de histórico curta (últimos ~10 turnos).
- Teto diário `FINANCEIRO_LLM_DAILY_BUDGET_USD`: ao estourar, o bot responde que atingiu o limite e só aceita comandos fixos.
- O **prompt de sistema** (`app/Ai/prompts/system.md`) contém: data/hora de hoje e fuso; glossário da seção 3; regras da seção 7; catálogo compacto (nome + id) de membros, origens e categorias; pendências ativas do chat; instruções de formato de resposta; e a regra *"você só altera dados chamando `propose_*`; nunca afirme que algo foi salvo antes da confirmação"*.
- Para viewers, as tools de escrita **nem são registradas**.

### 8.2 Tools de leitura (executam direto; Eloquent parametrizado, **sem SQL livre**)

| Tool | Parâmetros principais | Retorno |
|---|---|---|
| `find_entities` | `kind` (member/origin/category), `query` | candidatos com id, nome, score |
| `query_movements` | member, origin, category, period_from, period_to, date_buy_from/to, min/max value, text, installment_group, order, limit | linhas + total |
| `aggregate` | metric (sum/count/avg), group_by (member/origin/category/period/payday), mesmos filtros | grupos e totais |
| `get_balance` | member?, period_from, period_to | movimentos, recebimentos, saldo, quebra por origem/vencimento |
| `list_installments` | group_id ou movement_id | parcelas (pagas/restantes por período) |
| `query_receipts` | member, period_from/to, date range | recebimentos + total |
| `generate_report` | type, filters, format (pdf/csv) | arquivo enviado via `sendDocument` |

Tipos de relatório: por devedor/mês, por origem (fatura), por categoria, extrato completo, saldo geral.

### 8.3 Tools de escrita (só propõem)

`propose_movements(itens[])` · `propose_update_movements` · `propose_delete_movements(escopo)` · `propose_receipt` / `propose_update_receipt` / `propose_delete_receipt` · `propose_entity_change(kind, criar|renomear|arquivar, dados)` · `revise_proposal(id, mudanças)`.

Todas: resolvem nomes → IDs, rodam o `ProposalValidator`, criam `PendingAction` e retornam um resumo curto ao modelo.

### 8.4 Exemplos de mensagens → comportamento esperado (base do conjunto de avaliação)

| Mensagem | Esperado |
|---|---|
| "lance 10 reais para beatriz no nubank, pagar em janeiro de 2027, compra em 10/12/2026" | `propose_movements` 1 linha, `period=2027-01`, `installment=1/1` |
| "…compra em 10/12/2027" | mesma proposta com ⚠️ de data muito à frente |
| "300 em 3x pro fulano no itaú a partir de fevereiro" | 3 linhas de 100,00, períodos 02/03/04, `1/3…3/3` |
| "3x de 150 pra beatriz no nubank, categoria mercado" | 3 linhas de 150,00 |
| "fulano me pagou 300 hoje" | pergunta a competência → `propose_receipt` |
| "quanto o fulano deve em dezembro/2027?" | `get_balance` |
| "total da fatura do nubank em janeiro" | `aggregate` por origem + período |
| "o que a beatriz comprou mês passado?" | `query_movements` |
| "quais parcelas faltam do tênis do fulano?" | `find_entities` → `list_installments` |
| "apaga as parcelas 4 a 6 desse grupo" | `propose_delete_movements` |
| "cria categoria Farmácia" | `propose_entity_change` |
| "o nubank é cartão, vence dia 10, titular Carlos" | `propose_entity_change` (rename/kind/payday) |
| "me gera o relatório do fulano de 2027" | `generate_report` |
| "lança 20 pra maria" (Maria não existe) | oferece criar Maria na mesma confirmação |
| "lança 20 pra ana" (duas Anas) | botões para escolher |

---

## 9. Segurança 🔒

- **Allowlist:** compara `from.id` (nunca `username`), só chat privado. Não autorizado → silêncio + log (não revela que o bot existe).
- **`/meuid`:** única exceção — responde só o próprio ID numérico a quem pedir, para viabilizar o primeiro cadastro. Desativável com `TELEGRAM_ENABLE_MEUID=false` depois da configuração.
- **Papéis:** `TELEGRAM_ADMIN_IDS` escrevem; demais IDs da lista leem. Verificado no registro de tools **e** no executor.
- **Telefone (opcional):** botão "Compartilhar contato"; aceitar só se `contact.user_id == from.id` e o número estiver em `TELEGRAM_ALLOWED_PHONES`.
- **Webhook (se usado):** validar `secret_token`; deduplicar por `update_id`.
- **Confirmação:** só o autor confirma; `expires_at`; revalidação no momento de gravar; idempotência por transição de status.
- **Prompt injection:** conteúdo de `description` volta ao modelo apenas como dado; sem escrita direta, o pior caso é uma proposta errada que você vê antes de confirmar.
- **HTML do Telegram:** todo texto vindo de usuário/banco passa por `htmlspecialchars` antes de entrar em `<pre>`.
- **Reversibilidade:** soft delete, `audit_logs`, `/desfazer`, backup agendado.
- **Segredos:** `.env` fora do git; `ANTHROPIC_API_KEY` e token do bot só no servidor; nunca copiar segredos do legado (usuário `root`, `APP_KEY`).
- **Custo:** teto diário, limite de passos e rate limit por usuário.

---

## 10. Importação do legado

O projeto antigo **não tem arquivo `.sql`**; o dump será gerado do MySQL `dalle_cost`.

1. Gerar dump apenas dos dados das 5 tabelas (`members`, `categories`, `origins`, `movements`, `receipts`): `mysqldump --no-create-info --complete-insert`.
2. Restaurar em `dalle_cost_legacy` (conexão `legacy`), sem tocar no banco de origem.
3. **Inspecionar antes de importar:** valores distintos de `origins.payday`; formatos de `period` e de datas; quantidade de `group_id` nulos; lançamentos com `member_id`/`origin_id`/`category_id` nulos.
4. `php artisan legacy:import [--dry-run] [--fresh]` copia **na ordem das FKs** (members → categories → origins → movements → receipts), **preservando IDs**, normalizando:
   - `period`: aceita `YYYY-MM` e o antigo `MM/YYYY`.
   - `date_buy` / `date_receipt`: aceita `date` e o antigo `d/m/Y`.
   - `payday`: converte para 1–31; valores inválidos vão para o relatório.
   - `group_id` nulo (parcelas anteriores a 2026-09-22): **não adivinha agrupamento**; lista em relatório de suspeitas.
5. `php artisan legacy:reconcile`: compara contagem e `SUM(value)` **por (membro, período)** — e por tabela — entre legado e novo. Tem que fechar **ao centavo**.
6. Ajustar `AUTO_INCREMENT` após a cópia.
7. **Não importar:** `users`, `sessions`, `cache`, `jobs`, `personal_access_tokens`.
8. Pós-importação: classificar `origins.kind` (pode ser pelo chat: "o Nubank é cartão").

⚠️ Pontos do legado que o novo sistema corrige: PDF somava movimentos sem origem mas não os listava; `payday` string ordenava "10" antes de "5"; relatório não mostrava recebimentos nem saldo; exclusão era definitiva.

---

## 11. Estrutura de pastas (alvo)

```
app/
  Ai/
    FinanceAgent.php
    Tools/                 # FindEntities, QueryMovements, Aggregate, GetBalance, ListInstallments,
                           # QueryReceipts, GenerateReport, ProposeMovements, ProposeReceipt, ...
    prompts/system.md
  Telegram/
    Middleware/AllowedUsers.php
    Handlers/              # AgentHandler, PendingActionHandler, CommandHandlers
    Keyboards/
    Formatters/PreviewFormatter.php
  Domain/
    Actions/               # CreateMovements, UpdateMovements, DeleteMovements, CreateReceipt, ...
    Services/              # NameResolver, ProposalValidator, PendingActionService, BalanceService, ReportService
    Enums/                 # OriginKind, PendingStatus, PendingType, Role
    Support/               # parsers de dinheiro/data/período
  Models/                  # Member Category Origin Movement Receipt PendingAction AuditLog TelegramUser LlmUsage
  Console/Commands/        # LegacyImport, LegacyReconcile, ExpirePending, BackupDatabase
config/financeiro.php      # allowlist, papéis, limites, teto diário, expiração
database/migrations/
resources/views/reports/   # blade do PDF
routes/telegram.php        # registro de handlers (convenção do Nutgram — confirmar na F0-07)
tests/{Unit,Feature,Ai}/
PROJETO.md
```

## 12. Configuração (`.env.example` alvo)

```dotenv
APP_NAME=Financeiro
APP_ENV=local
APP_TIMEZONE=America/Sao_Paulo
APP_LOCALE=pt_BR

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=financeiro
DB_USERNAME=financeiro
DB_PASSWORD=
DB_COLLATION=utf8mb4_0900_ai_ci
# conexão do legado (apenas para legacy:import)
LEGACY_DB_DATABASE=dalle_cost_legacy

QUEUE_CONNECTION=database
CACHE_STORE=database

# Telegram (TELEGRAM_TOKEN é a variável do pacote nutgram/laravel, confirmada na F0-07)
TELEGRAM_TOKEN=
TELEGRAM_ALLOWED_IDS=
TELEGRAM_ADMIN_IDS=
TELEGRAM_ALLOWED_PHONES=
TELEGRAM_ENABLE_MEUID=true
# Comandos de teste do fluxo sem IA (/lancar, /receber; F2-08). Desligados por padrão: ligue só em desenvolvimento.
TELEGRAM_ENABLE_DEV_COMMANDS=false

# IA (confirmado na F3-01: ANTHROPIC_API_KEY e FINANCEIRO_AI_MODEL são lidos pelo config/ai.php; os outros dois entram na F3-06 e na F3-08)
ANTHROPIC_API_KEY=
FINANCEIRO_AI_MODEL=claude-haiku-5-5
FINANCEIRO_LLM_DAILY_BUDGET_USD=1.00
FINANCEIRO_AGENT_MAX_STEPS=6

# Regras
FINANCEIRO_PENDING_TTL_MINUTES=30
FINANCEIRO_MAX_FUTURE_DAYS=7
FINANCEIRO_HIGH_VALUE=50000
```

---

## 13. Etapas e tarefas

### Fase 0 — Fundação

**Pronto quando:** o bot responde apenas ao seu ID autorizado e ignora qualquer outra conta. ✔ **Cumprido em 2026-12-10** (teste ao vivo com a conta do usuário + 30 testes automatizados cobrindo estranho, grupo e `/meuid`).

- [x] **F0-01 Verificar ambiente.** PHP ≥ 8.3, Composer, MySQL 8 em execução no WSL, extensões da seção 5. Decidir a versão do Laravel.
  - Resultado (2026-12-10): PHP **8.3.33** ✓ · Composer **2.7.1** ✓ · cliente MySQL **8.0.46** ✓ e servidor respondendo na porta local ✓ · Git **2.34.1** ✓ · pasta do projeto contém só `PROJETO.md`.
  - Extensões exigidas pelo Laravel 13 (ctype, curl, dom, fileinfo, filter, hash, mbstring, openssl, pcre, PDO, session, tokenizer, xml) estão todas presentes; também há `pdo_mysql`, `gd`, `zip`.
  - **Decisão:** Laravel 13 (correções até Q3/2027 e segurança até mar/2028; o Laravel 12 do legado só recebe segurança desde ago/2026).
  - ⚠️ Faltam `bcmath` e `intl` (não exigidas pelo Laravel, mas previstas neste plano) → ver F0-01b.
  - ℹ️ Todo comando `php` imprime um aviso: `redis.so` não carrega (`undefined symbol: igbinary_serialize`, ordem de carga das extensões). Não afeta este projeto (fila e cache no MySQL), mas o aviso pode poluir a saída de comandos; correção opcional em F0-01b.
- [x] **F0-01b Completar extensões do PHP** *(ação do usuário, exige `sudo`; recomendada antes da Fase 2)*. Instalar `bcmath` (aritmética de dinheiro) e `intl` (formatação pt_BR) com `sudo apt install php8.3-bcmath php8.3-intl` e conferir com `php -m`. Verificado em 2026-12-10: os pacotes existem no repositório `ondrej/php` (candidato 8.3.36, o PHP instalado é 8.3.33, então o apt deve atualizar os pacotes `php8.3-*` junto — correção de patch). O `sudo` exige senha, por isso **esta tarefa é sua**; opcionalmente inclua `unzip` no mesmo comando (`sudo apt install php8.3-bcmath php8.3-intl unzip`).
  - ⚠️ 1ª e 2ª tentativas (2026-12-10) falharam com **404** em todos os pacotes `php8.3-*`. Diagnóstico: o índice local do PPA `ondrej/php` foi atualizado pela última vez em **2026-11-12** e ainda aponta para a build `8.3.36`, que foi removida; o PPA hoje só tem a **`8.3.37-2`**. Ou seja, o `sudo apt update` ainda não tinha sido executado com sucesso antes do `install`. Comando correto, numa linha só: `sudo apt update && sudo apt install php8.3-bcmath php8.3-intl unzip` (o `&&` impede instalar se o `update` falhar). Depois conferir com `php -m | grep -E "bcmath|intl"`.
  - ⚠️ Não rodar `sudo apt autoremove` por enquanto: o apt lista `php8.3-mbstring` e `php8.3-sqlite3` como "não mais necessários" (foram instalados como dependência de um metapacote ausente) e removeria extensões que usamos. Se quiser evitar o risco: `sudo apt-mark manual php8.3-mbstring php8.3-sqlite3`.
  - ✅ Concluída (2026-12-10): `php -m` mostra `bcmath`, `intl`, `mbstring`, `gd`, `pdo_mysql`; PHP agora **8.3.37**; `unzip` instalado (`/usr/bin/unzip`). O aviso do `redis.so` persiste (inofensivo, extensão não usada). O erro de GPG do repositório `yarn` no `apt update` é alheio ao projeto. Opcional: silenciar o aviso do `redis.so` carregando `igbinary` antes dele ou desativando a extensão `redis`, que não usamos. Sem `bcmath`/`intl` o projeto ainda funciona (o Laravel traz `brick/math`), mas o plano assume as duas.
- [x] **F0-02 Criar o projeto Laravel** em `/home/carlosdavi/financeiro`. ⚠️ O `composer create-project` exige pasta vazia e esta já contém `PROJETO.md`: criar numa pasta temporária e mover, ou mover o arquivo temporariamente.
  - Resultado (2026-12-10): criado com `composer create-project laravel/laravel` numa pasta irmã temporária e movido com `mv -n` (sem sobrescrever); temporária removida com `rmdir`. Skeleton **v13.11.0**, `php artisan --version` → **Laravel Framework 13.46.0**; `PROJETO.md` intacto.
  - Sobras do skeleton a tratar na **F0-04**: (a) `database/database.sqlite` criado pelo Composer (migrou `users`, `cache`, `jobs` no SQLite) → apagar; (b) migration padrão `create_users_table` cria `users`, `password_reset_tokens` e `sessions`, que **não usamos** (sem login web; o acesso é `telegram_users`) → remover/ajustar mantendo `cache` e `jobs`; (c) `.env` atual aponta para `DB_CONNECTION=sqlite`, a trocar para MySQL na F0-03.
  - ⚠️ O skeleton trouxe `CLAUDE.md` e `AGENTS.md` (idênticos) pedindo para instalar o **Laravel Boost**. Não faz parte do plano e **não foi instalado**; decisão registrada na seção 16 e na F0-05.
  - ℹ️ `unzip` não está instalado, então o Composer extrai pacotes pelo PHP (mais lento e perde permissões de execução). Opcional: `sudo apt install unzip` (ver F0-01b).
- [x] **F0-03 Preparar o MySQL.** Criar bancos `financeiro` e `financeiro_test`, usuário dedicado com privilégios só neles; configurar `.env`; adicionar a conexão `legacy` em `config/database.php`.
  - Resultado (2026-12-10): criados `financeiro`, `financeiro_test` e `dalle_cost_legacy` (vazio, aguarda o dump da F1-04), todos `utf8mb4` / `utf8mb4_0900_ai_ci`. Usuário `financeiro` (`@localhost` e `@127.0.0.1`) com `ALL PRIVILEGES` **somente** nesses 3 bancos; senha aleatória gravada apenas no `.env` (chmod 600, ignorado pelo git). Servidor: MySQL 8.0.46, porta 3306.
  - `.env` agora: `DB_CONNECTION=mysql`, `DB_DATABASE=financeiro`, `DB_USERNAME=financeiro`, `DB_COLLATION=utf8mb4_0900_ai_ci`, `LEGACY_DB_DATABASE=dalle_cost_legacy`. Conexão `legacy` adicionada em `config/database.php` (mesmas credenciais, outro banco).
  - Verificado com `php artisan db:show` e `db:show --database=legacy`: ambas conectam (0 tabelas em cada).
  - O dump do legado (F1-04) será gerado com o acesso admin do `dalle-cost`; o usuário `financeiro` só escreve em `dalle_cost_legacy`. O banco de origem `dalle_cost` **não é tocado** por este projeto.
  - ⚠️ Na F0-01, `mysqladmin ping` sem credenciais voltou *Access denied* para o usuário do sistema (`carlosdavi`): o servidor está no ar, mas não há acesso sem senha. Definir aqui qual acesso administrativo usar para criar bancos e usuário (ex.: `sudo mysql`, ou as credenciais admin que o legado já usa); **não copiar senhas para arquivos versionados**.
- [x] **F0-04 Configuração base.** Timezone `America/Sao_Paulo`, locale `pt_BR`, fila e cache em `database`; `config/financeiro.php` lendo o `.env`.
  - Incluir a limpeza das sobras do skeleton (ver F0-02): apagar `database/database.sqlite`; remover/ajustar a migration `create_users_table` (sem `users`/`password_reset_tokens`/`sessions`; manter `cache` e `jobs`) e trocar `SESSION_DRIVER` para `array`/`file`, já que não há sessão web.
  - Ajustar `phpunit.xml` para os testes rodarem em MySQL `financeiro_test` (o skeleton usa SQLite em memória) e rodar `php artisan migrate` para criar as tabelas padrão.
  - Resultado (2026-12-10): `config/app.php` → `timezone` = `env('APP_TIMEZONE', 'America/Sao_Paulo')`, `locale` e `faker_locale` = `pt_BR`. `config/financeiro.php` criado (seções `telegram`, `ai`, `rules`; listas de IDs viram `int[]`, telefones viram só dígitos, dinheiro fica como string para bcmath; `config:show financeiro` confirma a leitura do `.env`). `.env`: `APP_NAME=Financeiro`, `APP_LOCALE`/`APP_FAKER_LOCALE=pt_BR`, `SESSION_DRIVER=array`, `CACHE_STORE`/`QUEUE_CONNECTION=database`, `APP_TIMEZONE` e as variáveis `TELEGRAM_*` (vazias, preenchidas na F0-06) e `FINANCEIRO_*`.
  - Sobras do skeleton removidas: `database/database.sqlite`, migration `create_users_table`, `app/Models/User.php`, `database/factories/UserFactory.php`; `DatabaseSeeder` ficou vazio (dados fictícios na F1-03). `php artisan migrate` criou no `financeiro`: `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `migrations`.
  - `phpunit.xml` → `DB_CONNECTION=mysql`, `DB_DATABASE=financeiro_test` (o `<env>` do phpunit tem precedência sobre o `.env`; usuário e senha continuam só no `.env`). Cache/sessão `array` e fila `sync` nos testes mantidos.
  - Verificação: `about` mostra timezone `America/Sao_Paulo`, locale `pt_BR`, cache/fila `database`, sessão `array`; `DB_DATABASE=financeiro_test php artisan db:show` conecta como `financeiro`; `php artisan test` → 2 testes passando. ⚠️ Esses 2 testes não tocam no banco: a conexão real com `financeiro_test` só é exercitada de fato quando houver testes com `RefreshDatabase` (F0-09/F1).
  - Pendências deixadas de propósito: `config/auth.php` ainda aponta para `App\Models\User` (inofensivo; não há login web — revisar/limpar se algum dia o `config/auth.php` for tocado); rota `/` (welcome) do skeleton ainda existe e é o que o `ExampleTest` testa; `.env.example` completo fica na F0-05.
- [x] **F0-05 (opcional) `git init`**, `.gitignore`, `.env.example` completo da seção 12.
  - ✅ Já resolvido (2026-12-10): `CLAUDE.md` e `AGENTS.md` do skeleton (que pediam o Laravel Boost) foram substituídos por um ponteiro curto para este `PROJETO.md`; **Boost não será instalado**. Se algum dia quiser o Boost, é decisão nova.
  - Resultado (2026-12-10): `git init -b dev`; remoto `origin` = `git@github.com:For-Davi/financeiro.git` (**repositório público**). SSH: o `Host github.com` do `~/.ssh/config` já usa a chave `id_rsa_004`; `ssh -T git@github.com` respondeu `Hi For-Davi!`, então nada precisou ser trocado. `.env.example` completo (seção 12, adaptado) e `.gitignore` reforçado: `.env.*` (menos o `.env.example`), `*.sql`, `*.sql.gz`, `/storage/backups/`, `/storage/app/reports/`.
  - ⚠️ **Repositório público:** nunca versionar nomes reais de devedores, valores reais, dump do legado, backups ou relatórios gerados (`PROJETO.md`, testes, fixtures e seeders usam só nomes fictícios). Os exemplos do `PROJETO.md` foram anonimizados antes do primeiro commit.
  - ℹ️ O `.gitignore` **global** do usuário ignora `CLAUDE.md` e `.claude/` (incluindo `.claude/commands/continuar.md`): não vão para o repositório. O `AGENTS.md` leva o mesmo ponteiro para este arquivo. O hook `commit-msg` do template (`~/.git-templates`) só remove trailers de coautoria/atribuição automática da mensagem.
- [x] **F0-06 Criar o bot no @BotFather.** Guardar o token no `.env`. Descobrir seu ID (via `/meuid` na F0-08 ou @userinfobot) e preencher `TELEGRAM_ALLOWED_IDS` e `TELEGRAM_ADMIN_IDS`.
  - Resultado (2026-12-10): bot criado no @BotFather com `/setjoingroups` → Disable (`getMe` confirma `can_join_groups: false`). Token validado (`getMe` → `ok:true`) e gravado **só no `.env`**, por prompt oculto no terminal do usuário (nunca passou pelo chat). O ID numérico do usuário veio do `getUpdates` da própria API (sem bot de terceiros) e foi gravado em `TELEGRAM_ALLOWED_IDS` e `TELEGRAM_ADMIN_IDS`; `php artisan config:show financeiro.telegram` lê as duas listas como `int[]`.
  - ⚠️ Repositório público: token, ID e username do bot ficam **somente** no `.env` (ignorado pelo git); não escrevê-los no `PROJETO.md`, em testes ou fixtures. `TELEGRAM_ALLOWED_PHONES` segue vazio (verificação por telefone é opcional) e `TELEGRAM_ENABLE_MEUID=true` até a F0-08.
  - Mensagens antigas ("oi") ficam pendentes na API do Telegram por até 24 h e serão entregues ao primeiro `nutgram:run`: inofensivo, mas esperado.
- [x] **F0-07 Instalar `nutgram/laravel`.** Publicar config, registrar handlers, rodar `nutgram:run`. Confirmar a convenção de rotas (`routes/telegram.php`) e os nomes das variáveis `.env`.
  - Já confirmado na F0-06 (doc do `nutgram/laravel`): o token é `TELEGRAM_TOKEN` (`config/nutgram.php` → `env('TELEGRAM_TOKEN')`); `nutgram:run` faz polling; `safe_mode` liga sozinho com `APP_ENV=production` e, no webhook, usa `md5(config('app.key'))` como secret — então `TELEGRAM_WEBHOOK_SECRET` do `.env.example` **não é necessária** e foi removida do `.env.example` e da seção 12 (rever na F5-05).
  - Resultado (2026-12-10): `composer require nutgram/laravel` instalou **`nutgram/laravel` 1.8.0** + `nutgram/nutgram` 4.53.5 (+ `nutgram/hydrator`, `sergix44/container`). ⚠️ A 2.0.0 (a mais nova) exige **PHP ^8.4** e o ambiente é 8.3.37: o Composer escolheu sozinho a 1.8 (`^1.8`). Não migrar para a 2.x sem atualizar o PHP; a doc online pode descrever a 2.x, então na dúvida conferir o código em `vendor/nutgram/`.
  - `vendor:publish --tag=nutgram` criou `config/nutgram.php` e `routes/telegram.php` (convenção de rotas confirmada; carregado sozinho, `routes => true`). Em `config/nutgram.php`: `config.polling.allowed_updates = ['message', 'callback_query']` (chave confirmada no `NutgramServiceProvider` da 1.8.0). No console o pacote usa sempre **polling**; em testes (`runningUnitTests`) troca o bot por `Nutgram::fake` (útil na F0-09).
  - `routes/telegram.php` tem um `/start` **provisório** ("Financeiro no ar.") só para provar o polling; é substituído na F0-08, quando o middleware `AllowedUsers` passa a barrar quem não está na allowlist.
  - Verificação: `nutgram:list` mostra `onCommand /start`; `nutgram:run --once --pollingTimeout=10` → o bot respondeu "Financeiro no ar." no chat do usuário. ⚠️ `--once` (modo `SingleUpdate`) lê só o **último** update pendente (`offset -1`), processa, confirma e encerra; a 1ª tentativa foi inconclusiva porque o último update era um texto ("oi") sem handler. Para testar um comando, ele tem que ser a última mensagem. Em produção/dev contínuo usar `nutgram:run` (sem `--once`).
- [x] **F0-08 Middleware `AllowedUsers` + `/start`, `/ajuda`, `/meuid`.** Regras da seção 9 (inclui a exceção do `/meuid` e a flag que a desliga).
  - Resultado (2026-12-10): criados `app/Domain/Enums/Role.php` (`admin`/`viewer`, resolvido por `from.id` a partir de `config/financeiro.php`; **admin é permitido mesmo fora de `TELEGRAM_ALLOWED_IDS`**), `app/Telegram/Middleware/AllowedUsers.php` e `app/Telegram/Commands/{Start,Ajuda,MeuId}Command.php` (formato do Nutgram **4.x**: classe que estende `Command`, registrada com `registerCommand`; na 5.x isso muda para interface). `routes/telegram.php`: middleware global + 3 comandos + `fallback` para texto livre (o `/start` provisório da F0-07 foi removido).
  - Desenho: o middleware é **global e negar-por-padrão**; o Nutgram o anexa a todo handler, inclusive o `fallback`, então uma mensagem solta de um estranho também passa pelo porteiro. Ordem: chat não privado → ignora + log; `from.id` fora da allowlist → silêncio + `Log::warning('telegram.acesso_negado')` com motivo, `from_id`, tipo do chat e `update_id` (**nunca o texto**); autorizado → segue. Única exceção: o texto exato `/meuid` (com `TELEGRAM_ENABLE_MEUID=true`, só `update->message`, não clique de botão) → o próprio middleware responde só o ID de quem pediu e encerra a cadeia, sem chegar a outro handler. Com a flag `false`, o comando nem é registrado e a exceção some.
  - Verificação: `pint --test --dirty` passou (corrigi `routes/telegram.php` à mão); `Role::forTelegramId` → `Admin` para o ID do usuário e `null` para um ID aleatório e para `null`; `nutgram:list` mostra os 3 comandos + fallback; teste real com `nutgram:run` em segundo plano: `/ajuda` lista os comandos, `/meuid` devolve o ID do próprio usuário, texto solto cai no fallback; `storage/logs/laravel.log` não foi criado (nenhum aviso/erro). ⚠️ O caminho do **estranho** (silêncio + log) e o do **grupo** não deram para testar ao vivo (só há uma conta): ficam na F0-09.
  - Adiado de propósito: a seção 4.1 manda o middleware atualizar `telegram_users` (perfil, `last_seen_at`), mas a tabela só nasce na F1-02 → o registro entra lá. Recomendação: depois que todos os IDs estiverem no `.env`, pôr `TELEGRAM_ENABLE_MEUID=false` (reduz a única exceção ao silêncio).
- [x] **F0-09 Testes da allowlist** com os utilitários de teste do Nutgram: ID permitido responde; ID fora da lista não recebe nada; grupo é ignorado.
  - Cobrir também (ficou sem teste ao vivo na F0-08): estranho mandando texto solto → silêncio e **exatamente 1** log `telegram.acesso_negado` (conferir que o `fallback` só dispara quando nenhum handler casa, sem duplicar o log); estranho mandando `/meuid` → recebe só o ID; `/meuid arg` de estranho → silêncio; `/meuid` com a flag desligada → silêncio; admin fora de `TELEGRAM_ALLOWED_IDS` → permitido; log nunca contém o texto da mensagem. Em testes o pacote troca o bot por `Nutgram::fake`.
  - Resultado (2026-12-10): `tests/Feature/Telegram/RoleTest.php` (7) e `tests/Feature/Telegram/AllowedUsersTest.php` (21) com o bot falso, **IDs fictícios (111 admin, 222 viewer, 333 estranho) e `financeiro.telegram.*` definidos no `setUp`** (nunca dependem do `.env`). Cobrem: autorizados (admin, viewer, admin fora da allowlist, fallback, `/meuid`); estranho em `/start`, `/ajuda`, texto solto e clique de botão → silêncio + **exatamente 1** `Log::warning` (motivo, `from_id`, `chat_type`); o log **não contém o texto** da mensagem; `/meuid` de estranho (com e sem `@bot`; com argumento ou flag desligada = silêncio); grupo, supergrupo, canal, `sender` e tipo desconhecido ignorados até para admin; estranho pedindo `/meuid` em grupo ignorado. Suíte inteira: **30 testes, 62 asserções, todos passando** (+ `pint --test` ok). Sem banco (nenhum `RefreshDatabase`).
  - Achado nos testes, corrigido em produção: no bot falso o `Update::$update_id` não é inicializado e `updateId()` lança `Error` (no Telegram real sempre vem preenchido). O `deny()` agora lê `update()?->update_id ?? null` e o tipo do chat (`Chat::$type` é `ChatType|string`) sem assumir enum — o caminho de negar **nunca pode lançar exceção**, porque no Nutgram uma exceção sem tratador derruba o polling (tratador global de exceções = F4-06).
  - ⚠️ Armadilhas dos testes do Nutgram (valem para as próximas fases): (1) resolver o bot com `app(Nutgram::class)` **depois** de ajustar a config e **só então** chamar `Log::spy()`, senão o provider recebe `null` como logger; (2) quem fala e o tipo do chat vêm de `setCommonUser()`/`setCommonChat()` (o `hearCallbackQueryData` não aceita remetente); (3) o `routes/telegram.php` é carregado na primeira resolução do bot, então flags lidas ali (`enable_meuid`) têm que ser definidas antes; (4) `assertNoReply()` e `assertCalled('sendMessage', n)` bastam para "silêncio" e "exatamente n respostas".

### Fase 1 — Banco e importação do legado

**Pronto quando:** `legacy:reconcile` não aponta nenhuma diferença (contagens e somas por membro/período).

- [x] **F1-01 Migrations de domínio** (6.3) + Models, casts (`decimal:2`, `date`), relacionamentos e enum `OriginKind`.
  - Resultado (2026-12-10): 5 migrations (`2026_12_10_13000{1..5}_create_{members,categories,origins,movements,receipts}_table`), models `Member`, `Category`, `Origin`, `Movement`, `Receipt` em `app/Models/`, enum `App\Domain\Enums\OriginKind` (`card|bank|batch|other`) e trait `App\Models\Concerns\Archivable` (`scopeActive()` e `isArchived()`; as ações de arquivar entram na F2-03). `Movement` e `Receipt` com `SoftDeletes`; `value` com cast `decimal:2` (lido como **string** `"10.00"`, para bcmath), `date_buy`/`date_receipt` como `date`, `aliases` como `array`, `kind` como enum, `payday` como `integer`. `$fillable` explícito em todos (a importação do legado, F1-06, usará o query builder para preservar IDs).
  - Conferido no banco real (`db:table movements`): `decimal(15,2)`, `period char(7)`, `group_id char(36)`, collation `utf8mb4_0900_ai_ci`, índices `(member_id, period)`, `(origin_id, period)`, `(period)`, `(group_id)` e 3 FKs `restrict`. Dois desvios pequenos da seção 6.3: `name` também indexado em `categories` e `origins` (não só em `members`), para o `NameResolver` da F2-02.
  - Testes: `tests/Feature/Models/DomainModelsTest.php` (8, com `RefreshDatabase` no `financeiro_test`): relacionamentos e casts, `kind` padrão `other`, soma `0.10 + 0.10 + 0.10 = 0.30` sem float, soft delete, `RESTRICT` ao excluir membro/origem/categoria em uso (e membro com recebimento), `scopeActive`, índices previstos. Suíte: **38 testes, 101 asserções, todos passando**; `pint --test` ok.
  - 🔒 **Trava nos testes** (`tests/TestCase.php`): `createApplication()` recusa rodar se a conexão padrão não apontar para `financeiro_test`. Motivo: o `<env>` do `phpunit.xml` não sobrescreve uma variável já exportada no shell, e o `RefreshDatabase` apaga todas as tabelas do banco configurado. Provado com `DB_DATABASE=financeiro php artisan test --filter=Tests.Feature.ExampleTest` → falhou com a mensagem da trava, antes de tocar no banco. ⚠️ Nunca provar a trava com um teste que use `RefreshDatabase`.
  - `php artisan migrate` aplicado no `financeiro` (5 tabelas, vazias). CHECK constraints (valor ≥ 0,01, formato de `period`) **não** foram criadas de propósito: validação fica em PHP (F2-04) e o importador (F1-06) normaliza formatos antigos.
- [x] **F1-02 Migrations de controle** (6.4): `telegram_users`, `pending_actions`, `audit_logs`, `llm_usage`; publicar as do `laravel/ai` mais adiante (F3-01).
  - Levar junto o que a F0-08 adiou: o `AllowedUsers` passa a registrar/atualizar `telegram_users` (perfil, `last_seen_at`, papel) para quem está autorizado.
  - Resultado (2026-12-10): 4 migrations (`2026_12_10_13000{6..9}_create_{telegram_users,pending_actions,audit_logs,llm_usage}_table`), enum `App\Domain\Enums\PendingStatus` e models `TelegramUser`, `PendingAction` (`HasUuids`, id uuid v7), `AuditLog` e `LlmUsage` (`$table = 'llm_usage'`, singular) em `app/Models/`. `php artisan migrate` aplicado no `financeiro`.
  - Schema: `telegram_users.telegram_id` bigint único (IDs do Telegram passam de 32 bits); `role` e `pending_actions.status` são `enum` no banco (valor fora da lista é recusado); `payload`/`result`/`before`/`after` são `json` com cast `array`; `llm_usage.cost_usd` é `decimal(10,6)` lido como string (bcmath). Todas as FKs são `RESTRICT` (o rastro nunca fica órfão). Índices: `pending_actions (status, expires_at)` e `(telegram_user_id, status)`; `audit_logs (subject_type, subject_id)`, `(telegram_user_id, created_at)` e `group_id`; `llm_usage (telegram_user_id, created_at)`.
  - `audit_logs` e `llm_usage` têm só `created_at` (`UPDATED_AT = null`), preenchido pelo Eloquent, **sem** `DEFAULT CURRENT_TIMESTAMP`: o default usaria o fuso do servidor MySQL e não o `America/Sao_Paulo` do app. Consequência: inserção via query builder (ex.: importador) precisa informar `created_at`.
  - Middleware: `AllowedUsers` chama `TelegramUser::registerSeen()` (nome = `first_name last_name`, `username`, papel vindo do `.env`, `last_seen_at`) **depois** de autorizar; estranho, grupo e `/meuid` de estranho nunca viram registro. `phone` e `phone_verified_at` não são tocados (só chegam pelo "Compartilhar contato", F-futura). Se o registro falhar, o erro é reportado (`report()`) e o bot segue respondendo.
  - Testes: `tests/Feature/Models/ControlModelsTest.php` (11) e 9 casos novos em `AllowedUsersTest` (agora com `RefreshDatabase`: registro de admin/viewer/admin fora da allowlist, segunda mensagem atualiza sem duplicar, papel acompanha o `.env`, telefone preservado, estranho e grupo sem registro, falha de registro não bloqueia a resposta). Suíte: **58 testes, 179 asserções, todos passando**; `pint --test` ok.
  - ⚠️ Não testado ao vivo: o registro com a conta real só acontece no próximo `nutgram:run` (a 1ª mensagem do usuário cria a linha em `telegram_users` do banco `financeiro`). A tabela de conversa do `laravel/ai` e o `PendingType` (enum dos tipos de proposta) ficam para F3-01 e F2-05.
- [x] **F1-03 Factories e seeders de desenvolvimento** (dados fictícios para testes e demonstração).
  - Resultado (2026-12-10): `HasFactory` nos 9 models e uma factory para cada (`database/factories/`). Estados em inglês: `archived()` (membro/categoria/origem), `withAliases()`, `bank()`/`batch()`, `withoutOrigin()`/`withoutCategory()`/`deleted()` (lançamento; `deleted()` também em recebimento), `installment($n, $total, $primeiroPeriodo, $grupo)` e `installments($total, $primeiroPeriodo)` (parcelas iguais, mesmo grupo, períodos consecutivos), `admin()`/`viewer()`, `confirmed()`/`cancelled()`/`expired()`/`failed()`. Trait `Concerns\FakesMoney` gera dinheiro como **string decimal** (o float só existe dentro do Faker).
  - Convenções das factories: lançamento padrão é compra à vista `1/1`, paga no mês **seguinte** ao da compra (o `period` é uma closure que acompanha `date_buy`, inclusive quando um teste o sobrescreve); sem `->for(...)` cria membro, origem e categoria novos, e com `->for(...)` não sobra relação extra. `installments()` fixa valor, data e grupo, mas cada parcela cria os próprios membro/origem/categoria se faltar `->for(...)`. O `payload` da `PendingActionFactory` é `[]` de propósito (formato definido na F2-05). `TelegramUserFactory` usa IDs entre 1 e 9 bilhões, longe dos IDs pequenos dos testes. `installment()`/`installments()` são só apoio de teste: a regra real de parcelas e arredondamento é da `CreateMovements` (F2-03).
  - `Database\Seeders\DemoSeeder` (dados fixos e fictícios: 7 membros, 6 categorias, 4 origens, 15 lançamentos, 4 recebimentos). Cobre os casos difíceis: R$ 10 do exemplo 8.4, 3x de 150 e 3x de 100, 100,00 em 3x = 33,33 / 33,33 / 33,34, lançamento sem origem/categoria, origem arquivada ainda em uso, duas "Ana" (nome ambíguo), vencimentos 5/10/28 e um lote sem vencimento, lançamento e recebimento apagados, pagamento a maior (saldo de Fulano em 2027-02 = −300,00). Saldos conhecidos: Beatriz 2027-01 = 155,00; Fulano 2026-12 = 150,00.
  - 🔒 Uso: `php artisan db:seed --class=DemoSeeder`. **Não** entra no `DatabaseSeeder` (que continua sem semear nada): o `financeiro` vai receber os dados reais do legado na F1-06. O seeder recusa rodar fora de `local`/`testing` e recusa rodar se **qualquer** das 5 tabelas de domínio tiver linhas (inclusive apagadas). Não foi rodado no banco `financeiro`; só nos testes.
  - Testes: `tests/Feature/Database/FactoriesTest.php` (23: todas as factories criam registro válido, `period` acompanhando a data, `for()` sem relações extras, parcelas na virada do ano, estados, custo da IA `0.000450` para 3000/300 tokens) e `DemoSeederTest.php` (9: contagens, saldos ao centavo, soma das parcelas = 100,00, casos difíceis do legado, as 4 travas). Suíte: **90 testes, 429 asserções, todos passando**; `pint --test` ok.
- [x] **F1-04 Gerar e restaurar o dump do legado** em `dalle_cost_legacy` (seção 10, passos 1–2).
  - Resultado (2026-12-10): dump das 5 tabelas (`members`, `categories`, `origins`, `movements`, `receipts`) do banco `dalle_cost` em `storage/backups/dalle_cost_dump.sql` (13 KB, permissão 600, pasta 700; coberto pelo `.gitignore` por `/storage/backups/` e `*.sql`). Feito com `mysqldump --single-transaction --no-tablespaces --complete-insert` via TCP, **somente leitura** no banco de origem; só é aceito se terminar com `Dump completed`. Restaurado em `dalle_cost_legacy` com o usuário dedicado `financeiro`.
  - Conferência (origem × staging, só contagens): `members` 7/7, `categories` 5/5, `origins` 3/3, `movements` 37/37, `receipts` 7/7; `SUM(value)` de `movements` e `receipts` iguais. O volume é pequeno: dá para conferir tudo a olho na F1-09.
  - ⚠️ **Desvio da seção 10:** o passo 1 manda `--no-create-info`, mas o dump sem `CREATE TABLE` não teria onde ser restaurado (o banco de staging nasceu vazio). Foi gerado **estrutura + dados**, então `dalle_cost_legacy` tem o schema real do legado (inclusive `payday` string e os formatos antigos), que é o que a F1-05 precisa inspecionar. O dump traz `DROP TABLE IF EXISTS` das 5 tabelas, então restaurar de novo é seguro, mas só ali: nunca apontar para `financeiro`.
  - Segredos: a senha do `root` do legado e a do usuário `financeiro` foram lidas dos respectivos `.env` e passadas por `MYSQL_PWD` ao processo (nada impresso, gravado ou copiado para o projeto novo; mesma decisão da F0-03). Os dados reais (nomes, valores) não foram exibidos em nenhum momento.
  - ⚠️ O script ficou na pasta temporária da sessão (`f1_04_legado.sh`, **fora do repositório** e sujeita a limpeza). Se o legado receber lançamentos novos antes da virada, será preciso refazer dump + restauração + importação (F1-09): reescrever o script ou decidir guardá-lo em `scripts/` com caminhos configuráveis.
- [x] **F1-05 Inspeção dos dados reais** (seção 10, passo 3); registrar os achados no Log (seção 17).
  - Resultado (2026-12-10): inspeção **somente leitura** em `dalle_cost_legacy` (sessão `READ ONLY`, usuário `financeiro`); nenhuma consulta selecionou `name`/`description` nem listou valores em dinheiro. Abaixo, só formatos e contagens.
  - **Schema real do legado:** `period`, `payday` e `installment` são `varchar(255)` (`payday` é `NOT NULL`); `date_buy` e `date_receipt` já são `date` nativo (a migration de conversão já rodou); `value` é `decimal(15,2)`; nomes `varchar(255)`; collation `utf8mb4_unicode_ci`; as 5 FKs são `SET NULL`; todas as tabelas têm `created_at`/`updated_at`.
  - **Volume e IDs:** members 7 (ids 1–7), categories 5 (1–5), origins 3 (1–3), movements 37 (ids 1–**42**), receipts 7 (ids 1–**8**). Há "buracos" de IDs (5 lançamentos e 1 recebimento foram excluídos no legado): o `AUTO_INCREMENT` tem que ser `MAX(id)+1`, nunca `COUNT+1` (alvo: 8 / 6 / 4 / 43 / 9).
  - **`payday`:** os 3 valores são válidos (`'12'`, `'15'`, `'25'`); não há inválido nem nulo. Nenhuma origem é lote sem vencimento.
  - **`period`:** todos em `YYYY-MM` (nenhum `MM/YYYY`); **1 lançamento tem período `0269-02`** (ano impossível, provável erro de digitação) — a única linha de `movements` com `period` antes do mês da compra, a confirmar na F1-07. Faixa dos demais: até `2027-03`. Recebimentos: `2025-09` a `2025-10`. Nenhum período fora do padrão.
  - **Datas:** nenhuma nula, zerada ou fora de `AAAA-MM-DD`. Compras de 2025-07-01 a 2025-09-21; recebimentos de 2025-02-06 a 2025-09-06.
  - **`group_id`: os 37 lançamentos estão sem grupo** (0 grupos). Todas as compras são de 2025, ou seja, anteriores ao corte do `group_id` no legado. ℹ️ A migration do legado que o cria tem `2026` no nome do arquivo, mas os dados são de 2025; sem efeito na importação.
  - **`installment`:** 31 `NULL`, 1 `1/1`, **4 no formato `i/N` sem grupo** (parcelas que não dá para reagrupar com segurança) e **1 string vazia `''`**.
  - **Nulos:** 0 lançamentos sem membro ou sem data; **5 sem origem** e **14 sem categoria**; 25 sem descrição. 0 recebimentos sem membro; 0 origens sem titular. **0 referências quebradas** (FK apontando para linha inexistente).
  - **Valores:** nenhum nulo, zero, negativo ou ≥ R$ 50.000 (nenhum alerta de valor alto). Nomes: o maior tem 11 caracteres (limite novo: 120), sem espaços nas pontas, vazios nem repetidos; não precisa limpeza.
  - **Alertas da seção 7.1 no dado real:** só o `period` `0269-02`; nenhum período a mais de 60 meses à frente.
  - **Conclusão para a F1-06/F1-07 (padrões propostos):** (1) importar o `period` `0269-02` **como está** e listá-lo no relatório de suspeitas, sem adivinhar a correção (corrigir depois pelo bot; preserva a conciliação ao centavo); (2) `installment` `''` → `NULL` e listado; os 31 `NULL` ficam `NULL` (não inventar `1/1`) e entram só como informativo; as 4 `i/N` sem grupo ficam avulsas e vão ao relatório; (3) `origins.kind` = `other` nas 3 origens, classificar pelo chat depois; (4) manter `NULL` em origem/categoria (nullable no novo schema); (5) **preservar `created_at`/`updated_at`** do legado (o plano não dizia); (6) o importador continua aceitando `MM/YYYY` e `d/m/Y` como o plano manda, mas este dump não os contém, então a cobertura vem de fixtures sintéticas nos testes.
- [x] **F1-06 Comando `legacy:import`** com `--dry-run` e `--fresh`, preservando IDs e normalizando formatos.
  - Resultado (2026-12-10): `php artisan legacy:import [--dry-run] [--fresh] [--force]` (`app/Console/Commands/LegacyImport.php`, só a casca: confirmação do `--fresh` e saída em tabelas). Toda a lógica está em `App\Domain\Legacy\`: `LegacyImporter` (serviço), `LegacyNormalizer` (funções puras de período/data/payday), `SuspectType` + `LegacySuspect` (achados), `LegacyImportResult` e `LegacyImportException`. O banco legado só é **lido**; a conexão `legacy` e a `default` são injetadas no importador.
  - Como funciona: copia `members → categories → origins → movements → receipts` em lotes de 200 (por `id`), **preservando IDs e `created_at`/`updated_at`** (copiados literalmente, sem conversão de fuso: o fuso do legado é desconhecido), tudo em **uma transação** (`--dry-run` percorre o mesmo caminho e faz `rollBack` no fim). Insere pelo query builder (os models não permitem `id`/timestamps em massa). No fim confere que o banco novo tem exatamente o que foi mandado gravar.
  - Normalizações: `period` aceita `YYYY-MM` e `MM/YYYY` (mês de 1 dígito também); datas aceitam `AAAA-MM-DD` (com ou sem hora) e `d/m/Y`; `payday` vira inteiro 1–31 (`'05'` → 5); `origins.kind` = `other`; `aliases`, `archived_at`, `deleted_at` e `receipts.description` = `NULL`.
  - **Suspeito = importado e listado (nunca corrigido sozinho):** `payday` fora de 1–31 → `NULL`; `period` com ano fora de 2000–2100 ou anterior ao mês da compra → como está; data ilegível (`0000-00-00`, 31/02, texto) → `NULL`; `installment` em branco → `NULL`; parcela `i/N` com N>1 **sem** `group_id` → avulsa (não adivinha grupo); `i/N` incoerente → como está; `group_id` que não é UUID → `NULL`; valor ≤ 0 → como está; FK apontando para registro inexistente → `NULL`. O detalhe só leva formatos e IDs (nunca nome nem descrição; há teste para isso).
  - **Bloqueia tudo (nada é gravado) e lista todas as linhas de uma vez:** `period` ilegível (mês fora de 1–12 ou texto), nome com mais de 120 caracteres, `installment` com mais de 10 caracteres, `description` acima de 64 KB.
  - 🔒 Travas: sem `--fresh`, recusa se **qualquer** das 5 tabelas de domínio tiver linhas (inclusive apagadas); `--fresh` pergunta antes (ou exige `--force` sem interação; no `--dry-run` não pergunta) e **recusa se `audit_logs` tiver registros**, porque aí o bot gravou dados que não existem no legado; erro no meio desfaz também a limpeza do `--fresh`; recusa se a conexão `legacy` apontar para o mesmo banco (host, porta, nome e prefixo) do projeto novo; recusa se faltar tabela no legado.
  - Testes: `tests/Unit/Legacy/LegacyNormalizerTest.php` (36 casos) e `tests/Feature/Legacy/LegacyImportTest.php` (30). O "legado" dos testes é de mentira: a conexão `legacy` é apontada para o próprio `financeiro_test` com prefixo `legacy_` (tabelas criadas e apagadas por teste; há asserção de que o banco é `financeiro_test`). **Nenhum teste lê ou escreve o staging real** `dalle_cost_legacy`. Suíte: **156 testes, 648 asserções, todos passando**; `pint --test` ok.
  - **Execução real (2026-12-10):** `--dry-run` no staging mostrou exatamente o previsto na F1-05; em seguida `legacy:import` (sem `--fresh`, tabelas vazias) gravou no `financeiro`: members 7, categories 5, origins 3, movements 37, receipts 7 (lidas = importadas). **7 suspeitos**: 4 parcelas `i/N` sem grupo (`movements#2`, `#40`, `#41`, `#42`), 1 parcela em branco (`movements#3`), e `movements#39` com período `0269-02` (implausível **e** anterior à compra). Nenhum `payday` inválido, órfão ou valor ≤ 0. O banco `financeiro` agora tem os dados reais: o `DemoSeeder` passa a recusar rodar ali (trava).
  - ⚠️ O console só mostra o resumo por tipo (até 10 IDs); o relatório completo em arquivo foi feito na **F1-07**. O `AUTO_INCREMENT` (explícito `MAX(id)+1`) fica na **F1-09**; os inserts com `id` explícito já empurram o contador para `MAX(id)+1`, mas ainda não foi conferido.
- [x] **F1-07 Relatório de suspeitas** (`group_id` nulo, `payday` inválido, órfãos) gravado em arquivo.
  - Resultado (2026-12-10): `legacy:import` agora grava um relatório em Markdown sempre que há suspeitos, **inclusive no `--dry-run`** (é assim que se gera o relatório de uma importação já feita, sem tocar no banco). Serviço `App\Domain\Legacy\LegacySuspectReport` (`write()` grava, `render()` monta o texto); o comando só chama e avisa o caminho.
  - Onde fica: `storage/backups/legacy-suspeitos-AAAAMMDD-HHMMSS.md` (pasta configurável em `config/financeiro.php`, chave `legacy.report_dir`; caminho próprio com `--report=caminho`, e o comando **recusa** sobrescrever arquivo existente, checando antes de importar). Permissão **0600** no arquivo e **0700** na pasta (umask restrita durante a gravação). Pasta já está no `.gitignore`.
  - Conteúdo: cabeçalho (data, modo "IMPORTAÇÃO REAL" ou "ENSAIO (--dry-run)", banco de origem), aviso de que contém dados reais, resumo por tipo e uma seção por tipo presente com o **que fazer** (`SuspectType::advice()`, em português). Cada suspeito traz o **contexto lido do legado**: nome do membro/origem/categoria, valor em R$, data, período e parcela originais, grupo e descrição numa linha. Linha que sumiu do legado → "(linha não encontrada no legado)"; FK órfã → "(#98 inexistente)". Sem suspeitos → nenhum arquivo.
  - 🔒 Privacidade: **o console continua mostrando só contagens e `tabela#id`**; nome, valor e descrição reais só existem no arquivo (há teste que falha se aparecerem na saída). Falha ao gravar o relatório (pasta sem permissão etc.) vira aviso e **não desfaz a importação**.
  - Testes: 11 novos em `tests/Feature/Legacy/LegacyImportTest.php` (conteúdo, contexto, conselhos, modo real × ensaio, órfão, linha sumida, sem suspeitos, permissões 0600/0700, `--report`, recusa de sobrescrita, importação abortada não gera relatório, falha de gravação). Os testes gravam numa pasta temporária em `storage/framework/testing/` (apagada no fim): **nunca** em `storage/backups`. Suíte: **167 testes, 742 asserções, todos passando**; `pint --test` ok.
  - **Relatório real (2026-12-10):** `legacy:import --dry-run --fresh` (nada gravado; transação desfeita) gerou o arquivo com os mesmos **7 suspeitos** da F1-06 (4 parcelas `i/N` sem grupo, 1 parcela em branco, 1 período `0269-02` listado em dois tipos). Para **regenerar** a qualquer momento: `php artisan legacy:import --dry-run --fresh`. O conteúdo é para o Carlos ler e decidir; **não entra no repositório nem neste arquivo**.
- [x] **F1-08 Comando `legacy:reconcile`** (contagem e soma por tabela e por membro/período).
  - Resultado (2026-12-10): `php artisan legacy:reconcile [--valores]` (`app/Console/Commands/LegacyReconcile.php`, só a casca: saída e código de retorno **0 = fecha, 1 = diferença ou conferência impossível**). A lógica está em `App\Domain\Legacy\LegacyReconciler` (+ `LegacyReconcileResult`, `ReconcileTotals`, `ReconcileGroup`, `ReconcileRows`). **Só lê** dos dois bancos.
  - Três conferências, todas exatas (bcmath, nunca float): (1) **por tabela**: contagem e, em `movements`/`receipts`, `SUM(value)`; (2) **por (membro, período)** em `movements` e `receipts`: contagem e soma; (3) **linha a linha pelo ID** (a importação preserva IDs): o que só existe no legado, o que só existe no novo e, nas tabelas com dinheiro, o que tem `value` diferente.
  - Espelha o importador para que uma importação correta sempre feche: `period` do legado é normalizado (`MM/YYYY` → `YYYY-MM`) antes de agrupar; `member_id` que aponta para membro inexistente no legado conta como "sem membro" (o importador grava `NULL`); o banco novo é lido **sem** o filtro de soft delete (linha apagada continua sendo linha importada). Só faz sentido enquanto o bot não gravou dados novos: com `audit_logs` preenchida o comando avisa que diferença é esperada.
  - 🔒 Privacidade: por padrão o console mostra **só contagens, "ok/DIFERE" e `tabela#id`**; **`--valores`** acrescenta somas em R$ e nomes dos membros (para a F1-09, conferir contra o painel antigo **no terminal do Carlos**). Há testes que falham se somas ou nomes aparecerem sem `--valores`.
  - Refatoração: as travas "legado = mesmo banco do novo" e "falta tabela no legado" foram para `LegacyPreconditions`, usada pelo importador e pelo conciliador (sem a primeira, comparar o banco com ele mesmo sempre "fecharia"; mensagens inalteradas). O legado simulado dos testes virou o trait `tests/Feature/Legacy/Concerns/FakesLegacyDatabase.php`, usado por `LegacyImportTest` e `LegacyReconcileTest`.
  - Testes: 20 novos em `tests/Feature/Legacy/LegacyReconcileTest.php` (fecha; membro/período; soma exata de centavos, `0,10 + 0,20 + 1234,56`; bancos vazios; período em formato antigo; membro órfão; soft delete; valor alterado; 1 centavo; linha que sumiu, a mais e nova no legado; tabela sem dinheiro; travas; 5 do comando). Suíte: **187 testes, 862 asserções, todos passando**; `pint --test` ok.
  - **Execução real (2026-12-10), sem `--valores`:** `members` 7/7, `categories` 5/5, `origins` 3/3, `movements` 37/37 (soma ok), `receipts` 7/7 (soma ok); **38 grupos membro×período comparados** (`movements` 34, `receipts` 4), 0 com diferença; linha a linha: mesmos IDs e mesmos valores. **Fecha ao centavo: nenhuma diferença.** (Também confirma que o `--dry-run` da F1-07 desfez tudo: o `financeiro` segue com 7/5/3/37/7.) Para ver as somas e os nomes: `php artisan legacy:reconcile --valores` no terminal do Carlos.
- [x] **F1-09 Pós-importação:** acertar `AUTO_INCREMENT`; conferir manualmente 3 combinações membro/mês contra o painel antigo.
  - ✅ `AUTO_INCREMENT` (2026-12-10): lido no `financeiro` com `information_schema_stats_expiry = 0` na sessão (o MySQL 8 guarda estatísticas em cache e poderia devolver valor velho). Resultado: `members` 8 (máx. 7), `categories` 6 (máx. 5), `origins` 4 (máx. 3), `movements` 43 (máx. 42), `receipts` 9 (máx. 8), ou seja, **todos já em `MAX(id)+1`**: os inserts com `id` explícito do importador empurraram o contador, então **nenhum `ALTER TABLE` foi necessário**. No MySQL 8 o contador é persistente (não volta atrás num reinício). Lembrete: `--fresh` apaga linhas mas não recua o contador; em nova importação ele só avança ou fica (sobra um buraco de IDs, inofensivo).
  - ✅ Conferência manual (2026-12-10): o Carlos rodou `php artisan legacy:reconcile --valores` no próprio terminal e, vendo o resultado (legado = banco novo em todas as tabelas e nos 38 grupos), mandou seguir; entendido como "bateu com o painel antigo" nas 3 combinações. Nenhum nome nem valor real foi copiado para este arquivo. Se alguma combinação não tiver batido, reabrir esta tarefa. Combinações escolhidas só por ID e período (34 grupos de `movements` listados com contagens e marcas, sem valores): **membro 6 em 2025-09** (2 lançamentos + 1 recebimento no mesmo mês), **membro 3 em 2026-10** (2 lançamentos, 1 sem origem) e **membro 5 em 2025-11** (parcela do meio de uma série `i/N` sem grupo; é uma das 4 do relatório de suspeitos). Extra opcional: **membro 7 em `0269-02`** (`movements#39`, o período impossível; o painel antigo pode nem mostrá-lo).

### Fase 2 — Núcleo de domínio e bot sem IA

**Pronto quando:** é possível lançar, editar, apagar e desfazer **por comandos fixos**, sempre com preview e botão de confirmação, e tudo fica registrado em `audit_logs`. ✔ **Código e testes cumpridos em 2026-12-10** (`/lancar`, `/receber`, `/editar`, `/apagar` e `/desfazer`; 1561 testes). ✔ **Teste no Telegram de verdade feito pelo Carlos em 2026-12-10** (roteiros da F2-08 e da F2-09; o que foi conferido, no banco e nas capturas, está no Log). **Fase 2 concluída; a Fase 3 pode começar.**

- [x] **F2-01 Value objects e parsers** (`Support/`): dinheiro PT-BR ("R$ 1.250,50", "10 reais"), data `dd/mm/aaaa`, período `mm/aaaa` e `YYYY-MM`.
  - Resultado (2026-12-10): em `app/Domain/Support/` (seção 11), tudo puro (sem banco nem aplicação): `Money`, `MoneyParser`, `Period`, `DateParser` e `ParseException`.
  - **`Money`** (`final readonly`): guarda string decimal com 2 casas (`'1250.50'`) e calcula com bcmath, nunca float. `of()` (só formato canônico: ponto, até 2 casas), `zero()`, `amount()`, `add`/`subtract`, `compare`/`equals`, `isZero`/`isPositive`/`isNegative`, `format()` → `R$ 1.250,50` / `-R$ 10,00` (também sem float). Pode ser negativo (saldo de quem pagou a mais); `-0.00` vira `0.00`; limite de **13 dígitos inteiros** (cabe em `DECIMAL(15,2)`), inclusive no resultado de uma soma.
  - **`MoneyParser`** (texto → `Money`): `R$ 1.250,50`, `R$1.250,50`, `1250,50`, `10,5`, `10`, `10 reais`, `1 real`, `10 REAIS`, `50 centavos`, `10 reais e 50 centavos` (o "5" de "e 5 centavos" é R$ 0,05, não 0,50), `1250.50`. Aceita espaço não separável (NBSP). **Regra do ponto (decisão):** no formato brasileiro o ponto separa milhar, então `1.250` = R$ 1.250,00 e `10.500` = R$ 10.500,00; com 1 ou 2 dígitos depois do ponto (`10.5`, `1250.50`) ele é decimal. **Recusa em vez de adivinhar:** mais de 2 casas (`10,555`, com mensagem própria), valor negativo, formato inglês (`1,250.50`), outra moeda, número que não cabe em `DECIMAL(15,2)`.
  - **`Period`** (`final readonly`, `year`/`month`): `parse()` aceita `2027-01`, `2027-1`, `01/2027`, `1/2027`; `of()`, `fromDate()`, `value()` (`2027-01`), `label()` (`01/2027`), `addMonths()` (vira o ano; aceita negativo), `monthsUntil()`, `compare`/`equals`/`isBefore`/`isAfter`. A aritmética é com inteiros (`ano*12 + mês`), não com strings. Só valida estrutura (mês 1–12, ano de 4 dígitos 0001–9999): plausibilidade e "mais de 60 meses à frente" são do `ProposalValidator` (F2-04), que usa `monthsUntil()` e `isBefore()`. **Nome de mês ("janeiro de 2027") não é parseado aqui:** o agente de IA entrega o `YYYY-MM` já resolvido.
  - **`DateParser`**: `dd/mm/aaaa` (também `d/m/aaaa`) e `AAAA-MM-DD`; devolve `CarbonImmutable` à 00:00 no fuso padrão do PHP (o Laravel ajusta para `APP_TIMEZONE`). Recusa ano de 2 dígitos (`10/12/26`), data inexistente (`31/02`, `29/02/2027`), hora, `10-12-2026` e "ontem"/dia-mês sem ano (isso fica para o agente e para o preview "assumido").
  - Todos têm `parse()` (lança `ParseException`, com **mensagem em português que o bot pode mostrar como está**, citando só um trecho de 40 caracteres da entrada) e `tryParse()` (devolve `null`).
  - Testes: `tests/Unit/Support/{Money,MoneyParser,Period,DateParser}Test.php` (165 casos, com `DataProvider`; só valores fictícios). **Os testes acharam um bug meu:** `reais?` não casa "real" (só "reai"/"reais"); corrigido para `(?:reais|real)` e acrescentado o caso "10 real". Suíte: **352 testes, 1077 asserções, todos passando**; `pint --test` ok.
  - Fica para depois (de propósito): `LegacySuspectReport` e `legacy:reconcile` ainda formatam R$ com `number_format((float) …)` (só exibição); podem passar a usar `Money::format()` quando mexermos neles.
- [x] **F2-02 `NameResolver`:** normalização (acento/caixa), aliases, aproximação; retorna `exato | candidatos | nenhum`.
  - Resultado (2026-12-10): `App\Domain\Services\NameResolver::resolve(EntityKind $kind, string $query, bool $includeArchived = false, int $limit = 5): NameResolution`, mais `NameResolution` (`status`, `candidates`, `isExact()`, `isNone()`, `entity()`) e `NameCandidate` (`id`, `name`, `score`, `alias`, `archived`), todos `final readonly`. Enums novos em `app/Domain/Enums/`: `EntityKind` (`member`/`origin`/`category`, com `modelClass()` e `hasAliases()`; mesmos valores do `kind` da tool `find_entities`) e `NameResolutionStatus` (`exact`/`candidates`/`none`). Em `app/Domain/Support/`: `NameNormalizer` (`normalize()` e `words()`, puro).
  - **Normalização:** NBSP/tab/quebra de linha viram espaço, apóstrofo some (`D'Ávila` → `davila`), `Str::ascii` tira o acento (API conferida na doc do Laravel; os testes cobrem ç, ã, õ, ü, ñ), minúsculas, o resto que não é `a-z0-9` vira espaço (`Itaú-PJ` → `itau pj`).
  - **Resultado por status (seção 7, regra 5):** `exact` = **uma só** entidade com texto igual ao nome ou apelido (única situação que segue sem perguntar); `candidates` = duas ou mais iguais (nome ambíguo, devolve só as iguais) **ou** nenhuma igual mas há parecidas; `none` = nada parecido (o fluxo oferece criar). **Aproximação nunca resolve sozinha.** Um primeiro nome de cadastro único (`beatriz` × `Beatriz Souza`) é candidato, não exato.
  - **Score (camadas; cada palavra digitada precisa casar com alguma palavra do nome, vale a mais fraca):** 100 igual · 90 mesmas palavras (qualquer ordem, ignorando as partículas de/da/do/das/dos, ou iguais sem espaços: `nu bank` × `Nubank`) · 70 começo de palavra com 3+ letras · 60 erro de digitação (Levenshtein ≤ 1 em palavras de 4–6 letras, ≤ 2 em 7+; palavra de até 3 letras não tolera troca). Digitar **mais** palavras do que o cadastro tem (`ana paula` × `Ana`) não é candidato. Ordem: score ↓, nome sem acento ↑, id ↑. `limit` mínimo 1 (padrão 5).
  - **Dados:** compara em PHP sobre a lista inteira da tabela (dezenas de linhas; reavaliar se passar de alguns milhares), porque apelidos são JSON e o MySQL não faz aproximação. Só lê. Arquivados ficam de fora, a menos que `includeArchived` (consultar histórico); o candidato traz `archived`. Só devedores têm apelidos; apelido que não é texto é ignorado; empate entre nome e apelido fica com o nome (o `alias` do candidato só vem preenchido quando foi o apelido que casou melhor).
  - Testes: `tests/Unit/Support/NameNormalizerTest.php` (22) e `tests/Feature/Domain/NameResolverTest.php` (36, com `RefreshDatabase` no `financeiro_test`; só nomes fictícios). Suíte: **410 testes, 1197 asserções, todos passando**; `pint --test` ok.
  - ℹ️ Para as próximas tarefas: F2-04 (`ProposalValidator`) e F3-03 (`find_entities`) consomem este resultado; "criar na mesma confirmação" (`none`) e "botões para escolher/confirmar" (`candidates`) ficam com o `PendingActionService`/`PreviewFormatter` (F2-05/F2-06).
- [x] **F2-03 Actions de escrita:** `CreateMovements` (expansão de parcelas, regra 7.2/7.3), `UpdateMovements`, `DeleteMovements` (escopos), `CreateReceipt`/`Update`/`Delete`, ações de entidade (criar, renomear, arquivar). Feita em duas rodadas.
  - [x] **Rodada 1 — movimentos** (2026-12-10): `CreateMovements`, `UpdateMovements`, `DeleteMovements`.
  - [x] **Rodada 2 — recebimentos e entidades** (2026-12-10): `CreateReceipt`/`UpdateReceipt`/`DeleteReceipt` e as ações de criar, renomear, arquivar (e desarquivar) devedor/origem/categoria. Reaproveitou o molde da rodada 1 (transação, `ActiveEntityGuard`, `ActionException`, antes/depois por linha). Recebimento não tem grupo: o escopo é só por IDs.
  - **Resultado da rodada 1 (2026-12-10):** tudo em `app/Domain/Actions/`. Três Actions com `handle()`, cada uma numa `DB::transaction` (**todas ou nenhuma**; linhas travadas com `FOR UPDATE` em alterar/apagar) e devolvendo `list<MovementChange>` (uma por linha, na ordem das parcelas). Peças de apoio: `NewMovements` (a compra: valor, `AmountMode`, quantidade, 1º período, data, IDs de membro/origem/categoria, descrição), `MovementScope`, `MovementSelector`, `MovementPatch`, `MovementChange`, `ActiveEntityGuard`, `ActionException`. Fora da pasta: `Money::splitEvenly()`, enum `AmountMode` (`per_installment`/`total`) e `EntityKind::label()`/`isFeminine()` (mensagens em português).
  - **`CreateMovements::handle(NewMovements ...$compras)`:** para N parcelas grava N linhas, a *i* com `period = início + (i−1) meses`, `installment = "i/N"` e o mesmo `group_id` (uuid v4 novo **por compra**; à vista = `1/1` com grupo próprio). Aceita várias compras (uma confirmação de `propose_movements(itens[])`): todas ou nenhuma. **Regra 7.3** em `Money::splitEvenly()`: cada parcela = quociente arredondado **em direção a zero** ao centavo e a **última absorve a diferença** (100,00 em 3x = 33,33 / 33,33 / 33,34; a soma fecha sempre ao centavo, testado com totais até 13 dígitos e 1000 partes). Recusa sem gravar nada: lista vazia, quantidade fora de 1–1000 (`NewMovements::MIN/MAX_QUANTITY`; `WARN_QUANTITY` = 60 é do validador), valor por parcela < R$ 0,01 (inclusive total pequeno demais para repartir: `R$ 0,02 em 3x`), período da última parcela fora de 0001–9999, devedor/origem/categoria inexistente ou arquivado (origem e categoria são opcionais; devedor é obrigatório). Alertas (data futura, valor alto, duplicata) **não** bloqueiam aqui: são do `ProposalValidator` (F2-04).
  - **Escopo (`MovementScope` + `MovementSelector`):** `only($id)`, `ids([...])`, `group($uuid)`, `installments($uuid, $de, $ate = null)` ("parcelas 4 a 6" = `installments($g, 4, 6)`; "da 4 em diante" = `installments($g, 4)`). O seletor só enxerga lançamentos **não apagados**, ordena **numericamente** pela parcela (não pelo texto `"10/12"` e não pelo ID) e **nunca devolve seleção parcial**: ID que não existe/já foi apagado, grupo ou intervalo vazio → `ActionException` e nada é feito. Lançamento antigo do legado sem `group_id` só se alcança por ID (não adivinha grupo). Na proposta o escopo deve ser resolvido em IDs para o preview mostrar exatamente o que será atingido (payload da pendência com `ids`).
  - **`UpdateMovements::handle(MovementScope, MovementPatch)`:** `MovementPatch` é fluente e imutável (`value`, `dateBuy`, `period`, `shiftPeriod`, `member`, `origin`, `category`, `description`); campo ausente = não mexe; `origin(null)`/`category(null)`/`description(null ou em branco)` **limpam**. `group_id` e `installment` não mudam (mudar a quantidade de parcelas = apagar e lançar de novo). `period()` fixa a competência de **uma** linha; em várias linhas use `shiftPeriod(±meses)`, que mantém o intervalo entre as parcelas (vira o ano; passar de 0001–9999 recusa tudo, inclusive desfaz as linhas já alteradas). Devolve **só as linhas que de fato mudaram** (antes ≠ depois); lista vazia = o pedido não mudava nada. Tirar uma origem arquivada de um lançamento (`origin(null)`) é permitido.
  - **`DeleteMovements::handle(MovementScope)`:** soft delete (a linha segue no banco com `deleted_at`). Devolve uma `MovementChange` por linha (`after.deleted_at` preenchido). Apagar de novo o mesmo escopo é recusado ("já foi apagado").
  - **`MovementChange` (base do `audit_logs` e do `/desfazer`):** `id`, `before`, `after` (`before = null` ao criar). Os estados são só os campos de domínio (`group_id`, `value` como string decimal, `date_buy`, `period`, `member_id`, `origin_id`, `category_id`, `description`, `installment`, `deleted_at`), em tipos simples, prontos para JSON. **As Actions não gravam `audit_logs`**: quem grava é a `PendingActionService` (F2-05), a partir desta lista; o `/desfazer` (F2-09) reverte criar → apagar, alterar → restaurar `before`, apagar → restaurar a linha.
  - Testes (133 novos; só nomes fictícios): `tests/Unit/Support/MoneySplitTest.php`, `tests/Unit/Actions/{NewMovements,MovementScope,MovementPatch}Test.php` (puros) e `tests/Feature/Domain/Actions/{CreateMovements,MovementSelector,UpdateMovements,DeleteMovements}Test.php` (banco `financeiro_test`, com o trait `Concerns/MakesMovementGroups` que cria os grupos **da última parcela para a primeira**, de modo que os IDs não sigam a ordem das parcelas). Cobrem, entre outros: o exemplo da seção 8.4 (R$ 10, `1/1`, `2027-01`), 3x de 100, 300 em 3x, 100 em 3x, virada de ano, 1000 parcelas, "apaga as parcelas 4 a 6" de um grupo de 8, ordem `2/12` antes de `10/12`, rollback real (erro do banco na 2ª compra desfaz a 1ª) e rollback de alteração no meio do lote. Suíte: **543 testes, 1508 asserções, todos passando**; `pint --test` ok.
  - **Resultado da rodada 2 (2026-12-10):** tudo em `app/Domain/Actions/`, no mesmo molde: `handle()` numa `DB::transaction` (**todos ou nenhum**; linhas travadas com `FOR UPDATE` ao alterar/apagar/renomear/arquivar), `ActionException` em português e nada gravado quando recusa.
  - **Recebimentos:** `CreateReceipt::handle(NewReceipt ...$recebimentos)`, `UpdateReceipt::handle(array $ids, ReceiptPatch)` e `DeleteReceipt::handle(array $ids)`, todos devolvendo `list<ReceiptChange>` (`id`, `before`, `after` com `value` string decimal, `period`, `date_receipt`, `member_id`, `description`, `deleted_at`). `NewReceipt` = valor, competência (`Period`), data do recebimento, devedor e descrição (a competência é sempre informada: perguntar quando falta é do agente). `ReceiptPatch` é fluente e imutável como o `MovementPatch` (valor, data, competência, devedor, descrição; `description(null)` limpa), **sem** deslocamento de período: recebimento não tem parcelas. `ReceiptSelector` resolve IDs em linhas **não apagadas**, ordem do ID, repetidos contam uma vez, **nunca seleção parcial** (ID que sumiu recusa tudo). `UpdateReceipt` devolve só as linhas que de fato mudaram. Recusas: lista vazia, valor < R$ 0,01, devedor inexistente/arquivado (só ao **trocar para** ele: recebimento de devedor arquivado continua editável e apagável), ID inexistente ou já apagado. Alertas continuam do `ProposalValidator` (F2-04).
  - **Entidades:** `CreateEntity::handle(NewEntity)`, `RenameEntity::handle(EntityKind, id, nome)`, `ArchiveEntity::handle(EntityKind, id)` e `UnarchiveEntity::handle(EntityKind, id)`, devolvendo um `EntityChange` (`kind`, `id`, `before`, `after`; `kind->value` é o `subject_type` do futuro `audit_logs`). `NewEntity` tem uma fábrica por tipo: `member($nome, $apelidos)`, `origin($nome, OriginKind, $payday, $memberId)` e `category($nome)`; limpa espaços (inclusive o não separável) e descarta apelido em branco, repetido ou igual ao nome. **Entidade nunca é excluída** (seção 7, regra 7): não existe ação de excluir, só arquivar, e o histórico continua apontando para ela. O desarquivar **não estava no plano**: entrou porque o trait `Archivable` já o prometia e o `/desfazer` (F2-09) precisa dele para reverter um arquivamento.
  - **Regras de nome (`EntityNameGuard`):** nome e apelido com letras ou números e até 120 caracteres (contados em caracteres, não bytes); **não repete** o nome ou apelido de outra entidade **ativa** do mesmo tipo (igualdade ignorando acento, caixa e pontuação, usando o próprio `NameResolver`: só score 100 bloqueia, então "Nu Bank" × "Nubank" passa e o resolvedor segue pedindo confirmação). Mesmo nome em tipos diferentes é permitido; nome de arquivada não bloqueia. Origem: vencimento de 1 a 31 e titular existente e não arquivado. **Renomear** recusa entidade arquivada (só muda por `UnarchiveEntity`), nome igual ao atual (trocar só a caixa/acento vale) e nome de outra ativa; os apelidos do devedor não mudam ali. **Desarquivar** confere o nome (e os apelidos) de novo, porque outro pode tê-lo tomado enquanto estava arquivada. Arquivar um devedor **não** arquiva as origens de que ele é titular.
  - **Limites aceitos:** duas criações simultâneas do mesmo nome podem passar juntas (não há linha para travar e o banco não tem unicidade; no uso pessoal do bot o pior caso é um nome repetido, que o resolvedor trata como ambíguo). Editar apelidos, tipo, vencimento ou titular de entidade já existente **não** faz parte da F2-03 (o plano só prevê criar, renomear e arquivar); entra se o uso pedir.
  - Testes (219 novos; só nomes fictícios): puros em `tests/Unit/Actions/{NewReceipt,ReceiptPatch,NewEntity,EntityNameGuard}Test.php` e de banco (`financeiro_test`) em `tests/Feature/Domain/Actions/{CreateReceipt,ReceiptSelector,UpdateReceipt,DeleteReceipt,CreateEntity,RenameEntity,ArchiveEntity,UnarchiveEntity}Test.php`, com o trait `Concerns/SnapshotsDomainState` (foto do banco para provar que a recusa não mudou nada, e `tipos()` para rodar o mesmo teste nos três tipos de entidade). Suíte: **762 testes, 2072 asserções, todos passando**; `pint --test` ok.
- [x] **F2-04 `ProposalValidator`:** erros e alertas da seção 7.1.
  - **Resultado (2026-12-10):** `app/Domain/Services/ProposalValidator.php` confere uma proposta **antes** de ela virar pendência, só lendo o banco (nunca grava). Um método por ação, com os mesmos DTOs das Actions: `createMovements(NewMovements ...)`, `updateMovements(MovementScope, MovementPatch)`, `deleteMovements(MovementScope)`, `createReceipts(NewReceipt ...)`, `updateReceipts(array $ids, ReceiptPatch)` e `deleteReceipts(array $ids)`. Devolve um `ValidationResult` (`issues`, `errors()`, `warnings()`, `isValid()`, `hasWarnings()`, `has(IssueCode)`, `errorMessages()`, `warningMessages()`); cada `ProposalIssue` tem `code`, `message` e `item` (proposta com vários itens numera: "Item 2: …"). Quem consome decide pelo **código** (`App\Domain\Enums\IssueCode`), não pelo texto.
  - **Erros (bloqueiam; 7 códigos):** `NothingToDo` (nada a lançar/registrar/alterar), `ValueTooSmall` (< R$ 0,01, inclusive parcela que sairia < R$ 0,01), `QuantityOutOfRange` (parcelas fora de 1–1000), `PeriodOutOfRange` (período, ou deslocamento, fora de 0001–9999), `PeriodOnManyRows` (período exato em várias linhas), `EntityUnavailable` (devedor/origem/categoria inexistente ou arquivado) e `ScopeUnavailable` (escopo ou ID que não acha nada ou já foi apagado).
  - **Alertas (não bloqueiam; aparecem no preview; 6 códigos):** `ManyInstallments` (> 60 parcelas), `DateTooFarAhead` (data a mais de 7 dias de hoje), `PeriodBeforePurchase` (período anterior ao mês da compra), `PeriodTooFarAhead` (período a mais de 60 meses à frente), `HighValue` (valor acima de R$ 50.000,00) e `PossibleDuplicate` (mesmo devedor, valor, origem e data, criado há menos de 10 minutos). Limites em `config/financeiro.php` → `rules` (`max_future_days`, `high_value`, `warn_installments`, `warn_months_ahead`, `duplicate_window_minutes`); os limites de erro (`min_value` R$ 0,01 e `max_installments` 1000) são os mesmos das Actions.
  - **Regras de montagem:** (1) **sem regra duplicada**: entidades e escopo passam pelo `ActiveEntityGuard`, `MovementSelector` e `ReceiptSelector` das Actions (a exceção vira problema) e as mensagens de erro coincidem **palavra por palavra** com as das Actions (testes comparam as duas); (2) item com **erro** não recebe alertas; (3) o alerta de valor alto olha o valor **como foi digitado** (por parcela ou total, conforme o `AmountMode`), então "100000" no lugar de "1000" é pego mesmo em 10x; (4) em compra parcelada o alerta de período olha a **primeira** parcela; (5) recebimento tem os mesmos alertas de data, período, valor e duplicata, **menos** "período anterior ao mês da compra"; (6) alteração só confere o que o patch toca (mudar só a descrição não reacende alerta de período antigo), com mensagens agregadas no singular/plural; (7) o "hoje" vem de `now()->toImmutable()`, então os testes o congelam com `travelTo`.
  - **Fora desta tarefa:** validar criar, renomear e arquivar **entidade** (as Actions já recusam na gravação); se a tool de entidade da F3-04 precisar de pré-validação, entra lá.
  - Testes (115 novos; só nomes fictícios): `tests/Unit/Services/{ValidationResult,IssueCode}Test.php` (puros) e `tests/Feature/Domain/{ProposalValidatorMovements,ProposalValidatorUpdateMovements,ProposalValidatorReceipts}Test.php` (banco `financeiro_test`), com o trait `Concerns/FixesProposalRules` (congela o hoje em 10/12/2026 e fixa os limites, para não depender do dia nem do `.env`). Cobrem cada código de erro e de alerta, o limite exato (7 e 8 dias, 60 e 61 parcelas, R$ 50.000,00 e R$ 50.000,01), duplicata dentro e fora da janela, proposta com vários itens, e os testes de **consistência** com `CreateMovements`, `UpdateMovements`, `CreateReceipt`, `UpdateReceipt` e `DeleteReceipt`. Suíte: **877 testes, 2410 asserções, todos passando**; `pint --test` ok.
- [x] **F2-05 `PendingActionService`:** criar, revisar, confirmar (idempotente), cancelar; comando agendado `pending:expire`.
  - **Resultado da rodada 1 (2026-12-10): os tipos de proposta e o `payload`.** Em `app/Domain/Enums/`: `PendingType` (10 tipos, valores de até 50 caracteres como em `pending_actions.type`: `create_movements`, `update_movements`, `delete_movements`, `create_receipts`, `update_receipts`, `delete_receipts`, `create_entity`, `rename_entity`, `archive_entity`, `unarchive_entity`) e `AuditAction` (`create`, `update`, `delete`, `archive`, `unarchive`; renomear conta como `update`). `PendingType` sabe a classe da proposta (`proposalClass()`), a ação de auditoria (`auditAction()`) e reconstrói a proposta do payload (`decode()`).
  - **`app/Domain/Proposals/`:** interface `Proposal` (`type()`, `toPayload()`, `fromPayload()`) e uma classe `final readonly` por tipo, que carrega os **mesmos DTOs das Actions**, com tudo já em ID: `CreateMovementsProposal(NewMovements ...)`, `UpdateMovementsProposal(ids, MovementPatch)`, `DeleteMovementsProposal(ids)`, `CreateReceiptsProposal(NewReceipt ...)`, `UpdateReceiptsProposal(ids, ReceiptPatch)`, `DeleteReceiptsProposal(ids)`, `CreateEntityProposal(NewEntity)`, `RenameEntityProposal`, `ArchiveEntityProposal`, `UnarchiveEntityProposal`. O payload é só dado simples: dinheiro como texto `"300.00"`, competência `"2027-01"`, data `"2026-12-10"`, enums pelo valor; alteração guarda só os campos que o patch muda (`null` = limpar). `PayloadReader` lê com tipo conferido e `InvalidProposalPayload` nomeia o campo errado (payload corrompido = linha adulterada ou bug, nunca entrada do usuário).
  - **Escopo por IDs:** alterar e apagar **lançamentos** só aceitam lista de IDs (o preview mostra exatamente as linhas atingidas); lista vazia é recusada já na montagem com a mensagem da Action ("Informe pelo menos um lançamento."). Para **recebimentos**, lista vazia passa na montagem e quem recusa é o validador/Action, como antes. `PendingAction.type` passou a ter cast para `PendingType`.
  - Testes (136 novos; só nomes fictícios): `tests/Unit/Proposals/{PayloadReader,ProposalPayload}Test.php`, `tests/Unit/Enums/PendingTypeTest.php` (puros) e `tests/Feature/Models/PendingActionPayloadTest.php` (todas as propostas passando pela coluna JSON do MySQL, que reordena as chaves). Suíte: **1013 testes, 2710 asserções, todos passando**; `pint --test` ok.
  - **Resultado da rodada 2 (2026-12-10): o serviço, a auditoria e o `pending:expire`.** `app/Domain/Services/PendingActionService` (`final`) com `propose`, `revise`, `confirm`, `cancel`, `expireOverdue`, `activeForChat`, `bindMessage` e `revalidate`. Apoio: `ProposalRunner` (valida e executa a proposta resolvendo a Action certa pelo contêiner; entidade não tem pré-validação, as Actions recusam na gravação), `AuditRecorder` (grava `audit_logs` em lote de 200 a partir das listas `MovementChange`/`ReceiptChange`/`EntityChange`; `group_id` só em lançamento), `ProposalResult` e `DecisionResult` (o que a F2-06/F2-07 usam para montar a mensagem) e os enums `AuditSubject` (`movement`, `receipt`, `member`, `origin`, `category`) e `DecisionStatus` (`confirmed`, `cancelled`, `refused`, `already_handled`, `expired`, `forbidden`, `not_found`).
  - **Propor:** só o administrador do `.env` propõe; a proposta passa pelo `ProposalValidator`, e **com erro nada é criado**. O TTL vem de `financeiro.rules.pending_ttl_minutes` (padrão 30 min). **Revisar** só dentro do mesmo tipo, revalida e renova o prazo; trocar de tipo é recusado ("cancele esta e faça um novo pedido").
  - **Confirmar (idempotente):** a pendência é reivindicada por `UPDATE … WHERE status = 'pending' AND expires_at > now()`; quem perde a corrida recebe `AlreadyHandled`/`Expired`, sem gravar nada. Reivindicação + Action + `audit_logs` + `result` rodam numa **única transação**. Se a Action recusar (`ActionException`), tudo volta atrás e a pendência fica `failed` com `result {"error": "…"}`. Payload ilegível (`InvalidProposalPayload`) é reportado e vira `failed` ("Não consegui ler esta proposta. Faça o pedido de novo."). Erro inesperado **não** marca nada: a pendência continua `pending` e a exceção sobe.
  - **Autoridade:** só o autor da pendência **e** que ainda seja administrador no `.env` (`Role::forTelegramId($id)?->canWrite()`) confirma, cancela ou revisa; os demais recebem `Forbidden`/`NotFound` sem saber se a proposta existe. **Expiração preguiçosa:** pendência vencida nunca é confirmada, mesmo que o `pending:expire` ainda não tenha rodado (a reivindicação olha o prazo e marca `expired`).
  - **`pending:expire`:** `app/Console/Commands/ExpirePendingActions` marca como `expired` as pendências vencidas (usa `expireOverdue`, que devolve as linhas para a F2-07 editar as mensagens). Agendado em `routes/console.php` com `Schedule::command('pending:expire')->everyMinute()->withoutOverlapping()`; precisa de `php artisan schedule:work` (dev) ou do cron `* * * * * php artisan schedule:run` (produção).
  - Testes (101 novos; só nomes fictícios): `tests/Unit/Enums/AuditSubjectTest.php` e `tests/Unit/Services/DecisionResultTest.php` (puros) e, no banco `financeiro_test`, `tests/Feature/Domain/{AuditRecorder,PendingActionServicePropose,PendingActionServiceConfirm,PendingActionServiceTypes,ExpirePendingActions,ProposalRunner}Test.php`, com o trait `Concerns/MakesPendingActions` (congela o hoje em 10/12/2026 e cria autor administrador e serviço). Cobrem propor com erro/alerta, revisar, confirmar duas vezes e em corrida, expirar (preguiçosa e pelo comando), autor diferente, ex-administrador, falha da Action, payload corrompido, e os 10 tipos de ponta a ponta com a auditoria gravada. Suíte: **1114 testes, 3252 asserções, todos passando**; `pint --test` ok.
  - ℹ️ Para as próximas tarefas: a F2-06 monta o preview a partir de `Proposal` + `revalidate()`; a F2-07 usa `DecisionResult::status` e as pendências de `expireOverdue` para editar as mensagens; a F2-09 usa `audit_logs` (`AuditAction` + `AuditSubject` + `before`/`after`) para o `/desfazer`.
- [x] **F2-06 `PreviewFormatter`:** tabela em `<pre>`, colunas alinhadas, escape de HTML, truncamento em 4096 caracteres (primeiras/últimas linhas + total + botão "ver todas").
  - **Resultado (2026-12-10):** tudo em `app/Telegram/Formatters/` (seção 11). `PreviewFormatter::format(Proposal, ValidationResult): Preview` monta o texto de qualquer um dos 10 tipos de proposta **a partir da proposta e do banco, nunca do texto do modelo** (seção 4.1, item 7), e `errors(ValidationResult): string` monta a mensagem de quando o pedido **não virou proposta** (lista dos erros). Os alertas entram como parâmetro porque vêm de `PendingActionService::revalidate()` (não ficam no payload, ver F2-05).
  - **O que sai:** título (com emoji), os dados que valem para todas as linhas (Devedor, Origem, Categoria, Compra, Descrição), **uma tabela em `<pre>`** (`Parc.`, `Período`, `Valor`…), o resumo (compra: "Por parcela … · Total"; alterar: "Total" e a lista **"Vai mudar"**, com o valor novo `R$ x → R$ y`; apagar: "Total") e os blocos `⛔ Não dá para confirmar` (erros) e `⚠️ Atenção` (alertas), no máximo 6 linhas (`MAX_NOTES`; o resto vira "… e mais N (toque em 🔎 para ver tudo)"). Dinheiro `R$ 1.250,50`, data `10/12/2026`, competência `02/2027`. Compra parcelada mostra a última parcela à parte quando difere (100,00 em 3x → "a última: R$ 33,34").
  - **Colunas que se repetem sobem para o cabeçalho** (`PreviewColumn::$hoist`): se todas as linhas têm o mesmo devedor/origem/categoria/data/descrição, o valor aparece uma vez em cima e a tabela de 12 parcelas fica só com parcela, período e valor (cabe na tela do celular). Se varia, a coluna entra na tabela. Colunas têm largura máxima (`max`) e o excesso vira "…".
  - **Truncamento (`PreviewDocument`, limite 4096):** só a tabela encolhe. Passou do limite → ficam as primeiras e as últimas linhas (metade e metade, achadas por busca binária na maior quantidade que cabe) com `… N linhas omitidas …` no meio. O tamanho é contado em **unidades UTF-16** (emoji vale 2, como o Telegram) incluindo as tags HTML, ou seja, com folga. `Preview` traz `text` (vai na mensagem com os botões), `pages` (o conteúdo **inteiro** repartido em mensagens que cabem no limite, para o botão 🔎 "ver todas"; só corta entre duas linhas da tabela, repete o cabeçalho na página seguinte e fecha cada `<pre>` dentro da própria página), `truncated` e `canConfirm`.
  - 🔒 **Escape:** nome, descrição e qualquer texto do banco/usuário passam por `htmlspecialchars` (`ENT_QUOTES`) antes de entrar na mensagem; as aspas que o próprio formatter coloca em volta da descrição também saem como `&quot;` (o Telegram as mostra como `"`). `PreviewText::html()` limita o tamanho **depois** de escapar (nome/descrição: 80 caracteres e 120 já escapados; alerta: 160 e 200), cortando entre caracteres e nunca no meio de uma entidade (`&lt;`). Descrição com várias linhas vira uma só.
  - **ID que não acha nada não some nem ganha nome inventado:** em alterar/apagar, lançamento ou recebimento inexistente vira a linha `#12 · não encontrado`; devedor/origem/categoria inexistente aparece como `#id`; entidade **arquivada** continua com o nome. `canConfirm` é `false` quando a validação tem **erro** (a F2-07 esconde o ✅).
  - Também mudou `OriginKind`: método `label()` ("cartão", "banco", "lote", "outro"), usado no preview de "Cadastrar origem" (como o `EntityKind::label()`).
  - Testes: unitários `tests/Unit/Telegram/{PreviewDocument,PreviewTable,PreviewText}Test.php` (sem banco) e de banco (`financeiro_test`) `tests/Feature/Telegram/PreviewFormatter{CreateMovements,ChangeMovements,Receipts,Entities,Notes}Test.php`, com o trait `Concerns/BuildsPreviews`. Cobrem os exemplos da tabela 8.4 (R$ 10 à vista, 3x de 150, 300 em 3x), escape de `<script>` e de aspas, descrição longa, tabela grande truncada e paginada, alertas e erros, ID inexistente e entidade arquivada. 109 testes no filtro `Preview`. Suíte: **1222 testes, 3582 asserções, todos passando**; `pint --test` ok.
  - ⚠️ A 1ª rodada falhou em 2 dos 109, ambos **expectativa desatualizada do teste** (código estava certo): aspas literais no lugar de `&quot;` e corte da descrição em 119 caracteres (o corte é `VALUE_LENGTH` = 80). Teste ajustado; o do corte agora usa a constante.
  - ℹ️ **Ainda não foi visto no Telegram de verdade** (só em teste): o alinhamento da tabela em fonte monoespaçada no celular e o limite de 4096 só se confirmam ao enviar, na F2-07/F2-08. Para a F2-07: `Preview::$canConfirm` decide se o ✅ aparece, `Preview::$truncated` se o 🔎 aparece e `Preview::$pages` é o que o 🔎 envia (uma mensagem por página).
- [x] **F2-07 Handlers de callback** (✅ ❌ ✏️ 🔎) com checagem de autor e papel. Feita em duas rodadas.
  - [x] **Rodada 1 — botões e cliques** (2026-12-10). [x] **Rodada 2 — `pending:expire` edita no Telegram as mensagens das pendências vencidas** (⌛ e tira os botões) (2026-12-10).
  - **Resultado da rodada 1 (2026-12-10):** `app/Telegram/Keyboards/{PendingButton,PendingKeyboard}`, `app/Telegram/Handlers/{PendingActionHandler,PreviewSender}`, `app/Telegram/Formatters/DecisionText` e a rota em `routes/telegram.php`; no serviço, o método novo `PendingActionService::openFor()`. Nenhum clique passa por IA: o handler só pergunta ao `PendingActionService` (autor, papel, prazo, idempotência) e traduz o `DecisionResult` em aviso e em edição da mensagem.
  - **Botões:** `callback_data` = `a:{uuid}:ok|no|ed|all` (41 bytes; limite 64). `PendingKeyboard::make($pendencia, $preview, $withEdit)`: ✅ só com `Preview::$canConfirm`; ✏️ só com `$withEdit`; ❌ sempre; 🔎 só com `Preview::$truncated` (em 2ª linha). Rota `$bot->onCallbackQueryData('a:{id}:{action}', …)->where('id', UUID)->whereIn('action', …)`; o handler revalida (UUID e ação) e **sempre responde ao callback**.
  - **O que cada botão faz:** ✅ `confirm()` · ❌ `cancel()` · ✏️ só confere a pendência (`openFor()`) e orienta ("Responda a esta mensagem com a correção…") · 🔎 reconstrói o preview (`revalidate()`) e manda `Preview::$pages` em mensagens HTML separadas, no máximo `MAX_PAGES` = 10 + um aviso do que faltou (a mensagem com os botões não muda). `openFor(id, ator)` devolve a pendência **só se** o ator é o autor e ainda admin e ela segue aberta; senão o `DecisionResult` (`NotFound`/`Forbidden` com o mesmo aviso "Não encontrei essa proposta.", `Expired`, `AlreadyHandled`); não muda nada além de encerrar como `expired` uma pendência vencida que a varredura ainda não pegou.
  - **Mensagem depois da decisão:** ✅/❌/recusa/vencida **mantêm o texto original** (a tabela que o usuário viu) e ganham uma linha final ("✅ Confirmado: 3 lançamentos gravados.", "❌ Cancelado. Nada foi gravado.", "⛔ Não gravei nada: motivo", "⌛ Esta proposta expirou…"), com os botões removidos. Texto e `entities` vêm do próprio clique (`CallbackQuery::$message`): não dá para refazer o preview do banco depois de gravar (um lançamento apagado deixaria de aparecer). Sem o texto original (mensagem velha demais) ou se estouraria 4096 com o rodapé, a mensagem vira só o rodapé. **Clique repetido** (`AlreadyHandled`) só avisa ("Essa proposta já foi confirmada/cancelada…") e tira os botões que ainda existirem, **sem reescrever o texto**; quem não pode (`Forbidden`/`NotFound`) só recebe o aviso, sem mexer na mensagem. Só a recusa na gravação vira alerta (com OK); os demais avisos somem sozinhos.
  - **Robustez:** toda chamada ao Telegram do handler passa por `safely()`: falha (mensagem velha, "message is not modified", rede) vira `Log::warning('telegram.chamada_falhou', [metodo, erro])` e **nunca desfaz a decisão nem derruba o `nutgram:run`** (tratador global = F4-06). Erro inesperado (banco fora do ar…) é reportado (`report()`), o usuário recebe "Não consegui concluir agora. Tente de novo em instantes." e a pendência continua `pending` (o serviço já garante), então dá para clicar de novo.
  - **`PreviewSender::send($bot, $pendencia, $validacao, $comCorrigir)`** (não estava no plano): ponto único de envio do preview com teclado, e guarda o `message_id` com `bindMessage()`. A F2-08 (comandos de desenvolvimento) e a F3-06 (agente) só o chamam.
  - ⚠️ **Achado:** o `fallback` do Nutgram **também recebe clique de botão** que nenhuma rota reconheceu. Sem tratamento, um botão velho ou corrompido ganhava "Ainda não entendo mensagens livres" e continuava girando. O `fallback` agora só responde ao callback quando o update é um clique. Outro detalhe: `whereIn('action', ['ok','no','ed','all'])` vira `(ok|no|ed|all?)`, então `al` também casa com a rota; o handler descarta (só responde ao callback).
  - Testes (79 novos; só nomes e IDs fictícios): unitários `tests/Unit/Telegram/{PendingKeyboard,DecisionText}Test.php`; de banco `tests/Feature/Domain/PendingActionServiceOpenForTest.php` e `tests/Feature/Telegram/PendingActionCallbacksTest.php` (bot falso: confirmar grava e audita uma vez, clique duplo, cancelar, vencida, recusa na gravação, outro admin/leitor/estranho/ex-admin, ✏️, 🔎 com 300 parcelas e com 3×1000 (limite de páginas), payload ilegível, erro inesperado, falha do Telegram ao editar, sem texto original, dados fora do padrão, e enviar o preview e clicar no botão que foi realmente enviado). Suíte: **1301 testes, 3997 asserções, todos passando**; `pint --test` ok.
  - ℹ️ **Ainda não visto no Telegram de verdade** (só no bot falso): editar com as `entities` do clique, remover o teclado com `reply_markup` vazio e o aspecto do rodapé só se confirmam ao enviar de verdade (F2-08). O ✏️ não aparece nos comandos de desenvolvimento (`withEdit` falso).
  - **Resultado da rodada 2 (2026-12-10): o `pending:expire` fecha a mensagem no Telegram.** `app/Telegram/Handlers/ExpiredPreviewCloser::close($bot, $vencidas)` troca o preview de cada pendência vencida **que tem `message_id`** por "⌛ Esta proposta expirou sem confirmação. Faça o pedido de novo." (`DecisionText::EXPIRED`, o mesmo texto do rodapé do clique tardio) e tira os botões; devolve `['edited' => n, 'failed' => n]`. `ExpirePendingActions` passou a chamá-lo logo depois de `expireOverdue()` e imprime só contagens ("N proposta(s) marcada(s) como expirada(s).", "N mensagem(ns) atualizada(s) no Telegram.", e um aviso se alguma não pôde ser atualizada).
  - **O bot só é criado quando há o que editar:** sem vencida com `message_id` o comando nem resolve o `Nutgram` (roda a cada minuto; não gasta nada nem exige token à toa). Se o bot não puder ser criado (token ausente) ou o Telegram falhar, o comando **continua terminando com sucesso** — marcar como `expired` no banco já foi feito e é o que protege o dinheiro — e deixa aviso no terminal e no log. Falha numa mensagem (velha demais, apagada, 429, rede) não impede as demais.
  - **`TelegramCall::attempt($metodo, $chamada)`** (`app/Telegram/Support/`, não estava no plano): o "tenta, e se falhar só registra `telegram.chamada_falhou` e devolve `false`" que antes vivia em `PendingActionHandler::safely()`; agora o handler e o `ExpiredPreviewCloser` usam o mesmo. Para testes: o trait `tests/Feature/Telegram/Concerns/InspectsTelegramCalls` (`bot()`, `chamadas()`, `metodos()`, `dadosDe()`), extraído do teste da rodada 1 e usado pelos dois.
  - **Dois caminhos de expiração, um texto:** pendência que vence e é pega pela varredura (esta rodada) tem a mensagem **substituída** pelo "⌛…"; pendência que o usuário clica **depois** de vencida e antes da varredura é encerrada pelo clique (`openFor`/`confirm`) e o handler a edita **mantendo o texto original + rodapé**. A diferença é de propósito: fora de um clique não existe o texto original para reaproveitar, e proposta vencida nunca foi gravada.
  - **Limitações assumidas:** não há nova tentativa quando a edição falha (o usuário que clicar depois recebe o aviso de proposta expirada de qualquer jeito); uma rajada grande de vencimentos de uma vez pode levar 429 do Telegram, o que só aparece no log.
  - Testes (11 novos na suíte, 10 deles em `ExpiredPreviewCloserTest`; nomes fictícios): `tests/Feature/Telegram/ExpiredPreviewCloserTest.php` (edita a vencida e tira os botões; só as vencidas; sem `message_id` só marca; já resolvida não é reescrita; rodar de novo não repete; sem vencida o bot nem é criado; falha numa não impede as outras; bot não criável avisa e termina bem; saída só com contagens). Suíte: **1312 testes, 4085 asserções, todos passando**; `pint --test` ok.
  - ℹ️ **Continua sem teste no Telegram de verdade** (só no bot falso): editar uma mensagem sem `entities` com `reply_markup` vazio e o limite de edições por minuto. Fecha na F2-08, com `schedule:work` rodando e uma proposta deixada vencer.
- [x] **F2-08 Comandos de desenvolvimento** que exercitam o fluxo sem IA (ex.: `/lancar 10 beatriz nubank 2027-01`), removíveis depois.
  - [x] **Código e testes** (2026-12-10; `/editar` e `/apagar` entraram numa segunda parte no mesmo dia, ver abaixo). [x] **Teste manual no Telegram de verdade** (feito pelo Carlos em 2026-12-10; resultado no bloco "Teste manual feito" abaixo e no Log).
  - **Resultado (2026-12-10):** pasta `app/Telegram/Dev/` (`CommandArguments`, `DevEntityResolver`, `DevProposalBuilder`, `DevChangeProposalBuilder`, `DevCommandHandler`, `DevCommandException`), a rota em `routes/telegram.php` e a chave `financeiro.telegram.enable_dev_commands` (`TELEGRAM_ENABLE_DEV_COMMANDS`, **desligada por padrão**; também no `.env.example`). Com a chave ligada o `/ajuda` lista os quatro comandos; desligada, eles nem são registrados (caem no `fallback`). **Para remover depois:** apagar a pasta, o bloco `if` da rota, a chave de config, a linha do `.env.example` e o bloco `if` do `/ajuda`.
  - **Comandos:** `/lancar VALOR DEVEDOR ORIGEM COMPETÊNCIA [Nx] [total]` (sem `total` o valor é por parcela; `3x`/`12X` = parcelas; competência `2027-01` ou `01/2027`; valor em formato brasileiro, ex.: `R$1.250,50`) e `/receber VALOR DEVEDOR COMPETÊNCIA`. Nome com espaço vai entre aspas (`"ana paula"`; as aspas "bonitas" do celular também valem). A data da compra/recebimento é **hoje**. Sem argumentos, mostram só o uso.
  - **Sem IA, mesmo caminho:** o texto vira `NewMovements`/`NewReceipt` → `CreateMovementsProposal`/`CreateReceiptsProposal` → `PendingActionService::propose()` → `PreviewSender::send(withEdit: false)` (✅ ❌ e, se a tabela for cortada, 🔎; **sem ✏️**). Quem grava é o clique em ✅, pelo handler da F2-07. O comando só **propõe**.
  - **Nome de entidade:** só um nome igual (ignorando acento/caixa; apelido vale para devedor) resolve. Nome **parecido** ou **ambíguo** não é escolhido: o bot lista as opções com o `#id` ("Não sei qual devedor você quis dizer com "ana": Ana Clara (#3), Ana Paula (#4). Digite o nome completo.") e **nada é criado** nem proposto; nome inexistente ou arquivado → "Não achei nenhum devedor chamado "x"". Origem e categoria seguem a mesma regra (aqui só origem; categoria fica sem preencher).
  - **Erros:** texto que não vira valor/competência/parcela responde a mensagem do parser + o uso, sem proposta; pedido que o `ProposalValidator` recusa (valor 0, 0 parcelas) responde "⛔ Não consegui preparar esse pedido" e **não cria pendência**; leitor que digita o comando recebe "Só quem administra o bot pode pedir alterações."; estranho continua sem resposta nenhuma (o porteiro vem antes). Falha do Telegram ou erro inesperado é reportado (`report()`), o usuário recebe "Não consegui concluir agora…" e **nunca derruba o `nutgram:run`**; a pendência que já tinha sido criada vence sozinha.
  - **Detalhe do Nutgram (4.53.5):** o `Command` casa o texto **inteiro** (`^/lancar$`), então `/lancar 10 …` não casaria. O padrão `lancar{args}` com `->where('args', '(?:\s.+)')` casa `/lancar` sozinho e `/lancar` + espaço + argumentos, e **não** `/lancarxyz` (coberto por teste). O comando não aparece no menu do Telegram (sem descrição).
  - Testes (45 novos; só nomes fictícios: Beatriz, Ana Paula, João, Carlos…): `tests/Unit/Telegram/CommandArgumentsTest.php` e `tests/Feature/Telegram/DevCommandsTest.php` (comando → pendência + preview + botões; parcelas, total, formatos de valor e competência; nome com aspas, sem acento, em outra caixa, apelido, parecido, ambíguo, arquivado; os erros acima; leitor; estranho; chave desligada; `/lancarxyz`; `/ajuda` com e sem a chave; clique em ✅ grava **uma vez só** mesmo clicando duas vezes, ❌ não grava; falha do Telegram). Suíte: **1357 testes, 4238 asserções, todos passando**; `pint --test` ok.
  - ⚠️ **Roteiro do teste manual (o que o bot falso não prova):** (1) no `.env` ponha `TELEGRAM_ENABLE_DEV_COMMANDS=true` e rode `php artisan nutgram:run` (e, em outro terminal, `php artisan schedule:work`); (2) `/lancar 10 <devedor> <origem> 2027-01` → a tabela em `<pre>` está alinhada no celular? ✅ grava e a mensagem mantém a tabela + "✅ Confirmado…" sem botões?; (3) `/lancar 10 <devedor> <origem> 2027-01 300x` → o 🔎 aparece e manda as páginas (limite de 4096 do Telegram)?; (4) `/lancar` com nome errado → a lista de opções; (5) deixe uma proposta vencer (`FINANCEIRO_PENDING_TTL_MINUTES=1`) → em até ~2 min a mensagem vira "⌛ Esta proposta expirou…" e os botões somem?; (6) ❌ e clique repetido. Anote no Log o que não se comportou como no bot falso.
  - **Segunda parte (2026-12-10): `/editar` e `/apagar`** (fecha o "lançar, editar, apagar e desfazer por comandos fixos" da Fase 2). Mesma chave `TELEGRAM_ENABLE_DEV_COMMANDS` e mesmo caminho dos outros dois: texto → `UpdateMovementsProposal`/`UpdateReceiptsProposal`/`DeleteMovementsProposal`/`DeleteReceiptsProposal` → `PendingActionService::propose()` → `PreviewSender::send(withEdit: false)`; quem grava é o ✅. Código novo: `app/Telegram/Dev/DevChangeProposalBuilder.php` (argumentos → proposta), `editar()`/`apagar()` no `DevCommandHandler`, duas rotas (`editar{args}`, `apagar{args}`) e duas linhas no `/ajuda`.
  - **Sintaxe:** `/apagar [recebimento] ID [ID ...]` e `/editar [recebimento] ID [ID ...] CAMPO VALOR [CAMPO VALOR ...]`. Sem a palavra `recebimento` (ou `lançamento`) o alvo são **lançamentos**. O ID aceita `#12` ou `12`, separado por espaço (vírgula não vale). Campos de lançamento: `valor` (**por parcela**; em várias linhas todas passam a ter esse valor), `data`, `competencia` (ou `periodo`; fixa uma linha), `deslocar` (meses, `+1`/`-2`; mantém o intervalo entre as parcelas), `devedor`, `origem`, `categoria`, `descricao`. Campos de recebimento: `valor`, `data`, `competencia`, `devedor`, `descricao`. O nome do campo vale sem acento e em qualquer caixa. `origem`, `categoria` e `descricao` aceitam `-`, `nenhum`, `nenhuma` ou `vazio` para **tirar**. Valor, data (`10/12/2026` ou `2026-12-10`) e competência usam os mesmos parsers do `/lancar`; nome com espaço vai entre aspas e a regra de nome parecido/ambíguo é a mesma (lista as opções, não escolhe sozinho).
  - **O alvo é sempre uma lista de IDs** (não há "todas do grupo" nem "da parcela 4 em diante" aqui): é o que o preview mostra e o que a gravação revalida (seção 4.1). Escolher o grupo/intervalo e resolver em IDs é do agente (F3-04). ⚠️ **Os previews de editar/apagar não mostram o `#id`** das linhas; quem mostra é a tabela do `/desfazer` (coluna `ID`) e o banco. Para o teste manual: lance, confirme, peça `/desfazer`, anote os IDs e clique ❌.
  - **Erros** (sem proposta e sem pendência): sem argumentos → só o uso; sem ID, ID 0, campo desconhecido (lista os válidos para aquele alvo; `origem` em recebimento é recusado), campo repetido, campo sem valor, valor/data/competência/meses ilegíveis, `competencia` junto de `deslocar`, aspas abertas → mensagem em português + o uso; ID que não existe ou já foi apagado, valor 0 → "⛔ Não consegui preparar esse pedido" (o `ProposalValidator`); leitor → "Só quem administra o bot pode pedir alterações."; estranho segue sem resposta; falha do Telegram é reportada e não derruba o `nutgram:run`.
  - **Testes (52 novos; nomes fictícios):** `tests/Feature/Telegram/DevChangeCommandsTest.php` (bot falso, banco de teste): propõe sem gravar e sem ✏️; ✅ grava **uma vez só** (clique duplo não audita de novo); ❌ não muda nada; vários campos de uma vez; aspas bonitas; `deslocar` positivo e negativo (as 3 parcelas andam juntas); limpar origem/categoria/descrição; recebimentos; apagar com soft delete (linhas continuam no banco); ID repetido conta uma vez; os erros acima; chave desligada, `/editarxyz`, `/ajuda` com e sem a chave; **ciclos completos com o `/desfazer`**: apagar → desfazer devolve as mesmas linhas e editar → desfazer devolve valor e descrição. Suíte: **1472 testes, 5026 asserções, todos passando**; `pint --test` ok.
  - ⚠️ **Roteiro do teste manual de `/editar` e `/apagar` (passos 12–16, depois dos da F2-08 e da F2-09):** (12) `/lancar 10 <devedor> <origem> 2027-01 3x` → ✅ → `/desfazer` (anote os 3 IDs na coluna `ID`) → ❌; (13) `/editar <id1> valor 12` → o preview de alteração mostra "R$ 10,00 → R$ 12,00" legível no celular? ✅ → "✅ Confirmado: 1 lançamento alterado."; (14) `/editar <id1> <id2> <id3> deslocar +1` → as três competências andam um mês; ✅; (15) `/apagar <id2> <id3>` → ✅ → "2 lançamentos apagados"; `/desfazer` → ✅ → as duas voltam; (16) `/receber 300 <devedor> 2026-12` → ✅ → `/desfazer` (anote o ID do recebimento) → ❌ → `/editar recebimento <id> valor 250` → ✅ e `/apagar recebimento <id>` → ✅. Anote no Log o que não se comportou como no bot falso.
  - ✅ **Teste manual feito (2026-12-10, pelo Carlos, no Telegram de verdade; cobre os roteiros da F2-08 e da F2-09):** com `nutgram:run` e `schedule:work` rodando, `TELEGRAM_ENABLE_DEV_COMMANDS=true`, o devedor `Testador` e a origem `Testebanco` (cadastros de teste, ficam no banco) e um `mysqldump` de segurança feito antes (em `storage/backups`, ignorada pelo git). Conferido **no banco** (consultas só de leitura) e nas capturas de tela: lançamento à vista gravado (valor, competência `2027-01`, parcela 1/1); `/lancar … 300x` mostrou os alertas "São 300 parcelas (acima de 60)" e "Parece repetido…", a última página do 🔎 terminou em `300/300 12/2051 R$ 10,00` e o ❌ **não gravou nada**; `/editar 1 cor azul` e `/apagar 99999999` devolveram os erros certos (campo desconhecido com a lista de campos; "não existe ou já foi apagado", sem botões); `/editar … valor 12` e `deslocar +1` mudaram valor e competências; `/apagar` fez soft delete (`deleted_at` preenchido, linhas continuam no banco); recebimento criado, **apagado** (`delete_receipts` confirmado) e restaurado pelo `/desfazer`; **cadeia de `/desfazer` do mais novo ao mais antigo** (cada um reverteu o que a ação fez, inclusive valor e deslocamento) e, no fim, "Não há nenhuma ação sua para desfazer."; todas as linhas do `Testador` terminaram com `deleted_at` e **nenhuma sumiu**; **expiração:** com `FINANCEIRO_PENDING_TTL_MINUTES=1` a proposta ficou `expired` (prazo de 60 s no banco, varredura do `schedule:work`) e a mensagem virou "⌛ Esta proposta expirou sem confirmação. Faça o pedido de novo." sem botões. A mensagem do ✅ do `/desfazer` manteve a tabela `ID`/`Resumo` e fechou com "✅ Confirmado: ação desfeita (1 linha revertida).". **Nenhum desvio do bot falso foi apontado.** Isso fecha os ℹ️ "ainda não visto no Telegram de verdade" das F2-05, F2-06 e F2-07 (editar a mensagem do clique, tirar o teclado com `reply_markup` vazio, editar pela varredura de expiração).
- [x] **F2-09 `AuditLog` + `/desfazer`** (reverte a última ação confirmada do usuário). Feita em duas rodadas.
  - [x] **Rodada 1 — domínio do desfazer** (2026-12-10). [x] **Rodada 2 — Telegram, código e testes** (preview, comando, rota, `/ajuda`; 2026-12-10). [x] **Teste manual no Telegram de verdade** (feito pelo Carlos em 2026-12-10; resultado no bloco "Teste manual feito" da F2-08, acima, que cobre os dois roteiros).
  - ✅ **Rodada 1 verificada (2026-12-10):** os 30 testes de `UndoActionTest` passaram de primeira (281 asserções). A suíte completa acusou 4 falhas, todas **expectativas antigas** de testes que não conheciam os casos novos (código de produção certo): `PendingTypeTest` (3: valores gravados, ação de auditoria de cada tipo e textos do log, agora com `undo`) e `IssueCodeTest` (1: 13 → 15 códigos; `UndoUnavailable` e `UndoConflict` são erros). O `pint` achou um import sem uso em `UndoActionTest` (corrigido). Suíte: **1387 testes, 4528 asserções, todos passando**; `pint --test` ok.
  - **Arquivos novos da rodada 1:** `app/Domain/Proposals/UndoProposal.php`, `app/Domain/Services/{UndoPlanner,UndoPlan,UndoStep}.php`, `app/Domain/Actions/UndoPendingAction.php`, `app/Domain/Enums/UndoOperation.php`, `tests/Feature/Domain/UndoActionTest.php` (30 casos). **Alterados:** `AuditAction` (+`Undo`), `PendingType` (+`Undo`, `proposalClass`, `auditAction`), `IssueCode` (+`UndoUnavailable`, `UndoConflict`), `AuditSubject` (+`usesSoftDeletes()`, `snapshot()`), `ProposalRunner` (validar/executar `UndoProposal`), `PendingActionService::propose` (só desfaz a própria ação) e `DecisionText::done` (rodapé do tipo `undo`).
  - **Desenho (decidido, ver o Log):** o `/desfazer` é **mais uma proposta** (`PendingType::Undo`, payload `{target, author_id}`): sai com preview e ✅/❌, expira e é idempotente como qualquer alteração. A reversão sai só do `before`/`after` do `audit_logs` da ação alvo (`UndoOperation`): lançamento/recebimento criado → apagado (soft delete), apagado → restaurado, alterado → campos de volta; entidade criada/desarquivada → **arquivada** (nunca excluída), arquivada → desarquivada, renomeada → nome de volta (via as Actions de entidade). **Todas ou nenhuma**; a linha só é revertida se ainda está exatamente como a ação a deixou (senão: conflito, nada muda). A última ação desfazível = a última confirmada **do usuário**, com linhas no log e ainda não desfeita; um desfazer nunca é alvo de outro (pedir `/desfazer` de novo volta a ação anterior). As linhas que o desfazer grava no log têm `action = undo`.
  - ⚠️ **Já corrigido, mas confira no teste:** a detecção de "já foi desfeita" conta só desfazeres que **deixaram linhas no `audit_logs`** (`UndoPlanner::undoneTargets`, `whereHas('auditLogs')`); contar "confirmado" faria o desfazer em andamento se recusar a si mesmo (a confirmação marca `confirmed` antes de gravar).
  - **Resultado da rodada 2 (2026-12-10): o `/desfazer` no Telegram.** **Preview:** ramo novo `PreviewFormatter::undo()` para `UndoProposal`: título "↩️ Desfazer a última ação", linha "Ação: Lançamentos gravados · 10/12/2026 14:32" (o que a ação alvo fez e quando foi confirmada), as colunas que não variam sobem para o cabeçalho ("Fazer: Apagar", "Tipo: Lançamento"), tabela só com `ID` e `Resumo` (parcela · competência · valor; entidade: o nome; renomear: "nome atual → nome de volta") e a linha final ("Total: R$ 300,00 · 3 linhas", ou "Linhas: 1 linha" quando não há dinheiro). Alteração ganha o bloco "Vai voltar:" com até 6 linhas ("• #12 · Valor R$ 80,00 → R$ 100,00") e "… e mais N". O plano vem de `UndoPlanner::plan()` (o mesmo que confere a gravação); plano recusado (já desfeita, linha que mudou…) sai **sem tabela**, com os motivos no bloco "⛔ Não dá para confirmar" e `canConfirm` falso. **Comando:** `app/Telegram/Handlers/DesfazerHandler` (lógica) + `app/Telegram/Commands/DesfazerCommand` (descrição "Desfaz a última ação confirmada"), registrado em `routes/telegram.php` **fora** da chave `enable_dev_commands` (é do produto, não de desenvolvimento). Fluxo: perfil → só administrador ("Só quem administra o bot pode pedir alterações.", conferido **antes** de procurar a ação, para o leitor não ver "nada para desfazer") → `UndoPlanner::lastUndoable()` (sem ação → "Não há nenhuma ação sua para desfazer.") → `propose(UndoProposal)` → recusa do plano vira `PreviewFormatter::errors()` e **não cria pendência** → senão `PreviewSender::send(withEdit: false)` (✅ ❌, sem ✏️: desfazer não se corrige por texto). Falha do Telegram ou erro inesperado é reportado e o usuário recebe "Não consegui concluir agora…". `/ajuda` lista `/desfazer`. **Testes (33 novos; só nomes fictícios):** `tests/Feature/Telegram/PreviewFormatterUndoTest.php` (15: lançar 3x com o texto exato, singular, apagar → restaurar, alterar → "Vai voltar" com escape de HTML, limite de 6 linhas, recebimentos, cadastro → arquivar, arquivar → desarquivar, renomear, HTML no nome, linha que mudou, ação já desfeita, ação inexistente, lote de 300 cabendo em 4096) e `tests/Feature/Telegram/DesfazerCommandTest.php` (18, bot falso, com os comandos de desenvolvimento **desligados**: propõe sem reverter, ✅ reverte e fecha a mensagem, clique duplo reverte uma vez, ❌ não muda nada, pedir de novo depois de cancelar, cada desfazer volta uma ação a mais, sem ação, proposta/cancelada não contam, já desfeita, ação de outro admin, conflito antes e **entre o pedido e o clique** (todas ou nenhuma, pendência `failed`), leitor, estranho, leitor clicando no botão do admin, `/ajuda`, falha do Telegram). Suíte: **1420 testes, 4781 asserções, todos passando**; `pint --test` ok.
  - ⚠️ **Roteiro do teste manual do `/desfazer` (o que o bot falso não prova; junto com o da F2-08, passos 1–6):** (7) com `nutgram:run` rodando e `TELEGRAM_ENABLE_DEV_COMMANDS=true`, `/lancar 10 <devedor> <origem> 2027-01 3x` → ✅; depois `/desfazer` → a tabela do desfazer (3 linhas `ID`/`Resumo`) está alinhada no celular e o cabeçalho "Fazer: Apagar" / "Tipo: Lançamento" faz sentido?; ✅ → a mensagem mantém a tabela e fecha com "✅ Confirmado: ação desfeita (3 linhas revertidas)." sem botões? (8) `/desfazer` de novo, sem outra ação confirmada → "Não há nenhuma ação sua para desfazer."; (9) `/lancar …` → ✅ → `/desfazer` → ❌ → nada muda e um novo `/desfazer` volta a oferecer a mesma ação (o lançamento continua gravado); (10) `/receber 300 <devedor> 2026-12` → ✅ → `/desfazer` → o recebimento some; (11) deixe um `/desfazer` vencer (`FINANCEIRO_PENDING_TTL_MINUTES=1`) → a mensagem vira "⌛ Esta proposta expirou…". Anote no Log o que não se comportou como no bot falso.
- [x] **F2-10 Testes:** parcelas e arredondamento, idempotência da confirmação, expiração, soft delete, desfazer, permissões. (2026-12-10)
  - **Método:** cada uma das seis áreas já tinha testes pontuais (feitos junto com cada tarefa da Fase 2). Em vez de repetir, a F2-10 **levantou o que cada área cobria** e fechou as lacunas: o que estava testado só para o lançamento passou a ser testado para **todos os tipos de proposta**, e o que dependia de uma ordem de eventos que o teste sequencial não alcança (a corrida entre dois cliques) ganhou um teste que a reproduz. Nenhum código de produção mudou.
  - **`tests/Feature/Domain/ProposalLifecycleTest.php` (86 casos = 6 cenários nos 11 tipos + 2 nos 10 tipos desfazíveis):** os provedores vêm de `PendingType::cases()` e o `match` que monta a proposta de cada tipo **não tem `default`**: um tipo novo quebra o teste até alguém dizer como exercitá-lo. Para **cada** tipo: (1) a proposta montada é do tipo certo e é aceita; (2) **idempotência:** confirmar 3× muda o domínio e o `audit_logs` só na 1ª (o resto responde "já resolvida" e não mexe em nada); (3) **corrida:** depois de o serviço ler a proposta ainda `pending`, "o outro clique" a confirma (um `retrieved` do Eloquent muda só a linha do banco); o `UPDATE` condicional não leva nada, o serviço responde "já resolvida" e **nada** é gravado nem auditado; (4) **expiração:** passado o prazo, confirmar responde "expirou" (sem a varredura ter rodado), não grava nem audita, e o clique seguinte repete o aviso; (5) **permissões:** leitor não propõe ("Só quem administra o bot pode pedir alterações."), e leitor e outro administrador não confirmam nem cancelam a proposta do autor, que continua aberta e o autor ainda confirma; (6) quem perdeu o acesso de administrador não confirma a própria proposta; (7) **desfazer:** confirmar e desfazer devolve **o que o usuário enxerga** (sem apagados nem arquivados) ao estado de antes, para os 10 tipos desfazíveis (um desfazer não se desfaz); (8) **soft delete / nunca excluir:** depois de confirmar e de desfazer nenhuma linha de nenhuma tabela de domínio some (apagar é soft delete, entidade só arquiva).
  - **`tests/Feature/Domain/Actions/InstallmentSweepTest.php` (3 testes, 8.525 asserções):** varre 13 totais "difíceis" (R$ 0,01, 0,02, 0,99, 33,34, 99,99, 1.234,56, 50.000…) × 12 quantidades (1 a 60), **gravando pela `CreateMovements`**: N linhas `i/N` num só `group_id` com competências consecutivas e a mesma data de compra; as N−1 primeiras = total ÷ N arredondado **para baixo**; a última absorve a diferença (nunca menor que as outras e passa delas em menos de N centavos); soma **exatamente** igual ao total; nenhuma parcela abaixo de R$ 0,01 (senão recusa e **nada** é gravado). Mais: "por parcela" repete o valor sem arredondar e à vista é igual nos dois modos.
  - **Verificação por mutação:** tirei de propósito o `where status = pending` do `claim()` (a trava da seção 4.2): os 11 casos de corrida falharam; restaurado pelo `git`. Ou seja, o teste da corrida não é vazio.
  - **Onde ficou o resto das seis áreas (já existia):** parcelas e arredondamento (`MoneySplitTest`, `NewMovementsTest`, `CreateMovementsTest`); idempotência e expiração (`PendingActionServiceConfirmTest`, `ExpirePendingActionsTest`, `ExpiredPreviewCloserTest`, `PendingActionCallbacksTest`, e os cliques duplos de `DevCommandsTest`, `DevChangeCommandsTest` e `DesfazerCommandTest`); soft delete (`DeleteMovementsTest`, `DeleteReceiptTest`, `PendingActionServiceTypesTest`); desfazer (`UndoActionTest`, `PreviewFormatterUndoTest`, `DesfazerCommandTest`); permissões (`RoleTest`, `AllowedUsersTest`, `PendingActionServiceProposeTest`, `PendingActionCallbacksTest`, leitor/estranho em cada comando). Suíte: **1561 testes, 14.213 asserções, todos passando**; `pint --test` ok.

### Fase 3 — Agente de IA

**Pronto quando:** a frase do exemplo vira o preview correto (com o alerta de data) e consultas de saldo retornam o valor certo.

- [x] **F3-01 Instalar `laravel/ai` + *spike*.** Configurar provider `anthropic` e modelo `claude-haiku-5-5`; publicar migrations (`ai-migrations`). Confirmar: definição de tools, captura de tokens usados, memória de conversa, e se há como controlar cache de prompt. Se faltar algo essencial, adotar o SDK oficial da Anthropic.
  - [x] **Instalação e spike sem a API** (2026-12-10). [x] **Chamada real com a chave** (2026-12-10; resultado no fim deste bloco).
  - **Instalado:** `laravel/ai` **v1.6.0** (traz só `symfony/yaml` junto). `config/ai.php` publicado e **reduzido à Anthropic** (o pacote traz 19 provedores que não usamos): provider padrão `anthropic`, modelo em `providers.anthropic.models.text.default` = `FINANCEIRO_AI_MODEL` (padrão `claude-haiku-5-5`) e `conversations.generate_title = false`. Migration das conversas copiada como `2026_12_10_130010_create_agent_conversations_table.php` e **rodada no banco de desenvolvimento** (tabelas `agent_conversations` e `agent_conversation_messages`, vazias). ⚠️ A tag `ai-migrations` da documentação **não existe** na 1.6: o pacote chama `publishesMigrations()` sem grupo, e só `vendor:publish --provider=…` as publicaria (junto com stubs que não queremos); por isso o arquivo foi copiado.
  - **Spike sem chamar a API:** `tests/Feature/Ai/AnthropicSdkContractTest.php` (**11 testes, 61 asserções**). O cliente HTTP é falso (`Http::fake` + `preventStrayRequests`) e devolve respostas no formato da Messages API; o teste confere o que o SDK **manda** e o que ele **entende**. Serve também de trava de atualização: o agente da Fase 3 depende de cada comportamento abaixo e uma versão nova do SDK que o mude quebra aqui. **Verificação por mutação:** com `generate_title = true` os 2 testes que cuidam disso falham (2 chamadas à API em vez de 1).
  - **As quatro perguntas da tarefa:** (1) **Tools:** interface `Laravel\Ai\Contracts\Tool` (`description()`, `schema()` com `->required()`, `handle(Request)`; `name()` é opcional, **sem ele o nome é o da classe**, então definir `name()` em snake_case: `find_entities`, `propose_movements`…); o schema vira `input_schema` com `required`, a tool roda no PHP e o resultado volta ao modelo como `tool_result`. (2) **Tokens:** `$resposta->usage` (`TextUsage`) soma os passos; `inputTokens` **já inclui** o cache lido e o escrito; há `cacheReadInputTokens`, `cacheWriteInputTokens` e `uncachedInputTokens()`; o evento `Laravel\Ai\Events\AgentPrompted` entrega o uso total de cada execução (é o gancho do `llm_usage`, F3-08). (3) **Memória:** `Conversational` + `RemembersConversations` grava em `agent_conversations*` (título, mensagens e `usage` por resposta; o participante é polimórfico e o `TelegramUser` serve); também dá para mandar o histórico à mão com `withMessages()` num agente que não é `Conversational`. (4) **Cache de prompt:** os atributos `#[CacheInstructions]` e `#[CacheToolDefinitions]` na classe do agente põem `cache_control: ephemeral` no último bloco do `system` e na última tool. **Conclusão: o `laravel/ai` basta; o SDK oficial da Anthropic não será usado.**
  - ⚠️ **Achados que mudam o desenho das próximas tarefas** (os de comportamento do SDK têm teste em `AnthropicSdkContractTest`; o da `ValidationException` veio da leitura do código e o do `llm_usage` é uma conta):
    - **O título automático da conversa é 1 chamada extra à IA por conversa nova** (`ai.conversations.generate_title` vem `true` no pacote): custo que o `llm_usage` não veria. Desligado no `config/ai.php`.
    - **`max_tokens` padrão do SDK é 64.000:** o agente tem que definir `maxTokens()` (F3-02).
    - **`temperature`/`top_p` não são enviados a modelos 5.x** (só a 3.x e 4.x): configurar temperatura no Haiku 5.5 não faz nada.
    - **No último passo as tools não rodam** ("The agent reached its maximum number of steps…") e, se o modelo insistir em pedir tool, **a resposta final vem vazia** (`text === ''`). O `AgentHandler` (F3-06) precisa de uma frase de reserva; e um *middleware* por passo pode mandar `tool_choice: none` no último passo (testado), para o modelo ter que responder em texto. `maxSteps()` e `maxTokens()` podem ser **métodos** do agente (leem o config / `FINANCEIRO_AGENT_MAX_STEPS`).
    - **Exceção dentro de uma tool vira texto para o modelo** ("The tool call failed: <mensagem da exceção>", `is_error`) e é `report()`ada: as tools (F3-03/F3-04) devem capturar os próprios erros e devolver uma frase limpa, nunca deixar um detalhe interno subir.
    - **Tool que o agente não tem derruba a execução** com `NoSuchToolException` (ex.: viewer sem `propose_*` e o modelo tenta chamar mesmo assim): o `AgentHandler` precisa capturar (F3-05/F3-06). Erro de validação (`ValidationException`) dentro da tool, ao contrário, volta ao modelo para ele corrigir.
    - **`llm_usage` (seção 6.4) não tem colunas de cache:** para o custo certo (F3-08) faltam `cache_read_tokens` e `cache_write_tokens` (custo = não-cacheado × tarifa + lido × tarifa de leitura + escrito × tarifa de escrita).
    - Sem prejuízo: o cabeçalho `anthropic-beta: web-fetch-2025-09-10` vai em toda chamada; `SeuAgente::fake([...])` e `assertPrompted` permitem testar o `AgentHandler` sem API (testado).
  - **Testes não dependem mais do `.env`:** o `phpunit.xml` passou a fixar `FINANCEIRO_PENDING_TTL_MINUTES=30`, `FINANCEIRO_MAX_FUTURE_DAYS=7` e `FINANCEIRO_HIGH_VALUE=50000` e a **zerar `ANTHROPIC_API_KEY`**. Motivo: depois do teste manual o `.env` ficou com o prazo em 5 minutos e 8 testes quebraram (liam o `.env`); e a chave real nunca deve chegar a um teste (evita gasto e chamada de verdade). Suíte: **1572 testes, 14.274 asserções, todos passando**; `pint --test` ok.
  - ✅ **Chamada real feita (2026-12-10, chave do Carlos no `.env`):** `\Laravel\Ai\agent(instructions: "Responda só com uma palavra.")->prompt("Diga ok.")` respondeu **"Ok"**, com `meta` = modelo `claude-haiku-5-5` e provider `anthropic` (ou seja, o id do modelo é aceito e o config novo funciona de ponta a ponta). `usage`: `input_tokens` 26, `output_tokens` 5, `cache_read_input_tokens` 0, `cache_write_input_tokens` 0, `reasoning_tokens` 0. **A API real devolve `0` (não `null`) nos campos de cache quando não há cache**, igual ao que o teste simula. Antes da chave, o primeiro comando deu 401 "x-api-key header is required" porque o `.env` **não tinha a linha** `ANTHROPIC_API_KEY` (o app lê a chave vazia e não manda o cabeçalho): erro de configuração, não de código; mostra também que a rota e o formato da requisição estavam certos.
  - ⏳ **Fica para a F3-02:** testar o **cache de prompt de verdade** (se a Anthropic grava e a partir de quantos tokens do prompt o Haiku 5.5 passa a cachear), e uma rodada real com tool e `cache_control`, porque só o prompt de sistema verdadeiro tem tamanho para isso. Até lá, o que está provado do cache é o que o SDK **manda** (`cache_control` no `system` e na última tool), não o que a Anthropic **faz** com isso.
- [ ] **F3-02 Prompt de sistema e `AgentContextBuilder`:** data de hoje, glossário, regras, catálogo compacto, pendências ativas.
- [ ] **F3-03 Tools de leitura:** `find_entities`, `query_movements`, `aggregate`, `get_balance`, `list_installments`, `query_receipts` (e `BalanceService`).
- [ ] **F3-04 Tools de escrita:** `propose_*` e `revise_proposal`, usando as Actions e o validador da Fase 2.
- [ ] **F3-05 Registro de tools por papel** (viewer sem escrita).
- [ ] **F3-06 `AgentHandler`:** lock por chat, `typing`, tratamento de erro/timeout com mensagem amigável, envio do preview gerado pelo PHP.
- [ ] **F3-07 Memória de conversa** com janela limitada e injeção da pendência ativa; prioridade para *reply* a mensagem do bot.
- [ ] **F3-08 Registro de uso** em `llm_usage` (tokens e custo estimado por chamada) e **teto diário** (`FINANCEIRO_LLM_DAILY_BUDGET_USD`).
- [ ] **F3-09 Conjunto de avaliação** (~40 frases, incluindo a tabela 8.4) + comando `ai:eval` que roda contra o Haiku e reporta acertos de tool/parâmetros. Escalar para Sonnet só onde falhar.

### Fase 4 — Relatórios e operação

**Pronto quando:** "gere o relatório do Fulano de 2027" entrega o PDF no chat e o sistema roda sozinho (processo supervisionado + backup).

- [ ] **F4-01 `ReportService` + view do PDF**, portando `export_pdf.blade.php` do legado e corrigindo: listar movimentos sem origem ("Sem origem"), ordenar por `payday` numérico, incluir recebimentos e saldo por período, título "Relatório de Dívidas".
- [ ] **F4-02 `generate_report`** (PDF e CSV) com envio via `sendDocument`; tipos da seção 8.2.
- [ ] **F4-03 `/custo`:** gasto de IA do dia e do mês a partir de `llm_usage`.
- [ ] **F4-04 Backup agendado do MySQL** (`mysqldump` + retenção) via scheduler.
- [ ] **F4-05 Operação:** `nutgram:run` sob Supervisor ou systemd; rotação de logs; README de operação (subir, parar, atualizar, restaurar backup).
- [ ] **F4-06 Hardening:** rate limit por usuário, mensagens de erro amigáveis, limite de tamanho de entrada.
  - Incluir um `onException` global no Nutgram (hoje uma exceção em qualquer handler derruba o `nutgram:run`: logar, avisar o usuário com mensagem amigável e seguir). O Nutgram 4.x tem rate limit nativo (`InteractsWithRateLimit`, aplicado como middleware): avaliar antes de escrever o nosso. Conferir no código de `vendor/nutgram/`, não só na doc (a doc online já descreve a 5.x).

### Fase 5 — Opcional (conforme necessidade)

- [ ] **F5-01 Mensagens de voz:** transcrição antes de interpretar.
- [ ] **F5-02 Foto de comprovante/nota:** extração de valor, data e estabelecimento → proposta de lançamento.
- [ ] **F5-03 Lembretes de vencimento** via scheduler a partir de `origins.payday` e resumo semanal.
- [ ] **F5-04 Tool `run_readonly_sql`** com usuário MySQL só `SELECT`, validador, `LIMIT` e timeout — apenas se as tools tipadas deixarem lacunas.
- [ ] **F5-05 Migrar para webhook** (domínio + HTTPS + `secret_token` + deduplicação por `update_id`), se a hospedagem exigir.

---

## 14. Testes e verificação

1. **Importação:** `legacy:reconcile` sem diferenças; amostra manual de 3 combinações membro/mês conferida contra o painel antigo.
2. **Unitários:** parsers; expansão de parcelas e arredondamento; `BalanceService` contra números conhecidos do legado; confirmação 2× grava 1×.
3. **Segurança:** conta fora da lista não recebe resposta nem aciona a IA; contato encaminhado de outra pessoa é rejeitado; viewer não consegue confirmar escrita.
4. **Fluxo real** (`nutgram:run` com bot de teste): enviar a frase do exemplo → preview com alerta → corrigir → ✅ → 1 linha no banco com `group_id`, `period=2027-01`, `installment=1/1`; repetir com ❌ (nada gravado) e com `/desfazer`.
5. **Avaliação da IA:** `ai:eval` (F3-09) com meta de acerto definida antes de ajustar prompts.
6. **Custo:** `/custo` confere com o uso no console da Anthropic.

## 15. Custos (estimativa)

Premissas: 15 interações/dia (450/mês), ~2,5 chamadas ao modelo por interação, 3.000 tokens de entrada + 300 de saída por chamada, câmbio ≈ R$ 5,50/US$.

| Modelo | US$/Mtok (entrada/saída) | ≈ por mês | ≈ R$ |
|---|---|---|---|
| **Haiku 5.5** (padrão) | 0,10 / 0,50 | US$ 0,5 | **~R$ 3** |
| Sonnet 5.5 | 2 / 10 | US$ 10 | ~R$ 56 |
| Opus 5.5 | 4 / 20 | US$ 20 | ~R$ 111 |

| Item | Custo |
|---|---|
| Telegram Bot API | grátis |
| Rodar no seu PC/WSL (polling) | R$ 0 (só funciona com o PC ligado) |
| VPS pequena 24/7 (1–2 GB) | ~R$ 30–40/mês (varia) |
| Domínio + HTTPS | só com webhook (~R$ 40–60/ano) |
| Backups | desprezível |

**Total realista: ~R$ 3 (IA) + R$ 0–40 (infra).**

## 16. Pontos em aberto e riscos

| Ponto | Padrão adotado | Quando decidir |
|---|---|---|
| Valores reais de `origins.payday` | converter para 1–31; inválidos vão ao relatório | F1-05 |
| Parcelas antigas sem `group_id` | deixar avulsas e listar no relatório | F1-07 |
| ~~Haverá outras pessoas no bot?~~ | **decidido:** só o usuário (admin), sem viewers por enquanto; liberar leitura depois = incluir o ID em `TELEGRAM_ALLOWED_IDS` | F0-06 ✔ |
| ~~Versão do Laravel~~ | **decidido: Laravel 13** (PHP 8.3.33 atende) | F0-01 ✔ |
| ~~`CLAUDE.md`/`AGENTS.md` do skeleton pedem instalar Laravel Boost~~ | **decidido:** não instalar; os dois arquivos agora apontam para o `PROJETO.md` | 2026-12-10 ✔ |
| `laravel/ai` vs SDK oficial da Anthropic | começar com `laravel/ai` | F3-01 |
| Hospedagem (PC vs VPS) | polling no PC; VPS quando quiser 24/7 | F4-05 |
| Limiar de alerta de data futura | 7 dias | F2-04 |
| **Risco:** modelo interpreta mal uma frase | preview gerado pelo PHP + confirmação por botão + `/desfazer` | contínuo |
| **Risco:** dump com formatos antigos | importador aceita formatos novos e antigos | F1-06 |
| **Risco:** gasto de IA fora do esperado | teto diário + limite de passos + `/custo` | F3-08 |

## 17. Log de decisões e andamento

| Data | Fase/Tarefa | Decisão ou nota |
|---|---|---|
| 2026-12-10 | Planejamento | Plano aprovado; stack: Laravel + MySQL + Nutgram + `laravel/ai` (Claude Haiku 5.5); acesso por allowlist de IDs no `.env`; polling por padrão. |
| 2026-12-10 | Planejamento | Legado analisado: saldo = recebimentos − movimentos por membro e `period`; PDF e `payday` com quirks listados na seção 10. Não existe `.sql` no legado. |
| 2026-12-10 | F0-01 | Ambiente verificado: PHP 8.3.33, Composer 2.7.1, MySQL 8.0.46 (servidor no ar), Git 2.34.1. **Laravel 13 escolhido.** Pendências: `bcmath` e `intl` ausentes (F0-01b, ação do usuário com sudo); aviso inofensivo do `redis.so`; acesso admin ao MySQL a definir na F0-03. |
| 2026-12-10 | F0-01b | Não executada: `sudo` exige senha. Pacotes `php8.3-bcmath`/`php8.3-intl` confirmados no repositório `ondrej/php`; instalação fica com o usuário. |
| 2026-12-10 | F0-02 | Projeto criado (skeleton v13.11.0, Laravel 13.46.0) via pasta temporária + `mv -n`. Sobras do skeleton (SQLite, migrations `users`/`sessions`) tratadas na F0-04. `CLAUDE.md`/`AGENTS.md` do skeleton pedem Laravel Boost: não instalado, decisão na F0-05. |
| 2026-12-10 | F0-01b | 1ª tentativa do usuário falhou com 404 (índice do apt velho). Instrução: `sudo apt update` e repetir o `install`. Aviso: não rodar `apt autoremove` (listaria `php8.3-mbstring`/`php8.3-sqlite3`). |
| 2026-12-10 | F0-05 (parcial) | `CLAUDE.md`/`AGENTS.md` trocados por ponteiro ao `PROJETO.md`; Laravel Boost **não** será instalado. |
| 2026-12-10 | F0-03 (decisão) | Acesso administrativo ao MySQL: usar o `root` que o `dalle-cost` já usa, passado ao `mysql` por variável de ambiente (nunca gravado em arquivo ou histórico); usuário dedicado do novo projeto com senha forte gerada, só no `.env` (fora do git). |
| 2026-12-10 | F0-03 | Bancos `financeiro`, `financeiro_test`, `dalle_cost_legacy` e usuário dedicado `financeiro` criados por script (`bash` + `mysql`, senha nunca exibida). Conexão `legacy` adicionada; `db:show` confirma as duas conexões. `dalle_cost` (origem) intocado. |
| 2026-12-10 | F0-01b | Concluída pelo usuário: `sudo apt update && sudo apt install php8.3-bcmath php8.3-intl unzip`. Causa das falhas anteriores: índice do PPA `ondrej/php` velho (12/11) apontando para a build 8.3.36 removida; PPA hoje tem 8.3.37-2. PHP 8.3.37 com `bcmath` e `intl`. |
| 2026-12-10 | Fluxo de trabalho | Criado o atalho `/continuar` (`.claude/commands/continuar.md`): lê o `PROJETO.md`, resume feito/pendente e começa pela primeira tarefa `[ ]` da seção 13. |
| 2026-12-10 | F0-04 | Concluída. Config base (fuso, locale, cache/fila/sessão), `config/financeiro.php`, `phpunit.xml` em MySQL `financeiro_test`, sobras do skeleton removidas, tabelas padrão migradas. |
| 2026-12-10 | F0-04 (decisão) | **Fuso `America/Sao_Paulo`** mantido conforme o plano, apesar de a doc do Laravel 13 recomendar `UTC` para `timezone`: o Brasil não tem horário de verão e não há API/web; `date_buy`/`period` são só data, sem fuso. `created_at`/`expires_at` ficam no horário de Brasília. |
| 2026-12-10 | F0-04 (decisão) | `config/financeiro.php` guarda as listas brutas `allowed_ids` e `admin_ids`; **quem decide se admin precisa estar também na allowlist é o middleware (F0-08)** — sugerido tratar admin como implicitamente permitido, para um admin fora da lista não ficar mudo. Token do bot e secret do webhook ficam na config do Nutgram (F0-07). |
| 2026-12-10 | F0-05 | Concluída. `git init -b dev`, remoto `origin` = `For-Davi/financeiro` via SSH (chave `id_rsa_004` já era a da conta For-Davi; `~/.ssh/config` não foi alterado). `.env.example` completo e `.gitignore` reforçado. |
| 2026-12-10 | F0-05 (decisão) | Repositório **público** → nomes dos exemplos do `PROJETO.md` trocados por fictícios (Fulano e Beatriz; Maria e Ana mantidas, são genéricas). Regra daqui em diante: nada de nomes/valores reais de devedores, dump, backup ou relatório no git. |
| 2026-12-10 | F0-05 (publicação) | Primeiro commit `241a779` (57 arquivos, sem `.env`) publicado em `origin/dev` (`For-Davi/financeiro`, público); `dev` acompanha `origin/dev`. Conferido antes do commit: só o `.env.example` é versionado e nenhum nome real restou nos arquivos preparados. |
| 2026-12-10 | F0-06 | Concluída. Bot criado, entrada em grupos desativada, token validado e guardado só no `.env`; ID do usuário descoberto via `getUpdates` e gravado como admin e allowlist. Detalhes sensíveis (token, ID, username) deliberadamente fora deste arquivo por o repositório ser público. |
| 2026-12-10 | F0-06 (decisão) | Só o usuário é admin; sem viewers por enquanto (padrão da seção 16). |
| 2026-12-10 | F0-07 | Concluída. `nutgram/laravel` 1.8.0 instalado, config e rotas publicadas, polling restrito a `message`/`callback_query`, `/start` provisório respondendo no Telegram real via `nutgram:run --once`. |
| 2026-12-10 | F0-07 (decisão) | **Versão do pacote: 1.8.x**, porque a 2.0.0 exige PHP ^8.4 (ambiente: 8.3.37). Subir o PHP é decisão futura, não necessária agora. |
| 2026-12-10 | F0-07 (decisão) | `TELEGRAM_WEBHOOK_SECRET` removida do `.env.example` e da seção 12: o pacote deriva o secret do webhook de `md5(APP_KEY)` quando `safe_mode` (ligado com `APP_ENV=production`). Rever na F5-05. |
| 2026-12-10 | F0-08 | Concluída. Middleware global `AllowedUsers` (negar por padrão: chat privado + allowlist por `from.id`, silêncio + log para os demais), enum `Role`, comandos `/start`, `/ajuda`, `/meuid` e `fallback`. Testado ao vivo com a conta do usuário; caminho do estranho/grupo fica para a F0-09. |
| 2026-12-10 | F0-08 (decisão) | **Admin é implicitamente permitido** (não precisa estar também em `TELEGRAM_ALLOWED_IDS`). Era a sugestão do Log da F0-04, agora decidida. |
| 2026-12-10 | F0-08 (decisão) | Registro em `telegram_users` adiado para a F1-02 (a tabela ainda não existe). Nesta fase o papel vem só do `.env`. |
| 2026-12-10 | F0-09 | Concluída. 28 testes novos (Role + AllowedUsers) com o bot falso; suíte total 30/30. **Fase 0 concluída** ("Pronto quando" cumprido). |
| 2026-12-10 | F0-09 (decisão) | O caminho de negar nunca lança exceção (tipo de chat desconhecido e `update_id` não inicializado tratados). Tratador global de exceções do Nutgram fica para a F4-06 (hoje uma exceção em handler derruba o `nutgram:run`). |
| 2026-12-10 | F1-01 | Concluída. Migrations, models, enum `OriginKind` e trait `Archivable`; 8 testes de schema/models; suíte 38/38; tabelas criadas no `financeiro`. |
| 2026-12-10 | F1-01 (decisão) | **Trava no `Tests\TestCase`**: testes só rodam no banco `financeiro_test` (o `RefreshDatabase` apagaria o banco real se `DB_DATABASE` do shell vencesse o `phpunit.xml`). |
| 2026-12-10 | F1-01 (decisão) | Índice em `name` também em `categories` e `origins`; sem CHECK constraints (validação em PHP). |
| 2026-12-10 | F1-02 | Concluída. Tabelas `telegram_users`, `pending_actions`, `audit_logs`, `llm_usage` + models + enum `PendingStatus`; `AllowedUsers` registra o perfil de quem é autorizado (pendência da F0-08 resolvida). Suíte 58/58. |
| 2026-12-10 | F1-02 (decisão) | `created_at` de `audit_logs`/`llm_usage` vem do Eloquent (fuso do app), sem `DEFAULT CURRENT_TIMESTAMP` do MySQL. |
| 2026-12-10 | F1-02 (decisão) | Falha ao registrar `telegram_users` é só reportada: o registro é anotação e não pode silenciar o bot nem derrubar o polling. `PendingType` fica para a F2-05 (`pending_actions.type` é `varchar(50)` por enquanto). |
| 2026-12-10 | F1-03 | Concluída. Factories dos 9 models, `DemoSeeder` fictício com trava e 32 testes novos; suíte 90/90. |
| 2026-12-10 | F1-03 (decisão) | `DemoSeeder` **não** entra no `DatabaseSeeder`: roda só com `--class=DemoSeeder`, só em `local`/`testing` e só com as 5 tabelas de domínio vazias, para nunca misturar demonstração com os dados reais do legado. |
| 2026-12-10 | F1-03 (decisão) | Estados das factories em inglês (como o resto do código de domínio: `archived()`, `deleted()`, `installments()`); comentários e nomes de teste em português. |
| 2026-12-10 | F1-04 | Concluída. Dump das 5 tabelas do legado restaurado em `dalle_cost_legacy`; contagens (7/5/3/37/7) e somas de `movements`/`receipts` batem com a origem. Origem só lida. |
| 2026-12-10 | F1-04 (decisão) | Dump com **estrutura + dados** (e não `--no-create-info`, como dizia a seção 10) para o staging ter o schema real do legado. Dados reais ficam só em `storage/backups/` (git-ignorado); nada deles entra no `PROJETO.md`. |
| 2026-12-10 | F1-05 | Concluída. Dados reais bem comportados: `payday` 3/3 válidos, `period` todo em `YYYY-MM`, datas nativas, 0 órfãos, 0 valores suspeitos, 37/37 lançamentos sem `group_id`. Achados a tratar: 1 `period` com ano impossível (`0269-02`), 1 `installment` vazio, 4 parcelas `i/N` sem grupo, 5 lançamentos sem origem e 14 sem categoria, IDs com buracos (movements até 42 com 37 linhas; receipts até 8 com 7). |
| 2026-12-10 | F1-05 (decisão) | Padrões propostos para a F1-06/F1-07: importar dado suspeito **como está** e listá-lo no relatório (nunca corrigir sozinho), `installment ''` → `NULL`, `NULL` não vira `1/1`, `kind=other`, `AUTO_INCREMENT = MAX(id)+1`, preservar `created_at`/`updated_at`. |
| 2026-12-10 | F1-06 | Concluída. `legacy:import` (+ serviço `LegacyImporter`, `LegacyNormalizer`, tipos de suspeito) com 66 testes novos; suíte 156/156. Importação real feita no `financeiro`: 7/5/3/37/7 linhas, 7 suspeitos (os previstos na F1-05). |
| 2026-12-10 | F1-06 (decisão) | Suspeito é importado e listado, nunca corrigido; só o que não cabe no schema novo bloqueia (e aborta tudo). `--fresh` só vale enquanto `audit_logs` está vazio. `created_at`/`updated_at` do legado copiados literalmente (fuso do legado desconhecido). |
| 2026-12-10 | F1-06 (decisão) | Testes do importador usam um legado simulado em `financeiro_test` (prefixo `legacy_` na conexão `legacy`), para nunca depender nem tocar o staging real. |
| 2026-12-10 | F1-07 | Concluída. `LegacySuspectReport` + opção `--report` no `legacy:import`; relatório Markdown em `storage/backups/` (0600, git-ignorado) com contexto real dos 7 suspeitos; 11 testes novos, suíte 167/167. Relatório real gerado via `--dry-run --fresh` (o comando confirmou que a transação foi desfeita). |
| 2026-12-10 | F1-07 (decisão) | Dados reais (nomes, valores, descrições) só no arquivo do relatório; o console segue mostrando apenas contagens e `tabela#id`. O relatório também sai no `--dry-run`, para poder ser regenerado sem alterar o banco. Falha ao gravar o relatório só avisa, não desfaz a importação. |
| 2026-12-10 | F1-08 | Concluída. `legacy:reconcile` (+ `LegacyReconciler`, `LegacyPreconditions`) com 20 testes novos; suíte 187/187. Conferência real **fecha ao centavo**: 7/5/3/37/7 linhas iguais, 38 grupos membro×período sem diferença, mesmos IDs e valores linha a linha. |
| 2026-12-10 | F1-08 (decisão) | Console mostra só contagens e `tabela#id`; somas e nomes só com `--valores`, para rodar no terminal do Carlos. Conciliador lê o novo sem filtro de soft delete, normaliza `period` e trata membro órfão como "sem membro", igual ao importador. Código de saída 1 em qualquer diferença. |
| 2026-12-10 | F1-09 | Concluída. `AUTO_INCREMENT` já em `MAX(id)+1` nas 5 tabelas (8/6/4/43/9), sem `ALTER TABLE`; 3 combinações membro/mês conferidas pelo Carlos contra o painel antigo (membro 6 em 2025-09, membro 3 em 2026-10, membro 5 em 2025-11). |
| 2026-12-10 | **Fase 1 concluída** | "Pronto quando" atendido: `legacy:reconcile` sem nenhuma diferença (7/5/3/37/7 linhas, somas de `movements` e `receipts` iguais, 38 grupos membro×período, mesmos IDs e valores). Os 7 suspeitos seguem importados como estão e listados no relatório de `storage/backups/` (corrigir depois pelo bot, Fase 2+). Suíte: 187 testes. |
| 2026-12-10 | Fase 1 (pendência) | Se o legado receber lançamentos novos antes da virada: refazer o dump (F1-04), `legacy:import --dry-run --fresh` e depois `legacy:import --fresh` (só vale com `audit_logs` vazia) e `legacy:reconcile`. O script do dump está só no scratchpad da sessão (volátil): salvar em `scripts/` (sem credenciais) antes de precisar dele de novo. |
| 2026-12-10 | F2-01 | Concluída. `Money`, `MoneyParser`, `Period`, `DateParser` e `ParseException` em `app/Domain/Support/`; 165 testes novos, suíte 352/352. Os testes pegaram um bug do parser (`reais?` não casava "real"), corrigido. |
| 2026-12-10 | F2-01 (decisão) | Ponto no dinheiro: `1.250` = mil duzentos e cinquenta (milhar); `10.5`/`10.50` = decimal. Na dúvida (mais de 2 casas, negativo, ano de 2 dígitos, data inexistente) o parser **recusa** com mensagem em português, nunca arredonda nem adivinha. Nomes de mês e datas relativas ficam com o agente de IA. `Period` só valida estrutura; plausibilidade é do `ProposalValidator` (F2-04). |
| 2026-12-10 | F2-02 | Concluída. `NameResolver` (+ `NameResolution`, `NameCandidate`, enums `EntityKind` e `NameResolutionStatus`, `NameNormalizer`) com 58 testes novos; suíte 410/410. |
| 2026-12-10 | F2-02 (decisão) | Aproximação (palavra, começo de palavra, erro de digitação) **nunca** resolve sozinha: só uma igualdade exata e única vira `exact`; tudo o mais é `candidates` para o usuário confirmar. Nome ambíguo devolve só as entidades iguais, sem misturar aproximadas. Mais palavras digitadas do que o cadastro tem = `none` (não chuta). |
| 2026-12-10 | F2-02 (decisão) | Comparação em PHP (sobre a tabela inteira) em vez de SQL: apelidos são JSON e não há aproximação no MySQL; volume é de dezenas de linhas. Partículas de/da/do/das/dos são ignoradas ao comparar palavras; arquivados só entram com `includeArchived`. `EntityKind` nasceu aqui (não estava na seção 11) e serve também às ações de entidade (F2-03) e à tool `find_entities` (F3-03). |
| 2026-12-10 | Fluxo de trabalho | Nova regra (item 6 de "Como usar este arquivo"): a cada tarefa concluída e a cada fase fechada, **commit + push em `origin/dev`** para não perder progresso. Pedido do Carlos. |
| 2026-12-10 | F2-03 (rodada 1) | Concluída a rodada 1: `CreateMovements`, `UpdateMovements`, `DeleteMovements` (+ `NewMovements`, `MovementScope`, `MovementSelector`, `MovementPatch`, `MovementChange`, `ActiveEntityGuard`, `ActionException`, `Money::splitEvenly`, `AmountMode`); 133 testes novos, suíte 543/543. A F2-03 segue `[~]` até a rodada 2 (recebimentos e entidades). |
| 2026-12-10 | F2-03 (decisão) | **As Actions devolvem o antes/depois por linha (`MovementChange`) e não gravam `audit_logs`**: só a Action sabe o estado anterior (ela seleciona as linhas), e a auditoria é da `PendingActionService` (F2-05), que a grava junto com `pending_action_id`; o `/desfazer` (F2-09) usa a mesma lista. |
| 2026-12-10 | F2-03 (decisão) | Regra 7.3 no `Money::splitEvenly()`: arredonda **em direção a zero** ao centavo e a última parcela absorve a diferença (para valor positivo é o "arredonda para baixo" do plano). O **modo do valor** (`AmountMode`: por parcela × total) é parte da compra; se a frase do usuário for ambígua, quem pergunta é o agente, antes de chegar à Action. |
| 2026-12-10 | F2-03 (decisão) | Escopo de apagar/alterar nunca é parcial: ID que sumiu, grupo ou intervalo vazio recusa tudo. Parcela é ordenada pelo número (`2/12` < `10/12`). Na proposta, o escopo vira lista de IDs (o preview mostra exatamente o que será atingido) e a gravação revalida que todos ainda existem. |
| 2026-12-10 | F2-03 (decisão) | Não estava no plano: `MovementScope::installments($g, $de, $ate)` (faixa "4 a 6") e `MovementPatch::shiftPeriod(±meses)` (adiar/antecipar várias parcelas mantendo o intervalo). `period()` exato só vale para um lançamento. Valor, data, membro, origem, categoria e descrição editáveis; `group_id` e `installment` não (mudar a quantidade = apagar e relançar). |
| 2026-12-10 | F2-03 (decisão) | `ActionException` (mensagem em português, mostrável ao usuário) para tudo que impede gravar na hora: as Actions **revalidam** entidades existentes/não arquivadas, quantidade 1–1000 e valor ≥ R$ 0,01, mas **não** emitem alertas (seção 7.1), que são do `ProposalValidator` (F2-04). Devedor é obrigatório no lançamento; origem e categoria, opcionais. |
| 2026-12-10 | F2-03 (rodada 2) | Concluída a rodada 2 e, com ela, a **F2-03**: `CreateReceipt`, `UpdateReceipt`, `DeleteReceipt`, `CreateEntity`, `RenameEntity`, `ArchiveEntity`, `UnarchiveEntity` (+ `NewReceipt`, `ReceiptPatch`, `ReceiptSelector`, `ReceiptChange`, `NewEntity`, `EntityChange`, `EntityNameGuard`, `EntityLocator`); 219 testes novos, suíte 762/762. |
| 2026-12-10 | F2-03 (decisão) | **Nome repetido não entra no cadastro:** criar/renomear/desarquivar recusa nome ou apelido igual (sem acento, caixa e pontuação) ao de outra entidade ativa do mesmo tipo. O banco não tem unicidade (o legado repete nomes), mas nome repetido deixaria o `NameResolver` sempre em `candidates` e o bot perguntando toda vez. Só o igual bloqueia; "Nu Bank" × "Nubank" não. |
| 2026-12-10 | F2-03 (decisão) | Não estava no plano: `UnarchiveEntity` (o trait `Archivable` já prometia "arquivar/desarquivar", e o `/desfazer` de um arquivamento precisa dela). Entidade arquivada fica congelada: não renomeia, só desarquiva (e aí o nome é conferido de novo). Arquivar devedor não arquiva as origens de que ele é titular. |
| 2026-12-10 | F2-03 (decisão) | Recebimento: escopo só por IDs e sem deslocamento de período (não tem parcelas). Recebimento de devedor arquivado continua editável/apagável; só trocar **para** um devedor arquivado é recusado, como no lançamento. Editar apelidos, tipo, vencimento ou titular de entidade existente fica de fora (o plano só prevê criar, renomear e arquivar). |
| 2026-12-10 | Fluxo de trabalho | Deslize meu: rodei um `ls` sem pedir confirmação no início da rodada 2 (só leitura, nada mudou). Admitido ao Carlos na hora; a regra de mostrar, explicar e esperar continua valendo para todo comando, inclusive de leitura. |
| 2026-12-10 | F2-04 | Concluída: `ProposalValidator` (+ `ValidationResult`, `ProposalIssue`, `IssueCode`); 115 testes novos, suíte 877/877. Seis métodos (criar/alterar/apagar lançamento e criar/alterar/apagar recebimento), 7 erros e 6 alertas da seção 7.1, todos com código estável. |
| 2026-12-10 | F2-04 (decisão) | **O validador trabalha sobre os DTOs tipados das Actions**: formato de data, período e valor já é garantido pelos parsers da F2-01, então ele só trata o que sobra (limites, existência, regras de negócio). Erros reaproveitam os guardas/seletores das Actions (sem regra copiada) e têm a **mesma mensagem** que a Action daria; testes de consistência comparam as duas para os mesmos dados. |
| 2026-12-10 | F2-04 (decisão) | Item com erro não recebe alertas (o erro já bloqueia a proposta, alerta junto só polui o preview). Alerta de valor alto compara o valor **digitado** (por parcela ou total), pois o erro de digitação que importa é o de dígito a mais. Alerta de período em compra parcelada olha a **primeira** parcela. Recebimento não recebe "período anterior à compra" (não há compra). Alteração só confere o que o patch toca. |
| 2026-12-10 | F2-04 (decisão) | Não estava no plano: o resultado separa **erro** (bloqueia) de **alerta** (o usuário decide no preview) e cada problema tem `IssueCode`, para a F2-06 (preview) e a F2-07 (botões) decidirem pelo código e não pelo texto. Os limites de alerta vêm de `config/financeiro.php`; os de erro (R$ 0,01 e 1000 parcelas) repetem os das Actions e os testes garantem que seguem iguais. |
| 2026-12-10 | F2-04 (decisão) | Validar criar/renomear/arquivar **entidade** ficou fora: as Actions já recusam na gravação com mensagem em português; só entra no validador se a tool de entidade (F3-04) pedir pré-validação. |
| 2026-12-10 | F2-04 (teste) | A 1ª rodada acusou 3 testes "risky": o helper `assertTem` só devolvia o problema quando chamado sem trecho de mensagem, sem nenhuma asserção. Corrigido para sempre asseverar que o código existe; 2ª rodada sem risky. |
| 2026-12-10 | F2-05 (rodada 1) | Concluída a rodada 1: `PendingType`, `AuditAction`, interface `Proposal` + 10 classes de proposta, `PayloadReader`, `InvalidProposalPayload`; 136 testes novos, suíte 1013/1013. A F2-05 segue `[~]` até a rodada 2 (serviço, auditoria e `pending:expire`). |
| 2026-12-10 | F2-05 (decisão) | **Uma classe de proposta por tipo, com os DTOs das Actions**, em vez de arrays soltos: o preview (F2-06), as tools (F3-04) e o serviço trabalham com objetos tipados, e o `payload` JSON é só a forma gravada (ida e volta testada, inclusive pelo MySQL). O preview sai desse objeto, nunca do texto do modelo (seção 4.1, item 7). |
| 2026-12-10 | F2-05 (decisão) | Não estava no plano: `AuditAction` (o `/desfazer`, F2-09, precisa saber como reverter cada linha) e o cast de `pending_actions.type` para `PendingType`. Criar + lançar na mesma confirmação ("nome inexistente → oferece criar", seção 7, regra 5) **não** cabe num tipo só: fica para a F3-04, que decide se vira duas pendências em sequência ou um tipo composto. |
| 2026-12-10 | F2-05 (rodada 2) | Concluída a rodada 2 e a **F2-05 fechada**: `PendingActionService`, `ProposalRunner`, `AuditRecorder`, `ProposalResult`, `DecisionResult`, `AuditSubject`, `DecisionStatus` e o comando `pending:expire` (agendado a cada minuto, sem sobreposição). 101 testes novos, suíte 1114/1114, `pint` ok. |
| 2026-12-10 | F2-05 (decisão) | **Alertas não ficam no `payload`**: são recalculados por `revalidate()` enquanto a pendência está aberta. Gravados, passariam a acusar duplicata de si mesmos depois da confirmação (o lançamento já existiria). A F2-06 monta o preview chamando `revalidate()`. |
| 2026-12-10 | F2-05 (decisão) | **Confirmação = `UPDATE … WHERE status = 'pending' AND expires_at > now()` + uma única transação** (reivindicar, executar a Action, gravar `audit_logs` e `result`). Dois cliques ou duas instâncias nunca gravam em dobro, e a auditoria nunca fica sem o lançamento nem o contrário. Falha da Action desfaz tudo e marca `failed` com o motivo; **erro inesperado deixa a pendência `pending`** (o usuário pode tentar de novo) e a exceção sobe para o log. |
| 2026-12-10 | F2-05 (decisão) | **Autoridade = autor da pendência + ainda administrador no `.env`.** Perder o papel depois de propor cancela o poder de confirmar. Quem não pode vê "não encontrei essa proposta", sem revelar que ela existe. Pendência vencida nunca confirma, mesmo sem o `pending:expire` ter rodado (expiração preguiçosa na própria reivindicação). |
| 2026-12-10 | F2-05 (decisão) | Não estava no plano: `AuditSubject`, `DecisionStatus`, `AuditRecorder` e `ProposalRunner`. Os dois enums dão à F2-07 e ao `/desfazer` (F2-09) um vocabulário fechado, em vez de texto; o `ProposalRunner` isola "qual validador/Action serve a este tipo" para o serviço não ter um `match` gigante. Proposta de **entidade** não tem pré-validação (as Actions recusam na gravação com mensagem em português). |
| 2026-12-10 | F2-05 (decisão) | O serviço **não edita mensagens do Telegram**: devolve `DecisionResult` e, em `expireOverdue`, as pendências vencidas. Quem edita o texto e tira os botões é a F2-07. O `pending:expire` só muda o status; **precisa do agendador rodando** (`schedule:work` em dev, cron `schedule:run` em produção), senão só vale a expiração preguiçosa. |
| 2026-12-10 | F2-05 (teste) | A 1ª rodada acusou 6 testes falhando, todos por `assertSame` em JSON lido do MySQL: a coluna JSON **reordena as chaves** (por tamanho, depois ordem alfabética). O código de produção estava certo; os testes passaram a usar `assertEquals` nesses pontos (`result`, `before`, `after`, `payload`). Vale para as próximas tarefas que comparem JSON do banco. |
| 2026-12-10 | F2-06 | Concluída: `PreviewFormatter` (+ `Preview`, `PreviewDocument`, `PreviewTable`, `PreviewColumn`, `PreviewBody`, `PreviewNames`, `PreviewText`) em `app/Telegram/Formatters/` e `OriginKind::label()`; 109 testes no filtro `Preview`, suíte 1222/1222, `pint` ok. O trabalho já estava escrito e sem commit nem registro no início desta sessão (sessão anterior interrompida); foi revisado, testado e fechado aqui. |
| 2026-12-10 | F2-06 (decisão) | **O preview é função pura de `Proposal` + `ValidationResult` + banco**: nada vem do texto do modelo e nada é gravado. Os alertas são parâmetro (vêm de `revalidate()`), coerente com a decisão da F2-05 de não gravá-los no payload. O formatter devolve um `Preview` (`text`, `pages`, `truncated`, `canConfirm`) e **não conhece botões nem Telegram**: montar teclado e enviar é da F2-07. |
| 2026-12-10 | F2-06 (decisão) | **Colunas constantes sobem para o cabeçalho** em vez de repetir em toda linha: o preview de uma compra em 12x cabe na largura do celular. Em lote com devedores diferentes, a coluna volta para a tabela. |
| 2026-12-10 | F2-06 (decisão) | **Só a tabela é truncada** (primeiras + últimas linhas, `… N linhas omitidas …`); título, resumo e alertas não. Para isso cada texto livre tem teto **depois do escape** (80/120 para nome e descrição, 160/200 para alerta, no máximo 6 alertas) e o excedente vai para o 🔎 "ver todas" (`Preview::pages`), que reparte o conteúdo inteiro em mensagens de até 4096, cortando só entre linhas da tabela. Tamanho contado em UTF-16 com as tags, ou seja, conservador. |
| 2026-12-10 | F2-06 (decisão) | **Falha de pedido ≠ preview:** quando a validação recusa a proposta (nada vira pendência), `PreviewFormatter::errors()` devolve só a lista dos erros ("⛔ Não consegui preparar esse pedido"). Quando a pendência existe mas a revalidação acha erro (ex.: entidade arquivada depois do pedido), o preview sai com o bloco "⛔ Não dá para confirmar" e `canConfirm = false`. |
| 2026-12-10 | F2-06 (teste) | A 1ª rodada falhou em 2 de 109 testes por expectativa velha, não por bug: as aspas em volta da descrição saem `&quot;` (escape completo, o Telegram aceita) e o corte da descrição é 80 (`VALUE_LENGTH`), não 120. Corrigidos os testes; o do corte passou a usar a constante. |
| 2026-12-10 | F2-07 (rodada 1) | Concluída a rodada 1: botões (`PendingButton`, `PendingKeyboard`), `PendingActionHandler`, `PreviewSender`, `DecisionText`, `PendingActionService::openFor()` e a rota `a:{id}:{action}`; 79 testes novos, suíte 1301/1301, `pint` ok. A F2-07 segue `[~]` até a rodada 2 (`pending:expire` editar as mensagens vencidas). |
| 2026-12-10 | F2-07 (decisão) | **A mensagem decidida mantém o texto original e ganha um rodapé** (em vez de ser trocada por um resumo): o usuário continua vendo a tabela que confirmou. Texto e `entities` vêm do clique, porque refazer o preview do banco depois de gravar não funciona (apagado deixa de aparecer). Sem texto original ou acima de 4096 → só o rodapé. |
| 2026-12-10 | F2-07 (decisão) | **✏️ só aparece quando há agente de IA** (`PendingKeyboard::make(..., $withEdit)`): a correção é por texto e, antes da Fase 3, o `fallback` responderia "não entendo mensagens livres". O handler do ✏️ já está pronto e testado (confere autor/prazo e orienta a responder com a correção); os comandos de desenvolvimento (F2-08) montam o teclado sem ele e a F3-06/F3-07 passa `withEdit = true`. |
| 2026-12-10 | F2-07 (decisão) | **Falha do Telegram ao responder ou editar nunca derruba o bot nem desfaz a decisão**: vira `Log::warning('telegram.chamada_falhou')` com só método e descrição. Clique repetido só avisa e tira os botões (não reescreve o texto, para não apagar a mensagem do 1º clique); quem não é o autor recebe o mesmo aviso de proposta inexistente e a mensagem fica intacta. O 🔎 manda no máximo 10 mensagens (proposta absurda de grande não inunda o chat). |
| 2026-12-10 | F2-07 (decisão) | Não estava no plano: `PendingActionService::openFor()` (a mesma checagem de autor, papel e prazo para quem só olha) e `PreviewSender` (envia o preview com botões e guarda o `message_id`; ponto único para a F2-08 e a F3-06). |
| 2026-12-10 | F2-07 (achado) | O `fallback` do Nutgram também recebe clique de botão sem rota: respondia "Ainda não entendo mensagens livres" a um botão velho/corrompido e o deixava girando. Corrigido (só responde ao callback) e coberto por teste. |
| 2026-12-10 | F2-07 (rodada 2) | Concluída a rodada 2 e, com ela, a **F2-07**: `ExpiredPreviewCloser`, `TelegramCall`, o `pending:expire` editando as mensagens das vencidas e o trait de teste `InspectsTelegramCalls`; 11 testes novos, suíte 1312/1312, `pint` ok. O `pint` pegou um import faltando num `{@see}` do `ExpiredPreviewCloser` (corrigido); nenhum teste falhou. |
| 2026-12-10 | F2-07 (decisão) | **No `pending:expire` a mensagem é substituída** por "⌛ Esta proposta expirou…" (no clique, o texto original é mantido): fora de um clique não há texto original, e proposta vencida nunca foi gravada. O comando **sempre termina com sucesso**, mesmo sem token ou com o Telegram fora: marcar como `expired` no banco é o que importa; a edição é cosmética e falha só vira aviso e log. O bot só é criado se houver vencida com `message_id`. |
| 2026-12-10 | F2-08 (código) | Código e testes concluídos: `/lancar` e `/receber` em `app/Telegram/Dev/`, atrás de `TELEGRAM_ENABLE_DEV_COMMANDS` (desligada por padrão); 45 testes novos, suíte 1357/1357, `pint` ok. A F2-08 fica `[~]` até o teste manual no Telegram de verdade (roteiro na seção 13). |
| 2026-12-10 | F2-08 (decisão) | **Os comandos de desenvolvimento só propõem, e com chave própria**: usam o mesmo `PendingActionService`/`PreviewSender` do agente, só mudam a entrada (sintaxe fixa em vez de IA), então o que se testa no Telegram é o fluxo real. Desligados por padrão para não existirem em produção por esquecimento; ficam isolados numa pasta para apagar de uma vez. Sem ✏️ (corrigir é por texto livre = agente). Nome parecido/ambíguo **nunca** é escolhido sozinho, igual à regra 5 da seção 7: o bot lista as opções com `#id` e pede o nome completo (os botões de escolha chegam com o agente, Fase 3). |
| 2026-12-10 | F2-08 (achado) | No Nutgram 4.53.5 um `Command` casa o texto inteiro: `/lancar 10 …` não casa com o padrão `lancar`. Solução: padrão `lancar{args}` + `where('args', '(?:\s.+)')`. Também: o bot falso **zera o histórico de requisições a cada interação** (`hearText()->reply()`), então um teste que clica duas vezes não pode reler o `sendMessage` do comando. |
| 2026-12-10 | F2-08 (processo) | Rodei três `grep` de leitura em `vendor/nutgram` sem mostrar e pedir confirmação antes (regra do `~/.claude/CLAUDE.md`). Nada foi alterado; a partir daí o `vendor/` é lido com a ferramenta de leitura de arquivos e todo comando de terminal passa pela confirmação. |
| 2026-12-10 | F2-09 (decisão) | **O `/desfazer` é uma proposta** (`PendingType::Undo`, `UndoProposal{target, author_id}`) e não uma ação imediata: segue o critério da Fase 2 ("sempre com preview e botão de confirmação") e reaproveita expiração, idempotência e auditoria. Reverte pelo `before`/`after` do `audit_logs` (`UndoOperation`), **todas ou nenhuma**, e só se a linha continua como a ação a deixou; mudança posterior (de qualquer pessoa) vira conflito e nada é revertido. |
| 2026-12-10 | F2-09 (decisão) | **Entidade criada e depois desfeita é arquivada, não excluída** (regra 7: entidade nunca é excluída; o doc antigo de `AuditAction` dizia "criar → apagar a linha"). Entidades são revertidas pelas Actions que já existem (`RenameEntity`, `ArchiveEntity`, `UnarchiveEntity`), que conferem as próprias regras (nome já usado etc.). |
| 2026-12-10 | F2-09 (decisão) | **Qual ação desfazer:** a última confirmada **do usuário**, com linhas no log e ainda não desfeita. Um desfazer não é alvo de outro desfazer (sem "refazer"): pedir `/desfazer` duas vezes volta duas ações, e para ter uma ação de volta se pede de novo. Novo `AuditAction::Undo`: as linhas do desfazer registram o próprio antes/depois, então o log conta a história inteira. |
| 2026-12-10 | F2-09 (pausa) | Rodada 1 (domínio) **escrita, mas não rodada nem commitada**: a sessão foi interrompida a pedido do Carlos. Retomar pelo bloco "PONTO DE PARADA" da F2-09 na seção 13. |
| 2026-12-10 | F2-09 (rodada 1) | Concluída a rodada 1 (domínio do desfazer): `UndoProposal`, `UndoPlanner`, `UndoPlan`, `UndoStep`, `UndoPendingAction`, `UndoOperation`; 30 testes novos + 4 expectativas antigas atualizadas, suíte 1387/1387, `pint` ok. A F2-09 segue `[~]` até a rodada 2 (Telegram). |
| 2026-12-10 | F2-09 (rodada 2) | Código e testes do `/desfazer` no Telegram concluídos: ramo `undo` do `PreviewFormatter`, `DesfazerHandler`, `DesfazerCommand`, rota e `/ajuda`; 33 testes novos, suíte 1420/1420, `pint` ok. A F2-09 fica `[~]` até o teste manual no Telegram de verdade (roteiro na seção 13), como a F2-08. |
| 2026-12-10 | F2-09 (decisão) | **`/desfazer` fica fora da chave dos comandos de desenvolvimento**: é do produto e continua existindo quando `/lancar` e `/receber` forem removidos. Só propõe (preview + ✅/❌); o leitor é barrado antes de procurar a ação. Sem ✏️. Plano recusado não cria pendência: o usuário vê os motivos e nada fica aberto. |
| 2026-12-10 | F2-09 (limite assumido) | (a) Pedir `/desfazer` duas vezes antes de clicar cria **duas propostas** para a mesma ação: a que for confirmada depois é recusada na gravação ("Essa ação já foi desfeita."), sem efeito colateral (coberto no domínio); (b) se a última ação tem conflito (linha mudou depois), o `/desfazer` **não pula** para uma anterior: o usuário precisa resolver ou cancelar; (c) `/desfazer texto` não casa o comando (cai no `fallback`), pois ele não recebe argumentos. |
| 2026-12-10 | Fase 2 (ponto de atenção) | O "Pronto quando" da Fase 2 diz "lançar, **editar, apagar** e desfazer por comandos fixos", mas os comandos fixos existentes são `/lancar`, `/receber` e `/desfazer`: **não há comando fixo para editar nem apagar** (as Actions e o preview existem e estão testados; falta só a entrada de texto). Decidir com o Carlos: (1) criar `/editar` e `/apagar` de desenvolvimento (tarefa nova, no molde da F2-08) ou (2) considerar o domínio coberto pelos testes e deixar a entrada para o agente (F3-04). **Decidido pelo Carlos (2026-12-10): opção (1)**, feita como segunda parte da F2-08 (linha abaixo). |
| 2026-12-10 | F2-08 (`/editar` e `/apagar`) | Código e testes concluídos: `DevChangeProposalBuilder`, `editar()`/`apagar()` no `DevCommandHandler`, rotas e `/ajuda`; 52 testes novos, suíte 1472/1472, `pint` ok. A F2-08 segue `[~]` até o teste manual no Telegram de verdade (roteiro, passos 12–16, na seção 13). |
| 2026-12-10 | F2-08 (decisão) | **`/editar` e `/apagar` miram só IDs**, nunca "todas do grupo" nem "da parcela N em diante": o preview tem que mostrar exatamente as linhas atingidas e a gravação revalida que todas ainda existem (seção 4.1); resolver grupo/intervalo em IDs é trabalho do agente (F3-04). Sintaxe de pares `campo valor` (em vez de `campo=valor`) para as aspas de nome com espaço funcionarem com o mesmo `CommandArguments` do `/lancar`. `valor` é por parcela (regra do `MovementPatch`). |
| 2026-12-10 | F2-08 (limite assumido) | Os previews de editar/apagar **não mostram o `#id`** das linhas (só mostram parcela, competência e valor); o `#id` aparece no `/desfazer` e no banco. Para o teste manual funciona (lançar → `/desfazer` → anotar os IDs → ❌), mas fica incômodo. Se incomodar, a saída é um comando de consulta de desenvolvimento (`/ver DEVEDOR [COMPETÊNCIA]`, só leitura) ou a consulta do agente (F3-05); **não foi criado**. |
| 2026-12-10 | Fluxo de trabalho | **Só nesta sessão** o Carlos dispensou a confirmação prévia de comandos do projeto ("pode autorizar todos os comandos"): testes, `pint`, `git` etc. rodaram mostrando e explicando, sem esperar o OK a cada um. **Não é regra permanente:** numa sessão nova a regra 4 volta a valer (mostrar, explicar e esperar), salvo nova dispensa. Mesmo nesta sessão, fica de fora o que sai do escopo do projeto (`sudo`, apagar dados reais, mexer fora da pasta). |
| 2026-12-10 | F2-10 | Concluída: 89 testes novos (`ProposalLifecycleTest`: 86 casos em 11 tipos, `InstallmentSweepTest`: varredura de parcelas e arredondamento), suíte 1561/1561, `pint` ok, **nenhum código de produção alterado**. A trava do `claim()` foi quebrada de propósito para provar que o teste de corrida a pega. |
| 2026-12-10 | F2-10 (decisão) | Em vez de somar testes repetidos, **testar cada tipo de proposta com as mesmas garantias** (idempotência, corrida, expiração, permissões, desfazer, nada some do banco): os provedores vêm de `PendingType::cases()` e o `match` não tem `default`, então um tipo novo (ex.: o composto "criar + lançar" da F3-04) **não entra sem ser exercitado**. |
| 2026-12-10 | F2-10 (achado) | Um clique em proposta **vencida** responde "expirou" também no segundo clique (não "já resolvida"): é o comportamento do serviço e já tinha teste (`cancelar_depois_do_prazo_tambem_diz_que_expirou`); minha expectativa inicial no teste novo é que estava errada. A corrida entre dois cliques só se reproduz forçando a mudança entre a leitura e o `UPDATE` (evento `retrieved` do Eloquent), porque um teste sequencial sempre cai antes, na checagem de status. |
| 2026-12-10 | Fase 2 (estado) | **Todas as tarefas da Fase 2 têm código e testes prontos** (F2-01 a F2-10). Restam só os testes manuais no Telegram de verdade, do Carlos: F2-08 (passos 1–6 e 12–16) e F2-09 (passos 7–11). A F2-08 e a F2-09 ficam `[~]` até lá; a Fase 3 (agente de IA) só começa depois, pela regra 3 de "Como usar este arquivo". |
| 2026-12-10 | F2-08 e F2-09 (teste manual) | **Teste manual no Telegram de verdade concluído pelo Carlos**, com `Testador`/`Testebanco` e backup prévio. Tudo se comportou como no bot falso: lançar à vista e em 300x (alertas e páginas do 🔎, ❌ sem gravar), editar valor e deslocar competência, apagar (soft delete), recebimentos, cadeia de `/desfazer` até "Não há nenhuma ação sua para desfazer.", nenhuma linha sumiu do banco e a proposta vencida virou "⌛ Esta proposta expirou…" sem botões (prazo de 60 s no banco). Detalhes no bloco "Teste manual feito" da F2-08 (seção 13). F2-08 e F2-09 marcadas `[x]`. |
| 2026-12-10 | F2-08 e F2-09 (não conferido) | **Sem evidência no banco nem em captura**, só nos testes automáticos: o rodapé "❌ Cancelado. Nada foi gravado." depois do ❌ e a lista de opções para nome parecido/inexistente no `/lancar`. Também não foi registrado se o alinhamento da tabela foi olhado no celular (a captura enviada mostra a tabela alinhada). Se aparecer algo estranho nesses pontos, abrir tarefa de correção. |
| 2026-12-10 | **Fase 2 concluída** | "Pronto quando" atendido: lançar, editar, apagar e desfazer **por comandos fixos** (`/lancar`, `/receber`, `/editar`, `/apagar`, `/desfazer`), sempre com preview e botão de confirmação, tudo em `audit_logs`; 1561 testes automáticos e o teste manual no Telegram de verdade. **A Fase 3 (agente de IA, F3-01 a F3-09) só começa com o OK do Carlos.** Lembretes de ambiente (fora do git): voltar `FINANCEIRO_PENDING_TTL_MINUTES` a 30 e reiniciar o `nutgram:run`; `TELEGRAM_ENABLE_DEV_COMMANDS` pode ficar `false` até precisar dos comandos de teste. |
| 2026-12-10 | Fase 3 (início) | OK do Carlos para começar a Fase 3 ("pode começar"). Primeira tarefa: F3-01. |
| 2026-12-10 | F3-01 (decisão) | **`laravel/ai` v1.6.0 basta; o SDK oficial da Anthropic não será usado.** Tools, tokens com cache, memória de conversa, cache de prompt (`#[CacheInstructions]`/`#[CacheToolDefinitions]`), middleware por passo, eventos (`AgentPrompted`) e `fake` existem e foram provados offline em `AnthropicSdkContractTest` (11 testes). Detalhes e achados na seção 13 (F3-01). |
| 2026-12-10 | F3-01 (achado) | A tag `ai-migrations` da documentação **não existe** na 1.6 (`publishesMigrations()` sem grupo); a migration foi copiada de `vendor/` para `database/migrations/2026_12_10_130010_…` e rodada no banco de desenvolvimento. `config/ai.php` reduzido à Anthropic (modelo por `FINANCEIRO_AI_MODEL`, `generate_title = false`). |
| 2026-12-10 | F3-01 (achado) | **Armadilhas do SDK que moldam a F3-02 a F3-08:** título automático = 1 chamada extra por conversa nova (desligado); `max_tokens` padrão 64.000 (definir `maxTokens()`); sem `temperature` em modelo 5.x; no último passo a tool não roda e a resposta pode vir vazia (frase de reserva + `tool_choice: none` por middleware); exceção de tool vira texto para o modelo (as tools devem devolver frase limpa); tool inexistente derruba a execução (`NoSuchToolException`); `name()` da tool em snake_case; `llm_usage` precisa de colunas de cache (F3-08). |
| 2026-12-10 | F3-01 (decisão) | **O `phpunit.xml` passou a fixar as regras que os testes assumem** (`FINANCEIRO_PENDING_TTL_MINUTES=30`, `FINANCEIRO_MAX_FUTURE_DAYS=7`, `FINANCEIRO_HIGH_VALUE=50000`) **e a zerar `ANTHROPIC_API_KEY`**. Antes os testes liam o `.env` de quem roda: com o prazo em 5 minutos (resto do teste manual) 8 testes quebraram, sem nenhum código errado. A chave real nunca deve chegar a um teste. Suíte 1572/1572, `pint` ok. |
| 2026-12-10 | F3-01 (chamada real) | **Concluída.** Com a chave do Carlos, o Haiku 5.5 respondeu "Ok" (26 tokens de entrada, 5 de saída, cache 0/0 como `0`, não `null`). O primeiro comando falhou com 401 porque o `.env` não tinha a linha `ANTHROPIC_API_KEY`: era configuração, não código. **F3-01 marcada `[x]`.** O teste do cache de prompt de verdade fica para a F3-02 (precisa do prompt de sistema real). |
| | | |
