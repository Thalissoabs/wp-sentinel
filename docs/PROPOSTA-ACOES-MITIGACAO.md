# De monitor para guardião — proposta de ações corretivas

**Status:** P0 implementado na versão 0.2.0 (guardião + higiene). P1–P3 pendentes de decisão.
**Base:** auditoria de desempenho medida no ambiente real + pesquisa em OWASP, Imperva, Cloudflare, MySQL, WordPress e RFC 5861.

---

## 1. Resumo executivo

Hoje o Sentinel **mede e avisa**. O passo seguinte é **agir** — mas agir no lugar certo, com
prova de que não piora a vida de usuário legítimo.

A conclusão da pesquisa é que existem **quatro alavancas reais** de ganho, em ordem de
impacto sobre lentidão/timeout em hospedagem compartilhada:

| # | Alavanca | Efeito esperado | Risco |
|---|---|---|---|
| 1 | **Cortar trabalho inútil** (bots, busca-spam, login forçado, XML-RPC, enumeração) | Alto — remove requisições caras antes de elas custarem PHP+MySQL | Baixo |
| 2 | **Não pagar duas vezes pela mesma página** (cache anônimo com `stale-if-error`) | Alto — a maior parte do tráfego de visitante anônimo deixa de tocar PHP | Médio |
| 3 | **Higiene do WordPress** (heartbeat, transients, autoload, WP-Cron) | Médio — reduz CPU de admin e picos periódicos | Baixo |
| 4 | **Banco** (query lenta → EXPLAIN → índice com aprovação) | Médio a alto, dependendo do caso | Médio (exige aprovação humana) |

O bloqueio de IP que você citou **entra**, mas como **quarta camada** e com correções
importantes de premissa (seção 3) — sozinho ele não resolve e pode causar dano.

---

## 2. O que já temos e o que falta

**Já temos (e é raro):** série histórica de TTFB por página, threads e queries do MySQL,
OPcache, WP-Cron atrasado, autoload, disco, load, requisições lentas com URL e pico de
memória, página de status que sobrevive ao incidente, alerta por e-mail.

**Falta:** (a) visão **por requisição** — hoje só sabemos o que aconteceu no ciclo de 5
minutos; (b) qualquer **capacidade de resposta**; (c) **atribuição** — não sabemos se a
lentidão veio de 3 visitantes, de 300 bots ou de uma query.

É exatamente esse trio que os módulos abaixo preenchem.

---

## 3. Correção de premissa: "muitas requisições simultâneas = ataque"

A ideia está na direção certa, mas do jeito literal ela **quebra sites legítimos**. Cinco
correções que a pesquisa sustenta:

1. **Simultaneidade não é sinal de abuso.** Um único visitante abre 6–30 conexões por
   página (HTML + CSS + JS + imagens). "N requisições ao mesmo tempo" é o comportamento
   normal de um navegador. O sinal útil é **taxa de requisições dinâmicas por janela de
   tempo, por endpoint** — não conexões simultâneas.
2. **IP compartilhado existe.** Em CGNAT de operadora móvel, milhares de pessoas saem pelo
   mesmo IP. Banir por IP sem TTL curto derruba usuários legítimos em massa.
3. **Bloquear em PHP não alivia gargalo de PHP.** Se o problema é worker esgotado, negar
   dentro do PHP ainda custa um worker. O ganho real vem de cortar a requisição **antes**
   do trabalho caro (busca, login, XML-RPC, REST) — ou de não deixá-la chegar ao PHP
   (`.htaccess` / cache).
4. **Bloqueio de IP é camada secundária.** OWASP é explícito: listas de IP são contornadas
   por proxies residenciais e não devem ser a defesa principal; o certo é resposta
   graduada (registrar → desafio → limitar → bloquear), com remoção automática.
5. **O alvo certo do login não é o IP, é o par.** O limite precisa de **dois baldes
   independentes** — por conta (usuário) e por origem (IP). Um único balde "IP+usuário"
   deixa o atacante testar um IP contra infinitos usuários sem nunca estourar o limite.

