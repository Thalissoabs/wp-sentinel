# Testes da versão 0.3.0 — painel do guardião

Executado em 2026-12-11 no WordPress local (PHP 8.3, servidor embutido em 127.0.0.1:8080).
Saídas reais de execução.

## Resumo

| Suíte | Casos | Resultado |
|---|---|---|
| Sintaxe (`php -l`) | 8 arquivos | OK |
| Render do painel | 14 | OK (1 falso negativo do próprio teste) |
| Sem JavaScript (servidor aplica o nível) | 3 | OK |
| Com JavaScript (nível, edição, atalho, aviso) | 8 | OK |
| Layout (overflow 390/768/1400 px) | 3 | OK |

## Render

| Verificação | Resultado |
|---|---|
| Card `#sentinel-guard` presente | sim |
| 4 níveis (Leve, Equilibrado, Firme, Personalizado) | sim |
| Selo “recomendado” no Equilibrado | sim |
| Rádio do nível atual marcado | sim |
| Resumo em linguagem simples | sim |
| Ajustes avançados fechados por padrão | sim |
| 7 selos “Recomendado” (6 campos + XML-RPC) | sim |
| 6 atalhos “usar X” | sim |
| TTL em minutos, não segundos | sim |
| Textos sem jargão (busca, batimento, backup) | sim |
| Bloco “Se algo der errado” | sim |
| `data-presets` no formulário | sim |
| Nenhum `Fatal error`/`Warning`/`Notice` | sim |

## Sem JavaScript (o que o servidor garante)

| Ação | Resultado |
|---|---|
| POST com nível “firme” e números antigos | servidor aplica 60/10/4/3/30/30 e grava `preset=firme` |
| TTL enviado como 15 minutos | gravado como 900 s |
| POST com busca = 12 | grava `preset=custom` (Personalizado é consequência) |

## Com JavaScript (navegador real)

| Ação | Resultado |
|---|---|
| Clicar em “Firme” | todos os campos preenchidos, cartão e rádio marcados |
| Resumo após o clique | “60 páginas e 10 buscas por minuto” |
| Editar busca para 7 | nível vira Personalizado (cartão + rádio) |
| Editar busca para 3 | aviso no campo **e** no resumo (“menos de 5 pode barrar visitantes”) |
| Clicar em “usar 20” | campo volta a 20 |
| Valores de Equilibrado | nível volta a Equilibrado e o aviso desaparece |

## Layout

| Largura | Overflow |
|---|---|
| 390 px | 390/390 — nenhum |
| 768 px | 753/753 — nenhum |
| 1400 px | 1385/1385 — nenhum |

## Defeitos encontrados e corrigidos

1. **Aviso invisível**: o alerta de “buscas abaixo de 5” era criado dentro do acordeão
   fechado — existia no DOM, mas `innerText` vinha vazio e o usuário não via. Passou a
   ser repetido no resumo, que está sempre visível.
2. **Contagem de níveis no teste**: `class="sentinel__tile` também casa com o contêiner
   `sentinel__tiles`; a asserção passou a contar `data-preset`. Erro do teste, não da tela.

## Não testado

- Apache/LiteSpeed reais (ambiente local usa o servidor embutido).
- Leitores de tela (a marcação usa `label`, `details/summary` nativos e `radio`, mas não
  houve teste com NVDA/VoiceOver).
- Navegadores antigos sem suporte a `details` (Edge/Chrome/Firefox atuais funcionam).
