# Segurança

## Modelo de ameaça

| Ator | Alcança | Superfície |
|---|---|---|
| Visitante anônimo | home, `/wp-json/*`, página de status (URL com hash) | REST sem token (401), página estática (métricas) |
| Administrador do site | painel Sentinel, token | formulários com nonce + capability |
| Quem escreve no banco (SQLi de terceiro, restore adulterado) | option `sentinel_settings` | nomes de arquivo, URLs de sonda, token |
| Quem lê logs do servidor | query strings | token do REST (mitigado por cabeçalho) |
| Rede (MITM no host) | tráfego da sonda | TLS verificado com CA bundle |

Premissa: o plugin roda em site público, em hospedagem compartilhada, e o painel é
usado por administradores. Não há API pública de escrita.

## Controles implementados

**Autenticação e autorização**

- Formulários `admin-post` exigem `check_admin_referer()` **e** `current_user_can()`
  (`manage_options`, filtrável por `sentinel_capability`). A renderização da tela
  também confere a capability.
- REST tem `permission_callback` próprio — nunca `__return_true` — com comparação de
  token por `hash_equals()` e recusa de token vazio.
- Token de 40 caracteres gerados por `wp_generate_password()`, com opção de rotação
  pelo painel; a tela exibe mascarado.
- Endpoint aceita o token no cabeçalho `X-Sentinel-Token` (fora do log de acesso);
  `?token=` continua aceito apenas por compatibilidade.

**Saída e dados**

- Todas as saídas dinâmicas passam por `esc_html`, `esc_attr` ou `esc_url`.
- Mensagens de erro do banco são redigidas (`for user '***'@'***'`) antes de qualquer
  persistência ou exibição — a página de status é pública.
- O log de requisições lentas guarda **apenas o caminho**, sem query string (evita
  token, chave de redefinição de senha e e-mail em histórico).
- `unserialize()` sempre com `allowed_classes => false`.
- Prefixo `sentinel_` em funções globais (evita colisão entre plugins).

**Arquivos**

- A pasta de dados nasce com `.htaccess` (`Require all denied`) e `index.php`.
- O nome da página de emergência é validado contra `^sentinel-live-[a-z0-9]{4,16}\.html$`,
  impedindo escrita fora do docroot (path traversal).
- Escrita atômica (`tmp` + `rename`) com `LOCK_EX`.
- `bin/probe.php` recusa execução pela web: responde **403 “CLI only”** quando o SAPI
  não é `cli`. O arquivo principal sai pelo guard `ABSPATH`.

**Rede**

- TLS verificado com o CA bundle do WordPress (`tls_verify` registrado em cada ciclo).
- `CURLOPT_FOLLOWLOCATION` desligado (evita bypass por redirecionamento).
- Alvos da sonda vêm da configuração do site, não de entrada de terceiros.

**Abuso**

- REST: no máximo um ciclo por 60 s.
- Botão “Medir agora”: mesmo freio.
- Requisições lentas: no máximo 30 registros por hora.
- Alertas: no máximo um e-mail a cada 30 min, após dois ciclos degradados.

**Guardião (0.2.0+)**

- Decide no carregamento do plugin, antes da query principal, sem consultar o banco por
  requisição (APCu quando existe; senão arquivo com `LOCK_EX`).
- **IP nunca é persistido**: `HMAC-SHA256` com sal derivado do token do plugin + data
  (rotativo diário), truncado; estado apagado em 6 h.
- **Whitelist obrigatória**: loopback, `SERVER_ADDR`, UA da sonda, lista do admin — a
  barreira contra autobloqueio.
- **Toda punição expira**: `429` com `Retry-After`; ban progressivo com teto de 6 h.
- **Falha aberto**: erro de contador/IO não bloqueia tráfego.
- **Kill switch em três lugares** e recuperação documentada (arquivo `off.json` por FTP).
- Sessão com cookie de login recebe 5× o orçamento (não isenção), o que limita o custo de
  um cookie forjado sem quebrar o editor de blocos.
- `guard_trust_proxy` vem **desligado**: `X-Forwarded-For` é falsificável e só deve ser
  usado atrás de proxy/CDN conhecido.
- Auditoria agregada por classe/dia, sem IP e sem URL.

## O que o plugin NÃO faz

- Não envia dados para servidores externos (sem telemetria, sem licença online).
- Não expõe credenciais na página de status: apenas métricas.
- Não registra IP: o guardião usa hash com sal diário; também não registra user-agent nem
  corpo de requisição.
- Não executa código remoto, não atualiza a si mesmo.

## Áreas sensíveis para quem for auditar

1. `Sentinel_Probe::db_config()` lê `wp-config.php` por regex — qualquer alteração no
   formato do arquivo precisa ser testada.
2. `Sentinel_Store::write_live()` grava no docroot: a validação do nome é a barreira
   contra path traversal.
3. `Sentinel_Probe::http_block()` faz requisições server-side: se um dia o alvo passar
   a vir de entrada de usuário, precisa de allowlist de host e esquema.
4. `Sentinel_Admin::render()` monta HTML com `printf`/concatenação — toda variável nova
   precisa de `esc_*`.

## Como reportar

Envie um e-mail para **contato@turingtec.com.br** com:

- versão do plugin e do WordPress;
- passos para reproduzir;
- impacto observado (leitura de dado, escrita, indisponibilidade).

Não abra issue pública antes do retorno. Prazo de resposta: até 5 dias úteis; correção
e divulgação coordenada após a confirmação.
