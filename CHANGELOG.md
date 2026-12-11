# Changelog

Todas as mudanças relevantes deste plugin são registradas aqui.
O formato segue [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/) e o
versionamento segue [SemVer](https://semver.org/lang/pt-BR/).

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
