# Arquitetura

## Componentes

| Arquivo | Papel | Carrega WordPress? |
|---|---|---|
| `bin/probe.php` | entrada do cron; executa um ciclo | **não** |
| `includes/class-sentinel-probe.php` | coleta HTTP, MySQL, PHP, WP, cache, host; veredito; alerta | não |
| `includes/class-sentinel-store.php` | JSONL, `latest.json`, `runtime.json`, página estática, retenção | não |
| `includes/class-sentinel-render.php` | HTML da página de emergência (inline CSS, zero dependências) | não |
| `includes/class-sentinel-admin.php` | tela do admin, formulários, nonces, capabilities | sim |
| `sentinel.php` | bootstrap, opções, cron, REST, hook de requisição lenta | sim |
| `includes/class-sentinel-guard.php` | orçamento por endpoint/IP, ban progressivo, 404 barato | não (roda no carregamento do plugin) |
| `includes/class-sentinel-hygiene.php` | heartbeat, XML-RPC, limpeza de transients | sim |

A separação é deliberada: **tudo que precisa funcionar durante um incidente não
depende do WordPress**. As classes de coleta/armazenamento/render usam apenas PHP puro
(`mysqli`, `curl`, `json_*`, `file_*`).

## Um ciclo

```
run($source)
 ├── db_config()        lê DB_* e $table_prefix direto do wp-config.php (regex)
 ├── connect()          mysqli com mysqli_report(OFF) + try/catch
 ├── read_options()     home, siteurl, blogname, admin_email, cron, active_plugins,
 │                      template, stylesheet, sentinel_settings, db_version
 ├── settings()         defaults + option salva + runtime.json (fallback sem banco)
 ├── write_runtime()    espelha home/login/live_file/alert_email/blogname em disco
 ├── http_block()       home, /wp-login.php, /wp-admin/  (só no processo CLI)
 ├── db_block()         SHOW GLOBAL STATUS/VARIABLES/PROCESSLIST
 ├── php_block()        versão, OPcache, limites
 ├── wp_block()         versão, cron atrasado, autoload, transients
 ├── cache_block()      drop-ins e pastas de cache conhecidas
 ├── host_block()       disco e load
 ├── verdict()          regras → ok | warn | bad + motivos
 ├── append()           linha no JSONL + latest.json
 ├── live()             regrava a página estática
 ├── maybe_alert()      e-mail com streak e janela de 30 min
 └── maybe_prune()      apaga JSONL além da retenção configurada
```

`run()` tem um `catch (Throwable)` que grava um ciclo `bad` com o motivo — a sonda
nunca morre sem deixar registro.

## Guardião

A única parte do plugin que **age** em vez de medir, e a única que roda antes da query
principal. Fluxo por requisição:

```
boot()  (carregamento do plugin)
 ├── fora do contexto web? (CLI, cron)          → sai
 ├── SENTINEL_GUARD_OFF / off.json / option     → sai (kill switch)
 ├── IP inválido                                → sai (falha aberto)
 ├── whitelist (loopback, SERVER_ADDR, sonda)   → sai
 ├── estado do IP (APCu ou arquivo)             → banido? 403 + Retry-After
 ├── classify()                                 → 404 (scan/enumeração) | deny (XML-RPC) | balde
 ├── consume(general)                           → 429 se estourou
 ├── consume(balde do endpoint)                 → 429 se estourou
 ├── consume_user(login)  [balde global]        → 429 se estourou
 ├── note_violation() (1/min) → ban progressivo
 └── save() + (só em negação) log_event()
```

**Contadores.** Janela deslizante aproximada: guarda a contagem da janela atual e da
anterior; a estimativa pondera a anterior pelo tempo já decorrido — evita a rajada na
virada que uma janela fixa permite. O estado é um JSON pequeno por IP (ou entrada APCu),
apagado após 6 h.

**Por que não `.htaccess` nesta fase.** Escrever `.htaccess` a cada requisição é caro e
arriscado; o ban de borda por arquivo é a fase P2, entre marcadores, com backup e
validação — e só faz sentido quando o volume justificar.

**Por que não mu-plugin.** `wp-content/mu-plugins` é mais um lugar para quebrar em
hospedagem compartilhada (permissão, backup, atualização). O carregamento do plugin já
acontece antes da query principal, o que basta para o objetivo.