**Consequência de projeto:** o "guardião" precisa de contador **por requisição**, decisão
em **milissegundos**, **dois baldes** no login, **TTL** em toda punição, **whitelist**
obrigatória e **kill switch**. É o que a seção 6.1 especifica.

---

## 4. O que a pesquisa mostra (números que justificam a prioridade)

- **Tráfego automatizado passou o humano.** 51% de todo o tráfego web em 2024 era
  automatizado; **37% era bot malicioso** (contra 32% em 2023) e 14% bot bom.
  *Imperva, 2025 Bad Bot Report.*
- **Crawlers de IA são um custo novo e grande.** Em julho/2025 o Cloudflare mediu, por
  visita devolvida ao site: Google ~5 páginas por visita, OpenAI ~1.091, Anthropic
  ~38.000. Em julho/2025 o Cloudflare tornou o **bloqueio de crawler de IA padrão** para
  domínios novos. UAs mais presentes: GPTBot 28,1%, ClaudeBot 23,3%, Meta-ExternalAgent
  17,7%, Amazonbot 14,1%, Bytespider 5,8%.
- **O padrão de defesa é em camadas.** OWASP recomenda edge (IP/ASN/fingerprint) +
  aplicação (limite por sessão/identidade, honeypot, desafio) + negócio; limite por IP,
  sessão, identidade **e** endpoint; token bucket / janela deslizante (nunca janela fixa,
  que permite rajada na virada); **429 genérico**, sem dizer qual balde estourou.
- **Resposta graduada funciona melhor que bloqueio.** OWASP: registrar → desafio →
  tarpit/entrega defasada → bloqueio parcial → retenção de conta. Bloqueio duro ensina o
  atacante o que funcionou.
- **fail2ban não é opção para o nosso público.** Ele lê `auth.log` e precisa de root:
  filter + jail + `ignoreip` (com `127.0.0.1` na lista, justamente para não se trancar
  fora). Em hospedagem compartilhada, o cliente não tem isso — logo o guardião tem de ser
  em PHP + `.htaccess`.
- **O "jeito certo" de limitar por endpoint já é padronizado no nginx** (que não temos):
  zonas separadas, com login em ~5 req/min e **busca** com chave só quando `?s=` não é
  vazio. Ou seja: a mitigação de flood de busca que medimos no log de erro é prática
  conhecida — só não existe pronta no Apache/cPanel.
- **IP é dado pessoal.** Recital 30 do GDPR e o caso *Breyer* (C-582/14) tratam IP como
  identificador online; o uso para segurança da rede é interesse legítimo (Recital 49),
  com retenção limitada — referência de mercado: **30–90 dias** para log de segurança, e
  hash/truncamento depois da janela de resposta. Guardar contador com **hash salgado** é
  pseudonimização, não anonimização — continua sendo dado pessoal e precisa constar na
  política de privacidade.
- **`stale-if-error` é o padrão da indústria para "site fora do ar"** (RFC 5861): em vez
  de 5xx, entrega a última cópia boa por uma janela limitada, com `Age` e aviso. É o que
  Cloudflare ("Always Online"), Fastly e Google CDN fazem.
- **Heartbeat custa caro em admin.** Cada pulso é um carregamento completo do WordPress:
  a cada **15 s** no editor e **60 s** nas outras telas. Baixar para 60 s corta 3–4× as
  requisições; desligar no front é seguro na maioria dos sites institucionais.
- **Query lenta tem assinatura clara:** `Rows_examined` muito maior que `Rows_sent`,
  `EXPLAIN` com `type=ALL` / `key=NULL` / `Using filesort`. Dá para detectar
  automaticamente a partir do que já capturamos no `PROCESSLIST`.

---

## 5. Arquitetura proposta

Quatro módulos, cada um com um papel e um nível de risco:

