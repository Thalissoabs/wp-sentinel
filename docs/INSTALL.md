# Instalação

Tempo estimado: 8 a 10 minutos.

## 1. Enviar os arquivos

**Opção A — Gerenciador de Arquivos / FTP**

Envie a pasta `sentinel` inteira para `wp-content/plugins/`, ficando assim:

```
wp-content/plugins/sentinel/
├── sentinel.php
├── readme.txt
├── includes/class-sentinel-{store,probe,render,admin}.php
├── bin/probe.php
└── assets/admin.{css,js}
```

**Opção B — painel do WordPress**

Compacte a pasta `sentinel` em um `.zip` e use *Plugins → Adicionar novo → Enviar
plugin*. O WordPress extrai e mantém a estrutura.

## 2. Ativar

Em *Plugins → Plugins instalados*, ative **Sentinel — Monitor de Desempenho**.
A ativação:

- cria `wp-content/sentinel/` com `.htaccess` (nega acesso web) e `index.php`;
- gera o token do endpoint REST e o nome da página de emergência;
- agenda o evento de 5 minutos no WP-Cron (rede de segurança).

Se aparecer erro de permissão, ajuste `wp-content` para `755` (ou `775` quando o
servidor usa grupo compartilhado).

## 3. Cron do sistema (obrigatório)

O WP-Cron só roda quando alguém visita o site — justamente o que falha num pico. O
cron do sistema é quem mede de fora.

**cPanel → Avançado → Trabalhos Cron → Adicionar novo**

- Frequência: *Uma vez a cada 5 minutos* (`*/5 * * * *`)
- Comando:

  ```cron
  /usr/local/bin/php -q /home/USUARIO/public_html/wp-content/plugins/sentinel/bin/probe.php >/dev/null 2>&1
  ```

Descubra os caminhos reais antes:

```bash
cd ~/public_html && pwd
which php
```

Se `which php` não devolver nada, use o PHP do EasyApache da mesma versão do site
(cPanel → MultiPHP Manager):

```bash
ls /opt/cpanel/ea-php*/root/usr/bin/php
```

**Teste manual antes de confiar no cron:**

```bash
/usr/local/bin/php -q ~/public_html/wp-content/plugins/sentinel/bin/probe.php
```

Saída esperada:

```
[sentinel] 2026-12-11 15:10:22 level=ok home=200/1.83s login=200/0.94s db=ok threads=2 tempo=1.9s
```

## 4. Alternativa sem cron (menos precisa)

```bash
curl -H "X-Sentinel-Token: SEU_TOKEN" https://SEUSITE/wp-json/sentinel/v1/probe
```

O token aparece em *Sentinel → Agendamento*. Esta via roda dentro do PHP do site: ela
atualiza MySQL/PHP e reaproveita o último TTFB medido pelo cron (o painel sinaliza
“medição interna”). Sem o cron, não existe série confiável de tempo de resposta.

## 5. Verificar

1. *Sentinel* no admin: “Último ciclo” muda a cada 5 minutos e a origem é `cli`.
2. `wp-content/sentinel/` contém `AAAA-MM.jsonl` crescendo e `latest.json`.
3. A página de emergência abre pelo link do painel e mostra o status atual.
4. `https://SEUSITE/wp-content/sentinel/AAAA-MM.jsonl` responde **403**.
5. `curl https://SEUSITE/wp-json/sentinel/v1/probe` sem token responde **401**.

## Guardião (contenção)

Vem ativado junto com o plugin. Antes de confiar nele:

1. **Sentinel → Guardião**: revise os limites (padrão: busca 20/min, login 6/min, geral
   120/min). Suba os números se o site tiver muitas pessoas atrás do mesmo IP (escritório,
   universidade, operadora móvel).
2. **Atrás de Cloudflare/proxy?** Marque “Confiar em X-Forwarded-For” e inclua o IP de
   saída da equipe em “IPs liberados”. Sem proxy, deixe desmarcado — o cabeçalho é
   falsificável.
3. **Teste de falso positivo**: navegue normalmente por dois minutos (busca, login, admin)
   e confirme que nada recebeu `429`.

### Se você ficar bloqueado

- Espere o `Retry-After` (15 min no primeiro nível; dobra na reincidência, teto 6 h).
- **Por FTP/Gerenciador de Arquivos**: apague ou crie
  `wp-content/sentinel/guard/off.json`. Enquanto o arquivo existir com `until` no futuro,
  o guardião não age. Apagar o arquivo religa.
- **No `wp-config.php`**: `define( 'SENTINEL_GUARD_OFF', true );`
- **No painel**: botão “Desligar por 1 hora” (não exige FTP).

## Solução de problemas

| Sintoma | Causa provável | O que fazer |
|---|---|---|
| “Sem dados ainda” depois de 15 min | cron não rodou | rodar o comando do passo 3 na mão e ver o erro |
| `Último ciclo` parado | cron sem permissão no PHP CLI ou caminho errado | usar o binário do MultiPHP Manager |
| `level=bad` com “MySQL: …” | credenciais/host do banco | conferir `wp-config.php`; a senha é lida de lá |
| Painel vazio, JSONL existe | permissão de leitura | garantir que o usuário do PHP lê `wp-content/sentinel` |
| Erro ao ativar | `wp-content` sem escrita | ajustar permissão da pasta |
| TTFB sempre igual | só REST/WP-Cron ativos | criar o cron do sistema |

## Desinstalação

Desative o plugin e apague:

- `wp-content/plugins/sentinel/`
- `wp-content/sentinel/`
- `sentinel-live-*.html` na raiz do site

A opção `sentinel_settings` pode ser removida com:

```bash
wp option delete sentinel_settings
```