## Decisões de projeto

**Por que medir HTTP só no CLI.** Requisição HTTP disparada de dentro do processo web
compete com o próprio worker: num servidor com um único worker, a sonda espera por si
mesma e produz timeout falso. No processo CLI (ou quando o `PHP_SAPI` não é `cli`),
o bloco HTTP é reaproveitado do último ciclo e marcado `http_stale: true`; o veredito
ignora os números nesse caso.

**Por que existe `runtime.json`.** Sem banco não há options para ler — e é exatamente
quando a sonda mais precisa medir HTTP. O espelho grava `home`, `login`, `live_file`,
`alert_email` e `blogname` depois de cada ciclo bem-sucedido.

**Por que JSONL e não tabela.** Escrever no MySQL durante uma crise de MySQL é
contraditório. Arquivo com `FILE_APPEND | LOCK_EX` funciona com o banco caído e é
trivial de baixar/analisar. O painel lê apenas a cauda (`tail`), não o arquivo inteiro.

**Por que `latest.json` separado.** O painel precisa do último ciclo a cada abertura;
ler a última linha de um JSONL grande seria desperdício.

**Por que a página de emergência é estática.** O caso de uso é “o site travou”: um HTML
gravado no docroot é servido pelo Apache sem PHP, sem banco e sem WordPress.

**Por que o token vai no cabeçalho.** URL com segredo aparece em access log, proxy e
histórico. O endpoint aceita `X-Sentinel-Token` (preferido) e mantém `?token=` por
compatibilidade com crons antigos.

**Por que TLS com CA bundle do WordPress.** `wp-includes/certificates/ca-bundle.crt`
já está no servidor e é atualizado junto com o core. Se o arquivo não existir, a sonda
cai no modo permissivo e registra `tls_verify: false` no ciclo — o painel não finge
que verificou.

## Formato do registro

```json
{
  "ts": 1797000000, "iso": "2026-12-11T15:00:00+00:00", "source": "cli",
  "http": {
    "home":  {"url": "https://site/", "code": 200, "dns": 0.01, "connect": 0.03,
              "tls": 0.09, "ttfb": 1.83, "total": 2.10, "bytes": 202429, "tls_verify": true},
    "login": {"code": 200, "ttfb": 0.94},
    "admin": {"code": 302, "ttfb": 0.22}
  },
  "http_stale": false,
  "db": {"ok": true, "version": "5.7.44", "threads": 2, "running": 1,
         "max_connections": 151, "usage_pct": 0.7, "slow_list": [], "longest": 0},
  "php": {"version": "8.2.27", "sapi": "cli", "opcache": {"enabled": true, "hit_rate": 99.2}},
  "wp": {"version": "6.8.3", "cron": {"overdue": 0, "events": 12}, "autoload": 812345},
  "cache": {"advanced_cache": false, "object_cache": false, "plugin": "", "pages": null},
  "host": {"disk_free_mb": 153600, "load_1m": 1.2},
  "verdict": {"level": "ok", "reasons": ["Tudo dentro do esperado"]}
}
```

Eventos de requisição lenta usam a mesma estrutura com `source: "slow-hook"` e a chave
`slow` (`elapsed`, `uri`, `method`, `peak_mb`) — o `uri` guarda apenas o caminho.

## Regras do veredito

| Condição | Nível |
|---|---|
| banco inacessível | bad |
| home sem resposta / HTTP ≥ 500 / TTFB ≥ 5 s | bad |
| login sem resposta / HTTP ≥ 500 / TTFB ≥ 8 s | bad |
| home TTFB ≥ 2,5 s ou login ≥ 3 s | warn |
| ≥ 95% das conexões MySQL em uso | bad (≥ 80% warn) |
| query rodando ≥ 10 s | warn |
| mais de 3 eventos de WP-Cron atrasados | warn |
| menos de 500 MB livres em disco | warn |
| `wp-admin` com HTTP ≥ 500 | warn |

## Retenção e volume

Um ciclo ocupa ~1,2 KB. A 288 ciclos/dia, um mês fica em torno de 10 MB. A poda ocorre
a cada ciclo, usando o campo *Retenção (dias)* das configurações.