```
                 ┌──────────────────────────────────────────────┐
   requisição →  │ 1. GUARD   (mu-plugin, ~2 ms)                │
                 │    classifica, conta, decide:                 │
                 │    200 | 429 | desafio | 403 (ban TTL)        │
                 └───────────────┬──────────────────────────────┘
                                 │ (só o que passa chega aqui)
                 ┌───────────────▼──────────────────────────────┐
                 │ 2. CACHE   (opcional, opt-in)                 │
                 │    acerto → HTML pronto (0 PHP, 0 MySQL)      │
                 │    erro 5xx → última cópia boa (stale)        │
                 └───────────────┬──────────────────────────────┘
                                 │
                 ┌───────────────▼──────────────────────────────┐
                 │ 3. DOCTOR  (cron, sem pressa)                 │
                 │    housekeeping + EXPLAIN + scorecard         │
                 └───────────────┬──────────────────────────────┘
                                 │
                 ┌───────────────▼──────────────────────────────┐
                 │ 4. CORE    (o Sentinel de hoje)               │
                 │    mede, grava, alerta, publica status        │
                 └──────────────────────────────────────────────┘
```

**Regra de ouro:** cada módulo é **desligável de forma independente** (constante em
`wp-config.php` + opção no painel) e **falha aberto** — se o guardião não conseguir contar,
ele deixa passar.

---

## 6. Catálogo de ações

### 6.1 GUARD — limitação e contenção (o "guardião" de borda)

Instalado como **mu-plugin** (`wp-content/mu-plugins/sentinel-guard.php`), carrega antes
dos plugins comuns. *Não* usa `advanced-cache.php` (que é território de plugin de cache e
só pode existir um).

| Ação | Mecanismo | Padrão proposto | Risco |
|---|---|---|---|
| **G1. Orçamento por endpoint** | token bucket por IP + endpoint, contador em arquivo com `flock` ou APCu | home 60/min; busca 12/min; login 5/min; XML-RPC 3/min; REST 30/min; `admin-ajax` 40/min | Baixo |
| **G2. Dois baldes no login** | balde por `username` **e** balde por IP, independentes | 5 falhas/10 min por conta; 20 falhas/10 min por IP | Baixo |
| **G3. Resposta graduada** | 1º excesso → `429` + `Retry-After`; reincidência → desafio JS/PoW; insistência → ban TTL | TTL 15 min → 1 h → 6 h (incremental, com teto) | Baixo |
| **G4. Ban de borda** | cron promove IPs reincidentes para bloco `Require ip` entre marcadores no `.htaccess` | máx. 200 IPs, TTL 1 h, expira sozinho | **Médio** |
| **G5. Whitelist obrigatória** | nunca limitar: `127.0.0.1`, `::1`, IP do próprio servidor, IPs da lista do admin, UA da sonda, requisições com cookie de admin válido | sempre ativa | — |
| **G6. Kill switch** | constante `SENTINEL_GUARD_OFF` + arquivo `wp-content/sentinel/guard-off` (criável por FTP) + botão no painel | sempre disponível | — |
| **G7. Auditoria de decisão** | registra agregado por hora: classe, endpoint, faixa de IP /24, decisão, motivo | 7 dias, sem IP cru | Baixo |

**Por que isso melhora timeout:** uma busca cara (`?s=`) custa 200–800 ms de PHP+MySQL.
Doze por minuto é uso humano; 600 por minuto é bot. O guardião corta 588 antes de elas
consumirem worker. É o mesmo raciocínio da zona `search` do nginx — só que em PHP.

**Custo honesto:** ~1–3 ms por requisição que passa. Se o gargalo for servir arquivo
estático, o guardião não ajuda em nada; se for PHP/MySQL (nosso caso medido), ajuda muito.

### 6.2 SHIELD — higiene de bots e de superfície de ataque

