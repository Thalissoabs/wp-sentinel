# Changelog

Todas as mudanças relevantes deste plugin são registradas aqui.
O formato segue [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/) e o
versionamento segue [SemVer](https://semver.org/lang/pt-BR/).

## [0.3.0] — 2026-12-11

### Adicionado

- **Níveis de proteção**: Leve, Equilibrado (recomendado) e Firme preenchem todos os
  números de uma vez; ao editar qualquer valor, o nível vira **Personalizado**
  automaticamente (detectado pelo servidor, não só pela tela).
- **Explicação em linguagem simples** em cada campo: o que é, para que serve e o valor
  recomendado em selo — com atalho “usar X” por linha.
- **Resumo em uma frase** (“hoje: até 120 páginas e 20 buscas por minuto…”) que acompanha
  os números enquanto são editados.
- **Aviso de valor arriscado**: busca abaixo de 5 mostra alerta no campo e no resumo.
- **Bloco “Se algo der errado”** com os três caminhos de recuperação (painel, FTP,
  constante).
- TTL do bloqueio exibido em **minutos** (o servidor converte para segundos).

### Alterado

- Formulário do guardião reorganizado: interruptor mestre → nível → resumo → ajustes
  avançados (fechados) → higiene → salvar.
- **Funciona sem JavaScript**: o rádio de nível chega ao servidor e, se os números não
  foram editados, o servidor aplica o preset escolhido.
- Tabela de bloqueios por classe saiu da vista principal: virou contagem resumida na
  linha de status (o detalhe continua disponível na API do painel).

## [0.2.0] — 2026-12-11

### Adicionado

- **Guardião de borda** (`includes/class-sentinel-guard.php`): orçamento por endpoint e
  por IP, decisão antes da query principal, contadores em APCu (quando existe) ou arquivo
  com `flock`, sem tocar o banco.
- **Dois baldes no login**: limite por IP e limite por conta/10 min, independentes —
  impede varredura de contas distribuída entre IPs.
- **Banimento progressivo** com TTL (15 min dobrando até 6 h), sempre expirável.
- **404 barato** para enumeração (`?author=`, `/wp/v2/users`) e varredura (`.env`,
  `.git`, `vendor`, backups de `wp-config`, `readme.html`), sem carregar o WordPress.
- **Higiene** (`includes/class-sentinel-hygiene.php`): XML-RPC desligado, heartbeat de
  60 s no admin e desligado no site, limpeza de transients expirados em lote.
- **Kill switch em três lugares**: constante `SENTINEL_GUARD_OFF`, botão no painel
  (desliga por 1 h) e arquivo `wp-content/sentinel/guard/off.json`.
- **Painel do guardião**: status, contagem de bloqueios por classe em 24 h, limites
  configuráveis, lista de IPs liberados e opção de confiar em `X-Forwarded-For`.
- `docs/PRIVACY.md` com a avaliação de interesse legítimo para o uso de hash de IP.

### Segurança

- IP nunca é armazenado: o contador usa `HMAC-SHA256` com sal rotativo diário e estado
  apagado em 6 h.
- Whitelist obrigatória: loopback, `SERVER_ADDR`, UA da sonda e lista do admin.
- Falha aberto: contador indisponível não bloqueia requisição.
- Sessão autenticada recebe multiplicador (5×), nunca isenção total.
- `bin/probe.php` poda estado velho do guardião; falha de poda não derruba a sonda.

### Alterado

- `Sentinel_Plugin::update_settings()` invalida o cache de configuração do guardião.
- `Sentinel_Store::maybe_prune()` continua cuidando do histórico; o estado do guardião
  tem poda própria.

## [0.1.0] — 2026-12-11

Primeira versão pública.

### Adicionado

- Sonda independente do WordPress (`bin/probe.php`), feita para rodar por cron do
  sistema e continuar medindo mesmo com o site fora do ar.
- Medição HTTP com tempos separados de DNS, TCP, TLS, TTFB e total para a home,
  para `/wp-login.php` e para `/wp-admin/`, com verificação de certificado TLS
  usando o CA bundle do próprio WordPress.
- Medição de MySQL (threads conectadas/executando, `max_connections`, queries
  acima de 2 s, uptime, conexões abortadas) e de PHP/OPcache.
- Medição de WordPress (versão, WP-Cron atrasado, autoload de options, transients
  expirados) e detecção de cache de página por drop-ins.
- Histórico em JSONL por mês, com retenção configurável e proteção por `.htaccess`.
- **Página de emergência estática** (`/sentinel-live-<hash>.html`), servida sem
  PHP, para consulta durante incidentes.
- Painel no admin com semáforo, KPIs, gráfico de TTFB, incidentes agrupados e
  requisições lentas capturadas por hook de `shutdown`.
- Alertas por e-mail com janela de silêncio e limite de envio.
- Endpoint REST alternativo com token no cabeçalho (`X-Sentinel-Token`) e freio
  de um ciclo por minuto.
- Rotação de token pelo painel, com exibição mascarada.

### Segurança

- Redação de credenciais em mensagens de erro do MySQL antes de persistir ou
  exibir (a página de status é pública).
- Validação do nome da página de emergência contra escrita fora do docroot.
- Registro de requisição lenta grava apenas o caminho, sem query string.
- Funções globais prefixadas com `sentinel_` para evitar colisão entre plugins.
- `permission_callback` próprio no REST (nunca público), `hash_equals` na
  comparação do token e `unserialize` com `allowed_classes` desabilitado.
