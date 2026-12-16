# Resposta portável

O [`ChargeIntent`](cobranca-portavel.md) deixou a **ida** portável. O `Payment` é a
**volta**: a cobrança como o gateway respondeu, na mesma forma nos dez.

[← voltar à documentação](README.md)

```php
use PHPay\Support\{ChargeIntent, Money};

$pagamento = $phpay->createPayment(ChargeIntent::pix(Money::reais('149,90')));

$pagamento->gateway;        // 'Woovi'
$pagamento->id;             // o id que findPayment() aceita
$pagamento->status;         // ?PaymentStatus
$pagamento->pixCopyPaste;   // o copia e cola
$pagamento->payload;        // a resposta crua, intacta
```

O `createCharge()` continua lá e continua devolvendo o array de cada gateway.
Mudar o retorno dele quebraria quem lê o array e quem implementa
`SupportsChargeIntents`, então o `createPayment()` é um método novo, numa
capacidade nova.

## Por que existe

O mesmo copia e cola mora em seis lugares diferentes entre os gateways:

| gateway | onde está o copia e cola |
| --- | --- |
| Asaas | **outro endpoint**, `payments/{id}/pixQrCode` → `payload` |
| Woovi | `charge.brCode` |
| Mercado Pago | `point_of_interaction.transaction_data.qr_code` |
| PagBank | `qr_codes[0].text` |
| Pagar.me | `charges[0].last_transaction.qr_code` |
| Cielo | `Payment.QrCodeString` |
| Inter | `pixCopiaECola` |

Quem trocava de gateway não reescrevia a criação, mas reescrevia toda a leitura.

## Os campos

| campo | o que é |
| --- | --- |
| `gateway` | quem tem a cobrança. No [fallback](fallback.md) é **quem cobrou**, o que o array não diz |
| `id` | o id que `findPayment()` aceita naquele gateway |
| `method` | `Method`, quando o gateway diz |
| `amount` | `Money`. Na criação é o do intent, que é autoritativo |
| `status` | `PaymentStatus`, ou `null` quando a resposta não trouxe estado |
| `pixCopyPaste` | o código EMV do Pix |
| `boletoLine` | a linha digitável |
| `boletoUrl` | onde o boleto é impresso |
| `checkoutUrl` | página hospedada onde o pagador paga |
| `expiresAt` | quando deixa de ser pagável, ou o vencimento do boleto |
| `missing` | campos que uma leitura depois da escrita não conseguiu preencher |
| `payload` | a resposta decodificada, intacta. Leia com `get('a.b.c')` |

**Campo que o gateway não mandou é `null`, nunca palpite.** Status ausente não vira
`PENDING`, do mesmo jeito que o webhook sem status não vira `UNKNOWN`.

A imagem do QR Code fica de fora de propósito: metade dos gateways manda URL, a
outra metade manda PNG em base64, e o Inter não manda nada. O copia e cola **é** o
pagamento, e qualquer codificador de QR o renderiza. A imagem de cada gateway
continua no `payload`.

## Depois que a cobrança existe, nada lança

O Asaas não devolve o copia e cola nem a linha digitável na criação. A biblioteca
os lê logo depois, em endpoints próprios. Se essa leitura falhar e a biblioteca
lançasse, quem chamou leria "falhou" e criaria outra cobrança: é a cobrança dupla
que o [retry](retry-e-idempotencia.md) existe para impedir, entrando por outra
porta.

Então o `Payment` volta mesmo assim, e diz o que faltou:

```php
$pagamento = $phpay->createPayment($intent);

if (!$pagamento->isComplete()) {
    // $pagamento->missing === ['pixCopyPaste']
    $pagamento = $phpay->findPayment($pagamento->id); // leitura, repetível
}
```

Isso não contradiz o [modelo de erros](erros.md): a criação **foi** um sucesso.
Falha da **própria** criação continua sendo `ApiException`.

## Consulta

`findPayment(string $id)` devolve o mesmo `Payment`. É uma capacidade à parte
(`Capability::PAYMENT_LOOKUP`), porque nem todo gateway que cria sabe consultar:

| gateway | consulta? | |
| --- | :-: | --- |
| AbacatePay | — | a v1 lista cobranças e não busca nenhuma por id |
| Rede | — | a biblioteca fala com a v2, e a forma da consulta lá não foi confirmada |
| Inter | ✅ | tenta `cob` e, se o txid for recusado, `cobv`: o id não diz qual dos dois é |
| os outros sete | ✅ | |

Na consulta, ao contrário da criação, falha lança: é leitura, e tentar de novo não
cobra ninguém.

## O que cada gateway tem de particular

- **Asaas**: o copia e cola e a linha digitável vêm de uma segunda leitura, que não
  é feita quando a cobrança já está paga ou encerrada. Com `billingType: UNDEFINED`
  o pagador ainda vai escolher, e `method` fica `null`.
- **Woovi**: o `id` é o **correlationID**, o seu id, que a consulta e o webhook usam.
- **PagBank**: o pedido não tem estado próprio, e o Pix volta com `charges: []` até
  ser pago. Um Pix recém-criado tem `status` **nulo**.
- **Pagar.me**: o `id` é o do pedido (`or_…`). A linha digitável é `line`, porque o
  `barcode` de lá é a URL de uma imagem.
- **Cielo**: o copia e cola vem na criação e não aparece na consulta. Guarde o da
  criação. Um Pix expirado e não pago continua com status 12 (pendente).
- **Efí**: só boleto, que é o caminho portável dela. Criação e consulta põem os
  mesmos campos em lugares diferentes, e os dois são lidos. Um *bolix* traz também o
  copia e cola.
- **Rede**: `00` é pago, a menos que a cobrança tenha ido com `capture: false` no
  `withExtra()`. Aí é `AUTHORIZED`, porque é dinheiro que ainda não entrou.
- **AbacatePay**: a cobrança é um link, então o que se paga é o `checkoutUrl`.