| Ação | Mecanismo | Padrão | Risco |
|---|---|---|---|
| **S1. Matar enumeração** | bloquear `?author=N`, `/?author=`, `/wp-json/wp/v2/users`, `?rest_route=/wp/v2/users` para anônimos; redirecionar para 404 | ligado | Baixo |
| **S2. XML-RPC** | desligar `xmlrpc.php` (ou só `system.multicall`) — é o endpoint preferido de força bruta porque testa vários logins por requisição | ligado (com aviso se algum plugin exigir) | Baixo |
| **S3. Honeypot no login** | campo invisível; preenchido ⇒ trata como bot (sem punir humano) | ligado | Baixo |
| **S4. Orçamento de crawler** | limite por UA de bot conhecido (Googlebot/Bingbot generosos; crawlers de IA apertados), com exceção de IP verificado quando possível | IA: 60 req/min; buscadores: 300/min | Médio |
| **S5. robots.txt gerenciado** | gera seção no `robots.txt` com `Crawl-delay` para UAs agressivos e opção "não treinar IA" | opt-in (decisão editorial do site) | Baixo |
| **S6. Cache de 404 e de busca vazia** | 404 e busca sem resultado são os hits mais caros de bot; guardar por 10 min | ligado | Baixo |
| **S7. Bloqueio de paths de scan** | `.env`, `wp-config.php.bak`, `/vendor/`, `/.git/`, `xmlrpc.php`, `wp-links-opml.php` → 404 barato no `.htaccess` | ligado | Baixo |

> Sobre **S4**: UA é falsificável, então isso é **redução de custo**, não segurança. Nunca
> bloquear UA de buscador legítimo (dano de SEO) e nunca usar UA como prova de identidade.

### 6.3 CACHE — não pagar duas vezes pela mesma página

Este é o de maior impacto e **o de maior risco**. Proposta: opt-in, escopo estreito.

| Ação | Mecanismo | Padrão | Risco |
|---|---|---|---|
| **C1. Cache de página anônimo** | cacheia só `GET` HTML **sem cookie de login**, fora de `/wp-admin`, `/wp-login`, `/carrinho`, `?preview=`, feed; TTL 5–10 min | desligado por padrão | **Alto** |
| **C2. `stale-if-error` no origin** | se o WP responder 5xx/timeout, entrega a última cópia boa (janela 30–60 min), com `Age` e `X-Sentinel-Stale: 1` | ligado quando C1 liga | Médio |
| **C3. Purge no publish** | ao publicar/editar, invalida só as URLs afetadas (home, arquivo, categoria, post) | automático | Baixo |
| **C4. Cache de 404/busca vazia** | ver S6 | ligado | Baixo |
| **C5. Compressão de fallback** | se a sonda detectar ausência de gzip/brotli, comprimir na saída (custa CPU, economiza banda) | opt-in, só se faltar compressão | Baixo |

**Por que vale:** com cache anônimo, um bot que pede 5.000 páginas custa ~0 de PHP. É a
única alavanca que **zera** trabalho em vez de racioná-lo.

**Por que é o último:** cache errado mostra conteúdo de um usuário para outro, quebra
formulário com nonce e serve página velha em site de notícia. Por isso: escopo mínimo,
`no-cache` em tudo que tem sessão, purge agressivo no publish, botão "limpar tudo", e
teste de aceitação com lista de 20 cenários (logado, comentarista, carrinho, preview,
comentário recém-enviado, página com shortcode dinâmico).

### 6.4 DOCTOR — diagnóstico acionável e higiene

