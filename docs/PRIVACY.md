# Privacidade

O Sentinel **não envia dados para fora do servidor**: não há telemetria, conta, licença
online ou serviço de terceiro. Tudo o que ele grava fica em arquivos locais.

## O que é gravado

| Dado | Onde | Retenção |
|---|---|---|
| Métricas dos ciclos (tempos, threads, versões, disco) | `wp-content/sentinel/AAAA-MM.jsonl` | retenção configurável (padrão 90 dias) |
| Último ciclo | `latest.json` | sobrescrito a cada ciclo |
| Página de status | `sentinel-live-<hash>.html` | sobrescrita a cada ciclo |
| Requisições lentas | mesma JSONL | mesma retenção; **só o caminho**, sem query string |
| Contador do guardião | `wp-content/sentinel/guard/ip-<hash>.json` | 6 horas |
| Estatística de bloqueios | `guard/stats-AAAA-MM-DD.json` | 14 dias (sem IP) |
| Lista de IPs liberados | option `sentinel_settings` | enquanto configurada |

**O IP do visitante nunca é gravado.** O guardião usa
`HMAC-SHA256(ip, token_do_plugin || AAAAMMDD)`, truncado — um pseudônimo que muda todo
dia e não pode ser revertido sem o segredo do plugin. Ainda assim, hash é
**pseudonimização, não anonimização**: sob o GDPR continua sendo dado pessoal, e o
tratamento está descrito abaixo.

## Base legal (GDPR/UK GDPR)

- **Finalidade**: segurança da informação — limitar abuso automatizado, força bruta e
  varredura, mantendo o site disponível.
- **Base legal**: interesse legítimo do controlador (Art. 6(1)(f)), com apoio no
  Recital 49 (processamento estritamente necessário para segurança de rede e informação).
- **Necessidade**: não existe meio menos intrusivo de limitar requisições por origem sem
  distinguir origens; o identificador é pseudonimizado, tem retenção de horas e não é
  usado para perfilamento, marketing ou compartilhamento.
- **Balanceamento**: o titular não é identificado pelo controlador sem esforço
  desproporcional; a retenção é curta; não há decisão automatizada com efeito jurídico.

## Direitos do titular

Pedidos de acesso, oposição ou eliminação devem ser dirigidos ao operador do site (quem
instalou o plugin). Como o dado é um hash com sal rotativo diário e retenção de horas,
na prática ele deixa de existir em menos de 24 h; ainda assim, o operador pode desligar o
guardião (constante `SENTINEL_GUARD_OFF` ou arquivo `guard/off.json`) e apagar
`wp-content/sentinel/guard/` a qualquer momento.

## Recomendações para quem instala

1. Mencionar na política de privacidade: coleta de identificador pseudonimizado de
   origem para segurança, com retenção curta e base legal de interesse legítimo.
2. Manter o guardião desligado se o site não puder tratar esse dado; nesse caso, use
   apenas o monitoramento (que não coleta IP).
3. Não publicar a pasta `wp-content/sentinel/` (o plugin já cria `.htaccess` negando).

## Página de status pública

A página de emergência tem URL com hash aleatório, `noindex` e mostra apenas métricas de
infraestrutura — nunca credenciais, IPs, URLs de usuários ou conteúdo.
