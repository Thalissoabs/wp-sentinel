# Sentinel — Monitor de Desempenho

![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4)
![WordPress](https://img.shields.io/badge/WordPress-6.0%2B-21759B)
![Versão](https://img.shields.io/badge/vers%C3%A3o-0.3.0-informational)
![Licença](https://img.shields.io/badge/licen%C3%A7a-PolyForm%20NC%201.0.0-blue)

Plugin de WordPress que **mede o próprio site por fora do WordPress** — HTTP, MySQL,
PHP e WP-Cron — a cada 5 minutos, e grava um histórico que explica por que ele fica
lento. Feito para o cenário mais comum de hospedagem compartilhada: quando o site
trava, ninguém consegue abrir o painel para descobrir o motivo.

![Painel do Sentinel](assets/screenshots/painel.png)

## Por que ele existe

Quem administra site em hospedagem compartilhada conhece o sintoma: em horário de pico
o painel fica lento, o editor não consegue publicar e o navegador mostra *timeout*.
Na hora de investigar, as ferramentas usuais falham: o monitor de plugins roda dentro
do WordPress (que é exatamente o que está travado), o log de erro do PHP só mostra o
que quebrou, e o gráfico do provedor chega depois.

O Sentinel inverte a lógica: a coleta roda por **cron do sistema**, em PHP puro, sem
carregar o WordPress (`mysqli` + `curl`). Se o site estiver pendurado, a sonda continua
medindo — e ainda regrava uma **página de status estática** que o Apache serve sem
executar PHP.

## O que ele mede

| Camada | Métricas |
|---|---|
| **HTTP** | DNS, TCP, TLS, TTFB e total de `/`, `/wp-login.php` e `/wp-admin/` |
| **MySQL** | threads conectadas e executando, `max_connections`, queries > 2 s, uptime, conexões abortadas |
| **PHP** | versão, OPcache (hit rate e memória), `memory_limit`, `max_execution_time` |
| **WordPress** | versão, WP-Cron atrasado, tamanho do autoload de options, transients expirados |
| **Cache** | presença de `advanced-cache.php`/`object-cache.php` e plugin de cache detectado |
| **Host** | disco livre, load average |

Além dos ciclos, um hook de `shutdown` registra **requisições lentas** (URL, tempo,
contexto e pico de memória), o que pega o problema entre duas medições.

## Recursos

- **Página de emergência estática** em `/sentinel-live-<hash>.html` — abre mesmo com
  PHP fora do ar, sem consultar o banco, com `noindex` e sem credenciais.
- **Painel com semáforo**, seis KPIs, gráfico de TTFB, incidentes agrupados por janela
  e tabela de requisições lentas.
- **Alertas por e-mail** quando o site piora por dois ciclos seguidos, com janela de
  silêncio de 30 minutos para não inundar a caixa.
- **Histórico em JSONL** (`wp-content/sentinel/AAAA-MM.jsonl`), retenção configurável,
  pasta negada por `.htaccess`.
- **Dois gatilhos**: cron do sistema (recomendado) e endpoint REST com token no
  cabeçalho, com freio de um ciclo por minuto.
- **TLS verificado** nas medições, usando o CA bundle que já vem com o WordPress.
- **Rotação de token** pelo painel, com exibição mascarada.
- **Guardião (desde 0.2.0)**: limita busca, login, XML-RPC, REST e `admin-ajax` por IP,
  com `429`, banimento progressivo e `404` barato para varredura e enumeração.
- **Higiene**: XML-RPC desligado, heartbeat de 60 s no admin, limpeza de transients
  expirados em um clique.

## Guardião — contenção antes do trabalho caro

![Guardião no painel](assets/screenshots/guardiao.png)

Medir mostra o problema; conter evita que ele aconteça. O guardião roda no carregamento
do plugin (antes da query principal) e decide em microssegundos:

| Endpoint | Limite padrão | Por quê |
|---|---|---|
| geral | 120/min | navegação normal |
| busca (`?s=`) | 20/min | é o hit mais caro de bot num WordPress |
| login | 6/min + **5 por conta/10 min** | dois baldes: IP e identidade |
| XML-RPC | desligado (403) | multicall testa vários logins por requisição |
| `admin-ajax` | 60/min | heartbeat e polling |
| REST | 60/min | API e enumeração |

**Níveis** (o painel preenche tudo com um clique; editar qualquer número vira “Personalizado”):

| Nível | Páginas/min | Buscas/min | Login/min | Login/conta | ajax | REST |
|---|---|---|---|---|---|---|
| Leve — redes compartilhadas | 300 | 40 | 10 | 8 | 120 | 120 |
| **Equilibrado** — recomendado | 120 | 20 | 6 | 5 | 60 | 60 |
| Firme — site pequeno | 60 | 10 | 4 | 3 | 30 | 30 |

Regras de segurança embutidas:

- **nunca** limita loopback, IP do próprio servidor, a sonda, ou IPs da lista do admin;
- sessão logada tem orçamento 5× maior (não isenção — cookie forjado ganha folga, não passe livre);
- **toda punição expira**: `429` com `Retry-After`; reincidência vira ban de 15 min,
  dobrando até o teto de 6 h;
- **nenhum IP é gravado**: o contador usa hash com sal rotativo diário e é apagado em 6 h;
- **falha aberto**: se não der para contar, a requisição passa;
- **kill switch em três lugares** — constante `SENTINEL_GUARD_OFF`, botão no painel
  (“Desligar por 1 hora”) e arquivo `wp-content/sentinel/guard/off.json` criável por FTP.

Custo medido: ~1 µs de CPU para classificar e contar. Em hospedagem sem APCu há uma
leitura e uma escrita de arquivo por requisição dinâmica (dezenas de µs em Linux); com
APCu, o contador fica em memória.

## Como funciona

```
cron do sistema (5 min)
        │
        ▼
bin/probe.php  ──►  HTTP (curl)  ──►  site público
   PHP puro         MySQL (mysqli) ──►  banco local
   sem WordPress    PHP / OPcache
                    WP-Cron / cache (SQL + disco)
        │
        ├──► wp-content/sentinel/AAAA-MM.jsonl   (histórico, 1 linha por ciclo)
        ├──► wp-content/sentinel/latest.json     (último ciclo)
        ├──► wp-content/sentinel/runtime.json    (home/login, para medir sem banco)
        └──► /sentinel-live-<hash>.html          (página estática de emergência)
```

No WordPress, o painel apenas **lê** esses arquivos. Quem mede a borda é sempre o
processo externo; quando a sonda roda dentro do pool de PHP (botão “Medir agora” ou
REST), ela reaproveita o último bloco HTTP e marca `http_stale`, para não produzir
timeout falso.

Detalhes de desenho em [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Requisitos

- WordPress 6.0 ou superior
- PHP 7.4 ou superior com `curl` e `mysqli` (o CLI do servidor também)
- Permissão de escrita em `wp-content/` (para a pasta de dados)
- Um cron do sistema a cada 5 minutos (cPanel, systemd timer ou `crontab`)

## Instalação

1. Copie a pasta `sentinel` para `wp-content/plugins/` e ative em **Plugins**.
2. Crie o cron do sistema a cada 5 minutos:

   ```cron
   */5 * * * * /usr/local/bin/php -q /caminho/do/site/wp-content/plugins/sentinel/bin/probe.php >/dev/null 2>&1
   ```

3. Abra **Sentinel** no menu do admin e clique em **Medir agora** para o primeiro ciclo.

Passo a passo detalhado (cPanel, caminho do PHP, verificação e solução de problemas)
em [docs/INSTALL.md](docs/INSTALL.md).

## Uso

- **Painel** (`wp-admin → Sentinel`): semáforo, KPIs, gráfico, incidentes, configurações.
- **Página de emergência**: link no painel; favorite no navegador da equipe. Ela é
  regravada a cada ciclo e não depende de PHP nem do banco.
- **Alertas**: configure o e-mail em *Configurações*; o envio usa `mail()` do servidor.
- **Configurações**: e-mail de alerta, limite de requisição lenta, captura de lentas,
  timeout da sonda e retenção do histórico.

![Página de emergência](assets/screenshots/emergencia.png)

## Segurança

O plugin foi escrito para rodar em site público e o código passa por revisão própria:
nonce + capability nos formulários, escaping em todas as saídas, comparação de token
com `hash_equals`, desserialização sem classes, pasta de dados negada por `.htaccess`,
`bin/probe.php` recusa execução pela web (403) e erros do banco são redigidos antes de
ir para a página pública.

Modelo de ameaça, controles e como reportar uma falha: [docs/SECURITY.md](docs/SECURITY.md).

> A página de emergência é pública por desenho (URL com hash aleatório e `noindex`).
> Ela mostra métricas de infraestrutura, nunca credenciais ou dados de usuário.

## Privacidade

O Sentinel **não envia dados para fora do servidor**. Não há telemetria, conta,
licença online ou serviço de terceiro. Tudo fica em arquivos locais, apagados conforme
a retenção configurada. Os e-mails de alerta saem pelo próprio `mail()` do host.

## Limitações conhecidas

- Mede apenas o site onde está instalado (não é monitor externo multi-site).
- Em hospedagem compartilhada, `SHOW GLOBAL STATUS` pode ser limitado pelo provedor;
  quando isso acontece, o painel mostra `—` no lugar do número.
- A captura de requisições lentas enxerga o tempo total da requisição, não o perfil
  interno (para isso seria necessário um profiler).
- O WP-Cron é rede de segurança: durante um incidente ele não roda — por isso o cron
  do sistema é obrigatório para uma série confiável.
- O banimento por IP é **contornável** por proxy residencial e é a última camada, não a
  primeira: o ganho principal vem do orçamento por endpoint e da higiene.
- O guardião roda em PHP: se o gargalo for servir arquivo estático, ele não ajuda; se for
  PHP/MySQL (o caso comum), corta a requisição antes do trabalho caro.
- Cache de página anônimo e `stale-if-error` estão planejados (fase P3 do roadmap) e
  ainda **não** existem neste plugin.

## Licença

**PolyForm Noncommercial License 1.0.0 + Termos Suplementares de atribuição.**

Em resumo (o texto da [LICENSE](LICENSE) é o que vale):

- ✅ usar, copiar, modificar e distribuir para fins **não comerciais**;
- ✅ usar no próprio site, inclusive por **empresa com fins lucrativos**, desde que o
  software em si não seja vendido nem cobrado;
- ✅ instituições públicas, educacionais e sem fins lucrativos, com qualquer fonte de
  recursos;
- ❌ vender, revender, sublicenciar ou embutir o plugin em produto/serviço pago como
  parte relevante — isso exige licença comercial separada;
- ❗ manter visível o crédito **“Desenvolvido por Thalisson André — TuringTec LTDA”**
  no cabeçalho, no painel e na página de status, e preservar o `NOTICE`.

Este plugin **não é open source** no sentido da OSI: é *source-available* com uso não
comercial. Também não é distribuído pelo diretório oficial do WordPress.org (que exige
licença GPL).

Licença comercial: **contato@turingtec.com.br**.

## Créditos

Desenvolvido por **Thalisson André** para a **TuringTec LTDA**.
Site: [turingtec.com.br](https://turingtec.com.br) · Contato: contato@turingtec.com.br

Obrigado ao projeto WordPress, cujo CA bundle (`wp-includes/certificates/ca-bundle.crt`)
é reaproveitado para verificar o TLS das medições.