| Ação | Mecanismo | Autonomia | Risco |
|---|---|---|---|
| **D1. Scorecard de hospedagem** | 25 checagens (HTTP/2, TLS, gzip, cache headers, OPcache, `max_children` visível, TTL de DNS, tamanho de página, nº de requests) com veredito e "o que pedir ao provedor" | só relatório | Baixo |
| **D2. Housekeeping de transients** | apaga transients expirados em lotes de 500 | 1 clique, com contagem antes/depois | Baixo |
| **D3. Autoload** | lista as 30 maiores options autoloaded com "dono" provável (core/tema/plugin) | só relatório; limpeza exige aprovação item a item | Médio |
| **D4. Heartbeat** | 60 s no admin, desligado no front | 1 clique | Baixo |
| **D5. Revisões/postmeta órfã** | conta e estima ganho | só relatório (apagar exige backup) | **Alto** |
| **D6. WP-Cron** | detecta tráfego de `wp-cron.php` por visita e recomenda cron do sistema | relatório + guia | Baixo |
| **D7. Query advisor** | pega a query lenta capturada, roda `EXPLAIN`, detecta `type=ALL`/`key=NULL`/`Rows_examined >> Rows_sent`, sugere índice composto | sugere; **criar índice exige aprovação** e mostra o `ALTER TABLE` | Médio |
| **D8. Índice: medir antes/depois** | registra `EXPLAIN` e tempo médio antes e depois da criação | automático após aprovação | Baixo |

> D7 é o achado mais valioso tecnicamente: `Rows_examined` alto com `type=ALL` é a
> assinatura clássica de índice faltando — e hoje já capturamos a query no `PROCESSLIST`.

### 6.5 OPS — resposta automática a incidente

| Ação | Mecanismo | Padrão |
|---|---|---|
| **O1. Modo incidente** | 2 ciclos `bad` seguidos ⇒ ativa C2 (stale), reduz TTL do cache, aumenta frequência de alerta | opt-in |
| **O2. Webhook** | além de e-mail: Slack/Discord/Telegram/URL genérica, com payload assinado | opt-in |
| **O3. Resumo diário** | 1 e-mail/dia com p95, top incidentes, top URLs lentas, bloqueios | opt-in |
| **O4. Linha do tempo** | correlaciona pico de TTFB com threads do MySQL, cron atrasado e volume de requisições | automático |

---

## 7. Segurança das próprias ações

Ação corretiva é a parte do plugin que pode **derrubar** o site. Regras não negociáveis:

1. **Whitelist sempre:** loopback, IP do servidor, IPs do admin, UA da sonda, sessão de
   admin autenticada. Sem isso, o primeiro ban pode ser o próprio dono.
2. **`.htaccess` só entre marcadores**, com backup do arquivo, validação estrita de IP
   (IPv4/IPv6, sem hostname), limite de 200 linhas e restauração em 1 clique.
3. **Ban com TTL e teto.** Nada eterno; nada de faixa de operadora; nada de ASN inteiro.
4. **Falha aberto.** Contador indisponível ⇒ deixa passar e registra.
5. **Kill switch em três lugares:** constante, arquivo e botão. Qualquer um desliga.
6. **Nunca punir humano por acidente:** `429` com `Retry-After` curto antes de `403`.
7. **Auditoria:** toda decisão gera linha agregada (classe, endpoint, decisão, motivo).
8. **Teste de não-regressão:** suíte que simula visitante normal, admin logado, Googlebot,
   bot agressivo, CGNAT (100 IPs distintos no mesmo /24) e confirma que só o bot é barrado.

---

## 8. Privacidade (GDPR) — muda o desenho

Hoje o plugin **não** guarda IP. Para limitar por IP, isso muda. Decisões:

- Guardar **hash salgado** (`HMAC-SHA256(ip, salt_do_dia)`), nunca o IP cru, para contagem.
- Retenção de contador: **24–48 h**; agregado de decisão: **7 dias**; sem IP em nenhum.
- Sal rotativo diário ⇒ hash não é correlacionável entre dias.
- **Nunca** publicar IP na página de status.
- Documentar na política de privacidade: finalidade (segurança da informação), base legal
  (interesse legítimo, Art. 6(1)(f) + Recital 49), retenção e direito de oposição.
- Manter uma nota de avaliação de interesse legítimo (LIA) no `docs/PRIVACY.md`.

---

## 9. Compatibilidade e limites (o que não dá para prometer)

