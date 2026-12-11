=== Sentinel — Monitor de Desempenho ===
Contributors: turingtec
Requires PHP: 7.4
Requires at least: 6.0
Tested up to: 7.0
Stable tag: 0.1.0
License: PolyForm Noncommercial License 1.0.0, com Termos Suplementares de atribuição
License URI: https://polyformproject.org/licenses/noncommercial/1.0.0

Sonda o próprio site a cada 5 minutos e explica por que ele fica lento.

== Descrição ==

O Sentinel mede, de forma independente do WordPress:

* HTTP: DNS, TCP, TLS, TTFB e total de `/`, `/wp-login.php` e `/wp-admin/`;
* MySQL: threads conectadas/rodando, conexões máximas, queries acima de 2 s, uptime,
  conexões abortadas;
* PHP: versão, OPcache (hit rate, memória), limite de memória e tempo de execução;
* WP: versão, WP-Cron atrasado, tamanho do autoload de options, transients expirados;
* Cache: presença de `advanced-cache.php`/`object-cache.php` e plugin de cache detectado;
* Host: disco livre e load average.

Cada ciclo gera uma linha em `wp-content/sentinel/AAAA-MM.jsonl` (protegido por
`.htaccess`) e regrava uma **página de emergência estática** em
`/sentinel-live-<hash>.html`, que o Apache serve sem executar PHP — útil justamente
quando o site está pendurado.

== Instalação ==

1. Envie a pasta `sentinel` para `wp-content/plugins/` e ative em Plugins.
2. Configure o cron do sistema (cPanel → Cron Jobs), a cada 5 minutos:

   */5 * * * * /usr/local/bin/php -q /caminho/do/site/wp-content/plugins/sentinel/bin/probe.php >/dev/null 2>&1

   Ajuste o binário do PHP conforme o servidor.
3. Alternativa sem cron (menos precisa, pois não mede de fora do pool de PHP):

   curl -H "X-Sentinel-Token: SEU_TOKEN" https://SEUSITE/wp-json/sentinel/v1/probe

   O token fica em Sentinel → Agendamento e pode ser regenerado a qualquer momento.
4. Abra **Sentinel** no menu do admin e clique em “Medir agora” para o primeiro ciclo.

== Perguntas frequentes ==

**Precisa do Cloudflare?** Não. Tudo roda no próprio servidor.
**Consome recursos?** ~2 requisições HTTP e 1 conexão MySQL a cada 5 minutos (~0,6% do
tráfego de um site pequeno).
**A página de emergência é pública?** Tem URL com hash aleatório e `noindex`, e contém
apenas métricas — nenhuma credencial ou dado de usuário.
**Posso usar em cliente/empresa?** Sim, para uso próprio. Vender o plugin, cobrar por
ele ou embuti-lo em produto comercial não é permitido pela licença.
**Preciso manter os créditos?** Sim. A citação “Desenvolvido por Thalisson André —
TuringTec LTDA” é obrigatória (ver LICENSE).

== Créditos ==

Desenvolvido por **Thalisson André** para a **TuringTec LTDA**.
Licenciado sob a PolyForm Noncommercial License 1.0.0 com Termos Suplementares de
atribuição. Este plugin não é distribuído pelo diretório oficial do WordPress.org.
