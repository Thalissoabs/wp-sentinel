# Testes da versão 0.2.0 — guardião e higiene

Executado em 2026-12-11, em WordPress local (PHP 8.3, servidor embutido em 127.0.0.1:8080,
MariaDB 3306). Todos os números abaixo são saída real de execução, não estimativa.

## Resumo

| Suíte | Casos | Resultado |
|---|---|---|
| Sintaxe (`php -l`) | 8 arquivos | OK |
| Unitário (`classify`, contador, hash, whitelist, kill switch, transients) | 31 | OK |
| HTTP de borda (busca, login×2, XML-RPC, enumeração, varredura, limite geral, navegação) | 10 | OK |
| HTTP extra (ban 403, kill switch, estatística, privacidade, loopback) | 7 | OK |
| Painel (render, salvar, limpar transients, botões do kill switch) | 11 | OK |
| Regressão (sonda CLI, REST 401/200, página de emergência) | 3 | OK |

## Prova por caso

### Classificação (unitário)

| Requisição | Esperado | Obtido |
|---|---|---|
| `/` | geral | geral |
| `/?s=teste` | busca, 20/min | busca, 20/min |
| `/?s=` | geral | geral |
| `wp-login.php` GET | geral | geral |
| `wp-login.php` POST | login, 6/min + usuário | login, 6/min, usuário `admin` |
| `xmlrpc.php` | 403 | 403 |
| `/?author=1` | 404 | 404 |
| `/author/admin/` | 404 | 404 |
| `/wp-json/wp/v2/users` | 404 | 404 |
| `/wp-json/wp/v2/posts` | REST | REST |
| `wp-admin/admin-ajax.php` | admin-ajax | admin-ajax |
| `/.env`, `wp-config.php.bak`, `/vendor/…` | 404 | 404 |
| `/feed/` | geral | geral |

### Contador (janela deslizante)

| Passo | Resultado |
|---|---|
| 5 requisições com limite 5 | 5 permitidas |
| 6ª no mesmo segundo | 429, `retry=55` |
| +60 s (virada da janela) | ainda 429 — não há rajada na virada |
| +120 s | liberada |

### Login: dois baldes independentes

| Cenário | Resultado |
|---|---|
| 9 POSTs do mesmo IP, contas diferentes | 6 passam, 3 × 429 (balde de IP) |
| 7 POSTs de IPs diferentes, mesma conta | 5 passam, 2 × 429 (balde de conta) |

O segundo caso é o que impede varredura distribuída: 7 IPs distintos não conseguem testar
a mesma conta além de 5 vezes em 10 minutos.

### Banimento e kill switch

| Cenário | Resultado |
|---|---|
| IP com `ban` gravado | 403 com `Retry-After: 599` |
| 3 violações (1/min) | ban de 900 s |
| +3 violações | 7200 s (dobra, teto 6 h) |
| `off.json` ativo + 25 buscas | 25 × 200 (nada bloqueado) |
| arquivo removido + 23 buscas | 20 × 200, 3 × 429 (volta a bloquear) |

### Falso positivo

| Cenário | Resultado |
|---|---|
| 30 acessos seguidos à home | 30 × 200 |
| 40 páginas variadas (`/`, `/feed/`, `?page_id=`, `?p=`) | 0 bloqueios |
| 60 acessos do loopback sem proxy | 0 bloqueios |
| IP na lista de liberados e em CIDR `/8` | liberados |

### Limite geral

126 requisições à home no mesmo minuto: **120 × 200, 6 × 429** — o limite é o configurado,
sem efeito colateral.

### Painel

- Card “Guardião — contenção e higiene” renderiza com status **ativo**.
- Salvar alteração (busca 25) persiste no banco; restaurar (20) volta ao valor.
- “Limpar transients expirados” executa e redireciona com a contagem.
- “Desligar por 1 hora” grava `guard/off.json`; “Religar agora” remove.
- Nenhum `Fatal error`/`Warning` na página.

### Privacidade

`grep -r "203.0.113" wp-content/sentinel/guard/` → **0 ocorrências**. O estado usa
`HMAC-SHA256` com sal diário, truncado em 24 caracteres.

### Custo

| Medida | Valor |
|---|---|
| `classify()` + `consume()` (CPU) | 1,0–1,1 µs por requisição |
| TTFB com guardião vs desligado (mediana de 15) | -0,1 ms a +5 ms — dentro do ruído da máquina |

O custo de I/O depende do host: com APCu o contador é memória; sem APCu é uma leitura e
uma escrita de arquivo pequeno por requisição dinâmica.

## Defeitos encontrados e corrigidos durante os testes

1. **Backup de `wp-config` não era barrado** — o regex esperava `wp-config.bak` e o nome
   real é `wp-config.php.bak`. Corrigido para aceitar as duas formas.
2. **Configuração em cache após salvar** — `Sentinel_Guard` guardava a option em static e
   não via a mudança feita na mesma requisição pelo painel. Adicionado `reset()`, chamado
   por `update_settings()`.
3. **Falso negativo no próprio teste** — a suíte usava o mesmo usuário para testar o balde
   de IP, e o balde de conta disparava antes. Era o comportamento correto; o teste foi
   corrigido para usar contas distintas.

## O que ainda não foi testado

- Produção (plugin segue inativo até ativação manual + cron).
- Apache/LiteSpeed reais (o ambiente local usa o servidor embutido do PHP).
- APCu (não disponível no PHP local; caminho exercitado só por leitura de código).
- Multisite.