| Ambiente | Guard (PHP) | Ban `.htaccess` | Cache | Observação |
|---|---|---|---|---|
| Apache / LiteSpeed (cPanel) | sim | sim | sim | alvo principal |
| nginx puro | sim | **não** (ignora `.htaccess`) | sim | ban vira só 429 |
| Servidor com página cache de plugin | sim | sim | **não** (conflito de drop-in) | integramos via mu-plugin |
| Atrás de CDN/proxy | sim, mas IP real depende de header confiável | idem | idem | validar `CF-Connecting-IP` só se o proxy for o nosso |
| Sem `APCu` | sim, com arquivo + `flock` | sim | sim | mais I/O por request |

Limites a declarar no README: não somos WAF, não substituímos CDN, não protegemos contra
DDoS volumétrico (isso é camada de rede/provedor), e o ban por IP é contornável por proxy.

---

## 10. Como medir eficácia (critérios de aceite)

Cada ação precisa provar ganho ou não entra:

- **Antes/depois em ambiente controlado:** carga sintética com 3 perfis (visitante, admin,
  bot de busca) medindo p50/p95 de TTFB, req/s suportado e % de 5xx até saturar.
- **Em produção:** p95 de TTFB do ciclo (já medido), threads máx. do MySQL, load, e
  **taxa de 429/403 por classe** — com meta de **0** para visitante/admin/buscador.
- **Falsos positivos:** métrica explícita; se um humano levar 429 em teste de 30 min de uso
  normalista, a ação é rejeitada.
- **Eficácia do cache:** hit ratio e % de requisições que não tocam o PHP.
- **Eficácia do D7:** tempo médio da query antes/depois do índice, com `EXPLAIN` anexado.

---

## 11. Roadmap por fases

| Fase | Entrega | Esforço | Risco | Valor |
|---|---|---|---|---|
| **P0** | G5 whitelist + G6 kill switch + G1/G2 (login e busca) + S1/S2/S3 + S7 + D4 + D2 | 4–6 dias | Baixo | Corta a maior fonte de carga barata |
| **P1** | G3/G7 (graduação + auditoria) + S4/S5/S6 + D1 scorecard + O2 webhook | 5–7 dias | Baixo-médio | Fecha higiene e dá visão |
| **P2** | G4 ban `.htaccess` com TTL + D7 índice com aprovação + D3/D5 relatórios | 5–8 dias | Médio | Ganho estrutural |
| **P3** | C1/C2/C3 cache anônimo + stale-if-error + O1 modo incidente | 8–12 dias | **Alto** | Maior ganho e maior cuidado |

Sugestão de sequência: **P0 → medir 2 semanas → P1 → medir → decidir P2/P3 com número na
mão.** Não empilhar fases sem medir, senão não se sabe o que funcionou.

---

## 12. O que NÃO vamos fazer

- **Detectar ataque por "requisições simultâneas".** Falso positivo por desenho.
- **Bloquear por faixa de operadora/CGNAT ou por ASN inteiro.**
- **Banir IP de buscador legítimo** (dano de SEO é irreversível na prática).
- **Escrever `.htaccess` a cada requisição** ou sem marcadores/backup.
- **Matar query no MySQL automaticamente** — `KILL` pode derrubar backup/relatório do
  próprio provedor; fica como ação manual sugerida.
- **Criar índice sem aprovação humana** com o `ALTER TABLE` à vista.
- **Substituir plugin de cache ou object cache** existente.
- **Prometer proteção contra DDoS volumétrico** — não é o nosso escopo.
- **CAPTCHA de terceiro por padrão** (privacidade + acessibilidade); desafio próprio,
  opt-in, com fallback acessível.

---

## 13. Riscos e mitigação

| Risco | Probabilidade | Impacto | Mitigação |
|---|---|---|---|
| Banir o próprio admin | Média | Alto | whitelist + kill switch + TTL + teste dedicado |
| `.htaccess` inválido derruba o site | Baixa | **Crítico** | marcadores, backup, validação de sintaxe trivial, restauração 1 clique, documento de recuperação por FTP |
| Cache serve página logada | Média | Alto | escopo `sem cookie`, 20 cenários de teste, purge no publish |
| 429 em usuário legítimo atrás de CGNAT | Média | Médio | limites por endpoint generosos, TTL curto, desafio antes de 403 |
| Guardião vira gargalo | Baixa | Médio | contador em APCu, `fail-open`, benchmark de 1–3 ms |
| Guardar IP viola política do site | Média | Médio | hash salgado, 24–48 h, `docs/PRIVACY.md`, item na política |
| Ganho não aparece | Média | Médio | medir antes/depois por fase; reverter se não provar |

---

## 14. Decisões pendentes

1. **Escopo da primeira entrega:** P0 enxuto (login+busca+higiene) ou P0+P1?
2. **Postura padrão:** só observar; `429`; ou banir de fato (com TTL)?
3. **Cache de página:** entra no roadmap (P3) ou fica fora por enquanto?
4. **Distribuição:** tudo no plugin público ou "Guard" como módulo separado (quem só quer
   monitorar não instala a parte que mexe no `.htaccess`)?
5. **Privacidade:** aceitar hash de IP com retenção de 48 h?

---

## 15. Fontes

- Imperva, *2025 Bad Bot Report* — 51% automatizado, 37% bots ruins, 14% bons.
  https://www.imperva.com/resources/reports/2025-Bad-Bot-Report.pdf
- OWASP, *Bot Management and Anti-Automation Cheat Sheet* — camadas, dois baldes no login,
  janela deslizante, 429 genérico, resposta graduada.
  https://cheatsheetseries.owasp.org/cheatsheets/Bot_Management_and_Anti-Automation_Cheat_Sheet.html
- OWASP, *Credential Stuffing Prevention* — MFA como melhor defesa, limitação temporária de
  IP, classificação residencial × hosting. https://cheatsheetseries.owasp.org/cheatsheets/Credential_Stuffing_Prevention_Cheat_Sheet.html
- Cloudflare, *The crawl-to-click gap* — razões crawl/visita e share de UAs de IA.
  https://blog.cloudflare.com/crawlers-click-ai-bots-training
- Cloudflare, *Control content use for AI training* — bloqueio de IA como padrão (jul/2025).
  https://blog.cloudflare.com/control-content-use-for-ai-training
- fail2ban, *WordPress guide* — filtros/jails, `ignoreip`, `maxretry`/`findtime`/`bantime`.
  https://fail2ban.dev/guides/wordpress
- nginx, *ngx_http_limit_req_module* e blog oficial — leaky bucket, zonas por endpoint,
  `burst`/`nodelay`, 429. https://nginx.org/en/docs/http/ngx_http_limit_req_module.html
- WordPress, *Editing wp-config.php* — `WP_CACHE`, `advanced-cache.php`, `object-cache.php`,
  camadas de cache. https://developer.wordpress.org/advanced-administration/wordpress/wp-config
- WordPress, *Heartbeat API* — 15 s no editor, 60 s nas demais telas.
  https://developer.wordpress.org/plugins/javascript/heartbeat-api/
- MySQL, *The Slow Query Log* — `long_query_time`, `mysqldumpslow`.
  https://dev.mysql.com/doc/refman/8.4/en/slow-query-log.html
- Percona/OneUptime, *Identify missing indexes* — `type=ALL`, `key=NULL`,
  `Rows_examined >> Rows_sent`, `sys.statements_with_full_table_scans`.
  https://oneuptime.com/blog/post/2026-03-31-mysql-identify-missing-indexes/view
- RFC 5861, *stale-while-revalidate / stale-if-error*. https://httpwg.org/specs/rfc5861.html
- ICO, *Legitimate interests* — interesse legítimo inclui segurança da rede.
  https://ico.org.uk/for-organisations/uk-gdpr-guidance-and-resources/lawful-basis/a-guide-to-lawful-basis/legitimate-interests
- GDPR, Recital 30 e *Breyer* (C-582/14) — IP como dado pessoal; retenção de log de
  segurança 30–90 dias. https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:62014CJ0582
